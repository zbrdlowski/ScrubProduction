<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');

function productScrubNoteResponse(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    productScrubNoteResponse(405, 'POST required.');
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$token = $_POST['csrf_token'] ?? null;
$expectedToken = $_SESSION['orders_product_scrub_note_csrf'] ?? '';
if ($userId <= 0 || !is_string($token) || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
    productScrubNoteResponse(403, 'Reopen the order and try again.');
}

require_once __DIR__ . '/../../includes/conn.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/orders_product_scrub_note.php';
require_once __DIR__ . '/activity_helper.php';

if (!auth_can('orders.view') || !auth_can('orders.manage')) {
    productScrubNoteResponse(403, 'You cannot edit this Scrub Note.');
}

$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
$note = $_POST['scrub_note'] ?? null;
if (array_key_exists('item_id', $_POST)) {
    productScrubNoteResponse(409, 'Reopen the order to edit its Scrub Note.');
}
if ($orderId <= 0 || !is_string($note) || !mb_check_encoding($note, 'UTF-8')) {
    productScrubNoteResponse(422, 'Invalid order or note.');
}
$note = trim(str_replace(["\r\n", "\r"], "\n", $note));

try {
    $conn->begin_transaction();
    $stmt = $conn->prepare('SELECT source_meta FROM orders WHERE id = ? FOR UPDATE');
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$order) {
        $conn->rollback();
        productScrubNoteResponse(404, 'Order not found.');
    }
    $sourceMeta = json_decode(trim((string) $order['source_meta']) ?: '{}', false, 512, JSON_THROW_ON_ERROR);
    if ($sourceMeta !== null && !is_object($sourceMeta) && !is_array($sourceMeta)) {
        $conn->rollback();
        productScrubNoteResponse(422, 'Could not read the saved order metadata.');
    }
    $sourceMeta = (object) $sourceMeta;
    $previous = ordersProductScrubNoteOverride((array) $sourceMeta);
    if ($previous !== $note) {
        $sourceMeta->{ORDER_PRODUCT_SCRUB_NOTE} = $note;
        $json = json_encode($sourceMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stmt = $conn->prepare('UPDATE orders SET source_meta = ? WHERE id = ?');
        $stmt->bind_param('si', $json, $orderId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not update the order metadata.');
        }
        $stmt->close();
        log_order_activity($conn, $orderId, $userId, 'order_scrub_note_updated', 'order', $orderId, [], 'Scrub note updated');
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    error_log('Product Scrub Note: ' . $error->getMessage());
    productScrubNoteResponse(500, 'Could not save the Scrub Note. Try again.');
}

productScrubNoteResponse(200, 'Scrub Note saved.');
