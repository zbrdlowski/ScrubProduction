<?php
declare(strict_types=1);

/** Shared by the mysqli order importer and PDO payout importer. */
function accounting_payout_currency_rows($db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    if ($db instanceof PDO) {
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function accounting_payout_currency_schema_ready($db): bool
{
    if ($db instanceof PDO && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return (bool) accounting_payout_currency_rows($db,
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'accounting_payout_transactions'");
    }
    return (bool) accounting_payout_currency_rows($db, "SHOW TABLES LIKE 'accounting_payout_transactions'");
}

/** An unknown or conflicting currency must never become a country-based guess. */
function accounting_payout_resolve_currency(array $rows): ?string
{
    $currencies = [];
    foreach ($rows as $row) {
        $currency = strtoupper(trim((string) ($row['transaction_currency'] ?? '')));
        // eBay item-detail rows use '--'; the order payment row carries the currency.
        if ($currency === '' || $currency === '--') {
            continue;
        }
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }
        $currencies[$currency] = true;
    }
    return count($currencies) === 1 ? (string) array_key_first($currencies) : null;
}

function accounting_payout_currency_for_order($db, array $order): ?string
{
    $rows = accounting_payout_currency_rows($db, '
        SELECT transaction_currency FROM accounting_payout_transactions
        WHERE transaction_type = \'ORDER\'
          AND (matched_order_id = ? OR (matched_order_id IS NULL
               AND order_number <> \'\' AND order_number IN (?, ?)))
    ', [(int) $order['id'], $order['external_order_id'], $order['order_number']]);
    return accounting_payout_resolve_currency($rows);
}

/** Change only the original transaction currency, never amounts or manual EUR overrides. */
function accounting_payout_sync_order_currency($db, int $orderId): bool
{
    if (!accounting_payout_currency_schema_ready($db)) {
        return false;
    }
    $orders = accounting_payout_currency_rows($db, '
        SELECT o.id, o.currency, o.order_number, o.external_order_id
        FROM orders o JOIN order_sources os ON os.id = o.source_id
        WHERE o.id = ? AND os.code = \'EBAY\'
    ', [$orderId]);
    if (!$orders) {
        return false;
    }
    $order = $orders[0];
    $currency = accounting_payout_currency_for_order($db, $order);
    if ($currency === null || $currency === $order['currency']) {
        return false;
    }
    $stmt = $db->prepare('UPDATE orders SET currency = ? WHERE id = ?');
    if ($db instanceof PDO) {
        $stmt->execute([$currency, $orderId]);
    } else {
        $stmt->bind_param('si', $currency, $orderId);
        $stmt->execute();
        $stmt->close();
    }
    return true;
}

/** Include already matched rows in repeat/overlapping reports; trust stored payment data. */
function accounting_payout_sync_report_currencies(PDO $pdo, array $rows): int
{
    $keys = array_values(array_unique(array_column($rows, 'source_key')));
    $orderIds = [];
    foreach (array_chunk($keys, 500) as $chunk) {
        $matched = accounting_payout_currency_rows($pdo, '
            SELECT DISTINCT matched_order_id FROM accounting_payout_transactions
            WHERE transaction_type = \'ORDER\' AND matched_order_id IS NOT NULL
              AND source_key IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
        ', $chunk);
        foreach ($matched as $row) {
            $orderIds[(int) $row['matched_order_id']] = true;
        }
    }
    $updated = 0;
    foreach (array_keys($orderIds) as $orderId) {
        $updated += accounting_payout_sync_order_currency($pdo, $orderId) ? 1 : 0;
    }
    return $updated;
}
