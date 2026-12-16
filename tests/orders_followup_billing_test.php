<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/conn.php';
require_once dirname(__DIR__) . '/includes/orders_workflow_helpers.php';

// Only connection-local tables are written; real orders and addresses are untouched.
$conn->query('CREATE TEMPORARY TABLE orders (id INT PRIMARY KEY)');
$conn->query('CREATE TEMPORARY TABLE order_addresses (order_id INT, type VARCHAR(16), country VARCHAR(8))');
$conn->query('INSERT INTO orders VALUES (1)');

$endpoint = file_get_contents(dirname(__DIR__) . '/scripts/orders/create_followup_order.php');
$extract = static function (string $startMarker, string $endMarker) use ($endpoint): string {
  $start = strpos($endpoint, $startMarker);
  $end = $start === false ? false : strpos($endpoint, $endMarker, $start);
  if ($start === false || $end === false) throw new RuntimeException('Missing endpoint block: ' . $startMarker);
  return substr($endpoint, $start, $end - $start);
};
eval($extract('function followup_sanitize_child_source_meta(', 'function followup_build_order_number('));
$billingCode = $extract('$isWarrantyClaim =', 'if (!is_array($selectedItemsRaw)');
$metadataAndTotalCode = $extract('$selectedItemIds =', '// Order Split:');
$build = static function (string $followupType, int $doNotInvoice) use ($conn, $billingCode, $metadataAndTotalCode): array {
  $orderId = 1;
  $parentCustomOrderId = 0;
  $userId = 7;
  $reason = 'Test replacement';
  $followupLabel = $followupType;
  $baseNote = '';
  $sourceOrder = ['order_number' => 'TEST', 'payment_method' => 'CARD', 'shipping_method' => 'Courier'];
  $itemsToClone = [['id' => 10, 'unit_price' => 100.0, 'followup_qty' => 2]];
  // Inherited DDP from the parent must not leak into EU warranty orders.
  $sourceMeta = followup_sanitize_child_source_meta([
    'customs_ddp_enabled' => 1, 'customs_ddp_amount' => 25.0, 'customs_ddp_note' => 'Parent DDP',
  ]);
  eval($billingCode);
  eval($metadataAndTotalCode);
  return ['meta' => json_decode($sourceMetaJson, true), 'total' => $newTotal,
    'payment' => $paymentMethod, 'note' => $newNote];
};
$checks = 0;
$assert = static function ($expected, $actual, string $message) use (&$checks): void {
  $checks++;
  if ($expected !== $actual) throw new RuntimeException($message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
};

try {
  $destinations = array_map(static fn(string $country): array => [$country, 'US', true], ORDERS_EU_COUNTRY_CODES);
  $destinations = array_merge($destinations, [
    ['US', 'DE', false], ['GB', 'DE', false], ['CH', 'DE', false],
    [null, 'DE', true], [null, 'US', false], [' de ', 'US', true], [null, null, false],
  ]);
  foreach ($destinations as [$shipping, $billing, $isEu]) {
    $conn->query('DELETE FROM order_addresses');
    foreach (['SHIPPING' => $shipping, 'BILLING' => $billing] as $type => $country) {
      if ($country === null) continue;
      $stmt = $conn->prepare('INSERT INTO order_addresses VALUES (1, ?, ?)');
      $stmt->bind_param('ss', $type, $country);
      $stmt->execute();
      $stmt->close();
    }
    $label = ($shipping ?? '(no shipping)') . '/' . ($billing ?? '(no billing)');
    $assert($isEu, ordersIsEuShipping($conn, 1), $label . ': shared shipping helper');
    // Client input cannot override the automatic warranty/split billing policy.
    foreach ([0, 1] as $submittedDoNotInvoice) {
      $order = $build('WARRANTY', $submittedDoNotInvoice);
      $assert($isEu, $order['meta']['_followup']['do_not_invoice'], $label . ': warranty invoice flag');
      $assert($isEu ? 0.0 : 5.0, $order['total'], $label . ': warranty total');
      $assert($isEu ? 0.0 : 5.0, (float) $order['meta']['_followup']['customs_ddp_amount'], $label . ': warranty DDP amount');
      $assert(!$isEu, !empty($order['meta']['customs_ddp_enabled']), $label . ': warranty DDP enabled');
      if ($isEu) {
        $assert(false, array_key_exists('customs_ddp_amount', $order['meta']), $label . ': no inherited DDP');
        $assert(false, array_key_exists('customs_ddp_note', $order['meta']), $label . ': no inherited DDP note');
        $assert('DO NOT INVOICE', $order['payment'], $label . ': payment method');
        $assert(false, str_contains($order['note'], 'DDP enabled'), $label . ': no DDP note');
      } else {
        $assert(5.0, (float) $order['meta']['customs_ddp_amount'], $label . ': DDP charge retained');
        $assert(true, str_contains($order['note'], 'DDP enabled: 5.00 EUR'), $label . ': DDP note retained');
      }
      $split = $build('SPLIT', $submittedDoNotInvoice);
      $assert($isEu, $split['meta']['_followup']['do_not_invoice'], $label . ': split policy unchanged');
      $assert($isEu ? 0.0 : 5.0, $split['total'], $label . ': split total unchanged');
      foreach (['REPEAT', 'CRASH'] as $type) {
        $other = $build($type, $submittedDoNotInvoice);
        $assert((bool) $submittedDoNotInvoice, $other['meta']['_followup']['do_not_invoice'], $label . ': ' . $type . ' manual billing retained');
        $assert($submittedDoNotInvoice ? 0.0 : 200.0, $other['total'], $label . ': ' . $type . ' total unchanged');
      }
    }
  }
} finally {
  $conn->query('DROP TEMPORARY TABLE IF EXISTS order_addresses');
  $conn->query('DROP TEMPORARY TABLE IF EXISTS orders');
}

echo 'orders_followup_billing: ', $checks, " checks passed\n";
