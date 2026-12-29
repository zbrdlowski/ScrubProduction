[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [string] $DumpPath
)

$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($DumpPath)) {
    Add-Type -AssemblyName System.Windows.Forms
    $dumpPicker = [System.Windows.Forms.OpenFileDialog]::new()
    try {
        $dumpPicker.Title = 'Select the Debian SQL dump'
        $dumpPicker.Filter = 'SQL dumps (*.sql)|*.sql'
        $dumpPicker.CheckFileExists = $true
        $dumpPicker.CheckPathExists = $true
        $dumpPicker.RestoreDirectory = $true

        if ($dumpPicker.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK) {
            return
        }
        $DumpPath = $dumpPicker.FileName
    } finally {
        $dumpPicker.Dispose()
    }
}

$database = 'scrubproduction'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$mysqldump = 'C:\xampp\mysql\bin\mysqldump.exe'
$connectionArgs = @('--no-defaults', '--protocol=tcp', '--host=127.0.0.1', '--user=root', '--default-character-set=utf8mb4')
$settingsFilter = "environment = 'development' AND section IN ('sftp', 'smtp')"

$dumpFile = Get-Item -LiteralPath $DumpPath
if ($dumpFile -isnot [System.IO.FileInfo] -or $dumpFile.Extension -ine '.sql' -or $dumpFile.Length -eq 0) {
    throw 'Provide a non-empty .sql dump file.'
}
foreach ($client in @($mysql, $mysqldump)) {
    if (-not (Test-Path -LiteralPath $client -PathType Leaf)) {
        throw "XAMPP MariaDB client not found at $client"
    }
}

$backupDirectory = Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'Darkscrub\Backups'
[void] [System.IO.Directory]::CreateDirectory($backupDirectory)
$runId = (Get-Date -Format 'yyyyMMdd-HHmmssfff') + '-' + [Guid]::NewGuid().ToString('N').Substring(0, 8)
$settingsBackup = Join-Path $backupDirectory "$runId-development-sftp-smtp.sql"
$compatibleDump = Join-Path ([System.IO.Path]::GetTempPath()) "darkscrub-$runId-xampp.sql"

function New-XamppCompatibleDump {
    param(
        [string] $SourcePath,
        [string] $DestinationPath
    )

    $replacements = [ordered] @{
        '(?i)(\bCOLLATE(?:\s*=\s*|\s+)`?)utf8mb4_uca1400_ai_ci\b' = '${1}utf8mb4_unicode_ci'
        '(?i)(\bCOLLATE(?:\s*=\s*|\s+)`?)utf8mb3_uca1400_ai_ci\b' = '${1}utf8_unicode_ci'
        '(?i)(\bCOLLATE(?:\s*=\s*|\s+)`?)utf8mb3_' = '${1}utf8_'
        '(?i)(\b(?:CHARACTER SET\s+|CHARSET\s*=\s*|SET NAMES\s+)`?)utf8mb3\b' = '${1}utf8'
    }

    # Match ASCII SQL syntax through a one-byte encoding. Dump rows may contain binary data.
    $byteEncoding = [System.Text.Encoding]::GetEncoding(28591)
    $buffer = [byte[]]::new(65536)
    $pendingLine = [System.IO.MemoryStream]::new()
    $changedLines = 0
    $reader = [System.IO.File]::OpenRead($SourcePath)
    try {
        $writer = [System.IO.File]::Create($DestinationPath)
        try {
            $writePendingLine = {
                $bytes = $pendingLine.GetBuffer()
                $length = [int] $pendingLine.Length
                $line = $byteEncoding.GetString($bytes, 0, $length)
                $convertedLine = $line
                if ($line -notmatch '^\s*(?:INSERT|REPLACE)\b') {
                    foreach ($pattern in $replacements.Keys) {
                        $convertedLine = [regex]::Replace($convertedLine, $pattern, $replacements[$pattern])
                    }
                }
                $changed = $convertedLine -cne $line
                if ($changed) {
                    $bytes = $byteEncoding.GetBytes($convertedLine)
                    $length = $bytes.Length
                }
                $writer.Write($bytes, 0, $length)
                $pendingLine.SetLength(0)
                return [int] $changed
            }

            while (($read = $reader.Read($buffer, 0, $buffer.Length)) -gt 0) {
                $offset = 0
                while ($offset -lt $read) {
                    $lineEnd = [Array]::IndexOf($buffer, [byte] 10, $offset, $read - $offset)
                    if ($lineEnd -lt 0) {
                        $pendingLine.Write($buffer, $offset, $read - $offset)
                        break
                    }
                    $pendingLine.Write($buffer, $offset, $lineEnd - $offset + 1)
                    $changedLines += & $writePendingLine
                    $offset = $lineEnd + 1
                }
            }
            if ($pendingLine.Length -gt 0) {
                $changedLines += & $writePendingLine
            }
        } finally {
            $writer.Dispose()
        }
    } finally {
        $reader.Dispose()
        $pendingLine.Dispose()
    }
    return $changedLines
}

function Invoke-LocalSqlFile {
    param(
        [string] $SqlPath,
        [string] $Phase
    )

    $stdoutPath = Join-Path $backupDirectory "$runId-$Phase.out.log"
    $stderrPath = Join-Path $backupDirectory "$runId-$Phase.err.log"
    $clientArgs = $connectionArgs + @('--one-database', '--binary-mode', $database)

    $process = Start-Process -FilePath $mysql -ArgumentList $clientArgs -WindowStyle Hidden -Wait -PassThru `
        -RedirectStandardInput $SqlPath -RedirectStandardOutput $stdoutPath -RedirectStandardError $stderrPath
    if ($process.ExitCode -ne 0) {
        throw "$Phase failed with exit code $($process.ExitCode). MariaDB log: $stderrPath"
    }

    Remove-Item -LiteralPath $stdoutPath, $stderrPath -ErrorAction SilentlyContinue
}

$lockPath = Join-Path $backupDirectory 'import-scrubproduction.lock'
try {
    $importLock = [System.IO.FileStream]::new(
        $lockPath, [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite,
        [System.IO.FileShare]::None, 4096, [System.IO.FileOptions]::DeleteOnClose
    )
} catch [System.IO.IOException] {
    throw 'Could not lock the local import. Check whether another import is running.'
}

try {
    $dumpArgs = $connectionArgs + @(
        '--single-transaction', '--no-create-info', '--skip-triggers', '--skip-add-locks', '--skip-disable-keys'
        '--replace', '--skip-extended-insert', "--where=$settingsFilter", "--result-file=$settingsBackup"
        $database, 'app_settings'
    )
    & $mysqldump @dumpArgs
    if ($LASTEXITCODE -ne 0) {
        throw 'The local settings backup failed. The dump import has not started.'
    }
    $backupSql = Get-Content -LiteralPath $settingsBackup -Raw -Encoding UTF8
    if ([regex]::Matches($backupSql, '(?m)^REPLACE INTO').Count -ne 2) {
        throw 'The backup must contain both development rows for SFTP and SMTP. The dump import has not started.'
    }
    $transactionalBackup = "START TRANSACTION;`r`n" + $backupSql + "`r`nCOMMIT;`r`n"
    [System.IO.File]::WriteAllText($settingsBackup, $transactionalBackup, [System.Text.UTF8Encoding]::new($false))

    Write-Host "Local settings backup saved to $settingsBackup"
    Write-Host 'Preparing an XAMPP-compatible copy of the dump'
    $changedLines = New-XamppCompatibleDump -SourcePath $dumpFile.FullName -DestinationPath $compatibleDump
    Write-Host "Converted charset or collation on $changedLines lines"
    $importFailure = $null
    $restoreFailure = $null
    try {
        Write-Host "Importing $($dumpFile.FullName) into local $database"
        Invoke-LocalSqlFile -SqlPath $compatibleDump -Phase 'import'
    } catch {
        $importFailure = $_.Exception.Message
    } finally {
        try {
            Write-Host 'Restoring development settings for SFTP and SMTP'
            Invoke-LocalSqlFile -SqlPath $settingsBackup -Phase 'restore'
        } catch {
            $restoreFailure = $_.Exception.Message
        }
    }

    if ($restoreFailure) {
        $errors = @($importFailure, $restoreFailure, "The settings backup is available at $settingsBackup")
        throw (($errors | Where-Object { $_ }) -join [Environment]::NewLine)
    }
    if ($importFailure) {
        throw "$importFailure The local SFTP and SMTP settings were restored."
    }

    Write-Host 'Import complete. Local SFTP and SMTP settings were restored.'
} finally {
    Remove-Item -LiteralPath $compatibleDump -ErrorAction SilentlyContinue
    $importLock.Dispose()
}
