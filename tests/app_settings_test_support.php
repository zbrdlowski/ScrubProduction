<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/app_settings_store.php';

function settingsTestDatabase(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE app_settings (environment TEXT, section TEXT, settings_json TEXT, version INTEGER DEFAULT 1, updated_by INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (environment, section))');
    $pdo->exec('CREATE TABLE app_settings_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, environment TEXT, section TEXT, action TEXT, changed_keys TEXT, actor_employee_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    return $pdo;
}

function settingsTestConfig(): array
{
    return ['environment' => 'development', 'encryption_key' => base64_encode(random_bytes(32)), 'allow_integrations' => false, 'allow_legacy_fedex' => false];
}
