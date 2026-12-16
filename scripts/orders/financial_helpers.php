<?php
declare(strict_types=1);

function order_financial_money_value($value): ?float
{
  if ($value === null || is_array($value) || is_object($value)) {
    return null;
  }

  $value = trim(str_replace(["\u{00A0}", ' '], '', (string) $value));
  $value = preg_replace('/[^\d.,\-]/', '', $value) ?? '';
  if ($value === '') {
    return null;
  }

  if (substr_count($value, ',') === 1 && substr_count($value, '.') === 0) {
    $value = str_replace(',', '.', $value);
  } elseif (substr_count($value, ',') > 0 && substr_count($value, '.') === 1) {
    $value = str_replace(',', '', $value);
  }

  return is_numeric($value) ? (float) $value : null;
}

function order_financial_bool_value($value): bool
{
  if (is_bool($value)) {
    return $value;
  }
  if (is_int($value) || is_float($value)) {
    return (float) $value !== 0.0;
  }
  if ($value === null || is_array($value) || is_object($value)) {
    return false;
  }

  $value = strtolower(trim((string) $value));
  return in_array($value, ['1', 'true', 'yes', 'y', 'on', 'ddp'], true);
}

function order_financial_table_exists(mysqli $conn, string $table): bool
{
  $escaped = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$escaped}'");
  if (!$res) {
    return false;
  }

  $exists = $res->num_rows > 0;
  $res->free();
  return $exists;
}

function order_financial_column_exists(mysqli $conn, string $table, string $column): bool
{
  $tableEsc = $conn->real_escape_string($table);
  $columnEsc = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$columnEsc}'");
  if (!$res) {
    return false;
  }

  $exists = $res->num_rows > 0;
  $res->free();
  return $exists;
}

function order_financial_order_columns_ready(mysqli $conn): bool
{
  foreach (['financial_total_value', 'financial_total_currency', 'financial_total_updated_by', 'financial_total_updated_at'] as $column) {
    if (!order_financial_column_exists($conn, 'orders', $column)) {
      return false;
    }
  }

  return true;
}

function order_financial_adjustments_ready(mysqli $conn): bool
{
  return order_financial_table_exists($conn, 'order_financial_adjustments');
}

function order_financial_adjustments_gateway_ready(mysqli $conn): bool
{
  return order_financial_adjustments_ready($conn)
    && order_financial_column_exists($conn, 'order_financial_adjustments', 'gateway');
}

function order_financial_adjustments_effect_ready(mysqli $conn): bool
{
  return order_financial_adjustments_ready($conn)
    && order_financial_column_exists($conn, 'order_financial_adjustments', 'affects_order_total');
}

function order_financial_require_adjustment_effect(mysqli $conn): void
{
  if (!order_financial_adjustments_effect_ready($conn)) {
    throw new RuntimeException('Run db/orders/add_financial_payment_effect.sql before recording or reclassifying payments.');
  }
}

function order_financial_parse_adjustment_effect($value): int
{
  if (!in_array($value, [0, 1, '0', '1'], true)) {
    throw new InvalidArgumentException('Select whether this payment/refund changes the order value. Refresh the page if this option is missing.');
  }
  return (int) $value;
}

// The same expression is used by detail totals and both FedEx export queries.
// Before migration, all existing movements retain their previous effect.
function order_financial_adjustment_value_sql(mysqli $conn): string
{
  return order_financial_adjustments_effect_ready($conn)
    ? 'CASE WHEN affects_order_total = 1 THEN amount ELSE 0 END'
    : 'amount';
}

function order_financial_set_adjustment_effect(mysqli $conn, int $id, int $effect): array
{
  $effect = order_financial_parse_adjustment_effect($effect);
  order_financial_require_adjustment_effect($conn);
  $conn->begin_transaction();
  try {
    $stmt = $conn->prepare('SELECT id, order_id, affects_order_total FROM order_financial_adjustments WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
      throw new RuntimeException('Payment/refund not found');
    }
    $stmt = $conn->prepare('UPDATE order_financial_adjustments SET affects_order_total = ? WHERE id = ? AND deleted_at IS NULL');
    $stmt->bind_param('ii', $effect, $id);
    $stmt->execute();
    $stmt->close();
    $conn->commit();
    return ['id' => $id, 'order_id' => (int) $row['order_id'],
      'old_affects_order_total' => (int) $row['affects_order_total'], 'affects_order_total' => $effect];
  } catch (Throwable $e) {
    $conn->rollback();
    throw $e;
  }
}

function order_financial_gateway_options(): array
{
  return ['PayPal', 'Bank Transfer', 'Credit Card', 'Cash'];
}

function order_financial_normalize_gateway(string $gateway): string
{
  $gateway = trim($gateway);
  foreach (order_financial_gateway_options() as $option) {
    if (strcasecmp($gateway, $option) === 0) {
      return $option;
    }
  }

  return '';
}

function order_financial_require_schema(mysqli $conn): void
{
  if (!order_financial_order_columns_ready($conn) || !order_financial_adjustments_ready($conn)) {
    throw new RuntimeException('Financial DB migration is not installed. Run db/orders/add_financial_breakdown_overrides.sql first.');
  }
}

function order_financial_base_total_from_order(array $order, array $sourceMeta = []): float
{
  $sourceMeta = order_financial_sanitize_followup_source_meta($sourceMeta);
  $sourceTotal = order_financial_money_value($sourceMeta['total_price_with_vat'] ?? null);
  if ($sourceTotal !== null) {
    return round($sourceTotal, 2);
  }

  $orderTotal = order_financial_money_value($order['total'] ?? ($order['order_total'] ?? null));
  if ($orderTotal !== null) {
    return round($orderTotal, 2);
  }

  return 0.0;
}

function order_financial_decode_source_meta(array $order): array
{
  $sourceMeta = json_decode((string) ($order['source_meta'] ?? ''), true);
  return is_array($sourceMeta) ? $sourceMeta : [];
}

function order_financial_source_meta_is_followup(array $sourceMeta): bool
{
  return is_array($sourceMeta['_followup'] ?? null) && !empty($sourceMeta['_followup']['is_followup']);
}

function order_financial_sanitize_followup_source_meta(array $sourceMeta): array
{
  if (!order_financial_source_meta_is_followup($sourceMeta)) {
    return $sourceMeta;
  }

  $followupType = strtoupper(trim((string) ($sourceMeta['_followup']['type'] ?? '')));
  $followupHasManualDdp = !empty($sourceMeta['_followup']['customs_ddp_manual']);
  $preservedWarrantyDdp = [];
  if ($followupType === 'WARRANTY' || $followupHasManualDdp) {
    foreach (['customs_ddp_amount', 'customs_ddp_enabled', 'customs_ddp_note'] as $ddpKey) {
      if (array_key_exists($ddpKey, $sourceMeta)) {
        $preservedWarrantyDdp[$ddpKey] = $sourceMeta[$ddpKey];
      }
    }
  }
  foreach ([
    'custom_order_id',
    'deposit_revision_limit',
    'deposit_revision_used',
    'deposit_total',
    'upsell_subtotal',
    'shipping_price',
    'customs_ddp_amount',
    'customs_ddp_enabled',
    'customs_ddp_note',
    'financial_breakdown',
    'payment_lines',
    'paid_net',
    'balance_due',
    'total_price_with_vat',
    'total_price_without_vat',
    'total_vat',
    'price_to_pay',
    'amount_paid',
    'payment_received_amount',
    'paid',
    'transaction_id',
    'transaction_ids',
  ] as $key) {
    unset($sourceMeta[$key]);
  }

  foreach ($preservedWarrantyDdp as $ddpKey => $ddpValue) {
    $sourceMeta[$ddpKey] = $ddpValue;
  }
  return $sourceMeta;
}

function order_financial_fetch_custom_order_id_by_int(mysqli $conn, string $sql, int $value): int
{
  if ($value <= 0) {
    return 0;
  }

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return 0;
  }

  $stmt->bind_param('i', $value);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $row ? (int) ($row['id'] ?? 0) : 0;
}

function order_financial_fetch_custom_order_id_by_string(mysqli $conn, string $sql, string $value): int
{
  $value = trim($value);
  if ($value === '') {
    return 0;
  }

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return 0;
  }

  $stmt->bind_param('s', $value);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $row ? (int) ($row['id'] ?? 0) : 0;
}

function order_financial_resolve_custom_order_id(mysqli $conn, array $order, ?array $sourceMeta = null): int
{
  if (!order_financial_table_exists($conn, 'custom_orders')) {
    return 0;
  }

  $sourceMeta = $sourceMeta ?? order_financial_decode_source_meta($order);
  if (order_financial_source_meta_is_followup($sourceMeta)) {
    return 0;
  }
  $sourceCode = strtoupper(trim((string) ($order['source_code'] ?? '')));
  $sourceMetaCustomId = (int) ($sourceMeta['custom_order_id'] ?? 0);
  $hasCustomOrderSignal = $sourceCode === 'CUSTOM' || $sourceMetaCustomId > 0;
  if ($sourceMetaCustomId > 0) {
    $customOrderId = order_financial_fetch_custom_order_id_by_int(
      $conn,
      'SELECT id FROM custom_orders WHERE id = ? LIMIT 1',
      $sourceMetaCustomId
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  $productionOrderId = (int) ($order['id'] ?? ($order['order_id'] ?? 0));
  if ($hasCustomOrderSignal && $productionOrderId > 0 && order_financial_column_exists($conn, 'custom_orders', 'production_order_id')) {
    $customOrderId = order_financial_fetch_custom_order_id_by_int(
      $conn,
      'SELECT id FROM custom_orders WHERE production_order_id = ? ORDER BY id DESC LIMIT 1',
      $productionOrderId
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  $orderNumber = trim((string) ($order['order_number'] ?? ''));
  if ($sourceCode === 'CUSTOM' && $orderNumber !== '' && order_financial_column_exists($conn, 'custom_orders', 'official_order_number')) {
    $customOrderId = order_financial_fetch_custom_order_id_by_string(
      $conn,
      'SELECT id FROM custom_orders WHERE UPPER(TRIM(official_order_number)) = UPPER(TRIM(?)) ORDER BY id DESC LIMIT 1',
      $orderNumber
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  $externalOrderId = trim((string) ($order['external_order_id'] ?? ''));
  if ($sourceCode === 'CUSTOM' && $externalOrderId !== '' && order_financial_column_exists($conn, 'custom_orders', 'internal_code')) {
    $customOrderId = order_financial_fetch_custom_order_id_by_string(
      $conn,
      'SELECT id FROM custom_orders WHERE UPPER(TRIM(internal_code)) = UPPER(TRIM(?)) ORDER BY id DESC LIMIT 1',
      $externalOrderId
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  return 0;
}

function order_financial_customs_ddp_from_source_meta(array $sourceMeta): array
{
  $amount = order_financial_money_value($sourceMeta['customs_ddp_amount'] ?? null);
  $breakdown = is_array($sourceMeta['financial_breakdown'] ?? null)
    ? $sourceMeta['financial_breakdown']
    : [];
  if ($amount === null && $breakdown) {
    $amount = order_financial_money_value($breakdown['customs_ddp'] ?? null);
  }
  $amount = max(0.0, round((float) ($amount ?? 0.0), 2));

  $enabled = array_key_exists('customs_ddp_enabled', $sourceMeta)
    ? order_financial_bool_value($sourceMeta['customs_ddp_enabled'])
    : $amount > 0.0;

  $note = trim((string) ($sourceMeta['customs_ddp_note'] ?? ''));
  if ($note === '' && $breakdown) {
    $note = trim((string) ($breakdown['customs_ddp_note'] ?? ''));
  }

  return [
    'enabled' => $enabled || $amount > 0.0,
    'amount' => $amount,
    'note' => $note,
    'has_explicit_enabled' => array_key_exists('customs_ddp_enabled', $sourceMeta),
  ];
}

function order_financial_customs_ddp(mysqli $conn, array $order, ?array $sourceMeta = null): array
{
  if ($sourceMeta === null) {
    $sourceMeta = order_financial_decode_source_meta($order);
  }
  $sourceMeta = order_financial_sanitize_followup_source_meta($sourceMeta);

  $info = order_financial_customs_ddp_from_source_meta($sourceMeta);
  if ($info['has_explicit_enabled'] || $info['enabled'] || $info['amount'] > 0.0) {
    return $info;
  }

  $customOrderId = order_financial_resolve_custom_order_id($conn, $order, $sourceMeta);
  if (
    $customOrderId <= 0
    || !order_financial_column_exists($conn, 'custom_orders', 'customs_ddp_amount')
  ) {
    return $info;
  }

  $noteSelect = order_financial_column_exists($conn, 'custom_orders', 'customs_ddp_note')
    ? 'COALESCE(customs_ddp_note, \'\') AS customs_ddp_note'
    : "'' AS customs_ddp_note";
  $stmt = $conn->prepare("
    SELECT COALESCE(customs_ddp_amount, 0) AS customs_ddp_amount, {$noteSelect}
    FROM custom_orders
    WHERE id = ?
    LIMIT 1
  ");
  if (!$stmt) {
    return $info;
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc() ?: [];
  $stmt->close();

  $amount = max(0.0, round((float) ($row['customs_ddp_amount'] ?? 0), 2));
  if ($amount <= 0.0) {
    return $info;
  }

  return [
    'enabled' => true,
    'amount' => $amount,
    'note' => trim((string) ($row['customs_ddp_note'] ?? '')),
    'has_explicit_enabled' => false,
  ];
}

function order_financial_custom_deposit_total(mysqli $conn, array $order, ?array $sourceMeta = null): float
{
  $sourceMeta = $sourceMeta ?? order_financial_decode_source_meta($order);
  $sourceMeta = order_financial_sanitize_followup_source_meta($sourceMeta);
  $sourceFinancialBreakdown = is_array($sourceMeta['financial_breakdown'] ?? null)
    ? $sourceMeta['financial_breakdown']
    : [];
  $sourceMetaDeposits = order_financial_money_value($sourceFinancialBreakdown['deposits'] ?? null);
  $fallbackDeposits = $sourceMetaDeposits !== null ? max(0.0, round($sourceMetaDeposits, 2)) : 0.0;

  $customOrderId = order_financial_resolve_custom_order_id($conn, $order, $sourceMeta);
  if (
    $customOrderId <= 0
    || !order_financial_table_exists($conn, 'custom_order_payments')
    || !order_financial_column_exists($conn, 'custom_order_payments', 'custom_order_id')
    || !order_financial_column_exists($conn, 'custom_order_payments', 'payment_kind')
    || !order_financial_column_exists($conn, 'custom_order_payments', 'amount')
  ) {
    return $fallbackDeposits;
  }

  $deletedFilter = order_financial_column_exists($conn, 'custom_order_payments', 'deleted_at')
    ? ' AND deleted_at IS NULL'
    : '';
  $stmt = $conn->prepare("
    SELECT COALESCE(SUM(amount), 0) AS total
    FROM custom_order_payments
    WHERE custom_order_id = ?
      AND UPPER(TRIM(payment_kind)) IN ('DEPOSIT', 'EXTRA_DEPOSIT')
      {$deletedFilter}
  ");

  if (!$stmt) {
    return $fallbackDeposits;
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc() ?: [];
  $stmt->close();

  return max(0.0, round((float) ($row['total'] ?? 0), 2));
}

function order_financial_fetch_adjustments(mysqli $conn, int $orderId): array
{
  if ($orderId <= 0 || !order_financial_adjustments_ready($conn)) {
    return [];
  }

  $gatewaySelect = order_financial_adjustments_gateway_ready($conn)
    ? 'ofa.gateway'
    : "'' AS gateway";

  $effectSelect = order_financial_adjustments_effect_ready($conn)
    ? 'ofa.affects_order_total'
    : '1 AS affects_order_total';

  $stmt = $conn->prepare("
    SELECT
      ofa.id,
      ofa.order_id,
      ofa.type,
      {$gatewaySelect},
      {$effectSelect},
      ofa.reference,
      ofa.purpose,
      ofa.amount,
      ofa.currency,
      ofa.created_by,
      ofa.created_at,
      TRIM(CONCAT(COALESCE(e.firstname, ''), ' ', COALESCE(e.lastname, ''))) AS created_by_name
    FROM order_financial_adjustments ofa
    LEFT JOIN employees e ON e.id = ofa.created_by
    WHERE ofa.order_id = ?
      AND ofa.deleted_at IS NULL
    ORDER BY ofa.created_at ASC, ofa.id ASC
  ");

  if (!$stmt) {
    return [];
  }

  $stmt->bind_param('i', $orderId);
  $stmt->execute();
  $res = $stmt->get_result();
  $rows = [];
  while ($row = $res->fetch_assoc()) {
    $rows[] = $row;
  }
  $stmt->close();

  return $rows;
}

function order_financial_adjustment_total(mysqli $conn, int $orderId): float
{
  if ($orderId <= 0 || !order_financial_adjustments_ready($conn)) {
    return 0.0;
  }

  $valueSql = order_financial_adjustment_value_sql($conn);
  $stmt = $conn->prepare("
    SELECT COALESCE(SUM({$valueSql}), 0) AS total
    FROM order_financial_adjustments
    WHERE order_id = ?
      AND deleted_at IS NULL
  ");

  if (!$stmt) {
    return 0.0;
  }

  $stmt->bind_param('i', $orderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc() ?: [];
  $stmt->close();

  return round((float) ($row['total'] ?? 0), 2);
}

function order_financial_order_items_total(mysqli $conn, int $orderId): ?float
{
  if (
    $orderId <= 0
    || !order_financial_table_exists($conn, 'order_items')
    || !order_financial_column_exists($conn, 'order_items', 'order_id')
    || !order_financial_column_exists($conn, 'order_items', 'qty')
    || !order_financial_column_exists($conn, 'order_items', 'unit_price')
  ) {
    return null;
  }

  $deletedFilter = order_financial_column_exists($conn, 'order_items', 'deleted_at')
    ? ' AND deleted_at IS NULL'
    : '';

  $stmt = $conn->prepare("
    SELECT COALESCE(SUM(qty * unit_price), 0) AS total
    FROM order_items
    WHERE order_id = ?
      {$deletedFilter}
  ");

  if (!$stmt) {
    return null;
  }

  $stmt->bind_param('i', $orderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc() ?: [];
  $stmt->close();

  return max(0.0, round((float) ($row['total'] ?? 0), 2));
}

function order_financial_manual_items_total(mysqli $conn, int $orderId): float
{
  if (
    $orderId <= 0
    || !order_financial_table_exists($conn, 'order_items')
    || !order_financial_column_exists($conn, 'order_items', 'options_json')
  ) {
    return 0.0;
  }

  $deletedFilter = order_financial_column_exists($conn, 'order_items', 'deleted_at')
    ? ' AND deleted_at IS NULL'
    : '';
  $stmt = $conn->prepare("
    SELECT qty, unit_price, options_json
    FROM order_items
    WHERE order_id = ? {$deletedFilter}
  ");
  if (!$stmt) {
    return 0.0;
  }

  $stmt->bind_param('i', $orderId);
  $stmt->execute();
  $res = $stmt->get_result();
  $total = 0.0;
  while ($item = $res->fetch_assoc()) {
    $options = json_decode((string) ($item['options_json'] ?? ''), true);
    if (is_array($options) && order_financial_bool_value($options['_manual'] ?? false)) {
      $total += (float) ($item['unit_price'] ?? 0) * max(1, (int) ($item['qty'] ?? 1));
    }
  }
  $stmt->close();

  return round($total, 2);
}

function order_financial_effective_totals(mysqli $conn, array $order, ?array $sourceMeta = null): array
{
  if ($sourceMeta === null) {
    $decoded = json_decode((string) ($order['source_meta'] ?? ''), true);
    $sourceMeta = is_array($decoded) ? $decoded : [];
  }
  $sourceMeta = order_financial_sanitize_followup_source_meta($sourceMeta);

  $sourceCurrency = strtoupper(trim((string) ($order['currency'] ?? 'EUR')));
  if ($sourceCurrency === '') {
    $sourceCurrency = 'EUR';
  }

  $orderId = (int) ($order['id'] ?? ($order['order_id'] ?? 0));
  $baseTotal = order_financial_base_total_from_order($order, $sourceMeta);
  if (order_financial_source_meta_is_followup($sourceMeta)) {
    $itemTotal = order_financial_order_items_total($conn, $orderId);
    if ($itemTotal !== null) {
      $followupMeta = is_array($sourceMeta['_followup'] ?? null) ? $sourceMeta['_followup'] : [];
      $followupInvoiceAmount = order_financial_money_value($followupMeta['invoice_amount'] ?? null);
      $customsDdp = order_financial_customs_ddp_from_source_meta($sourceMeta);
      $baseTotal = $itemTotal
        + max(0.0, round((float) ($followupInvoiceAmount ?? 0.0), 2))
        + ($customsDdp['enabled'] ? (float) $customsDdp['amount'] : 0.0);
    }
  }
  // Shoptet's imported total already includes bundled services, but never
  // items added in Production. Read their current values so edits/deletions
  // also take effect without changing the imported amount or payment records.
  $sourceCode = strtoupper(trim((string) ($order['source_code'] ?? '')));
  $manualItemsTotal = !order_financial_source_meta_is_followup($sourceMeta)
    && strpos($sourceCode, 'SHOPTET') !== false
      ? order_financial_manual_items_total($conn, $orderId)
      : 0.0;
  $providedAdjustmentsTotal = order_financial_money_value($order['financial_adjustments_total'] ?? null);
  $adjustmentsTotal = $providedAdjustmentsTotal !== null
    ? round($providedAdjustmentsTotal, 2)
    : order_financial_adjustment_total($conn, $orderId);
  $calculatedTotal = max(0.0, round($baseTotal + $manualItemsTotal + $adjustmentsTotal, 2));
  $customDepositsTotal = order_financial_custom_deposit_total($conn, $order, $sourceMeta);
  $customsCalculatedTotal = max(0.0, round($calculatedTotal - $customDepositsTotal, 2));

  $overrideValue = order_financial_money_value($order['financial_total_value'] ?? null);
  $overrideActive = $overrideValue !== null;

  $overrideCurrency = strtoupper(trim((string) ($order['financial_total_currency'] ?? 'EUR')));
  if ($overrideCurrency === '') {
    $overrideCurrency = 'EUR';
  }

  $effectiveTotal = $overrideActive ? max(0.0, round((float) $overrideValue, 2)) : $calculatedTotal;
  $customsEffectiveTotal = $overrideActive ? max(0.0, round((float) $overrideValue, 2)) : $customsCalculatedTotal;
  $effectiveCurrency = ($overrideActive || abs($adjustmentsTotal) >= 0.005) ? $overrideCurrency : $sourceCurrency;

  return [
    'base_total' => $baseTotal,
    'source_currency' => $sourceCurrency,
    'manual_items_total' => $manualItemsTotal,
    'adjustments_total' => $adjustmentsTotal,
    'calculated_total' => $calculatedTotal,
    'custom_deposits_total' => $customDepositsTotal,
    'customs_calculated_total' => $customsCalculatedTotal,
    'override_active' => $overrideActive,
    'override_value' => $overrideActive ? round((float) $overrideValue, 2) : null,
    'override_currency' => $overrideCurrency,
    'effective_total' => $effectiveTotal,
    'customs_effective_total' => $customsEffectiveTotal,
    'effective_currency' => $effectiveCurrency,
  ];
}

function order_financial_currency_suffix(string $currency): string
{
  $currency = strtoupper(trim($currency));
  if ($currency === 'EUR') {
    return ' €';
  }

  return $currency !== '' ? ' ' . $currency : '';
}
