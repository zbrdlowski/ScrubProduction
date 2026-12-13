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

/* Set the time period you want to archive (e.g., data older than 1 month)
Valid formats to use

'1 DAY'
'3 DAYS'
'1 WEEK'
'4 WEEKS'
'2 MONTHS'
'6 MONTHS'
'1 YEAR'
'3 YEARS'

Exact lengths
'24 HOURS'
'48 HOURS'
'72 HOURS'
'7 DAYS'

With fractional values
'1.5 WEEKS'
'2.25 MONTHS'

Combined values
'1 MONTH 10 DAYS'
'2 WEEKS 3 DAYS'
'1 YEAR 6 MONTHS 2 WEEKS'

Specific calendar
'first day of last month'
'last day of previous year'
'Monday last week'
'last Sunday'

*/
$archive_period = '2 WEEKS';
$timestamp_cutoff = date('Y-m-d H:i:s', strtotime("-$archive_period"));

try {
    withInventoryMovementArchiveLock($pdo, static function () use ($pdo, $timestamp_cutoff): void {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO archive_inventory_movements (item_id, order_id, item_name, shelf_id, shelf_name, quantity, movement_type, operator, timestamp)
                               SELECT item_id, order_id, item_name, shelf_id, shelf_name, quantity, movement_type, operator, timestamp
                               FROM inventory_movements
                               WHERE timestamp < :timestamp_cutoff");
        $stmt->execute(['timestamp_cutoff' => $timestamp_cutoff]);

        $stmt = $pdo->prepare("DELETE FROM inventory_movements WHERE timestamp < :timestamp_cutoff");
        $stmt->execute(['timestamp_cutoff' => $timestamp_cutoff]);

        $stmt = $pdo->prepare("DELETE FROM stock_levels WHERE item_id IN (SELECT item_id FROM archive_inventory_movements WHERE timestamp < :timestamp_cutoff)");
        $stmt->execute(['timestamp_cutoff' => $timestamp_cutoff]);

        $pdo->commit();
    });
    $_SESSION['success'] = 'Archiving completed successfully!';
} catch (InventoryMovementArchiveException $e) {
    http_response_code(409);
    exit($e->getMessage());
}
header('location: ../index.php?page=display_stock');
?>
