#Requires -Version 5.1
<#
Allows WhatsApp app links from the two Darkscrub HTTP origins for the current
Windows user in Chrome and Edge. Does not change JavaScript or server settings.
Run with -WhatIf to preview, or -Remove to remove only these two exact rules.
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param([switch]$Remove)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0

function Merge-DarkscrubWhatsAppPolicy {
    param([AllowEmptyString()][string]$Json, [switch]$Remove)

    # A leading dot disables subdomain matching; :80 limits the default HTTP port.
    $origins = @('http://.localhost:80', 'http://192.168.100.38:80')
    $entries = @()
    if (-not [string]::IsNullOrWhiteSpace($Json)) {
        if (-not $Json.Trim().StartsWith('[') -or -not $Json.Trim().EndsWith(']')) {
            throw 'The existing browser policy is not a JSON array. Nothing was changed.'
        }
        # A wrapper keeps empty/single/multiple arrays identical in PowerShell 5.1 and 7.
        $decoded = ConvertFrom-Json -InputObject ('{"entries":' + $Json + '}') -ErrorAction Stop
        $entries = $decoded.entries
    }
    foreach ($entry in $entries) {
        if ($null -eq $entry -or -not ($entry.PSObject.Properties.Name -contains 'protocol') -or
            -not ($entry.PSObject.Properties.Name -contains 'allowed_origins') -or
            $entry.protocol -isnot [string] -or $entry.allowed_origins -isnot [array]) {
            throw 'The existing browser policy has an unsupported entry. Nothing was changed.'
        }
        foreach ($origin in $entry.allowed_origins) {
            if ($origin -isnot [string]) {
                throw 'The existing browser policy has an invalid origin. Nothing was changed.'
            }
        }
    }

    $changed = $false
    $result = @()
    if ($Remove) {
        foreach ($entry in $entries) {
            if ($entry.protocol -ceq 'whatsapp') {
                $remaining = @($entry.allowed_origins | Where-Object { $origins -cnotcontains $_ })
                if ($remaining.Count -ne $entry.allowed_origins.Count) {
                    $changed = $true
                    if ($remaining.Count -eq 0) { continue }
                    $entry.allowed_origins = $remaining
                }
            }
            $result += $entry
        }
    } else {
        $result = $entries
        $whatsAppEntries = @($result | Where-Object { $_.protocol -ceq 'whatsapp' })
        if ($whatsAppEntries.Count -eq 0) {
            $result += [pscustomobject]@{ protocol = 'whatsapp'; allowed_origins = $origins }
            $changed = $true
        } else {
            $knownOrigins = @($whatsAppEntries | ForEach-Object { $_.allowed_origins })
            $missing = @($origins | Where-Object { $knownOrigins -cnotcontains $_ })
            if ($missing.Count -gt 0) {
                $whatsAppEntries[0].allowed_origins = @($whatsAppEntries[0].allowed_origins) + $missing
                $changed = $true
            }
        }
    }
    [pscustomobject]@{
        Changed = $changed
        Empty = $result.Count -eq 0
        Json = ConvertTo-Json -InputObject @($result) -Depth 30 -Compress
    }
}

$policyName = 'AutoLaunchProtocolsFromOrigins'
$browsers = @(
    @{ Name = 'Chrome'; Path = 'HKCU:\Software\Policies\Google\Chrome'; MachinePath = 'HKLM:\Software\Policies\Google\Chrome'; PolicyPage = 'chrome://policy' },
    @{ Name = 'Edge'; Path = 'HKCU:\Software\Policies\Microsoft\Edge'; MachinePath = 'HKLM:\Software\Policies\Microsoft\Edge'; PolicyPage = 'edge://policy' }
)

# Read and validate both browsers before making any change.
$plans = @()
foreach ($browser in $browsers) {
    $raw = ''
    $exists = $false
    if (Test-Path -LiteralPath $browser.Path) {
        $key = Get-Item -LiteralPath $browser.Path
        $exists = $key.GetValueNames() -contains $policyName
        if ($exists) {
            if ($key.GetValueKind($policyName) -ne [Microsoft.Win32.RegistryValueKind]::String) {
                throw ($browser.Name + ': existing policy must be REG_SZ. Nothing was changed.')
            }
            $raw = [string]$key.GetValue($policyName)
        }
    }
    if (Test-Path -LiteralPath $browser.MachinePath) {
        $machineKey = Get-Item -LiteralPath $browser.MachinePath
        if ($machineKey.GetValueNames() -contains $policyName) {
            Write-Warning ($browser.Name + ': a machine-wide policy may override this user setting. Verify it on ' + $browser.PolicyPage + '.')
        }
    }
    $merged = Merge-DarkscrubWhatsAppPolicy -Json $raw -Remove:$Remove
    $plans += [pscustomobject]@{ Browser = $browser; Exists = $exists; Previous = $raw; Merged = $merged }
}

Write-Host 'Scope: current Windows user; protocol whatsapp; HTTP localhost:80 and 192.168.100.38:80.'
Write-Host 'Browser policies apply to the whole origin, including other paths on these hosts.'
foreach ($plan in $plans) {
    $browser = $plan.Browser
    if (-not $plan.Merged.Changed) {
        Write-Host ($browser.Name + ': no change needed.')
        continue
    }
    $action = if ($Remove) { 'Remove the two Darkscrub WhatsApp rules' } else { 'Allow the two Darkscrub origins to open WhatsApp without a prompt' }
    Write-Host ($browser.Name + ' planned value: ' + $plan.Merged.Json)
    if (-not $PSCmdlet.ShouldProcess($browser.Path, $action)) { continue }

    # Refuse to overwrite a policy changed after the initial read.
    $currentExists = $false
    $current = ''
    if (Test-Path -LiteralPath $browser.Path) {
        $currentKey = Get-Item -LiteralPath $browser.Path
        $currentExists = $currentKey.GetValueNames() -contains $policyName
        if ($currentExists) { $current = [string]$currentKey.GetValue($policyName) }
    }
    if ($currentExists -ne $plan.Exists -or $current -cne $plan.Previous) {
        throw ($browser.Name + ': policy changed while preparing this update. Run the script again.')
    }
    $backupDirectory = Join-Path $env:LOCALAPPDATA 'Darkscrub\BrowserPolicyBackups'
    New-Item -ItemType Directory -Path $backupDirectory -Force | Out-Null
    $backupPath = Join-Path $backupDirectory ($browser.Name + '-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N') + '.json')
    [pscustomobject]@{ RegistryPath = $browser.Path; ValueName = $policyName; Existed = $plan.Exists; PreviousValue = $plan.Previous } |
        ConvertTo-Json -Depth 30 | Set-Content -LiteralPath $backupPath -Encoding UTF8

    if ($plan.Merged.Empty) {
        Remove-ItemProperty -LiteralPath $browser.Path -Name $policyName
    } else {
        if (-not (Test-Path -LiteralPath $browser.Path)) {
            New-Item -Path $browser.Path -Force | Out-Null
        }
        New-ItemProperty -LiteralPath $browser.Path -Name $policyName -PropertyType String -Value $plan.Merged.Json -Force | Out-Null
    }
    $savedKey = Get-Item -LiteralPath $browser.Path
    if ($plan.Merged.Empty) {
        if ($savedKey.GetValueNames() -contains $policyName) { throw ($browser.Name + ': verification failed.') }
    } elseif ([string]$savedKey.GetValue($policyName) -cne $plan.Merged.Json) {
        throw ($browser.Name + ': verification failed.')
    }
    Write-Host ($browser.Name + ': saved and verified. Backup: ' + $backupPath)
}
Write-Host 'In Chrome open chrome://policy; in Edge open edge://policy. Click Reload policies.'
Write-Host 'Check AutoLaunchProtocolsFromOrigins has status OK, then test Open WhatsApp App in Darkscrub.'
