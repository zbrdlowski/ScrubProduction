<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/app_settings_test_support.php';
require dirname(__DIR__) . '/includes/app_settings_view.php';
$pdo = settingsTestDatabase();
$config = settingsTestConfig();
$config['allow_integrations'] = true;
$store = new AppSettingsStore($pdo, $config);
$store->save('fedex', ['enabled' => '1', 'FEDEX_CLIENT_ID' => 'ui-test-id', 'FEDEX_CLIENT_SECRET' => 'ui-test-secret'], [], 0, 7);
$store->save('base', ['enabled' => '1', 'BASE_API_TOKEN' => 'ui-base-token'], [], 0, 7);
$target = dirname(__DIR__) . '/.cache/app-settings';
if (!is_dir($target)) { mkdir($target, 0700, true); }
foreach (['general', 'fedex', 'base'] as $section) {
    ob_start();
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="/"><title>Application Settings preview</title><link rel="stylesheet" href="dist/css/adminlte.min.css"><link rel="stylesheet" href="plugins/fontawesome-free/css/all.min.css"></head><body class="dark-mode" style="padding:16px;background:#343a40"><?php
    appRenderSettings($store, $section, 'ui-test-csrf');
    ?></body></html><?php
    file_put_contents($target . '/' . $section . '.html', ob_get_clean());
}
echo "Application settings UI fixtures generated.\n";
