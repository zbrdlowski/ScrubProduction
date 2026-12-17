<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/scripts/accounting/omega_export_helpers.php';
require_once dirname(__DIR__) . '/scripts/accounting/payout_matching.php';

function payoutCurrencyAssert(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE order_sources (id INTEGER PRIMARY KEY, code TEXT)');
$db->exec("INSERT INTO order_sources VALUES (1, 'EBAY'), (2, 'SHOPTET')");
$db->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, email TEXT, phone TEXT)');
$db->exec('CREATE TABLE orders (
    id INTEGER PRIMARY KEY, source_id INTEGER, order_number TEXT, external_order_id TEXT,
    imported_at TEXT, order_date TEXT, currency TEXT, total REAL,
    financial_total_value REAL, financial_total_currency TEXT,
    payment_method TEXT, shipping_method TEXT, source_meta TEXT, customer_id INTEGER
)');
$db->exec('CREATE TABLE accounting_payout_imports (
    id INTEGER PRIMARY KEY, imported_at TEXT, matched_order_count INTEGER DEFAULT 0
)');
$db->exec("INSERT INTO accounting_payout_imports (id, imported_at) VALUES
    (1, '2026-12-14 08:09:47'), (2, '2026-12-13 08:00:00'), (3, '2026-12-15 08:00:00')");
$db->exec('CREATE TABLE accounting_payout_transactions (
    id INTEGER PRIMARY KEY, import_id INTEGER, source_key TEXT UNIQUE, matched_order_id INTEGER,
    order_number TEXT, transaction_type TEXT, transaction_currency TEXT, payout_currency TEXT,
    exchange_rate REAL, gross_transaction_amount REAL, gross_payout_amount REAL, net_amount REAL
)');
$db->exec('CREATE TABLE accounting_omega_export_items (id INTEGER PRIMARY KEY, order_id INTEGER, payload_json TEXT)');
$db->exec('CREATE TABLE accounting_omega_manual_invoices (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE accounting_omega_manual_invoice_items (id INTEGER PRIMARY KEY, order_id INTEGER, restored_at TEXT)');
$db->exec('CREATE TABLE order_addresses (id INTEGER PRIMARY KEY, order_id INTEGER, type TEXT)');
$db->exec('CREATE TABLE order_items (
    id INTEGER PRIMARY KEY, order_id INTEGER, line_no INTEGER, sku TEXT, title TEXT,
    custom_label TEXT, item_type_code TEXT, qty INTEGER, unit_price REAL, options_json TEXT, deleted_at TEXT
)');

function currencyOrder(PDO $db, int $id, ?string $currency, array $extra = []): void
{
    $row = array_merge([
        'id' => $id, 'source_id' => 1, 'order_number' => 'ORDER-' . $id, 'external_order_id' => 'ORDER-' . $id,
        'imported_at' => '2026-12-14 07:17:35', 'order_date' => '2026-12-11',
        'currency' => $currency, 'total' => 100, 'financial_total_value' => null,
        'financial_total_currency' => null, 'source_meta' => '{"buyer_country":"Canada"}',
    ], $extra);
    $stmt = $db->prepare('INSERT INTO orders (' . implode(',', array_keys($row)) . ') VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    $stmt->execute(array_values($row));
}
function currencyPayout(PDO $db, int $id, ?int $orderId, array $extra = []): void
{
    $row = array_merge([
        'id' => $id, 'import_id' => 1, 'source_key' => 'payout-' . $id, 'matched_order_id' => $orderId,
        'order_number' => 'ORDER-' . $orderId, 'transaction_type' => 'ORDER',
        'transaction_currency' => 'USD', 'payout_currency' => 'EUR', 'exchange_rate' => 0.9,
        'gross_transaction_amount' => 100, 'gross_payout_amount' => 90, 'net_amount' => 75,
    ], $extra);
    $stmt = $db->prepare('INSERT INTO accounting_payout_transactions (' . implode(',', array_keys($row)) . ') VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    $stmt->execute(array_values($row));
}
function currencySnapshot(PDO $db): array
{
    $snapshot = [];
    foreach (['orders', 'accounting_payout_transactions', 'accounting_payout_imports', 'accounting_omega_export_items'] as $table) {
        $snapshot[$table] = $db->query('SELECT * FROM ' . $table . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

currencyOrder($db, 1, 'CAD', ['order_number' => '03-15571-98493', 'total' => 169.90,
    'financial_total_value' => 152.44, 'financial_total_currency' => 'EUR']);
currencyPayout($db, 1, 1, ['transaction_currency' => 'USD', 'gross_transaction_amount' => 169.90,
    'exchange_rate' => 0.89723, 'gross_payout_amount' => 152.44, 'net_amount' => 130]);
currencyOrder($db, 2, null, ['order_number' => '24-15542-19588', 'total' => 269.90]);
currencyPayout($db, 2, 2, ['gross_transaction_amount' => 269.90, 'exchange_rate' => 0.89804,
    'gross_payout_amount' => 242.38, 'net_amount' => 210.27]);
currencyOrder($db, 3, null);
currencyOrder($db, 4, 'CAD');
currencyOrder($db, 5, 'EUR');
currencyOrder($db, 6, 'EUR'); currencyPayout($db, 6, 6);
currencyOrder($db, 7, null, ['imported_at' => '2026-12-01 10:00:00']);
currencyPayout($db, 7, 7, ['transaction_currency' => 'AUD', 'gross_transaction_amount' => 400,
    'exchange_rate' => 0.6, 'gross_payout_amount' => 240]);
currencyOrder($db, 8, 'CAD'); currencyPayout($db, 8, null, ['order_number' => 'ORDER-8', 'import_id' => 2]);
currencyOrder($db, 9, null); currencyPayout($db, 9, 9, ['import_id' => 3]);
currencyOrder($db, 10, null); currencyPayout($db, 10, 10, ['exchange_rate' => null]);
currencyOrder($db, 11, 'USD'); currencyPayout($db, 11, 11, ['payout_currency' => 'GBP']);
currencyOrder($db, 12, 'USD'); currencyPayout($db, 12, 12, ['gross_payout_amount' => null]);
currencyOrder($db, 13, 'USD'); currencyPayout($db, 13, 13); currencyPayout($db, 113, 13, ['transaction_currency' => 'CAD']);
currencyOrder($db, 14, null); currencyPayout($db, 14, 14, ['transaction_type' => 'REFUND']);
currencyOrder($db, 15, 'EUR', ['source_id' => 2]); currencyPayout($db, 15, 15);
currencyOrder($db, 16, 'CAD', ['order_number' => 'LOCAL-16', 'external_order_id' => 'EXTERNAL-16']);
currencyPayout($db, 16, null, ['order_number' => 'EXTERNAL-16']);
currencyOrder($db, 17, null); currencyPayout($db, 17, 999, ['order_number' => 'ORDER-17']);
currencyOrder($db, 18, null); currencyPayout($db, 18, 18);
$db->exec("INSERT INTO accounting_omega_export_items VALUES (1, 18, '{\"total_eur\":269.90}')");
currencyOrder($db, 19, 'USD'); currencyPayout($db, 19, 19);
$db->exec('INSERT INTO accounting_omega_manual_invoice_items VALUES (1, 19, NULL)');
currencyOrder($db, 20, 'USD', ['imported_at' => '2026-12-01 10:00:00']); currencyPayout($db, 20, 20, ['import_id' => 2]);
currencyOrder($db, 21, 'CAD', ['financial_total_value' => 80, 'financial_total_currency' => 'EUR']);
currencyPayout($db, 21, 21, ['transaction_currency' => 'EUR', 'exchange_rate' => 1, 'gross_payout_amount' => 100]);
currencyOrder($db, 22, null); currencyPayout($db, 22, 22, ['transaction_currency' => null]);
currencyOrder($db, 23, 'EUR', ['imported_at' => '2026-12-01 10:00:00']); currencyPayout($db, 23, 23);

currencyOrder($db, 24, 'CAD'); currencyPayout($db, 24, 24);
currencyPayout($db, 124, 24, ['transaction_currency' => '--', 'exchange_rate' => null,
    'gross_transaction_amount' => null, 'gross_payout_amount' => null, 'net_amount' => null]);

$before = currencySnapshot($db);
$candidates = omega_export_collect_candidates($db, '2026-12-14', '2026-12-14', '2026-12-14');
$ready = array_column($candidates['ready'], null, 'id');
$waiting = array_column($candidates['waiting'], null, 'id');
$blocked = array_column($candidates['blocked'], null, 'id');
payoutCurrencyAssert($before === currencySnapshot($db), 'Candidate preview must not write to the database.');
payoutCurrencyAssert($ready[1]['currency'] === 'USD' && $ready[1]['_total_eur'] === 152.44,
    'Canadian customer: the actual USD payment must override the CAD guess.');
payoutCurrencyAssert($ready[2]['_total_eur'] === 242.38 && $ready[2]['_payout']['id'] === 2,
    'Missing currency: export gross EUR 242.38, not USD 269.90 or net EUR 210.27.');
$payload = omega_export_payload($db, $ready[2], 'TEST');
payoutCurrencyAssert($payload['total_eur'] === 242.38 && $payload['exchange_rate'] === 0.89804,
    'The final export payload must carry the payout total and rate.');
foreach ([3, 4, 9, 14, 17] as $id) {
    payoutCurrencyAssert(isset($waiting[$id]), "Order $id must wait for its own valid payout, ignoring refunds and future reports.");
}
foreach ([10, 11, 12, 13, 22] as $id) {
    payoutCurrencyAssert(isset($blocked[$id]), "Order $id must not silently export a foreign amount as EUR.");
}
foreach ([18, 19, 20] as $id) {
    payoutCurrencyAssert(!isset($ready[$id]) && !isset($waiting[$id]) && !isset($blocked[$id]),
        "Order $id must be excluded by batch, manual invoice or date range.");
}
payoutCurrencyAssert($ready[5]['_total_eur'] === 100.0 && $ready[15]['_total_eur'] === 100.0,
    'EUR without payout and non-eBay orders must keep their existing behavior.');
payoutCurrencyAssert($ready[6]['_total_eur'] === 90.0 && $ready[23]['_total_eur'] === 90.0,
    'Incorrect EUR import must not hide a foreign payout, including older orders.');
payoutCurrencyAssert($ready[7]['currency'] === 'AUD' && $ready[7]['_total_eur'] === 240.0,
    'A late payout must include an older order even when its imported currency is missing.');
payoutCurrencyAssert($ready[8]['currency'] === 'USD' && $ready[16]['currency'] === 'USD',
    'Earlier and unmatched payouts must be found by the order or external number.');
payoutCurrencyAssert($ready[21]['currency'] === 'EUR' && $ready[21]['_total_eur'] === 80.0,
    'Actual EUR payment must override CAD without altering the manual EUR total.');

payoutCurrencyAssert($ready[24]['currency'] === 'USD' && $ready[24]['_payout']['id'] === 24
    && $ready[24]['_total_eur'] === 90.0, 'Item-detail rows marked -- must not override or block the order payment row.');

$db->beginTransaction();
$report = [['source_key' => 'payout-1', 'transaction_currency' => 'AUD'],
    ['source_key' => 'payout-2'], ['source_key' => 'payout-1']];
payoutCurrencyAssert(accounting_payout_sync_report_currencies($db, $report) === 2,
    'Repeat reports must correct already matched orders using saved payment data.');
payoutCurrencyAssert(accounting_payout_sync_report_currencies($db, $report) === 0, 'Currency sync must be idempotent.');
$after = currencySnapshot($db);
payoutCurrencyAssert($after['orders'][0]['currency'] === 'USD' && $after['orders'][1]['currency'] === 'USD', 'Both affected orders must store USD.');
$expected = $before;
$expected['orders'][0]['currency'] = 'USD'; $expected['orders'][1]['currency'] = 'USD';
payoutCurrencyAssert($after === $expected, 'Only order currency may change; amounts, manual EUR totals, payouts and saved exports must remain intact.');
payoutCurrencyAssert(accounting_payout_sync_order_currency($db, 24), 'A payment currency must remain authoritative alongside item-detail rows marked --.');
payoutCurrencyAssert(accounting_payout_sync_order_currency($db, 8), 'Payout imported before its order must correct the country guess.');
payoutCurrencyAssert(accounting_payout_sync_order_currency($db, 16), 'External order number must match an unmatched payout.');
foreach ([3, 13, 14, 15, 17, 22] as $id) {
    payoutCurrencyAssert(!accounting_payout_sync_order_currency($db, $id), "Currency sync must ignore absent, conflicting, foreign-order or non-eBay data for $id.");
}
$db->rollBack();
payoutCurrencyAssert($before === currencySnapshot($db), 'A failed import must roll back currency changes too.');

// Importing the same report later also repairs orders that did not exist on its first upload.
currencyPayout($db, 30, null, ['order_number' => 'ORDER-30']);
currencyOrder($db, 30, 'CAD');
$db->beginTransaction();
payoutCurrencyAssert(accounting_payout_rematch_rows($db, [['source_key' => 'payout-30']]) === 1, 'Late order must be rematched.');
payoutCurrencyAssert(accounting_payout_sync_report_currencies($db, [['source_key' => 'payout-30']]) === 1, 'Rematched order must receive USD.');
$db->rollBack();
payoutCurrencyAssert(!accounting_payout_sync_order_currency(new PDO('sqlite::memory:'), 1),
    'Order imports must work on installations without the accounting payout module.');
echo "accounting payout currency: OK\n";
