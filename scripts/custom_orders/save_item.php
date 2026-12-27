<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$orderId = (int) ($_POST['custom_order_id'] ?? 0);
$itemId = (int) ($_POST['custom_item_id'] ?? 0);
$userId = (int) ($_SESSION['user_id'] ?? 0);
$isAjaxRequest = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$inlineEdit = (int) ($_POST['inline_edit'] ?? 0) === 1 && $isAjaxRequest;
$finish = static function (bool $ok, string $message, int $responseItemId = 0) use ($inlineEdit, $orderId): void {
  if ($inlineEdit) {
    header('Content-Type: application/json; charset=utf-8');
    if (!$ok) {
      http_response_code(422);
    }
    echo json_encode([
      'ok' => $ok,
      'message' => $message,
      'custom_order_id' => $orderId,
      'custom_item_id' => $responseItemId,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
  }

  customOrdersFlash($ok ? 'success' : 'danger', $message);
  customOrdersRedirect($orderId);
};

if ($orderId <= 0) {
  $finish(false, 'Invalid custom order.');
}

$orderStmt = $conn->prepare('SELECT production_order_id, exported_at FROM custom_orders WHERE id = ? LIMIT 1');
$orderStmt->bind_param('i', $orderId);
$orderStmt->execute();
$orderRow = $orderStmt->get_result()->fetch_assoc() ?: null;
$orderStmt->close();
if (!$orderRow) {
  $finish(false, 'Custom order not found.');
}
if (customOrdersIsExported($orderRow)) {
  $finish(false, customOrdersExportLockMessage(), $itemId);
}
$itemWorkflowStatusEnabled = false;
$customOrdersCanManage = auth_can('custom_orders.manage');

$type = strtoupper(trim((string) ($_POST['item_type_code'] ?? 'G')));
$allowedTypes = array_keys(customOrdersAllowedItemTypes());
if (!in_array($type, $allowedTypes, true)) {
  $type = 'G';
}
if (!$customOrdersCanManage && ($itemId <= 0 || $type !== 'G')) {
  $finish(false, 'You can only edit existing graphics items on your assigned custom orders.', $itemId);
}

$title = trim((string) ($_POST['title'] ?? ''));
$unitPrice = (float) ($_POST['unit_price'] ?? 0);
if ($itemId <= 0 && $type === 'F') {
  if ($title === '') {
    $title = 'Fitting';
  }
  if ($unitPrice <= 0) {
    $unitPrice = 39.90;
  }
}
if ($title === '') {
  $finish(false, 'Item title is required.', $itemId);
}

$payload = customOrdersItemPayloadFromPost($conn, $type);
$sku = trim((string) ($_POST['sku'] ?? 'MANUAL'));
$customLabel = trim((string) ($_POST['custom_label'] ?? ''));
$qty = max(1, (int) ($_POST['qty'] ?? 1));
$isUpsell = isset($_POST['is_upsell']) ? 1 : 0;
$hasUpsellSource = array_key_exists('upsell_source', $_POST);
$upsellSource = trim((string) ($_POST['upsell_source'] ?? ''));
$statusItem = [
  'item_type_code' => $type,
  'sku' => $sku,
  'custom_label' => $customLabel,
  'options_json' => $payload['options_json'],
  'internal_options_json' => $payload['internal_options_json'],
];
$requestedItemStatus = $itemWorkflowStatusEnabled ? (string) ($_POST['item_status'] ?? '') : '';
$itemStatus = customOrdersResolveItemStatus($conn, $statusItem, $requestedItemStatus);

if ($itemId > 0) {
  try {
    $conn->begin_transaction();
    $lockedOrder = customOrdersLockStatusOrder($conn, $orderId);
    if (!$lockedOrder) throw new RuntimeException('Custom order not found.');
    if (customOrdersIsExported($lockedOrder)) throw new RuntimeException(customOrdersExportLockMessage());

    $existingItem = null;
    $stmt = $conn->prepare('SELECT * FROM custom_order_items WHERE id = ? AND custom_order_id = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('ii', $itemId, $orderId);
    $stmt->execute();
    $existingItem = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$existingItem) {
      throw new RuntimeException('Custom item not found.');
    }
    if (!$customOrdersCanManage && (
      strtoupper(trim((string) $existingItem['item_type_code'])) !== 'G'
      || !customOrdersCanEditAssignedGraphics(customOrdersLockAssignedEmployee($conn, $orderId))
    )) {
      throw new RuntimeException('Only a graphics designer assigned to this custom order can edit this graphics item.');
    }
    if (!$itemWorkflowStatusEnabled) {
      $itemStatus = trim((string) ($existingItem['status'] ?? ''));
      if ($itemStatus === '') {
        $itemStatus = customOrdersResolveItemStatus($conn, $statusItem, '');
      }
    }
    if (!$hasUpsellSource) {
      $upsellSource = trim((string) ($existingItem['upsell_source'] ?? ''));
    }
    $replacesDescription = $type === 'G' && is_string($_POST['production_description'] ?? null)
      && isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[ordersResolveGraphicsSubcategory($statusItem)]);
    $payload = customOrdersPreserveItemNotes($payload, $existingItem, $replacesDescription);

    $stmt = $conn->prepare('
      UPDATE custom_order_items
      SET item_type_code = ?, sku = ?, title = ?, custom_label = ?, qty = ?, unit_price = ?,
          is_upsell = ?, upsell_source = ?, options_json = ?, internal_options_json = ?, status = ?, updated_by = ?
      WHERE id = ? AND custom_order_id = ?
    ');
    $stmt->bind_param('ssssidissssiii', $type, $sku, $title, $customLabel, $qty, $unitPrice, $isUpsell, $upsellSource, $payload['options_json'], $payload['internal_options_json'], $itemStatus, $userId, $itemId, $orderId);
    $stmt->execute();
    $stmt->close();

    $itemAfter = [
      'item_type_code' => $type,
      'sku' => $sku,
      'title' => $title,
      'custom_label' => $customLabel,
      'qty' => $qty,
      'unit_price' => $unitPrice,
      'is_upsell' => $isUpsell,
      'upsell_source' => $upsellSource,
      'status' => $itemStatus,
    ];
    $itemChanges = customOrdersActivityCollectChanges((array) $existingItem, $itemAfter, array_keys($itemAfter));
    $oldCategoryFields = customOrdersCategoryFieldsFromJson((string) ($existingItem['options_json'] ?? '{}'));
    $newCategoryFields = customOrdersCategoryFieldsFromJson((string) ($payload['options_json'] ?? '{}'));
    $categoryChanges = customOrdersActivityCollectChanges($oldCategoryFields, $newCategoryFields, ['category_info']);
    if ($categoryChanges) {
      $itemChanges = array_merge($itemChanges, $categoryChanges);
    }
    customOrdersLog(
      $conn,
      $orderId,
      'item_updated',
      $userId,
      [
        'item_id' => $itemId,
        'title' => $title,
        'item_type_code' => $type,
        'qty' => $qty,
        'unit_price' => $unitPrice,
        'changes' => $itemChanges,
        'category_info' => $newCategoryFields['category_info'] ?? '',
      ],
      $itemChanges ? ('Updated item fields: ' . count($itemChanges)) : 'Custom item updated'
    );
    $conn->commit();
  } catch (Throwable $e) {
    $conn->rollback();
    $finish(false, $e->getMessage(), $itemId);
  }
  $finish(true, 'Item updated.', $itemId);
}

$lineNo = customOrdersNextLineNo($conn, $orderId);
$stmt = $conn->prepare('
  INSERT INTO custom_order_items
    (custom_order_id, line_no, item_type_code, sku, title, custom_label, qty, unit_price, is_upsell, upsell_source, options_json, internal_options_json, status, created_by, updated_by)
  VALUES
    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
');
$stmt->bind_param('iissssidissssii', $orderId, $lineNo, $type, $sku, $title, $customLabel, $qty, $unitPrice, $isUpsell, $upsellSource, $payload['options_json'], $payload['internal_options_json'], $itemStatus, $userId, $userId);
$stmt->execute();
$newItemId = (int) $stmt->insert_id;
$stmt->close();

$autoPlasticsItemId = 0;
if (dept_is_moto_carpet_graphics_item($type, $sku, $customLabel, (string) $payload['internal_options_json'])) {
  $autoPlasticsLineNo = customOrdersNextLineNo($conn, $orderId);
  $autoPlasticsType = 'P';
  $autoPlasticsUnitPrice = 0.0;
  $autoPlasticsIsUpsell = 0;
  $autoPlasticsUpsellSource = 'MOTO_CARPET_AUTO_PLASTICS';
  $autoPlasticsOptionsJson = dept_moto_carpet_plastics_options_json((string) $payload['options_json'], $lineNo);
  $autoPlasticsInternalOptionsJson = json_encode([
    '_custom_source' => 'custom_orders_module',
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $autoPlasticsStatus = customOrdersResolveItemStatus($conn, [
    'item_type_code' => $autoPlasticsType,
    'sku' => $sku,
    'custom_label' => $customLabel,
    'options_json' => $autoPlasticsOptionsJson,
    'internal_options_json' => $autoPlasticsInternalOptionsJson,
  ], '');

  $autoStmt = $conn->prepare('
    INSERT INTO custom_order_items
      (custom_order_id, line_no, item_type_code, sku, title, custom_label, qty, unit_price, is_upsell, upsell_source, options_json, internal_options_json, status, created_by, updated_by)
    VALUES
      (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
  ');
  if (!$autoStmt) {
    $cleanupStmt = $conn->prepare('DELETE FROM custom_order_items WHERE id = ? AND custom_order_id = ?');
    if ($cleanupStmt) {
      $cleanupStmt->bind_param('ii', $newItemId, $orderId);
      $cleanupStmt->execute();
      $cleanupStmt->close();
    }
    $finish(false, 'Moto Carpet plastics item could not be prepared.', $newItemId);
  }
  $autoStmt->bind_param(
    'iissssidissssii',
    $orderId,
    $autoPlasticsLineNo,
    $autoPlasticsType,
    $sku,
    $title,
    $customLabel,
    $qty,
    $autoPlasticsUnitPrice,
    $autoPlasticsIsUpsell,
    $autoPlasticsUpsellSource,
    $autoPlasticsOptionsJson,
    $autoPlasticsInternalOptionsJson,
    $autoPlasticsStatus,
    $userId,
    $userId
  );
  if (!$autoStmt->execute()) {
    $autoStmt->close();
    $cleanupStmt = $conn->prepare('DELETE FROM custom_order_items WHERE id = ? AND custom_order_id = ?');
    if ($cleanupStmt) {
      $cleanupStmt->bind_param('ii', $newItemId, $orderId);
      $cleanupStmt->execute();
      $cleanupStmt->close();
    }
    $finish(false, 'Moto Carpet plastics item could not be created.', $newItemId);
  }
  $autoPlasticsItemId = (int) $autoStmt->insert_id;
  $autoStmt->close();
}
$newCategoryFields = customOrdersCategoryFieldsFromJson((string) ($payload['options_json'] ?? '{}'));

customOrdersLog(
  $conn,
  $orderId,
  'item_added',
  $userId,
  [
    'item_id' => $newItemId,
    'title' => $title,
    'item_type_code' => $type,
    'qty' => $qty,
    'unit_price' => $unitPrice,
    'status' => $itemStatus,
    'auto_plastics_item_id' => $autoPlasticsItemId ?: null,
    'category_info' => $newCategoryFields['category_info'] ?? '',
  ],
  'Custom item added'
);
$finish(true, 'Item added.', $newItemId);
