# Pure merge tests: only the function AST is loaded. No registry or browser is modified.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0
$scriptPath = Join-Path (Split-Path -Parent $PSScriptRoot) 'scripts\windows\configure_whatsapp_app_links.ps1'
$tokens = $null
$parseErrors = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($scriptPath, [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count) { throw ($parseErrors | Out-String) }
$function = $ast.Find({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Merge-DarkscrubWhatsAppPolicy' }, $true)
Invoke-Expression $function.Extent.Text
function Assert($condition, [string]$message) { if (-not $condition) { throw $message } }

$fresh = Merge-DarkscrubWhatsAppPolicy -Json ''
$entries = (ConvertFrom-Json -InputObject ('{"entries":' + $fresh.Json + '}')).entries
Assert ($fresh.Changed -and $entries.Count -eq 1) 'Create one WhatsApp rule.'
Assert ($entries[0].protocol -ceq 'whatsapp') 'Only WhatsApp is enabled.'
Assert (($entries[0].allowed_origins -join ',') -ceq 'http://.localhost:80,http://192.168.100.38:80') 'Exact hosts, HTTP port 80, no wildcard or path.'
Assert (-not (Merge-DarkscrubWhatsAppPolicy -Json $fresh.Json).Changed) 'Repeated setup is idempotent.'
Assert ((Merge-DarkscrubWhatsAppPolicy -Json '[]').Json -ceq $fresh.Json) 'An existing empty array accepts the rules.'
Assert (-not (Merge-DarkscrubWhatsAppPolicy -Json '[]' -Remove).Changed) 'An existing empty array remains unchanged on removal.'

$original = '[{"protocol":"zoommtg","allowed_origins":["https://meet.example.test"]},{"protocol":"whatsapp","allowed_origins":["https://existing.example.test"]}]'
$merged = Merge-DarkscrubWhatsAppPolicy -Json $original
$entries = (ConvertFrom-Json -InputObject ('{"entries":' + $merged.Json + '}')).entries
Assert ($entries.Count -eq 2) 'Do not duplicate WhatsApp entries.'
Assert ($entries[0].protocol -ceq 'zoommtg' -and $entries[0].allowed_origins[0] -ceq 'https://meet.example.test') 'Other application rules survive.'
Assert ($entries[1].allowed_origins.Count -eq 3 -and $entries[1].allowed_origins[0] -ceq 'https://existing.example.test') 'Existing WhatsApp origins survive.'
$undo = Merge-DarkscrubWhatsAppPolicy -Json $merged.Json -Remove
Assert ($undo.Json -ceq $original) 'Undo removes only the two added origins.'
Assert ((Merge-DarkscrubWhatsAppPolicy -Json $fresh.Json -Remove).Empty) 'Undo an otherwise empty policy.'
Assert (-not (Merge-DarkscrubWhatsAppPolicy -Json '' -Remove).Changed) 'Undo missing policy is harmless.'

$split = '[{"protocol":"whatsapp","allowed_origins":["http://.localhost:80"]},{"protocol":"whatsapp","allowed_origins":["http://192.168.100.38:80","https://other.example.test"]}]'
Assert (-not (Merge-DarkscrubWhatsAppPolicy -Json $split).Changed) 'Existing rules across entries are recognized.'
$removed = Merge-DarkscrubWhatsAppPolicy -Json $split -Remove
$entries = (ConvertFrom-Json -InputObject ('{"entries":' + $removed.Json + '}')).entries
Assert ($entries.Count -eq 1 -and $entries[0].allowed_origins[0] -ceq 'https://other.example.test') 'Remove exact rules across entries, preserve remaining origin.'

foreach ($bad in @('{}', 'not json', '[null]', '[{"protocol":"whatsapp","allowed_origins":"*"}]', '[{"protocol":"whatsapp","allowed_origins":[42]}]')) {
    $failed = $false
    try { Merge-DarkscrubWhatsAppPolicy -Json $bad | Out-Null } catch { $failed = $true }
    Assert $failed ('Reject malformed existing policy: ' + $bad)
}
Write-Output 'Browser policy tests passed: narrow scope, existing rules, idempotency, removal and malformed input.'
