<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('POST required.');
}
if ((int) ($_SESSION['user_id'] ?? 0) <= 0) {
    http_response_code(403);
    exit('No permission.');
}
require_once dirname(__DIR__, 2) . '/includes/conn.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
auth_require('settings.manage', 'No permission.');
if (!is_string($_POST['csrf'] ?? null) || empty($_SESSION['app_settings_csrf']) || !hash_equals($_SESSION['app_settings_csrf'], $_POST['csrf'])) {
    http_response_code(403);
    exit('Invalid request token.');
}
$section = is_string($_POST['section'] ?? null) ? $_POST['section'] : '';
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if (!isset(appSettingsDefinitions()[$section]) || !in_array($action, ['save', 'test', 'test_upload'], true)
    || ($action === 'test' && !appSettingsCanTestConnection($section))
    || ($action === 'test_upload' && $section !== 'sftp')) {
    http_response_code(400);
    exit('Invalid settings action.');
}
$store = appSettingsStore();
$actor = (int) $_SESSION['user_id'];
$uploadUrl = null;
try {
    if ($action === 'save') {
        if (!is_array($_POST['values'] ?? null) || !is_array($_POST['clear'] ?? [])
            || !is_scalar($_POST['version'] ?? null) || !ctype_digit((string) $_POST['version'])) {
            throw new InvalidArgumentException('Invalid settings request.');
        }
        $store->save($section, $_POST['values'], $_POST['clear'] ?? [], (int) $_POST['version'], $actor);
        $message = 'Settings saved.';
    } else {
        if ((int) ($_SESSION['app_settings_last_test'] ?? 0) > time() - 10) {
            throw new RuntimeException('Please wait a few seconds before testing again.');
        }
        $_SESSION['app_settings_last_test'] = time();
        require_once dirname(__DIR__, 2) . '/includes/app_integration_test.php';
        // Record the attempt before sending any external request.
        $store->audit($section, $action . '_started', [], $actor);
        if ($action === 'test_upload') {
            $uploadUrl = appTestSftpUpload($store);
            $message = 'Test file uploaded.';
        } else {
            $recipient = is_string($_POST['test_recipient'] ?? null) ? $_POST['test_recipient'] : '';
            $message = appTestIntegration($store, $section, $recipient);
        }
        $store->audit($section, $action . '_ok', [], $actor);
    }
    $_SESSION['app_settings_flash'] = ['type' => 'success', 'message' => $message, 'upload_url' => $uploadUrl];
} catch (Throwable $e) {
    if ($action !== 'save') {
        try { $store->audit($section, $action . '_failed', [], $actor); } catch (Throwable $ignored) { }
    }
    $safe = $e instanceof InvalidArgumentException || $e instanceof DomainException || get_class($e) === RuntimeException::class;
    $_SESSION['app_settings_flash'] = ['type' => 'danger', 'message' => $safe ? $e->getMessage() : 'Settings could not be processed. Check the database migration and server configuration.'];
}
header('Location: ../../index.php?page=app_settings&section=' . rawurlencode($section), true, 303);
exit;
