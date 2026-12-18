<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/accounting/omega_export_helpers.php';

function omegaVatAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE order_addresses (
    id INTEGER PRIMARY KEY, order_id INTEGER, type TEXT, name TEXT, company TEXT,
    company_id TEXT, country TEXT, street TEXT, city TEXT, zip TEXT
)');
$pdo->exec("INSERT INTO order_addresses VALUES (1, 1, 'BILLING', 'Test Customer', '', '', 'GB', 'Test 1', 'Test City', '12345')");
$pdo->exec('CREATE TABLE order_items (
    id INTEGER PRIMARY KEY, order_id INTEGER, line_no INTEGER, sku TEXT, title TEXT,
    custom_label TEXT, item_type_code TEXT, qty REAL, unit_price REAL, options_json TEXT, deleted_at TEXT
)');
$pdo->exec("INSERT INTO order_items VALUES (1, 1, 1, 'G_TEST', 'Graphics', 'G_TEST', 'G', 1, 100, NULL, NULL)");
$order = [
    'id' => 1, 'source_code' => 'EBAY', 'source_meta' => '{}',
    '_total_eur' => 120.0, 'order_number' => '25-15554-01611', 'external_order_id' => '',
    'order_date' => '2026-12-18', 'imported_at' => '2026-12-18',
    'customer_name' => 'Test Customer', 'customer_email' => 'test@example.test',
    'customer_phone' => '', 'payment_method' => '', 'shipping_method' => 'Courier',
];
$setOptions = $pdo->prepare('UPDATE order_items SET options_json = ? WHERE id = 1');
$setCountry = $pdo->prepare('UPDATE order_addresses SET country = ?');
$cases = [
    ['GB', ['eBay Reference Value' => 'GB 365 6085 76', 'Tax Status' => 'Code:Paid'], 'GB 365 6085 76'],
    ['AU', ['eBay Reference Value' => 'ABN#64652016681', 'Tax Status' => 'Code:PAID', 'eBay Collect And Remit Tax Type' => 'GST'], 'ABN#64652016681'],
    ['SG', ['_source_raw' => ['eBay Reference Value' => 'GST-TEST-SG']], 'GST-TEST-SG'],
    ['NZ', ['eBay Reference Value' => "  GST-TEST-NZ \t"], 'GST-TEST-NZ'],
    ['GB', ['eBay Reference Value' => ' ', '_source_raw' => ['eBay Reference Value' => 'GB 365 6085 76']], 'GB 365 6085 76'],
    ['GB', ['eBay Reference Value' => 'GB 365 6085 76', '_source_raw' => ['eBay Reference Value' => 'OLD-REFERENCE']], 'GB 365 6085 76'],
];
foreach ($cases as [$country, $options, $expected]) {
    // Include shipping to verify every R02 and the invoice totals stay unchanged.
    $options['Postage and packaging'] = 20;
    if (isset($options['_source_raw'])) $options['_source_raw']['Postage and packaging'] = 20;
    $setCountry->execute([$country]);
    $setOptions->execute([json_encode($options)]);
    $payload = omega_export_payload($pdo, $order, 'M2603000');
    omegaVatAssert($payload['vat_id'] === $expected, 'Keep the complete eBay tax reference, including its prefix and spaces.');
    omegaVatAssert($payload['company_id'] === '' && $payload['billing_is_company'] === false, 'The marketplace reference must not change buyer company classification.');
    $rows = omega_export_invoice_rows([$payload]);
    omegaVatAssert($rows[1][48] === $expected, 'The reference must be in R01 column AW (IC DPH).');
    omegaVatAssert($rows[1][12] === '0' && $rows[2][29] === '15t' && $rows[3][29] === '15s', 'The reference must not change VAT rates or tax types.');
    omegaVatAssert($rows[2][53] === 'X' && $rows[3][53] === 'X', 'A personal eBay buyer must retain X in KVDPH.');
    $lines = explode("\r\n", omega_export_rows_to_ansi($rows));
    $columns = explode("\t", $lines[1]);
    omegaVatAssert(count($columns) === 94 && $columns[48] === $expected, 'The TXT must preserve the exact IC DPH column and value.');
    $withoutRef = $payload;
    $withoutRef['vat_id'] = '';
    $baseline = omega_export_invoice_rows([$withoutRef]);
    $baseline[1][48] = $expected;
    $baseline[1][28] = $rows[1][28]; // Time of export is independent of the tax reference.
    omegaVatAssert($rows === $baseline, 'Only the document VAT ID changes.');
    omegaVatAssert(omega_export_partner_rows([$payload]) === omega_export_partner_rows([$withoutRef]), 'The reference is document metadata, not a change to the customer record.');
}

// Empty/placeholder or malformed references keep existing company-ID behavior.
$pdo->exec("UPDATE order_addresses SET company_id = 'BUYER-ID'");
foreach ([null, '', '  ', '-', '--', 'n/a', [], ['unexpected' => 'value'], true] as $empty) {
    $setOptions->execute([json_encode(['eBay Reference Value' => $empty])]);
    $payload = omega_export_payload($pdo, $order, 'M2603000');
    omegaVatAssert($payload['vat_id'] === 'BUYER-ID', 'Missing reference must retain the existing VAT-ID fallback.');
    omegaVatAssert(omega_export_invoice_rows([$payload])[1][48] === 'BUYER-ID', 'Existing identification must still be exported.');
}
$setOptions->execute(['{invalid json']);
omegaVatAssert(omega_export_payload($pdo, $order, 'M2603000')['vat_id'] === 'BUYER-ID', 'Malformed JSON must not become a tax reference.');
$setOptions->execute([json_encode(['eBay Reference Value' => 'GB 365 6085 76'])]);
$payload = omega_export_payload($pdo, $order, 'M2603000');
omegaVatAssert($payload['vat_id'] === 'GB 365 6085 76' && $payload['company_id'] === 'BUYER-ID' && $payload['billing_is_company'] === true, 'An available eBay reference takes precedence only in the document VAT-ID field.');
foreach (['SHOPTET', 'CUSTOM'] as $source) {
    $other = omega_export_payload($pdo, array_replace($order, ['source_code' => $source]), 'M2603000');
    omegaVatAssert($other['vat_id'] === 'BUYER-ID', 'Non-eBay sources retain their original identification.');
}

// A reference may be on a later product; repeated values must not be duplicated.
$setOptions->execute(['{}']);
$pdo->prepare("INSERT INTO order_items VALUES (2, 1, 2, 'S_TEST', 'Seat', 'S_TEST', 'S', 1, 20, ?, NULL)")
    ->execute([json_encode(['_source_raw' => ['eBay Reference Value' => 'GB 365 6085 76']])]);
$payload = omega_export_payload($pdo, $order, 'M2603000');
omegaVatAssert($payload['vat_id'] === 'GB 365 6085 76', 'Find the reference beyond the first product.');
$setOptions->execute([json_encode(['eBay Reference Value' => 'GB 365 6085 76'])]);
omegaVatAssert(omega_export_payload($pdo, $order, 'M2603000')['vat_id'] === 'GB 365 6085 76', 'Repeated product references produce one value.');
$setOptions->execute([json_encode(['eBay Reference Value' => 'DIFFERENT-REFERENCE'])]);
try {
    omega_export_payload($pdo, $order, 'M2603000');
    throw new LogicException('Conflicting references must not be silently selected.');
} catch (RuntimeException $error) {
    omegaVatAssert(strpos($error->getMessage(), $order['order_number']) !== false, 'Conflicting-reference error identifies the order.');
}
$pdo->exec("UPDATE order_items SET deleted_at = '2026-12-18' WHERE id = 2");
$setOptions->execute(['{}']);
omegaVatAssert(omega_export_payload($pdo, $order, 'M2603000')['vat_id'] === 'BUYER-ID', 'Deleted items must not provide the reference.');

// Store the reference with the immutable batch; never reread live JSON on download.
$pdo->exec('CREATE TABLE accounting_omega_export_items (id INTEGER PRIMARY KEY, batch_id INTEGER, payload_json TEXT)');
$pdo->prepare('INSERT INTO accounting_omega_export_items VALUES (1, 1, ?)')->execute([json_encode($payload)]);
$legacy = $payload;
unset($legacy['vat_id']);
$pdo->prepare('INSERT INTO accounting_omega_export_items VALUES (2, 2, ?)')->execute([json_encode($legacy)]);
$saved = omega_export_batch_payloads($pdo, 1)[0];
omegaVatAssert(omega_export_invoice_rows([$saved])[1][48] === 'GB 365 6085 76', 'New batch downloads retain the snapshotted reference.');
$old = omega_export_batch_payloads($pdo, 2)[0];
omegaVatAssert(omega_export_invoice_rows([$old])[1][48] === 'BUYER-ID', 'Old snapshots without vat_id retain their original identification.');

echo "OMEGA eBay VAT reference: OK\n";
