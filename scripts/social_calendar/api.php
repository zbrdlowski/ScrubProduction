<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function sc_reply(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$employeeId = (int) ($_SESSION['user_id'] ?? 0);
if ($employeeId <= 0 || !isset($_SESSION['permission'])) sc_reply(['ok' => false, 'error' => 'Please sign in to the application.'], 401);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    sc_reply(['ok' => false, 'error' => 'Method not allowed.'], 405);
}
if ($method === 'POST' && (empty($_SESSION['social_calendar_csrf'])
    || !is_string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)
    || !hash_equals($_SESSION['social_calendar_csrf'], $_SERVER['HTTP_X_CSRF_TOKEN']))) {
    sc_reply(['ok' => false, 'error' => 'Your form has expired. Refresh the page.'], 403);
}
session_write_close();
require_once __DIR__ . '/../../includes/conn.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/service.php';
try {
    if (!auth_can('social_calendar.manage')) sc_reply(['ok' => false, 'error' => 'You do not have permission to access this calendar.'], 403);
    if (!sc_query($pdo, 'SELECT id FROM employees WHERE id = ?', [$employeeId])->fetchColumn()) sc_reply(['ok' => false, 'error' => 'User not found.'], 401);
    if (!sc_ready($pdo)) sc_reply(['ok' => false, 'error' => 'The social media calendar is not ready yet. Contact an administrator.'], 503);
    if ($method === 'GET') sc_reply(['ok' => true] + sc_read($pdo, $_GET));
    $raw = file_get_contents('php://input', false, null, 0, 131073);
    if (strlen($raw) > 131072) throw new SocialCalendarError('The form is too large.', 413);
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new SocialCalendarError('Invalid form.', 400);
    $action = sc_text($_GET['action'] ?? '', 'Action', 20, true);
    sc_reply(['ok' => true] + sc_mutate($pdo, $employeeId, $action, $data));
} catch (SocialCalendarError $e) {
    sc_reply(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 422);
} catch (Throwable $e) {
    error_log('Social calendar: ' . $e->getMessage());
    sc_reply(['ok' => false, 'error' => 'The operation could not be completed. Please try again.'], 500);
}
