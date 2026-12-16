<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/includes/conn.php';
require_once __DIR__ . '/activity_helper.php';
require_once __DIR__ . '/financial_helpers.php';

if (!auth_can('orders.financial')) {
  http_response_code(403);
  echo json_encode(['ok' => false, 'error' => 'No permission']);
  exit;
}

try {
  $id = (int) ($_POST['id'] ?? 0);
  if ($id <= 0) {
    throw new InvalidArgumentException('Missing payment/refund ID');
  }
  $effect = order_financial_parse_adjustment_effect($_POST['affects_order_total'] ?? null);
  $change = order_financial_set_adjustment_effect($conn, $id, $effect);
  log_order_activity($conn, $change['order_id'], (int) ($_SESSION['user_id'] ?? 0),
    'financial_adjustment_effect_updated', 'financial_adjustment', $id, $change,
    $effect ? 'Payment/refund changes order value' : 'Payment/refund recorded without changing order value');
  echo json_encode(['ok' => true] + $change);
} catch (Throwable $e) {
  echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
