<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if ((int) ($_SESSION['user_id'] ?? 0) <= 0) {
    http_response_code(403);
    exit('No permission for this Warehouse Maintenance action.');
}
require_once __DIR__ . '/plastics_access.php';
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
    $pdo->beginTransaction();

    // Move to archive
    $stmt = $pdo->prepare("INSERT INTO archive_inventory_movements
        (order_id, item_name, shelf_name, quantity, movement_type, operator, timestamp)
        SELECT order_id, item_name, shelf_name, quantity, movement_type, operator, timestamp
        FROM inventory_movements
        WHERE timestamp < :ts
    ");
    $stmt->execute(['ts' => $timestamp_cutoff]);

    // Count how many were archived
    $archived = $stmt->rowCount();

    // Delete from main table
    $stmt = $pdo->prepare("DELETE FROM inventory_movements
        WHERE timestamp < :ts
    ");
    $stmt->execute(['ts' => $timestamp_cutoff]);

    $deleted = $stmt->rowCount();

    $pdo->commit();

    $_SESSION['success'] = "Archiving completed successfully! ($archived moved, $deleted deleted)";
} catch (Exception $e) {
    $pdo->rollBack();
    $_SESSION['error'] = "Error during archiving: " . $e->getMessage();
}

header('Location: ../index.php?page=cleanup');
?>