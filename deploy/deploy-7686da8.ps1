# One-time deployment of 2e75731..7686da8 plus two PHP 7.4 compatibility fixes. Requires Windows OpenSSH and Git.
[CmdletBinding()]
param(
    [ValidatePattern('^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+$')]
    [string]$SshTarget = 'scrub@192.168.100.38',
    [ValidatePattern('^/[a-zA-Z0-9_./-]+$')]
    [string]$RemoteRoot = '/var/www/darkscrub',
    [switch]$PrepareOnly
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
$repo = Split-Path -Parent $PSScriptRoot
$base = '2e75731dbc430a9d8957a300d37a3296881a9dae'
$commit = '7686da81eb671609ce828987b40ac5b69f641ba7'
function Invoke-Checked {
    param([string]$Program, [string[]]$Arguments)
    & $Program @Arguments
    if ($LASTEXITCODE -ne 0) { throw "$Program failed (exit $LASTEXITCODE). Deployment stopped." }
}
function Write-Utf8Lf {
    param([string]$Path, [string]$Content)
    [IO.File]::WriteAllText($Path, $Content.Replace("`r`n", "`n"), [Text.UTF8Encoding]::new($false))
}
foreach ($tool in @('git', 'ssh', 'scp', 'tar')) { $null = Get-Command $tool -ErrorAction Stop }
$files = @(& git -C $repo diff --name-only --diff-filter=AM $base $commit -- db includes scripts index.php)
if ($LASTEXITCODE -ne 0 -or $files.Count -ne 51) { throw 'Expected 51 application/SQL files in the pinned commit range.' }
foreach ($file in $files) {
    if ($file -notmatch '^(db/|includes/|scripts/|index\.php$)' -or $file -match '(^|/)\.\.?(/|$)|[^a-zA-Z0-9_./-]') {
        throw "Unexpected archive path: $file"
    }
}
$job = 'darkscrub-7686da8-' + [Guid]::NewGuid().ToString('N')
$work = Join-Path $repo ('.cache\' + $job)
$null = New-Item -ItemType Directory -Path $work
$archive = Join-Path $work 'payload.tar'
Invoke-Checked git (@('-C', $repo, 'archive', '--format=tar', "--output=$archive", $commit, '--') + $files)

# Apply only these two reviewed PHP 7.4 fixes to the pinned release archive.
# Other working-tree edits are deliberately not part of this deployment.
$payload = Join-Path $work 'payload'
$null = New-Item -ItemType Directory -Path $payload
Invoke-Checked tar @('-xf', $archive, '-C', $payload)
$oldScope = @'
    return match ((int) ($_SESSION['dpt'] ?? 0)) {
        2, 4 => 'G', // Graphics Designer, Production
        6 => 'P',    // Plastics
        default => auth_can('orders.admin') ? ORDERS_QUICK_ITEM_STATUS_ALL : '',
    };
'@
$newScope = @'
    $department = (int) ($_SESSION['dpt'] ?? 0);
    if ($department === 2 || $department === 4) {
        return 'G'; // Graphics Designer, Production
    }
    if ($department === 6) {
        return 'P'; // Plastics
    }
    return auth_can('orders.admin') ? ORDERS_QUICK_ITEM_STATUS_ALL : '';
'@
$quickPath = Join-Path $payload 'includes\orders_quick_item_status.php'
$quickSource = [IO.File]::ReadAllText($quickPath).Replace("`r`n", "`n")
if (-not $quickSource.Contains($oldScope.Replace("`r`n", "`n"))) { throw 'Unexpected quick-status source in the pinned archive.' }
Write-Utf8Lf $quickPath ($quickSource.Replace($oldScope.Replace("`r`n", "`n"), $newScope.Replace("`r`n", "`n")))
$statusPath = Join-Path $payload 'includes\orders_status_helpers.php'
$statusSource = [IO.File]::ReadAllText($statusPath).Replace("`r`n", "`n")
$oldSignature = 'function ordersStatusCountQuery(mysqli $conn, string $sql, string $types, array $params): mysqli_result|false'
$newSignature = '/** @return mysqli_result|false */' + "`n" + 'function ordersStatusCountQuery(mysqli $conn, string $sql, string $types, array $params)'
if (-not $statusSource.Contains($oldSignature)) { throw 'Unexpected status-count signature in the pinned archive.' }
Write-Utf8Lf $statusPath ($statusSource.Replace($oldSignature, $newSignature))
Invoke-Checked tar (@('-cf', $archive, '-C', $payload, '--') + $files)
Write-Utf8Lf (Join-Path $work 'files.txt') (($files -join "`n") + "`n")
$migration = @'
<?php
// This helper stays in the private staging directory, outside the web root.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
[$script, $app, $payload, $backup, $dump] = $argv;
umask(0077);
$credentials = $backup . '/database-client.cnf';
$exitCode = 0;
try {
    chdir($app);
    require $app . '/includes/conn.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Production conn.php did not provide PDO.');
    }
    if (function_exists('appPrivateConfig') && (appPrivateConfig()['environment'] ?? '') !== 'production') {
        throw new RuntimeException('The server configuration is not marked production.');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $lang = $pdo->query("SHOW COLUMNS FROM employees LIKE 'lang'")->fetch(PDO::FETCH_ASSOC);
    if ($lang && (strtolower(str_replace(' ', '', $lang['Type'])) !== "enum('svk','eng')"
        || $lang['Null'] !== 'NO' || $lang['Default'] !== 'SVK')) {
        throw new RuntimeException('Existing employees.lang has an unexpected definition; no changes made.');
    }
    $check = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'order_display_preferences'");
    $preferencesExist = (bool) $check->fetchColumn();
    if ($preferencesExist) {
        $pdo->query('SELECT user_id, header_expanded FROM order_display_preferences LIMIT 0');
    }
    if (!isset($host, $username, $password, $dbname) || $dbname === '') {
        throw new RuntimeException('Cannot read the existing database connection for the backup.');
    }
    $quote = static function ($value): string {
        return '"' . strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r']) . '"';
    };
    $options = "[client]\nhost=" . $quote($host) . "\nuser=" . $quote($username)
        . "\npassword=" . $quote($password) . "\n";
    if (file_put_contents($credentials, $options) === false) { throw new RuntimeException('Cannot create private dump configuration.'); }
    $command = [$dump, '--defaults-extra-file=' . $credentials, '--single-transaction', '--skip-lock-tables',
        '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', $dbname, 'employees'];
    if ($preferencesExist) { $command[] = 'order_display_preferences'; }
    echo "Backing up the affected database tables...\n";
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'],
        1 => ['file', $backup . '/database-before.sql', 'w'],
        2 => ['file', $backup . '/database-backup-errors.log', 'w']], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0 || filesize($backup . '/database-before.sql') === 0) {
        throw new RuntimeException('Database backup failed; inspect the private backup log. No migration executed.');
    }
    unlink($credentials);
    $pdo->exec('SET SESSION lock_wait_timeout = 30');
    echo "Applying the two additive database migrations...\n";
    if (!$lang) {
        // Also works on MySQL versions without ADD COLUMN IF NOT EXISTS.
        $sql = file_get_contents($payload . '/db/employee_language.sql');
        $pdo->exec(str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $sql));
    }
    $pdo->exec(file_get_contents($payload . '/db/orders/order_display_preferences.sql'));
    $pdo->query('SELECT lang FROM employees LIMIT 0');
    $pdo->query('SELECT user_id, header_expanded FROM order_display_preferences LIMIT 0');
    echo "Database migrations OK.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof PDOException
        ? "Database operation failed. Application files have not been replaced; check DB privileges/schema.\n"
        : $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if (is_file($credentials)) { unlink($credentials); }
}
exit($exitCode);
'@
Write-Utf8Lf (Join-Path $work 'migrate.php') ($migration + "`n")
$installer = @'
#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
app=$(realpath -e -- "$1")
stage=$(realpath -e -- "$2")
backup='not created yet'
trap 'rc=$?; printf "Deployment stopped (exit %s). Backup: %s\nAdditive DB changes, if applied, are retained.\n" "$rc" "$backup" >&2; exit "$rc"' ERR
[[ $EUID -eq 0 && "$app" != / && -f "$app/index.php" && -f "$app/includes/conn.php" ]]
for tool in php tar flock systemctl install sha256sum; do command -v "$tool" >/dev/null; done
php -r 'echo "Debian CLI PHP: ", PHP_VERSION, PHP_EOL; if (PHP_VERSION_ID < 70400) { fwrite(STDERR, "This release requires PHP 7.4 or newer. No application/DB changes made.\n"); exit(1); }'
dump=$(command -v mariadb-dump || command -v mysqldump)
exec 9>/var/lock/darkscrub-deploy.lock
flock -n 9
# Identify running PHP handlers before any production changes.
services=()
while read -r unit rest; do
    [[ -z "$unit" ]] || services+=("$unit")
done < <(systemctl list-units --type=service --state=running --no-legend --plain 'php*-fpm.service')
if systemctl is-active --quiet apache2.service; then services+=(apache2.service); fi
if [[ ${#services[@]} -eq 0 ]]; then
    echo 'No running Apache/PHP-FPM service found. Check the server setup before deploying.' >&2
    exit 1
fi
cd "$stage"
sha256sum --check payload.sha256
mkdir payload
tar --extract --file payload.tar --directory payload --no-same-owner
mapfile -t files < files.txt
[[ ${#files[@]} -eq 51 ]]
syntax_failed=0
for file in "${files[@]}"; do
    [[ "$file" =~ ^[a-zA-Z0-9_./-]+$ && "$file" != /* && "/$file/" != *'/../'* ]]
    [[ -f "payload/$file" && ! -L "payload/$file" ]]
    [[ "$(realpath -m -- "$app/$file")" == "$app/$file" ]]
    [[ -d "$(dirname -- "$app/$file")" ]]
    if [[ -e "$app/$file" ]]; then [[ -f "$app/$file" ]]; fi
    if [[ "$file" == *.php ]]; then
        if ! lint_output=$(php -l "payload/$file" 2>&1); then
            printf '%s\n' "$lint_output" >&2
            syntax_failed=1
        fi
    fi
done
if [[ $syntax_failed -ne 0 ]]; then
    echo 'PHP syntax validation failed. No production application or database changes made.' >&2
    exit 1
fi
php -l migrate.php >/dev/null
echo 'All PHP files passed syntax checks on Debian.'
backup=$(mktemp -d /var/backups/darkscrub-7686da8-XXXXXXXX)
printf 'Backup: %s\n' "$backup"
: > "$backup/existing-files.txt"
: > "$backup/new-files.txt"
for file in "${files[@]}"; do
    if [[ -f "$app/$file" ]]; then
        printf '%s\n' "$file" >> "$backup/existing-files.txt"
    else
        printf '%s\n' "$file" >> "$backup/new-files.txt"
    fi
done
tar --create --gzip --file "$backup/files-before.tar.gz" --directory "$app" --no-recursion --files-from "$backup/existing-files.txt"
cp files.txt "$backup/deployed-files.txt"
printf '%s\n' '2e75731dbc430a9d8957a300d37a3296881a9dae..7686da81eb671609ce828987b40ac5b69f641ba7 + php74-v1' > "$backup/commits.txt"
php migrate.php "$app" "$stage/payload" "$backup" "$dump"
# Replace each file by rename; publish index.php last. Preserve existing ownership/mode.
for file in "${files[@]}"; do
    [[ "$file" == index.php ]] || printf '%s\n' "$file"
done > publish-files.txt
printf '%s\n' index.php >> publish-files.txt
while IFS= read -r file; do
    destination="$app/$file"
    parent=$(dirname -- "$destination")
    reference="$app/index.php"
    [[ ! -f "$destination" ]] || reference="$destination"
    owner=$(stat -c %u -- "$reference")
    group=$(stat -c %g -- "$reference")
    mode=$(stat -c %a -- "$reference")
    temporary=$(mktemp "$parent/.darkscrub-deploy.XXXXXXXX")
    install -o "$owner" -g "$group" -m "$mode" -- "$stage/payload/$file" "$temporary"
    mv -fT -- "$temporary" "$destination"
done < publish-files.txt
for service in "${services[@]}"; do
    systemctl reload "$service"
    systemctl is-active --quiet "$service"
done
for file in "${files[@]}"; do cmp --silent -- "$stage/payload/$file" "$app/$file"; done
printf '\nDeployment 7686da8 + PHP 7.4 fixes completed: 51 files and 2 migrations.\nBackup: %s\nReload the browser with Ctrl+F5.\n' "$backup"
'@
Write-Utf8Lf (Join-Path $work 'deploy.sh') ($installer + "`n")
$digest = (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant()
Write-Utf8Lf (Join-Path $work 'payload.sha256') ($digest + "  payload.tar`n")
Write-Host "Prepared 51 files from commit 7686da8 + PHP 7.4 fixes in $work"
if ($PrepareOnly) { Write-Host 'PrepareOnly: no server connection or production changes.'; return }
$remoteStage = '/tmp/' + $job
Invoke-Checked ssh @($SshTarget, "umask 077 && mkdir -- '$remoteStage'")
$uploads = @('payload.tar', 'payload.sha256', 'files.txt', 'migrate.php', 'deploy.sh') | ForEach-Object { Join-Path $work $_ }
Invoke-Checked scp ($uploads + @("${SshTarget}:$remoteStage/"))
Write-Host 'The next step asks for sudo if required, then backs up and updates production.'
Invoke-Checked ssh @('-t', $SshTarget, "sudo -- bash '$remoteStage/deploy.sh' '$RemoteRoot' '$remoteStage'")
Write-Host 'Done. Open http://192.168.100.38/darkscrub/ and press Ctrl+F5.'
