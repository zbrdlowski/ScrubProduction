<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$orderId = (int) ($_POST['custom_order_id'] ?? 0);
$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($orderId <= 0) {
  customOrdersFlash('danger', 'Invalid custom order.');
  customOrdersRedirect();
}

$existing = customOrdersGetOrder($conn, $orderId);
if (!$existing) {
  customOrdersFlash('danger', 'Custom order not found.');
  customOrdersRedirect();
}
$orderAlreadyExported = customOrdersIsExported($existing);
if (customOrdersExportLockedHeaderChanges($existing, $_POST)) {
  customOrdersFlash('danger', customOrdersExportLockMessage());
  customOrdersRedirect($orderId);
}
$customOrdersCanManage = auth_can('custom_orders.manage');
$numberComplexity = customOrdersComplexityLevel($_POST['number_complexity_level'] ?? null);
$postedComplexity = customOrdersComplexityLevel($_POST['complexity_level'] ?? null);
if (($_POST['complexity_only'] ?? '') === '1') {
  try {
    $conn->begin_transaction();
    $order = customOrdersLockStatusOrder($conn, $orderId);
    if (!$order) throw new RuntimeException('Custom order not found.');
    if (customOrdersIsExported($order)) throw new RuntimeException(customOrdersExportLockMessage());
    if (!$customOrdersCanManage && !customOrdersCanEditAssignedGraphics(customOrdersLockAssignedEmployee($conn, $orderId))) {
      throw new RuntimeException('Only a graphics designer assigned to this custom order can change its complexity.');
    }
    if ($postedComplexity === 0) throw new RuntimeException('Select a complexity.');
    $changes = customOrdersActivityCollectChanges($order, ['complexity_level' => $postedComplexity], ['complexity_level']);
    if ($changes) {
      $stmt = $conn->prepare('UPDATE custom_orders SET complexity_level = ?, updated_by = ?, updated_at = NOW() WHERE id = ?');
      $stmt->bind_param('iii', $postedComplexity, $userId, $orderId);
      $stmt->execute();
      $stmt->close();
      customOrdersLog($conn, $orderId, 'header_updated', $userId, ['changes' => $changes], 'Complexity updated');
    }
    $conn->commit();
    customOrdersFlash('success', 'Complexity saved.');
  } catch (Throwable $e) {
    $conn->rollback();
    customOrdersFlash('danger', $e->getMessage());
  }
  customOrdersRedirect($orderId);
}

if (!$customOrdersCanManage) {
  if ($orderAlreadyExported) {
    customOrdersFlash('danger', customOrdersExportLockMessage());
    customOrdersRedirect($orderId);
  }
  $requestedStatus = strtoupper(trim((string) ($_POST['status'] ?? ($existing['status'] ?? 'LEAD'))));
  if (!isset(customOrdersOrderStatuses()[$requestedStatus])) {
    customOrdersFlash('danger', 'Unknown custom order status.');
    customOrdersRedirect($orderId);
  }
  if (!customOrdersCanWorkerSetOrderStatus($requestedStatus)) {
    customOrdersFlash('danger', 'This status belongs to customer service and cannot be changed here.');
    customOrdersRedirect($orderId);
  }

  try {
    $saved = customOrdersSaveStatus($conn, $orderId, $requestedStatus, $userId, $numberComplexity);
  } catch (Throwable $e) {
    customOrdersFlash('danger', 'Custom order status was not saved: ' . $e->getMessage());
    customOrdersRedirect($orderId);
  }

  $flashMessage = 'Custom order status saved.';
  if ($saved['assigned_now']) {
    $flashMessage .= ' Official SO assigned: ' . $saved['official_order_number'] . '.';
  }
  customOrdersFlash('success', $flashMessage);
  customOrdersRedirect($orderId);
}

$posted = static function (string $key): bool {
  return array_key_exists($key, $_POST);
};

$postString = static function (string $key, array $existing) use ($posted): string {
  if ($posted($key)) {
    return trim((string) ($_POST[$key] ?? ''));
  }
  return trim((string) ($existing[$key] ?? ''));
};

$postNullableDate = static function (string $key, array $existing) use ($posted): ?string {
  if ($posted($key)) {
    $value = trim((string) ($_POST[$key] ?? ''));
    return $value !== '' ? $value : null;
  }
  $value = trim((string) ($existing[$key] ?? ''));
  return $value !== '' ? $value : null;
};

$postInt = static function (string $key, array $existing, int $min, int $max): int {
  $value = array_key_exists($key, $_POST) ? (int) ($_POST[$key] ?? 0) : (int) ($existing[$key] ?? 0);
  return max($min, min($max, $value));
};

$postFloat = static function (string $key, array $existing): float {
  return array_key_exists($key, $_POST) ? (float) ($_POST[$key] ?? 0) : (float) ($existing[$key] ?? 0);
};

$bindSaveParams = static function (mysqli_stmt $stmt, string $types, array &$values): void {
  $refs = [$types];
  foreach ($values as &$value) {
    $refs[] = &$value;
  }
  call_user_func_array([$stmt, 'bind_param'], $refs);
};

$saveParamType = static function ($value): string {
  if (is_int($value)) {
    return 'i';
  }
  if (is_float($value)) {
    return 'd';
  }
  return 's';
};

$data = [
  'status' => $postString('status', $existing) ?: 'LEAD',
  'source_channel' => $postString('source_channel', $existing),
  'social_platform' => $postString('social_platform', $existing),
  'social_handle' => $postString('social_handle', $existing),
  'customer_name' => $postString('customer_name', $existing),
  'customer_email' => $postString('customer_email', $existing),
  'customer_phone' => $postString('customer_phone', $existing),
  'customer_country' => customOrdersNormalizeCountry($postString('customer_country', $existing)),
  'bike_brand' => $postString('bike_brand', $existing),
  'bike_model' => $postString('bike_model', $existing),
  'bike_year' => $postString('bike_year', $existing),
  'bike_details' => $postString('bike_details', $existing),
  'rider_name' => $postString('rider_name', $existing),
  'rider_number' => $postString('rider_number', $existing),
  'payment_method' => $postString('payment_method', $existing),
  'billing_name' => $postString('billing_name', $existing),
  'billing_company' => $postString('billing_company', $existing),
  'billing_company_id' => $postString('billing_company_id', $existing),
  'billing_street' => $postString('billing_street', $existing),
  'billing_city' => $postString('billing_city', $existing),
  'billing_zip' => $postString('billing_zip', $existing),
  'billing_country' => customOrdersNormalizeCountry($postString('billing_country', $existing)),
  'billing_state' => customOrdersNormalizeState($postString('billing_state', $existing)),
  'billing_email' => $postString('billing_email', $existing),
  'billing_phone' => $postString('billing_phone', $existing),
  'shipping_name' => $postString('shipping_name', $existing),
  'shipping_company' => $postString('shipping_company', $existing),
  'shipping_company_id' => $postString('shipping_company_id', $existing),
  'shipping_street' => $postString('shipping_street', $existing),
  'shipping_city' => $postString('shipping_city', $existing),
  'shipping_zip' => $postString('shipping_zip', $existing),
  'shipping_country' => customOrdersNormalizeCountry($postString('shipping_country', $existing)),
  'shipping_state' => customOrdersNormalizeState($postString('shipping_state', $existing)),
  'shipping_email' => $postString('shipping_email', $existing),
  'shipping_phone' => $postString('shipping_phone', $existing),
  'shipping_method' => $postString('shipping_method', $existing),
  'shipping_price' => max(0.0, $postFloat('shipping_price', $existing)),
  'customs_ddp_amount' => max(0.0, $postFloat('customs_ddp_amount', $existing)),
  'customs_ddp_note' => $postString('customs_ddp_note', $existing),
  // Custom orders currently use one fixed currency. Change this constant value here
  // if the whole custom-order workflow moves to another currency in the future.
  'currency' => 'EUR',
  'deposit_revision_limit' => $postInt('deposit_revision_limit', $existing, 0, 20),
  'deposit_revision_used' => $postInt('deposit_revision_used', $existing, 0, 20),
  'graphics_brief' => $postString('graphics_brief', $existing),
  'customer_notes' => $postString('customer_notes', $existing),
  'internal_notes' => $postString('internal_notes', $existing),
  'bike_photo_urls' => $postString('bike_photo_urls', $existing),
  'reference_urls' => $postString('reference_urls', $existing),
  'last_contact_at' => $postNullableDate('last_contact_at', $existing),
  'next_followup_at' => $postNullableDate('next_followup_at', $existing),
  'dead_order_flag' => (int) ($_POST['dead_order_flag'] ?? 0) === 1 ? 1 : 0,
];
if ($postedComplexity > 0) {
  $data['complexity_level'] = $postedComplexity;
}

if ($posted('billing_same_as_shipping')) {
  $data['billing_same_as_shipping'] = (int) ($_POST['billing_same_as_shipping'] ?? 0) === 1 ? 1 : 0;
} elseif (array_key_exists('billing_same_as_shipping', $existing) && $existing['billing_same_as_shipping'] !== null) {
  $data['billing_same_as_shipping'] = (int) $existing['billing_same_as_shipping'] === 1 ? 1 : 0;
}

if ((int) ($data['billing_same_as_shipping'] ?? 0) === 1) {
  foreach (['name', 'company', 'company_id', 'street', 'city', 'zip', 'country', 'state', 'email', 'phone'] as $addressField) {
    $data['billing_' . $addressField] = $data['shipping_' . $addressField] ?? '';
  }
}

if ($data['customer_name'] === '') {
  $data['customer_name'] = trim((string) ($data['shipping_name'] ?: $data['billing_name']));
}
$data = customOrdersApplyContactEdits($data, $_POST);

$postedCustomerCountry = $posted('customer_country');
$addressCountry = $data['shipping_country'] ?: $data['billing_country'];
if (!$postedCustomerCountry) {
  $data['customer_country'] = $addressCountry;
} elseif ($data['customer_country'] === null || $data['customer_country'] === '') {
  $data['customer_country'] = $addressCountry;
}
if ($data['customer_country'] === null || $data['customer_country'] === '') {
  $data['customer_country'] = $data['shipping_country'] ?: $data['billing_country'];
}

if (!customOrdersCountryRequiresState($data['shipping_country'])) {
  $data['shipping_state'] = null;
}
if (!customOrdersCountryRequiresState($data['billing_country'])) {
  $data['billing_state'] = null;
}

if (!isset(customOrdersOrderStatuses()[$data['status']])) {
  $data['status'] = 'LEAD';
}

$data = customOrdersPreserveExportLockedHeader($existing, $data);

if (!$orderAlreadyExported && $posted('official_order_number')) {
  $manualOfficialNumber = trim((string) ($_POST['official_order_number'] ?? ''));
  if ($manualOfficialNumber !== '') {
    $data['official_order_number'] = $manualOfficialNumber;
    $manualPrefix = strtoupper(substr($manualOfficialNumber, 0, 2));
    if (in_array($manualPrefix, ['SO', 'GO', 'SC'], true)) {
      $data['official_prefix'] = $manualPrefix;
    }
  }
}

try {
  $conn->begin_transaction();

  // The cron may have changed the header since it was loaded above. Audit the
  // locked current row, and never restore a stale status on a contact-only edit.
  $existing = customOrdersLockStatusOrder($conn, $orderId);
  if (!$existing) throw new RuntimeException('Custom order not found.');
  if (customOrdersExportLockedHeaderChanges($existing, $_POST)) {
    throw new RuntimeException(customOrdersExportLockMessage());
  }
  $orderAlreadyExported = customOrdersIsExported($existing);
  if (!$posted('status')) $data['status'] = $existing['status'];
  $data = customOrdersPreserveExportLockedHeader($existing, $data);

  $autoAssignedOfficialNumber = '';
  if (!$orderAlreadyExported && trim((string) ($existing['official_order_number'] ?? '')) === '') {
    if (strtoupper(substr((string) ($data['official_order_number'] ?? ''), 0, 2)) === 'SO') {
      $data['complexity_level'] = customOrdersComplexityForSoNumber($existing, $postedComplexity ?: $numberComplexity);
    } elseif ($posted('status') && $data['status'] === 'DRAFT_X' && empty($data['official_order_number'])) {
      $autoAssignedOfficialNumber = customOrdersAssignNumberToLockedOrder($conn, $existing, 'SO', $userId, $postedComplexity ?: $numberComplexity);
    }
  }

  $contactId = customOrdersUpsertContactDirectory($conn, $data);

  $availableColumns = customOrdersTableColumns($conn, 'custom_orders');
  $updateValues = $data;
  $updateValues['contact_directory_id'] = $contactId;
  $updateValues['updated_by'] = $userId;

  $assignments = [];
  $types = '';
  $values = [];
  foreach ($updateValues as $column => $value) {
    if (!isset($availableColumns[$column]) || ($orderAlreadyExported && in_array($column, customOrdersExportLockedHeaderFields(), true))) {
      continue;
    }
    $assignments[] = '`' . $column . '` = ?';
    $types .= $saveParamType($value);
    $values[] = $value;
  }

  if (isset($availableColumns['updated_at'])) {
    $assignments[] = 'updated_at = NOW()';
  }

  if (!$assignments) {
    throw new RuntimeException('No compatible custom_orders columns found for header save.');
  }

  $types .= 'i';
  $values[] = $orderId;

  $stmt = $conn->prepare('UPDATE custom_orders SET ' . implode(",\n      ", $assignments) . ' WHERE id = ? LIMIT 1');
  if (!$stmt) {
    throw new RuntimeException('Could not prepare custom order header save: ' . $conn->error);
  }
  $bindSaveParams($stmt, $types, $values);
  if (!$stmt->execute()) {
    $error = $stmt->error ?: $conn->error;
    $stmt->close();
    throw new RuntimeException('Failed to save custom order header: ' . $error);
  }
  $stmt->close();

  if ($orderAlreadyExported) {
    customOrdersSyncProductionHeader($conn, $orderId, (int) $existing['production_order_id'], $data, $userId);
  }

  $trackedFields = array_keys($data);
  $changes = customOrdersActivityCollectChanges($existing, $data, $trackedFields);
  customOrdersLog(
    $conn,
    $orderId,
    'header_updated',
    $userId,
    [
      'status' => $data['status'],
      'changes' => $changes,
      'production_synced' => $orderAlreadyExported,
    ],
    $changes ? ('Updated ' . count($changes) . ' field(s)') : 'No visible field changes'
  );

  $conn->commit();

  $flashMessage = 'Custom order saved.';
  if ($orderAlreadyExported) {
    $flashMessage .= ' Production header synced.';
  }
  if ($autoAssignedOfficialNumber !== '') {
    $flashMessage .= ' Official SO assigned: ' . $autoAssignedOfficialNumber . '.';
  }
  customOrdersFlash('success', $flashMessage);
} catch (Throwable $e) {
  $conn->rollback();
  customOrdersFlash('danger', 'Custom order header was not saved: ' . $e->getMessage());
}
customOrdersRedirect($orderId);
