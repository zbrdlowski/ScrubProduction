<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__, 2) . '/includes/app_config.php';
require_once dirname(__DIR__) . '/accounting/payout_order_currency.php';

$options = getopt('', ['apply', 'order:']);
$apply = array_key_exists('apply', $options);
$config = appPrivateConfig()['database'];
$pdo = new PDO('mysql:host=' . $config['host'] . ';dbname=' . $config['database'] . ';charset=utf8mb4',
    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    if (!accounting_payout_currency_schema_ready($pdo)) {
        throw new RuntimeException('Chýba tabuľka accounting_payout_transactions.');
    }
    if (!$apply) {
        // Start through PDO so every driver tracks the transaction for rollBack().
        $pdo->exec('SET TRANSACTION READ ONLY');
    }
    $pdo->beginTransaction();
    $sql = "SELECT o.id, o.order_number, o.external_order_id, o.currency
        FROM orders o JOIN order_sources os ON os.id = o.source_id WHERE os.code = 'EBAY'";
    $params = [];
    if (isset($options['order'])) {
        $sql .= ' AND (o.order_number = ? OR o.external_order_id = ?)';
        $params = [(string) $options['order'], (string) $options['order']];
    }
    $sql .= ' ORDER BY o.id';
    $orders = accounting_payout_currency_rows($pdo, $sql, $params);
    $count = 0;
    foreach ($orders as $order) {
        $currency = accounting_payout_currency_for_order($pdo, $order);
        if ($currency === null || $currency === $order['currency']) {
            continue;
        }
        if ($apply && !accounting_payout_sync_order_currency($pdo, (int) $order['id'])) {
            continue;
        }
        echo ($apply ? 'UPDATED ' : 'DRY-RUN ') . $order['order_number'] . ': '
            . ($order['currency'] ?: '(prázdna)') . ' -> ' . $currency . PHP_EOL;
        $count++;
    }
    if ($apply) {
        $pdo->commit();
    } else {
        $pdo->rollBack();
    }
    echo ($apply ? 'Uložené opravy mien: ' : 'Navrhované opravy mien: ') . $count . PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
