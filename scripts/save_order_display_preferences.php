<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function orderDisplayPreferencesResponse(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    orderDisplayPreferencesResponse(401, 'Prihláste sa znova.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    orderDisplayPreferencesResponse(405, 'Neplatná metóda požiadavky.');
}
$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || empty($_SESSION['order_display_csrf']) || !hash_equals($_SESSION['order_display_csrf'], $token)) {
    orderDisplayPreferencesResponse(403, 'Platnosť formulára vypršala. Obnovte stránku.');
}
$expanded = $_POST['header_expanded'] ?? null;
if (!in_array($expanded, ['0', '1'], true)) {
    orderDisplayPreferencesResponse(422, 'Vyberte zbalenú alebo rozbalenú hlavičku.');
}

try {
    require_once __DIR__ . '/../includes/conn.php';
    require_once __DIR__ . '/../includes/order_display_preferences.php';
    saveOrderHeaderDisplayPreference($conn, $userId, $expanded === '1');
} catch (Throwable $error) {
    error_log('Order display preferences: ' . $error->getMessage());
    orderDisplayPreferencesResponse(500, 'Nastavenie sa nepodarilo uložiť. Skúste to znova.');
}

orderDisplayPreferencesResponse(200, 'Nastavenie objednávok bolo uložené.');
