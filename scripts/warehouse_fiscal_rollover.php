<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if ((int) ($_SESSION['user_id'] ?? 0) <= 0) {
    http_response_code(403);
    exit('Prihláste sa do aplikácie.');
}
require_once __DIR__ . '/plastics_access.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Uzávierku spustite cez formulár v aplikácii.');
}

$token = $_POST['csrf_token'] ?? null;
$expectedToken = $_SESSION['warehouse_fiscal_rollover_token'] ?? '';
if (!is_string($token) || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
    http_response_code(403);
    exit('Platnosť formulára vypršala. Obnovte stránku.');
}
$year = $_POST['closing_year'] ?? null;
if (!is_string($year) || !preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
    http_response_code(400);
    exit('Zadajte platný štvormiestny rok uzávierky.');
}
$year = (int) $year;
session_write_close();

require_once dirname(__DIR__) . '/includes/inventory_movement_archive.php';

ignore_user_abort(true);
set_time_limit(0);
ini_set('zlib.output_compression', '0');
header('Content-Type: application/x-ndjson; charset=UTF-8');
header('Cache-Control: no-store, no-transform');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
    ob_end_clean();
}

$emit = static function (string $type, string $message): void {
    echo json_encode(['type' => $type, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    flush();
};

try {
    rollOverInventoryMovementArchive($pdo, $year, static function (string $message) use ($emit): void {
        $emit('progress', $message);
    });
    $nextYear = $year + 1;
    $emit('success', "Uzávierka roka $year je dokončená. Sklad je pripravený na obdobie $nextYear. História pohybov už zahŕňa nový ročný archív.");
} catch (InventoryMovementArchiveException $e) {
    $emit('error', $e->getMessage());
} catch (Throwable $e) {
    error_log("Warehouse fiscal rollover for $year: " . $e->getMessage());
    $emit('error', 'Uzávierku sa nepodarilo dokončiť alebo potvrdiť. Obnovte stránku a skontrolujte posledný uzavretý rok. Podrobnosti sú v systémovom logu.');
}
