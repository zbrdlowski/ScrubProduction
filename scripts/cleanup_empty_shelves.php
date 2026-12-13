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

try {
    $stmt = $pdo->prepare("DELETE FROM stock_levels WHERE quantity = 0");
    $stmt->execute();

    $deleted = $stmt->rowCount();

    $_SESSION['success'] = "Empty shelf entries cleaned up! ($deleted deleted)";
} catch (Exception $e) {
    $_SESSION['error'] = "Cleanup failed: " . $e->getMessage();
}

header('Location: ../index.php?page=cleanup');
?>