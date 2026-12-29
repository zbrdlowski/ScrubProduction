<?php
declare(strict_types=1);
require __DIR__ . '/app_settings_test_support.php';
require dirname(__DIR__) . '/includes/app_settings_view.php';
require dirname(__DIR__) . '/includes/app_integration_test.php';
require dirname(__DIR__) . '/includes/auth.php';
$checks = 0;
function settingsCheck(bool $ok, string $message): void
{
    global $checks;
    ++$checks;
    if (!$ok) { throw new RuntimeException($message); }
}
function settingsReject(callable $run, string $message): void
{
    try { $run(); } catch (Throwable $e) { settingsCheck(true, $message); return; }
    settingsCheck(false, $message);
}
$pdo = settingsTestDatabase();
$config = settingsTestConfig();
$store = new AppSettingsStore($pdo, $config);
settingsCheck($store->values('general')['app_name'] === 'Scrub Production', 'Default app name');
settingsCheck(!$store->integrationEnabled('fedex'), 'Dev network blocked');
settingsCheck(!$store->integrationEnabled('base'), 'Base disabled');
settingsCheck($store->row('fedex') === null, 'No invented DB row');
$store->save('fedex', ['enabled' => '1', 'FEDEX_CLIENT_ID' => 'test-client-id', 'FEDEX_CLIENT_SECRET' => 'test-client-secret'], [], 0, 7);
settingsCheck($store->secret('fedex', 'FEDEX_CLIENT_ID') === 'test-client-id', 'Credential round trip');
settingsCheck($store->values('fedex')['FEDEX_CLIENT_SECRET'] === 'stored', 'Secrets masked');
$raw = $store->row('fedex')['settings_json'];
settingsCheck(strpos($raw, 'test-client') === false, 'No plaintext in DB');
settingsCheck(!$store->integrationEnabled('fedex'), 'DB enabled cannot override dev network gate');
settingsReject(function () use ($store) { appTestIntegration($store, 'fedex'); }, 'Connection test blocked before network');
$cipher = json_decode($raw, true)['FEDEX_CLIENT_SECRET'];
$store->save('fedex', ['FEDEX_CLIENT_ID' => '', 'FEDEX_CLIENT_SECRET' => '', 'FEDEX_TRACKING_SYNC_LIMIT' => '200'], [], 1, 7);
settingsCheck($store->secret('fedex', 'FEDEX_CLIENT_SECRET') === 'test-client-secret', 'Blank preserves secret');
settingsCheck(json_decode($store->row('fedex')['settings_json'], true)['FEDEX_CLIENT_SECRET'] === $cipher, 'Blank preserves ciphertext');
settingsReject(function () use ($store) { $store->save('fedex', [], [], 1, 7); }, 'Stale version blocked');
settingsReject(function () use ($store) { $store->save('fedex', ['FEDEX_SANDBOX' => '0'], [], 2, 7); }, 'API mode change requires fresh credentials');
settingsReject(function () use ($store) { $store->save('fedex', [], ['FEDEX_CLIENT_SECRET'], 2, 7); }, 'Cannot remove enabled credentials');
foreach (['0', '301', '-1', 'abc'] as $limit) {
    settingsReject(function () use ($store, $limit) { $store->save('fedex', ['FEDEX_TRACKING_SYNC_LIMIT' => $limit], [], 2, 7); }, 'Limit validation');
}
settingsReject(function () use ($store) { $store->save('fedex', ['FEDEX_HTTP_TIMEOUT' => '10'], [], 2, 7); }, 'Timeout validation');
settingsReject(function () use ($store) { $store->save('fedex', ['FEDEX_CLIENT_ID' => "bad\nheader"], [], 2, 7); }, 'Header injection blocked');
settingsReject(function () use ($store) { $store->save('fedex', ['FEDEX_LOCALE' => ['x']], [], 2, 7); }, 'Array injection blocked');
$store->save('fedex', ['FEDEX_CLIENT_SECRET' => 'test-client-secret'], [], 2, 7);
settingsCheck(json_decode($store->row('fedex')['settings_json'], true)['FEDEX_CLIENT_SECRET'] !== $cipher, 'Fresh IV for replacements');
$store->save('fedex', ['FEDEX_SANDBOX' => '0', 'FEDEX_CLIENT_ID' => 'new-test-id', 'FEDEX_CLIENT_SECRET' => 'new-test-secret'], [], 3, 7);
settingsCheck($store->fedexValue('FEDEX_API_BASE_URL') === 'https://apis.fedex.com', 'Production endpoint derived from mode');
settingsCheck($store->fedexValue('FEDEX_CLIENT_ID') === 'new-test-id', 'FedEx config adapter');
$store->save('fedex', ['enabled' => '0'], ['FEDEX_CLIENT_ID', 'FEDEX_CLIENT_SECRET'], 4, 7);
settingsCheck($store->secret('fedex', 'FEDEX_CLIENT_SECRET') === '', 'Explicit removal');
$store->save('base', ['BASE_API_TOKEN' => 'base-test-token', 'enabled' => '1'], [], 0, 7);
settingsCheck($store->secret('base', 'BASE_API_TOKEN') === 'base-test-token', 'Base encryption');
$wrongKey = $config;
$wrongKey['encryption_key'] = base64_encode(random_bytes(32));
$wrong = new AppSettingsStore($pdo, $wrongKey);
settingsCheck($wrong->values('base')['BASE_API_TOKEN'] === 'stored', 'UI renders even after DB clone');
settingsReject(function () use ($wrong) { $wrong->secret('base', 'BASE_API_TOKEN'); }, 'Wrong server key fails closed');
$wrong->save('base', ['enabled' => '0'], [], 1, 7);
settingsCheck($wrong->values('base')['enabled'] === '0', 'Can disable integration with inaccessible keys');
$wrong->save('base', ['BASE_API_TOKEN' => 'replacement-token'], [], 2, 7);
settingsCheck($wrong->secret('base', 'BASE_API_TOKEN') === 'replacement-token', 'Can replace cloned credentials');
$blob = json_decode($wrong->row('base')['settings_json'], true);
$blob['BASE_API_TOKEN'][15] = $blob['BASE_API_TOKEN'][15] === 'A' ? 'B' : 'A';
$stmt = $pdo->prepare("UPDATE app_settings SET settings_json = ? WHERE section = 'base'");
$stmt->execute([json_encode($blob)]);
settingsReject(function () use ($pdo, $wrongKey) { (new AppSettingsStore($pdo, $wrongKey))->secret('base', 'BASE_API_TOKEN'); }, 'Ciphertext tampering rejected');
$prod = $config;
$prod['environment'] = 'production';
$prod['allow_integrations'] = true;
$prod['allow_legacy_fedex'] = true;
$production = new AppSettingsStore($pdo, $prod);
settingsCheck($production->row('fedex') === null, 'Environment isolation');
settingsCheck($store->values('sftp')['SFTP_PORT'] === '22', 'Default SFTP port');
settingsCheck($store->values('smtp')['SMTP_PORT'] === '587', 'Default SMTP port');
$store->save('sftp', [
    'SFTP_HOST' => 'sftp.example.test',
    'SFTP_AUTH_METHOD' => 'key',
    'SFTP_PRIVATE_KEY_PATH' => '/etc/darkscrub/keys/sftp',
    'SFTP_PRIVATE_KEY_PASSPHRASE' => ' sftp test passphrase ',
    'SFTP_HOST_KEY_FINGERPRINT' => 'SHA256:' . str_repeat('A', 43),
    'SFTP_REMOTE_DIRECTORY' => '/incoming orders',
    'SFTP_PUBLIC_BASE_URL' => 'https://shop.example.test/user/documents/',
], [], 0, 7);
$store->save('smtp', [
    'SMTP_HOST' => '2001:db8::1',
    'SMTP_PORT' => '465',
    'SMTP_ENCRYPTION' => 'tls',
    'SMTP_FROM_EMAIL' => 'sender@example.test',
    'SMTP_PASSWORD' => ' smtp test password ',
], [], 0, 7);
settingsCheck($store->secret('sftp', 'SFTP_PRIVATE_KEY_PASSPHRASE') === ' sftp test passphrase ', 'SFTP passphrase preserves whitespace');
settingsCheck($store->secret('smtp', 'SMTP_PASSWORD') === ' smtp test password ', 'SMTP password preserves whitespace');
settingsCheck($store->values('sftp')['SFTP_REMOTE_DIRECTORY'] === '/incoming orders', 'SFTP remote directory saved');
settingsCheck($store->values('smtp')['SMTP_PASSWORD'] === 'stored', 'SMTP password masked');
settingsCheck($production->values('smtp')['SMTP_HOST'] === '', 'SMTP settings isolated by environment');
foreach ([
    ['sftp', 'SFTP_HOST', 'sftp://sftp.example.test'],
    ['sftp', 'SFTP_PORT', '65536'],
    ['sftp', 'SFTP_PRIVATE_KEY_PATH', '../private-key'],
    ['sftp', 'SFTP_HOST_KEY_FINGERPRINT', 'invalid'],
    ['sftp', 'SFTP_PUBLIC_BASE_URL', 'http://shop.example.test/user/documents/'],
    ['sftp', 'SFTP_PUBLIC_BASE_URL', 'https://user:pass@shop.example.test/user/documents/'],
    ['sftp', 'SFTP_PUBLIC_BASE_URL', 'https://shop.example.test/user/documents/?query=1'],
    ['smtp', 'SMTP_FROM_EMAIL', 'sender@example.test,other@example.test'],
    ['smtp', 'SMTP_PASSWORD', "test\r\npassword"],
] as [$section, $key, $value]) {
    settingsReject(function () use ($store, $section, $key, $value) {
        $store->save($section, [$key => $value], [], 1, 7);
    }, 'Reject invalid ' . $key);
}
$store->save('smtp', ['SMTP_PASSWORD' => ''], [], 1, 7);
settingsCheck($store->secret('smtp', 'SMTP_PASSWORD') === ' smtp test password ', 'Blank SMTP password preserves stored value');
foreach (['sftp', 'smtp'] as $section) {
    ob_start();
    appRenderSettings($store, $section, 'test-csrf');
    $html = ob_get_clean();
    settingsCheck(strpos($html, 'Test connection') !== false && strpos($html, 'form="as-test-form" class="btn btn-outline-info" disabled') !== false, 'Transport test respects the network gate');
    settingsCheck((strpos($html, 'name="test_recipient"') !== false) === ($section === 'smtp'), 'Only SMTP asks for a test recipient');
    settingsCheck((strpos($html, 'Test upload') !== false) === ($section === 'sftp'), 'Only SFTP offers a test upload');
    settingsReject(function () use ($store, $section) { appTestIntegration($store, $section); }, 'Transport test is blocked before network');
    settingsCheck(strpos($html, 'test password') === false && strpos($html, 'test passphrase') === false, 'Transport secrets stay out of HTML');
}
$networkConfig = $config;
$networkConfig['allow_integrations'] = true;
$networkStore = new AppSettingsStore($pdo, $networkConfig);
settingsCheck($networkStore->integrationEnabled('sftp') && $networkStore->integrationEnabled('smtp'), 'Saved transport hosts enable the test when network access is allowed');
$transportStore = new AppSettingsStore($pdo, $config + ['allow_transport_tests' => true]);
settingsCheck($transportStore->integrationEnabled('sftp') && $transportStore->integrationEnabled('smtp'), 'Transport tests can be allowed independently');
settingsCheck(!$transportStore->networkAllowed() && !$transportStore->integrationEnabled('fedex'), 'Allowing transport tests preserves the external API block');
settingsReject(function () use ($store) { appTestSftpUpload($store); }, 'SFTP upload respects the transport network gate');
ob_start();
appRenderSettings($transportStore, 'sftp', 'test-csrf', [
    'type' => 'success', 'message' => 'Test file uploaded.',
    'upload_url' => 'https://shop.example.test/user/documents/incoming%20orders/example.txt',
]);
$uploadHtml = ob_get_clean();
settingsCheck(strpos($uploadHtml, 'form="as-upload-form" class="btn btn-outline-info" disabled') === false, 'Configured SFTP upload is enabled');
settingsCheck(strpos($uploadHtml, 'href="https://shop.example.test/user/documents/incoming%20orders/example.txt"') !== false, 'SFTP upload result is a clickable HTTPS URL');
settingsReject(function () use ($networkStore) { appTestIntegration($networkStore, 'smtp', 'one@example.test,two@example.test'); }, 'SMTP only accepts one test recipient');
$store->save('sftp', [], ['SFTP_PRIVATE_KEY_PASSPHRASE'], 1, 7);
settingsCheck($store->secret('sftp', 'SFTP_PRIVATE_KEY_PASSPHRASE') === '', 'SFTP passphrase can be removed');
$savedEnv = [];
foreach (['FEDEX_CLIENT_ID' => 'env-test-id', 'FEDEX_CLIENT_SECRET' => 'env-test-secret', 'FEDEX_API_BASE_URL' => 'https://example.invalid'] as $name => $value) {
    $savedEnv[$name] = getenv($name);
    putenv($name . '=' . $value);
}
try {
    settingsCheck($production->integrationEnabled('fedex'), 'Explicit production legacy fallback');
    settingsCheck($production->fedexValue('FEDEX_CLIENT_ID') === 'env-test-id', 'Legacy key read');
    $importDb = settingsTestDatabase();
    $import = new AppSettingsStore($importDb, $prod);
    settingsReject(function () use ($import) { $import->importLegacyFedex(); }, 'Reject inconsistent legacy endpoint');
    putenv('FEDEX_API_BASE_URL=https://apis.fedex.com');
    $oldSandbox = getenv('FEDEX_SANDBOX');
    putenv('FEDEX_SANDBOX=0');
    try {
        $import->importLegacyFedex();
        settingsCheck($import->secret('fedex', 'FEDEX_CLIENT_SECRET') === 'env-test-secret', 'Import preserves credential');
        settingsCheck($import->values('fedex')['FEDEX_SANDBOX'] === '0', 'Import preserves production mode');
        settingsCheck($import->integrationEnabled('fedex'), 'Import preserves enabled integration');
        settingsCheck(strpos($import->row('fedex')['settings_json'], 'env-test-secret') === false, 'Import encrypted at rest');
        settingsReject(function () use ($import) { $import->importLegacyFedex(); }, 'Import cannot overwrite DB settings');
        settingsReject(function () use ($store) { $store->importLegacyFedex(); }, 'Dev import denied');
    } finally {
        putenv($oldSandbox === false ? 'FEDEX_SANDBOX' : 'FEDEX_SANDBOX=' . $oldSandbox);
    }
    $production->save('fedex', ['enabled' => '0'], [], 0, 7);
    settingsCheck(!$production->integrationEnabled('fedex'), 'Disabled DB section overrides legacy');
    settingsCheck($production->fedexValue('FEDEX_CLIENT_SECRET') === '', 'No resurrection of env credentials');
    settingsCheck($production->fedexValue('FEDEX_API_BASE_URL') === 'https://apis-sandbox.fedex.com', 'DB endpoint cannot be overridden by env');
} finally {
    foreach ($savedEnv as $name => $value) { putenv($value === false ? $name : $name . '=' . $value); }
}
settingsReject(function () use ($store) { $store->save('general', ['timezone' => 'No/Zone'], [], 0, 7); }, 'Timezone validation');
settingsReject(function () use ($store) { $store->save('general', ['app_name' => ''], [], 0, 7); }, 'Name validation');
$store->save('general', ['app_name' => '<img src=x onerror=alert(1)>', 'timezone' => 'Europe/Bratislava'], [], 0, 7);
ob_start();
appRenderSettings($store, 'general', 'test-csrf');
$html = ob_get_clean();
settingsCheck(strpos($html, '<img src=x') === false && strpos($html, '&lt;img') !== false, 'Stored XSS escaped');
ob_start();
appRenderSettings($wrong, 'base', 'test-csrf');
$html = ob_get_clean();
settingsCheck(strpos($html, 'replacement-token') === false && strpos($html, 'base-test-token') === false, 'No plaintext in rendered form');
settingsCheck(strpos($html, 'type="password"') !== false && strpos($html, 'value=""') !== false, 'Empty password inputs');
$audit = json_encode($pdo->query('SELECT * FROM app_settings_audit')->fetchAll(PDO::FETCH_ASSOC));
settingsCheck(strpos($audit, 'test-client') === false && strpos($audit, 'replacement-token') === false, 'No credentials in audit');
settingsCheck(strpos($audit, 'test password') === false && strpos($audit, 'test passphrase') === false, 'Transport secrets stay out of audit');
settingsCheck(strpos($audit, '<img') === false, 'Audit only stores field names');
$contextDb = settingsTestDatabase();
$contextStore = new AppSettingsStore($contextDb, $config);
$contextStore->save('base', ['BASE_API_TOKEN' => 'context-test-token'], [], 0, null);
$contextBlob = json_decode($contextStore->row('base')['settings_json'], true);
$stmt = $contextDb->prepare('INSERT INTO app_settings (environment, section, settings_json) VALUES (?, ?, ?)');
$stmt->execute(['production', 'base', json_encode($contextBlob)]);
settingsReject(function () use ($contextDb, $prod) { (new AppSettingsStore($contextDb, $prod))->secret('base', 'BASE_API_TOKEN'); }, 'Ciphertext bound to environment');
$stmt->execute(['development', 'fedex', json_encode(['FEDEX_CLIENT_SECRET' => $contextBlob['BASE_API_TOKEN']])]);
settingsReject(function () use ($contextDb, $config) { (new AppSettingsStore($contextDb, $config))->secret('fedex', 'FEDEX_CLIENT_SECRET'); }, 'Ciphertext bound to field');
$before = $contextStore->row('base');
$contextDb->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON app_settings_audit BEGIN SELECT RAISE(FAIL, 'test audit failure'); END");
settingsReject(function () use ($contextStore) { $contextStore->save('base', ['BASE_API_TOKEN' => 'must-not-persist'], [], 1, null); }, 'Audit failure aborts save');
settingsCheck((new AppSettingsStore($contextDb, $config))->row('base') === $before, 'Settings rolled back with failed audit');
$missing = new AppSettingsStore(new PDO('sqlite::memory:'), $config);
settingsCheck($missing->values('general')['app_name'] === 'Scrub Production', 'Missing schema defaults permit staged installation');
$_SESSION = ['user_id' => 7, 'permission' => 400];
settingsCheck(!auth_can('settings.manage'), 'Ordinary operator denied');
$_SESSION['permission'] = 900;
settingsCheck(auth_can('settings.manage'), 'Admin allowed');
settingsCheck(auth_page_permission('app_settings') === 'settings.manage', 'Page permission mapped');
echo 'Application settings: ' . $checks . " checks passed.\n";
