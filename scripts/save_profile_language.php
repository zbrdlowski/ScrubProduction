<?php
declare(strict_types=1);

session_start();
header('Cache-Control: no-store');

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(401);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

$token = $_POST['csrf_token'] ?? null;
$expectedToken = $_SESSION['profile_language_csrf'] ?? '';
if (!is_string($token) || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../includes/employee_language.php';
$language = $_POST['lang'] ?? null;
if (!is_string($language) || !isset(EMPLOYEE_LANGUAGES[$language])) {
    http_response_code(422);
    exit;
}

try {
    require_once __DIR__ . '/../includes/conn.php';
    saveEmployeeLanguage($conn, $userId, $language);
    http_response_code(204);
} catch (Throwable $error) {
    error_log('Profile language: ' . $error->getMessage());
    http_response_code(500);
}
