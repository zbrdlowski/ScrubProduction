<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/accounting/omega_export_helpers.php';
require_once dirname(__DIR__) . '/scripts/accounting/omega_helpers.php';

function omegaUpsellAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE order_addresses (
    id INTEGER PRIMARY KEY, order_id INTEGER, type TEXT, name TEXT, company TEXT,
    company_id TEXT, country TEXT, street TEXT, city TEXT, zip TEXT
)');
$pdo->exec("INSERT INTO order_addresses VALUES (1, 1, 'BILLING', 'Test Customer', 'Test Company', '', 'EE', 'Test 1', 'Tallinn', '12345')");
$pdo->exec('CREATE TABLE order_items (
    id INTEGER PRIMARY KEY, order_id INTEGER, line_no INTEGER, sku TEXT, title TEXT,
    custom_label TEXT, item_type_code TEXT, qty REAL, unit_price REAL, options_json TEXT, deleted_at TEXT
)');
$insert = $pdo->prepare('INSERT INTO order_items VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
function omegaUpsellItem(int $id, int $line, string $type, float $qty, ?float $price, string $tag = '', string $sku = 'G_TEST', ?string $deletedAt = null): void
{
    global $insert;
    $options = ['seat-cover' => 'Seatcover as on picture', '_source_raw' => ['seat-cover' => 'Seatcover as on picture']];
    if ($tag !== '') $options['_auto_generated'] = $tag;
    $insert->execute([$id, $line, $sku, 'Test product', $sku, $type, $qty, $price, json_encode($options), $deletedAt]);
}
function omegaUpsellTotal(array $payload): float
{
    $sum = $payload['shipping_eur'];
    foreach ($payload['items'] as $item) $sum += $item['qty'] * $item['unit_gross_eur'];
    return round($sum, 2);
}
$order = [
    'id' => 1, 'source_code' => 'SHOPTET', 'source_meta' => '{"shipping_price":24.8}',
    '_total_eur' => 272.8, 'order_number' => '2026000123', 'external_order_id' => '',
    'order_date' => '2026-12-18', 'imported_at' => '2026-12-18',
    'customer_name' => 'Test Customer', 'customer_email' => 'test@example.test',
    'customer_phone' => '', 'payment_method' => 'Bank transfer', 'shipping_method' => 'Courier',
];
omegaUpsellItem(1, 1, 'G', 1, 248);
omegaUpsellItem(2, 1000, 'S', 1, null, 'SHOPTET_AUTO_SEATCOVER');
omegaUpsellItem(3, 1002, 'G', 1, null, 'SHOPTET_AUTO_MIDFORKS');
$payload = omega_export_payload($pdo, $order, 'M2603000');
omegaUpsellAssert(count($payload['items']) === 2, 'Only the seat cover upsell must be split from the graphics.');
omegaUpsellAssert($payload['items'][0]['unit_gross_eur'] === 198.0, 'Deduct exactly EUR 50 from the graphics.');
omegaUpsellAssert($payload['items'][1]['unit_gross_eur'] === 50.0, 'Seat cover costs EUR 50 gross.');
omegaUpsellAssert($payload['items'][1]['description'] === omega_export_product('S')['description'], 'Use the full seat-cover description and customs codes.');
omegaUpsellAssert($payload['items'][1]['synthetic'] === '601' && $payload['items'][1]['analytic'] === '001', 'Use seat-cover accounts, not the inherited graphics SKU.');
omegaUpsellAssert(omegaUpsellTotal($payload) === 272.8, 'Splitting must preserve the order total and shipping.');

$rows = omega_export_invoice_rows([$payload]);
omegaUpsellAssert(count($rows) === 5, 'Export contains header, graphics, seat cover and shipping.');
omegaUpsellAssert($rows[1][12] === '24' && $rows[1][8] === '220' && $rows[1][14] === '52,8', 'Estonian VAT is 24 percent in the header and totals.');
omegaUpsellAssert($rows[1][88] === '-1' && $rows[1][89] === 'EE', 'Estonia retains OSS classification.');
omegaUpsellAssert($rows[3][4] === '40,3226' && $rows[3][48] === '50', 'Seat cover VAT is included in EUR 50.');
omegaUpsellAssert($rows[3][13] === '601' && $rows[3][14] === '001' && $rows[3][29] === 'OSSzd' && $rows[3][53] === 'A1', 'Seat-cover R02 retains accounting, OSS and company KVDPH fields.');
foreach ($rows as $row) omegaUpsellAssert(count($row) === 94, 'Every serialized record keeps its column layout.');
foreach (['SHOPTET' => '2026000123', 'EBAY' => '03-15571-98493', 'CUSTOM' => 'SO12345'] as $source => $number) {
    $vsPayload = array_replace($payload, ['source_code' => $source, 'order_number' => $number, 'invoice_number' => 'OF999999']);
    $vsRows = omega_export_invoice_rows([$vsPayload]);
    $lines = explode("\r\n", omega_export_rows_to_ansi($vsRows));
    $header = explode("\t", $lines[1]);
    omegaUpsellAssert($header[70] === $number && $header[33] === $number, 'BS (VS) and AH contain the order number, including prefixes and hyphens.');
}
foreach (['SK' => ['23', '03'], 'AT' => ['20', 'OSSzd'], 'US' => ['0', '15t']] as $country => [$vat, $type]) {
    $countryRows = omega_export_invoice_rows([array_replace($payload, ['country_code' => $country])]);
    omegaUpsellAssert($countryRows[1][12] === $vat && $countryRows[3][29] === $type && $countryRows[3][48] === '50', 'Seat cover uses destination VAT while retaining EUR 50 gross.');
}
$file = tempnam(sys_get_temp_dir(), 'omega-upsell-');
try {
    file_put_contents($file, omega_export_rows_to_ansi($rows));
    $parsed = accounting_omega_parse_file($file, 'test.txt');
    omegaUpsellAssert($parsed['invoice_row_count'] === 1 && $parsed['item_row_count'] === 3, 'OMEGA parser accepts graphics, seat cover and shipping.');
} finally {
    unlink($file);
}

// A fresh snapshot keeps the split even if live order items later change.
$pdo->exec('CREATE TABLE accounting_omega_export_items (id INTEGER PRIMARY KEY, batch_id INTEGER, payload_json TEXT)');
$pdo->prepare('INSERT INTO accounting_omega_export_items VALUES (1, 1, ?)')->execute([json_encode($payload)]);
$pdo->exec('UPDATE order_items SET qty = 2');
$multiple = omega_export_payload($pdo, array_replace($order, ['_total_eur' => 520.8]), 'M2603000');
omegaUpsellAssert($multiple['items'][0]['unit_gross_eur'] === 198.0 && $multiple['items'][1]['qty'] === 2.0, 'Deduct EUR 50 per seat cover for multiple quantities.');
omegaUpsellAssert(omegaUpsellTotal($multiple) === 520.8, 'Multiple quantities preserve the total.');
$saved = omega_export_batch_payloads($pdo, 1)[0];
omegaUpsellAssert($saved['items'][1]['qty'] == 1 && omegaUpsellTotal($saved) === 272.8, 'Re-download uses the saved split, not current live items.');

// Repeated SKU lines are linked by import insertion order, not synthetic line_no.
$pdo->exec('DELETE FROM order_items');
omegaUpsellItem(10, 2, 'G', 1, 120);
omegaUpsellItem(11, 1000, 'G', 1, null, 'SHOPTET_AUTO_MIDFORKS');
omegaUpsellItem(12, 1, 'G', 1, 248);
omegaUpsellItem(13, 1002, 'S', 1, null, 'SHOPTET_AUTO_SEATCOVER');
omegaUpsellItem(14, 3, 'S', 1, 79, '', 'S_STANDALONE');
$multiOrder = array_replace($order, ['_total_eur' => 471.8]);
$multi = omega_export_payload($pdo, $multiOrder, 'M2603000');
omegaUpsellAssert(array_column($multi['items'], 'unit_gross_eur') === [198.0, 50.0, 120.0, 79.0], 'Only the associated graphics is reduced; a standalone seat cover retains its price.');
omegaUpsellAssert(omegaUpsellTotal($multi) === 471.8, 'Multiple product totals reconcile.');
$discounted = omega_export_payload($pdo, array_replace($multiOrder, ['_total_eur' => 382.4]), 'M2603000');
omegaUpsellAssert(array_column($discounted['items'], 'unit_gross_eur') === [148.4, 50.0, 96.0, 63.2], 'Apply order discount before splitting the fixed EUR 50 upsell.');
omegaUpsellAssert(omegaUpsellTotal($discounted) === 382.4, 'Discounted totals reconcile.');
$pdo->exec("UPDATE order_items SET deleted_at = '2026-12-18' WHERE id = 13");
$deleted = omega_export_payload($pdo, $multiOrder, 'M2603000');
omegaUpsellAssert(array_column($deleted['items'], 'unit_gross_eur') === [248.0, 120.0, 79.0], 'A deleted upsell is not recreated from stale source options.');

// Built-in bundle components must not be confused with the checkbox upsell.
$pdo->exec('DELETE FROM order_items');
omegaUpsellItem(20, 1, 'G', 1, 248, '', 'GFPS_TEST');
omegaUpsellItem(21, 1000, 'S', 1, null, 'GFP_AUTO_SEATCOVER', 'GFPS_TEST');
$bundle = omega_export_payload($pdo, $order, 'M2603000');
omegaUpsellAssert(count($bundle['items']) === 1 && $bundle['items'][0]['unit_gross_eur'] === 248.0, 'Existing complete bundles retain their price and classification.');
$pdo->exec('DELETE FROM order_items');
omegaUpsellItem(30, 1, 'G', 1, 248);
omegaUpsellItem(31, 2, 'S', 1, 79, '', 'S_CUSTOM');
$custom = omega_export_payload($pdo, array_replace($order, ['source_code' => 'CUSTOM', '_total_eur' => 351.8]), 'M2603000');
omegaUpsellAssert(array_column($custom['items'], 'unit_gross_eur') === [248.0, 79.0], 'Explicitly priced CUSTOM items remain unchanged.');

// Bad relationships or totals must never produce a negative graphics price.
$pdo->exec('DELETE FROM order_items');
omegaUpsellItem(40, 1, 'G', 1, 248);
omegaUpsellItem(41, 1000, 'S', 1, null, 'SHOPTET_AUTO_SEATCOVER');
try {
    omega_export_payload($pdo, array_replace($order, ['_total_eur' => 74.79]), 'M2603000');
    throw new LogicException('Insufficient graphics price should have been rejected.');
} catch (RuntimeException $error) {
    omegaUpsellAssert(strpos($error->getMessage(), '50') !== false, 'Explain the insufficient price.');
}
$pdo->exec('DELETE FROM order_items WHERE id = 40');
try {
    omega_export_payload($pdo, $order, 'M2603000');
    throw new LogicException('Orphan seat cover should have been rejected.');
} catch (RuntimeException $error) {
    omegaUpsellAssert(strpos($error->getMessage(), 'Seat Cover') !== false, 'Explain the orphan seat cover.');
}

echo "OMEGA export upsell/VAT/VS: OK\n";
