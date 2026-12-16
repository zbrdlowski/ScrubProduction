<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/conn.php';
require_once dirname(__DIR__) . '/scripts/orders/financial_helpers.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$checks = 0;
$assert = static function ($expected, $actual, string $message) use (&$checks): void {
  $checks++;
  if ($expected !== $actual) throw new RuntimeException($message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
};
// Connection-local tables shadow every table written by these tests.
$conn->query('CREATE TEMPORARY TABLE order_items (order_id INT, qty INT, unit_price DECIMAL(12,2), options_json TEXT, deleted_at DATETIME NULL)');
$conn->query('CREATE TEMPORARY TABLE order_financial_adjustments (id INT AUTO_INCREMENT PRIMARY KEY, order_id INT,
  type VARCHAR(16), gateway VARCHAR(40), reference VARCHAR(120), purpose VARCHAR(190), amount DECIMAL(12,2),
  currency CHAR(3), created_by INT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL)');
$conn->query('CREATE TEMPORARY TABLE employees (id INT PRIMARY KEY, firstname VARCHAR(30), lastname VARCHAR(30))');
$conn->query("INSERT INTO order_items VALUES (1,1,212.90,'{\"_manual\":true}',NULL), (1,1,39.90,'{\"_manual\":true}',NULL)");
$order = ['id' => 1, 'source_code' => 'SHOPTET', 'total' => 184.8, 'currency' => 'EUR'];
$meta = ['total_price_with_vat' => 184.8, 'shipping_price' => 9.9];
$totals = static fn() => order_financial_effective_totals($conn, $order, $meta);
$assert(437.6, $totals()['calculated_total'], 'Added items counted once before any payment');
$conn->query("INSERT INTO order_financial_adjustments (order_id,type,gateway,reference,purpose,amount,currency) VALUES
  (1,'PAYMENT','PayPal','ORIGINAL-REFERENCE','Plastics kit + Fitting',252.80,'EUR')");
$assert('amount', order_financial_adjustment_value_sql($conn), 'Unmigrated schema preserves existing behavior');
$assert(690.4, $totals()['calculated_total'], 'Reproduce payment double-counting from screenshot');
$assert(1, (int) order_financial_fetch_adjustments($conn, 1)[0]['affects_order_total'], 'Legacy records report their historical effect');
$blocked = false;
try { order_financial_set_adjustment_effect($conn, 1, 0); } catch (RuntimeException $e) { $blocked = str_contains($e->getMessage(), 'add_financial_payment_effect.sql'); }
$assert(true, $blocked, 'Cannot silently save a payment-only record without the migration');
$conn->query('ALTER TABLE order_financial_adjustments ADD COLUMN affects_order_total TINYINT(1) NOT NULL DEFAULT 1 AFTER amount');
$assert(690.4, $totals()['calculated_total'], 'Migration does not guess the purpose of old payments');
$change = order_financial_set_adjustment_effect($conn, 1, 0);
$assert(1, $change['old_affects_order_total'], 'Reclassification records old effect for audit');
$assert(0, $change['affects_order_total'], 'Reclassification records new effect for audit');
$assert(437.6, $totals()['calculated_total'], 'Existing payment corrected without increasing value');
$row = order_financial_fetch_adjustments($conn, 1)[0];
$assert('ORIGINAL-REFERENCE', $row['reference'], 'Correction preserves payment reference');
$assert('Plastics kit + Fitting', $row['purpose'], 'Correction preserves payment purpose');
$assert(252.8, (float) $row['amount'], 'Correction preserves paid amount');

// Execute the actual endpoint INSERT so the API persistence is covered too.
$addSource = file_get_contents(dirname(__DIR__) . '/scripts/orders/add_order_financial_adjustment.php');
$start = strpos($addSource, '  $stmt = $conn->prepare("' . "\n" . '    INSERT INTO order_financial_adjustments');
$end = strpos($addSource, '  log_order_activity(', $start);
if ($start === false || $end === false) throw new RuntimeException('Cannot find payment INSERT');
$insertCode = substr($addSource, $start, $end - $start);
$insert = static function (float $amount, int $effect, string $purpose = 'Test payment', int $orderId = 1) use ($conn, $insertCode): int {
  $type = $amount < 0 ? 'REFUND' : 'PAYMENT';
  $gateway = 'PayPal'; $reference = 'REF-' . $purpose; $currency = 'EUR'; $userId = 7;
  $affectsOrderTotal = order_financial_parse_adjustment_effect($effect);
  eval($insertCode);
  return $adjustmentId;
};
$partialId = $insert(100, 0, 'Partial payment');
$assert(437.6, $totals()['calculated_total'], 'Payment for existing items changes no price');
$assert(0, (int) $conn->query('SELECT affects_order_total FROM order_financial_adjustments WHERE id = ' . $partialId)->fetch_row()[0], 'Endpoint stores payment-only classification');
$shippingId = $insert(15, 1, 'Extra shipping');
$assert(452.6, $totals()['calculated_total'], 'Shipping without an item raises value once');
$insert(25, 1, 'Design change');
$assert(477.6, $totals()['calculated_total'], 'Design work without an item raises value once');
$insert(-20, 0, 'Refund after item correction');
$assert(477.6, $totals()['calculated_total'], 'Payment-only refund does not reduce order value again');
$insert(-5, 1, 'Shipping refund');
$assert(472.6, $totals()['calculated_total'], 'Value-changing refund reduces value once');
$assert(35.0, order_financial_adjustment_total($conn, 1), 'Only value changes enter order total');
$assert(367.8, round(array_sum(array_column(order_financial_fetch_adjustments($conn, 1), 'amount')), 2), 'All payments/refunds remain in the history');
$insert(999, 1, 'Other order', 2);
$assert(472.6, $totals()['calculated_total'], 'Payments of other orders are isolated');
$conn->query('UPDATE order_financial_adjustments SET deleted_at = NOW() WHERE id = ' . $partialId);
$assert(472.6, $totals()['calculated_total'], 'Deleting a payment record leaves value unchanged');
$conn->query('UPDATE order_financial_adjustments SET deleted_at = NOW() WHERE id = ' . $shippingId);
$assert(457.6, $totals()['calculated_total'], 'Deleting an extra charge removes its value');
foreach ([$partialId, 99999] as $missingId) {
  $failed = false;
  try { order_financial_set_adjustment_effect($conn, $missingId, 0); } catch (RuntimeException $e) { $failed = true; }
  $assert(true, $failed, 'Deleted or missing movements cannot be reclassified');
}
order_financial_set_adjustment_effect($conn, 1, 1);
$assert(710.4, $totals()['calculated_total'], 'Changing classification back restores its exact value');
order_financial_set_adjustment_effect($conn, 1, 0);
$assert(457.6, $totals()['calculated_total'], 'Repeated classification is reversible');
$overridden = order_financial_effective_totals($conn, $order + ['financial_total_value' => 99], $meta);
$assert(99.0, $overridden['customs_effective_total'], 'Manual invoice override is preserved');
$assert(457.6, $overridden['calculated_total'], 'Calculated amount still excludes payment-only movements');

// Execute both export aggregation expressions against the same fixtures.
$exportSource = file_get_contents(dirname(__DIR__) . '/export_fedex_ready_to_ship.php');
$hasFinancialAdjustments = true;
$financialAdjustmentValueSql = order_financial_adjustment_value_sql($conn);
foreach (['financialAdjustmentJoin', 'adjustmentJoin'] as $name) {
  if (!preg_match('/\$' . $name . ' = \$hasFinancialAdjustments\s*\? (".*?")\s*:/s', $exportSource, $match)) throw new RuntimeException('Missing export join');
  $join = eval('return ' . $match[1] . ';');
  $query = 'SELECT ofa.* FROM (SELECT 1 AS id) o ' . $join;
  $export = $conn->query($query)->fetch_assoc();
  $assert(20.0, (float) ($export['financial_adjustments_total'] ?? $export['adjustments_total']), $name . ': FedEx excludes recorded-only payments');
}
foreach ([0, 1, '0', '1'] as $value) $assert((int) $value, order_financial_parse_adjustment_effect($value), 'Valid classification accepted');
foreach ([null, '', '2', 'false', true, [], 0.0] as $value) {
  $failed = false;
  try { order_financial_parse_adjustment_effect($value); } catch (InvalidArgumentException $e) { $failed = true; }
  $assert(true, $failed, 'Missing or invalid classification rejected');
}

// Check the actual rendered payment history and editing affordance.
$source = file_get_contents(dirname(__DIR__) . '/scripts/orders/get_order_detail.php');
$start = strpos($source, '<?php if (!empty($financialAdjustmentRows)): ?>');
$end = strpos($source, '<?php if ($paymentReceivedAmount !== null', $start);
$render = substr($source, $start, $end - $start);
function h($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
$orderId = 1; $financialAdjustmentRows = order_financial_fetch_adjustments($conn, 1); $financialAdjustmentEffectReady = true;
foreach ([true, false] as $financialCanEdit) {
  ob_start(); eval('?>' . $render); $html = ob_get_clean();
  $assert(true, str_contains($html, 'ORIGINAL-REFERENCE'), 'Reference remains visible');
  $assert(true, str_contains($html, '252.80'), 'Payment amount remains visible');
  $assert($financialCanEdit, str_contains($html, '<select'), 'Only financial editors can reclassify payments');
}
echo 'orders_financial_payment_effect: ', $checks, " checks passed\n";
