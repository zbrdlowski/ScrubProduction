<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
if ((int) ($_SESSION['user_id'] ?? 0) <= 0 || !auth_can('settings.manage')) {
    http_response_code(403);
    exit('No permission.');
}
header('Cache-Control: no-store');
require_once __DIR__ . '/app_settings_view.php';
if (empty($_SESSION['app_settings_csrf'])) {
    $_SESSION['app_settings_csrf'] = bin2hex(random_bytes(32));
}
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'general';
if ($section !== 'cron' && !isset(appSettingsDefinitions()[$section])) {
    $section = 'general';
}
$flash = $_SESSION['app_settings_flash'] ?? null;
unset($_SESSION['app_settings_flash']);
try {
    appRenderSettings(appSettingsStore(), $section, $_SESSION['app_settings_csrf'], $flash);
} catch (Throwable $e) {
    echo '<div class="alert alert-danger">Application settings are unavailable. Check the database migration and private configuration.</div>';
}
