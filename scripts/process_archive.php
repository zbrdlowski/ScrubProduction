<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if ((int) ($_SESSION['user_id'] ?? 0) <= 0) {
    http_response_code(403);
    exit('No permission for this Warehouse Maintenance action.');
}
require_once __DIR__ . '/plastics_access.php';
require_once dirname(__DIR__) . '/includes/inventory_movement_archive.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed');
}

if (empty($_POST['period'])) {
    $_SESSION['error'] = "No archive period selected!";
    header('Location: ../index.php?page=cleanup');
    exit;
}

$archive_period = $_POST['period'];
$timestamp_cutoff = date('Y-m-d H:i:s', strtotime("-$archive_period"));

try {
    $archived = withInventoryMovementArchiveLock($pdo, static function () use ($pdo, $timestamp_cutoff): int {
        return moveInventoryMovementsToArchive($pdo, $timestamp_cutoff);
    });
    $_SESSION['success'] = "Archiving completed successfully! ($archived moved, $archived deleted)";
} catch (InventoryMovementArchiveException $e) {
    $_SESSION['error'] = $e->getMessage();
} catch (Throwable $e) {
    error_log('Warehouse movement archive failed: ' . $e->getMessage());
    $_SESSION['error'] = 'Skladové pohyby sa nepodarilo archivovať. Podrobnosti sú v systémovom logu.';
}

header('Location: ../index.php?page=cleanup');
?>
