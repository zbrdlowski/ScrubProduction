<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/orders/financial_helpers.php';
require_once dirname(__DIR__) . '/scripts/orders/department_config.php';

// Exercise the real detail calculations without bootstrapping its HTTP endpoint.
$source = file_get_contents(dirname(__DIR__) . '/scripts/orders/get_order_detail.php');
foreach (['orderDetailMoneyValue', 'orderDetailPercentageBreakdownBySource',
  'productSpecDepartmentForItemType', 'productSpecNormalizeGraphicsSubcategory',
  'productSpecGraphicsSubcategoryFromItemData'] as $name) {
  if (!preg_match('/^function ' . $name . '\b.*?^\}/ms', $source, $match)) {
    throw new RuntimeException('Missing helper: ' . $name);
  }
  eval($match[0]);
}
$start = strpos($source, '$orderValueBreakdown = [');
$end = strpos($source, '$orderTrafficTypes = trafficTypesStringFromOrder', $start);
$breakdownCode = substr($source, $start, $end - $start);
$start = strpos($source, '$financialBreakdownAdjustment = 0.0;');
$end = strpos($source, '$paymentReceivedAmount =', $start);
$adjustmentCode = substr($source, $start, $end - $start);
$checks = 0;
$assert = static function ($expected, $actual, string $message) use (&$checks): void {
  $checks++;
  if ($expected !== $actual) {
    throw new RuntimeException($message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
  }
};
$item = static function (string $type, ?float $price, int $qty = 1, array $options = [], string $sku = ''): array {
  return ['item_type_code' => $type, 'unit_price' => $price, 'qty' => $qty,
    'options_json' => json_encode($options), 'sku' => $sku];
};
$read = static function (array $items, float $total, float $shipping = 9.9) use ($breakdownCode, $adjustmentCode): array {
  $order = ['source_code' => 'SHOPTET'];
  $sourceMeta = ['shipping_price' => $shipping];
  $isCustomOrder = false;
  $customFinancialBreakdown = [];
  $customsDdpAmount = 0.0;
  $financialBreakdownTotal = $total;
  $activePercentageBreakdown = null;
  eval($breakdownCode);
  eval($adjustmentCode);
  return array_map(static fn($value) => round((float) $value, 2), array_column($shoptetBreakdown, 'value', 'label'));
};
$graphics = [$item('G', 100), $item('G', 74.9)];
$plastics = $item('P', 212.9, 1, ['_manual' => true]);
$fitting = $item('F', 39.9, 1, ['_manual' => true]);
$assert(['Graphics' => 174.9, 'Shipping' => 9.9], $read($graphics, 184.8), 'Original order');
$assert(['Graphics' => 174.9, 'Plastics' => 212.9, 'Shipping' => 9.9],
  $read([...$graphics, $plastics], 397.7), 'Added plastics do not create a fictitious refund');
$assert(['Graphics' => 174.9, 'Fitting' => 39.9, 'Plastics' => 212.9, 'Shipping' => 9.9],
  $read([...$graphics, $plastics, $fitting], 437.6), 'Screenshot regression: one fitting, two graphics rows');
$assert(['Graphics' => 174.9, 'Fitting' => 69.0, 'Shipping' => 9.9],
  $read([...$graphics, $item('F', 34.5, 2, ['_manual' => true])], 253.8), 'Manual fitting uses its actual price and quantity');
$assert(['Fitting' => 39.9], $read([$fitting], 39.9, 0), 'Standalone fitting needs no graphics');
$assert(['Graphics' => 174.9, 'Shipping' => 9.9],
  $read([...$graphics, $item('F', 0, 1, ['_manual' => true])], 184.8), 'Free manual fitting does not take value from graphics');
$assert(['Graphics' => 174.9, 'Shipping' => 9.9],
  $read([...$graphics, $item('F', null, 1, ['_manual' => true])], 184.8), 'Unpriced manual fitting is not an imported bundle');
$assert(['Graphics' => 174.9, 'Fitting' => 39.9, 'Shipping' => 9.9],
  $read([...$graphics, $item('F', 39.9)], 224.7), 'Explicitly priced imported fitting is separate');
$assert(['Graphics' => 174.9, 'Shipping' => 9.9],
  $read([...$graphics, $item('F', 0)], 184.8), 'Explicit zero price is preserved');
$embedded = $item('F', null, 1, ['_auto_generated' => 'SHOPTET_AUTO_FITTING']);
$bundle = [$item('G', 139.9), $item('G', 74.9), $embedded];
$assert(['Graphics' => 174.9, 'Fitting' => 39.9, 'Shipping' => 9.9],
  $read($bundle, 224.7), 'Only one imported fitting is extracted despite two graphics rows');
$assert(['Graphics' => 174.9, 'Fitting' => 79.8, 'Shipping' => 9.9],
  $read([...$bundle, $fitting], 264.6), 'Embedded and manual fittings are each counted once');
$assert(['Graphics' => 200.0, 'Fitting' => 79.8, 'Shipping' => 9.9],
  $read([$item('G', 139.9, 2), $item('F', null, 2, ['_auto_generated' => 'SHOPTET_AUTO_FITTING'])], 289.7),
  'Imported fitting follows quantity, not number of graphics rows');
$subcat = productSpecGraphicsSubcategoryFromItemData(null, null, 'G_RT_TEST');
$assert(true, $subcat !== '', 'Fixture resolves a real graphics subcategory');
$subcatLabel = GRAPHICS_SUBCAT_LABELS[$subcat];
$assert(['Graphics' => 100.0, $subcatLabel => 20.0, 'Fitting' => 39.9, 'Shipping' => 9.9],
  $read([$item('G', 139.9), $item('G', 20, 1, [], 'G_RT_TEST'), $embedded], 169.8),
  'Graphics subcategories are not charged for the main fitting');
$assert(['Fitting' => 10.0, 'Shipping' => 9.9],
  $read([$item('G', 10), $embedded], 19.9), 'Embedded allocation cannot invent value beyond the graphics price');
$assert(['Graphics' => 174.9, 'Fitting' => 39.9, 'Shipping' => 9.9, 'Financial refund / adjustment' => -20.0],
  $read([...$graphics, $fitting], 204.7), 'Real financial refunds remain visible');
echo 'orders_shoptet_financial_breakdown: ', $checks, " checks passed\n";

if (!in_array('--database', $argv ?? [], true)) {
  exit;
}
require dirname(__DIR__) . '/includes/conn.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
// All writes target a connection-local temporary table, never application orders.
$conn->query('CREATE TEMPORARY TABLE order_items (id INT PRIMARY KEY, order_id INT, item_type_code VARCHAR(8),
  qty INT, unit_price DECIMAL(10,2) NULL, options_json TEXT, deleted_at DATETIME NULL)');
$insert = static function (int $id, array $item, int $orderId = 1) use ($conn): void {
  $stmt = $conn->prepare('INSERT INTO order_items (id, order_id, item_type_code, qty, unit_price, options_json) VALUES (?, ?, ?, ?, ?, ?)');
  $stmt->bind_param('iisids', $id, $orderId, $item['item_type_code'], $item['qty'], $item['unit_price'], $item['options_json']);
  $stmt->execute();
  $stmt->close();
};
$order = ['id' => 1, 'source_code' => 'SHOPTET', 'total' => 184.8, 'currency' => 'EUR', 'financial_adjustments_total' => 0];
$meta = ['total_price_with_vat' => 184.8, 'shipping_price' => 9.9];
$verify = static function (float $total, float $manual, string $label) use ($conn, $order, $meta, $assert, $read): void {
  $info = order_financial_effective_totals($conn, $order, $meta);
  $assert(184.8, $info['base_total'], $label . ': imported total preserved');
  $assert($manual, $info['manual_items_total'], $label . ': added items');
  $assert($total, $info['calculated_total'], $label . ': calculated total');
  $assert($total, $info['customs_effective_total'], $label . ': invoice/customs value');
  $items = $conn->query('SELECT * FROM order_items WHERE order_id = 1 AND deleted_at IS NULL')->fetch_all(MYSQLI_ASSOC);
  $rows = $read($items, $info['effective_total']);
  $assert($total, round(array_sum($rows), 2), $label . ': breakdown reconciles');
  $assert(false, isset($rows['Financial refund / adjustment']), $label . ': no fictitious refund');
};
try {
  $insert(1, $graphics[0]);
  $insert(2, $graphics[1]);
  $verify(184.8, 0.0, 'Before additions');
  $insert(3, $plastics);
  $verify(397.7, 212.9, 'After plastics');
  $insert(4, $fitting);
  $verify(437.6, 252.8, 'After fitting');
  $insert(5, $item('F', null, 1, ['_manual' => true, '_auto_generated' => 'TEST']));
  $insert(6, $item('P', 999, 1, ['_manual' => true]), 2);
  $verify(437.6, 252.8, 'Unpriced companion and another order ignored');
  $conn->query('UPDATE order_items SET qty = 2, unit_price = 34.50 WHERE id = 4');
  $verify(466.7, 281.9, 'Edited fitting price and quantity');
  $conn->query('UPDATE order_items SET deleted_at = NOW() WHERE id = 4');
  $verify(397.7, 212.9, 'Deleted fitting');
  $conn->query('UPDATE order_items SET deleted_at = NOW() WHERE id = 3');
  $verify(184.8, 0.0, 'Deleted plastics');
  $conn->query('UPDATE order_items SET deleted_at = NULL, qty = 1, unit_price = 39.90 WHERE id = 4');
  $adjusted = order_financial_effective_totals($conn, array_replace($order, ['financial_adjustments_total' => -10]), $meta);
  $assert(214.7, $adjusted['calculated_total'], 'Real refund is applied once');
  $overridden = order_financial_effective_totals($conn, $order + ['financial_total_value' => 99], $meta);
  $assert(224.7, $overridden['calculated_total'], 'Override preserves calculated amount');
  $assert(99.0, $overridden['customs_effective_total'], 'Explicit invoice override remains authoritative');
  $deposits = order_financial_effective_totals($conn, $order, $meta + ['financial_breakdown' => ['deposits' => 50]]);
  $assert(174.7, $deposits['customs_calculated_total'], 'Deposits deducted after adding manual items');
  $followup = order_financial_effective_totals($conn, $order, ['_followup' => ['is_followup' => true, 'invoice_amount' => 5]]);
  $assert(0.0, $followup['manual_items_total'], 'Follow-up does not add manual items twice');
  $assert(219.8, $followup['calculated_total'], 'Follow-up retains its item-based calculation');
  foreach (['CUSTOM', 'EBAY', 'MX_LOCKER'] as $sourceCode) {
    $other = order_financial_effective_totals($conn, array_replace($order, ['source_code' => $sourceCode]), $meta);
    $assert(184.8, $other['calculated_total'], $sourceCode . ': existing source calculation is preserved');
  }
  $conn->query("UPDATE order_items SET options_json = 'invalid json' WHERE id = 4");
  $assert(0.0, order_financial_manual_items_total($conn, 1), 'Malformed metadata is not treated as a manual addition');
  echo 'orders_shoptet_financial_database: ', $checks, " total checks passed\n";
} finally {
  $conn->query('DROP TEMPORARY TABLE order_items');
}
