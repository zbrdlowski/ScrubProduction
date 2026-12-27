<?php
session_start();

$base = dirname(__DIR__, 2);

require_once $base . '/includes/conn.php';
require_once $base . '/includes/auth.php';
require_once $base . '/includes/orders_status_helpers.php';
require_once $base . '/includes/orders_workflow_helpers.php';
require_once $base . '/includes/orders_quick_item_status.php';
require_once $base . '/includes/orders_plastics_gate_helpers.php';
require_once $base . '/includes/order_item_assignment_helpers.php';
require_once $base . '/includes/render_assigned_users.php';
require_once __DIR__ . '/activity_helper.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$itemId = (int)($_POST['item_id'] ?? 0);
$newStatus = trim($_POST['status'] ?? '');
$quickEdit = array_key_exists('quick_order_id', $_POST);
$note = $quickEdit ? '' : trim($_POST['note'] ?? '');
$expectedDate = $quickEdit ? '' : trim($_POST['expected_date'] ?? '');
$quickScope = '';
$quickOrderId = $quickEdit ? filter_var($_POST['quick_order_id'], FILTER_VALIDATE_INT) : 0;
if ($quickEdit) {
    $quickScope = ordersQuickItemStatusScope();
    $token = $_POST['csrf_token'] ?? null;
    if ($quickScope === ''
        || !is_string($token) || empty($_SESSION['orders_quick_status_csrf'])
        || !hash_equals($_SESSION['orders_quick_status_csrf'], $token)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You cannot edit item statuses from this list.']);
        exit;
    }
}

if (!$itemId || $newStatus === '') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$stmt = $conn->prepare("
    SELECT id, order_id, status, item_type_code, sku, custom_label, options_json, internal_options_json
    FROM order_items
    WHERE id = ?
      AND deleted_at IS NULL
    LIMIT 1
");
$stmt->bind_param('i', $itemId);
$stmt->execute();
$item = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$item) {
    echo json_encode(['success' => false, 'message' => 'Item not found']);
    exit;
}

$orderId = (int)$item['order_id'];
if ($quickEdit && $quickOrderId !== $orderId) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This item does not belong to the selected order.']);
    exit;
}
$userId = (int)$_SESSION['user_id'];
// Loading definitions can initialize their schema. Do this before taking the order lock.
ordersLoadStatusDefinitions($conn);
$conn->begin_transaction();

// Always lock parent before child. This prevents a deadlock when two items in
// the same order are changed concurrently and the workflow reads both items.
$orderLock = $conn->prepare("SELECT id FROM orders WHERE id = ? LIMIT 1 FOR UPDATE");
$orderLock->bind_param('i', $orderId);
$orderLock->execute();
$orderExists = (bool) $orderLock->get_result()->fetch_row();
$orderLock->close();

if (!$orderExists) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => 'Order not found']);
    exit;
}

$stmt = $conn->prepare("
    SELECT id, order_id, status, item_type_code, sku, title, custom_label, options_json, internal_options_json,
           waiting_note, expected_date
    FROM order_items
    WHERE id = ?
      AND order_id = ?
      AND deleted_at IS NULL
    LIMIT 1
    FOR UPDATE
");
$stmt->bind_param('ii', $itemId, $orderId);
$stmt->execute();
$item = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$item) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => 'Item not found']);
    exit;
}

if ($quickEdit) {
    if (!ordersQuickItemStatusAllows($item, $quickScope)) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'This item cannot be edited by your department.']);
        exit;
    }
    $note = (string) ($item['waiting_note'] ?? '');
    $expectedDate = (string) ($item['expected_date'] ?? '');
}

$oldStatus = $item['status'];
$itemType = strtoupper(trim((string)($item['item_type_code'] ?? '')));
$allowed = ordersGetItemStatusCodesForItem($conn, $item, true);

if (!in_array($newStatus, $allowed, true) && $newStatus !== strtoupper(trim((string)$oldStatus))) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => 'Status is not allowed for this item type or subcategory']);
    exit;
}

if ($newStatus === 'READY' && $itemType === 'S') {
    // DOČASNE VYPNUTÉ:
    // Validácia seat-cover operácií pred prechodom na READY ostáva zachovaná
    // nižšie v tomto bloku, ale je teraz bypassnutá. Dôvod: vstupné hodnoty
    // z importu zatiaľ prichádzajú vo viacerých jazykových/platformových
    // variantoch. Po zavedení translation flat file / normalizačnej vrstvy
    // treba tento blok znovu zapnúť a doladiť nad unifikovanými hodnotami.
    if (false) {
    $extOptArr      = json_decode((string)($item['options_json'] ?? ''), true) ?: [];
    $internalOptArr = json_decode((string)($item['internal_options_json'] ?? ''), true) ?: [];
    $confirmed      = $internalOptArr['_seat_cover_ops_confirmed'] ?? [];
    if (!is_array($confirmed)) $confirmed = [];

    // Rovnaká definícia ako v get_order_detail.php
    $seatOpsMeta = [
        'waterproof-seams'   => ['code' => 'Waterproof Seams',  'required_when' => 'exists_in_json', 'json_key' => 'waterproof-seams',   'internal_key' => '_seat_waterproof_seams'],
        'enduro-pocket'      => ['code' => 'Enduro Pocket',     'required_when' => 'filled',         'json_key' => 'enduro-pocket',      'internal_key' => '_seat_enduro_pocket'],
        'side-brand-patches' => ['code' => 'Sidebrand Patches', 'required_when' => 'exists_in_json', 'json_key' => 'side-brand-patches', 'internal_key' => '_seat_side_brand_patches'],
        'patch-applied'      => ['code' => 'Patch Applied',     'required_when' => 'exists_in_json', 'json_key' => 'patch-style',        'internal_key' => '_seat_patch_applied'],
    ];

    $missing = [];
    foreach ($seatOpsMeta as $opKey => $meta) {
        $jsonKey  = $meta['json_key'];
        $required = false;
        if ($meta['required_when'] === 'exists_in_json') {
            $required = array_key_exists($jsonKey, $extOptArr);
        } elseif ($meta['required_when'] === 'filled') {
            $val = $extOptArr[$jsonKey] ?? null;
            $required = ($val !== null && $val !== '' && $val !== [] && $val !== 'none');
        }
        $confirmedValue = $internalOptArr[$meta['internal_key']] ?? ($confirmed[$opKey] ?? ($extOptArr[$jsonKey] ?? null));
        $normalizedConfirmedValue = trim(mb_strtolower((string)$confirmedValue, 'UTF-8'));
        $isConfirmed = $confirmedValue === true
            || in_array($normalizedConfirmedValue, ['1', 'true', 'yes'], true);

        if ($required && !$isConfirmed) {
            $missing[] = $meta['code'];
        }
    }

    if (!empty($missing)) {
        $conn->rollback();
        echo json_encode([
            'success' => false,
            'message' => '⚠️ Položku nemožno označiť ako Ready. Najskôr potvrď: ' . implode(', ', $missing)
        ]);
        exit;
    }
    }
}

$normalizedOldStatus = strtoupper(trim((string) $oldStatus));
$normalizedNewStatus = strtoupper(trim($newStatus));
$isActualStatusChange = $normalizedOldStatus !== $normalizedNewStatus;

$isStockCheckRelease = $isActualStatusChange
    && ordersPlasticsGateIsStockCheckReleaseTransition($conn, $orderId, $item, $oldStatus, $newStatus);

// A same-value save is not the first production status change. Stock-check
// release transitions are stored in history, but they are intentionally ignored
// here so the next real department status change can still take the order.
$historyCheck = $conn->prepare("
    SELECT old_status, new_status
    FROM order_item_statuses
    WHERE order_item_id = ?
      AND COALESCE(old_status, '') <> new_status
    ORDER BY id ASC
");
$historyCheck->bind_param('i', $itemId);
$historyCheck->execute();
$historyResult = $historyCheck->get_result();
$hasMeaningfulHistory = false;
while ($historyRow = $historyResult->fetch_assoc()) {
    if (!ordersPlasticsGateIsIgnoredAssignmentTransition($conn, $item, $historyRow['old_status'] ?? '', $historyRow['new_status'] ?? '')) {
        $hasMeaningfulHistory = true;
        break;
    }
}
$historyCheck->close();
$isFirstStatusChange = $isActualStatusChange && !$isStockCheckRelease && !$hasMeaningfulHistory;
$departmentCode = orderItemDepartmentCode($itemType);
$shouldAutoAssignFromFirstStatusChange = $departmentCode === 'PLASTICS';
$autoPrimaryAssigned = false;
$autoPreparedAssigned = false;
$autoCheckedAssigned = false;

// First status change is a real auto-take only for Plastics. Other
// departments must use explicit Take/Assign; Ready still records CHECKED below.
if ($isFirstStatusChange && $shouldAutoAssignFromFirstStatusChange) {
    $autoPrimaryAssigned = orderItemEnsurePrimaryAssignment(
        $conn,
        $orderId,
        $userId,
        $departmentCode
    );
    $autoPreparedAssigned = orderItemSetRoleAssignment(
        $conn,
        $orderId,
        $itemId,
        $userId,
        'PREPARED'
    );
}

if ($isActualStatusChange && $normalizedNewStatus === 'READY') {
    $autoCheckedAssigned = orderItemSetRoleAssignment(
        $conn,
        $orderId,
        $itemId,
        $userId,
        'CHECKED'
    );
}

$autoItemAssigned = $autoPreparedAssigned || $autoCheckedAssigned;

$nullableNote = $quickEdit ? $item['waiting_note'] : ($note !== '' ? $note : null);
$update = $conn->prepare("
    UPDATE order_items
    SET status = ?,
        waiting_note = ?,
        expected_date = NULLIF(?, ''),
        completed_by = ?,
        completed_at = NOW()
    WHERE id = ?
");
$update->bind_param('sssii', $newStatus, $nullableNote, $expectedDate, $userId, $itemId);
$update->execute();
$update->close();

$history = $conn->prepare("
    INSERT INTO order_item_statuses
        (order_item_id, old_status, new_status, note, expected_date, changed_by)
    VALUES
        (?, ?, ?, ?, NULLIF(?, ''), ?)
");
$history->bind_param('issssi', $itemId, $oldStatus, $newStatus, $nullableNote, $expectedDate, $userId);
$history->execute();
$history->close();
log_order_activity(
    $conn,
    $orderId,
    $userId,
    'ITEM_STATUS_CHANGED',
    'order_item',
    $itemId,
    [
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'note' => $note,
        'expected_date' => $expectedDate,
        'auto_primary_assigned' => $autoPrimaryAssigned,
        'auto_prepared_assigned' => $autoPreparedAssigned,
        'auto_checked_assigned' => $autoCheckedAssigned,
        'stock_check_release' => $isStockCheckRelease,
    ],
    'Item status changed: ' . $oldStatus . ' → ' . $newStatus
);
if ($autoPrimaryAssigned) {
    log_order_activity(
        $conn,
        $orderId,
        $userId,
        'order_auto_taken',
        'order_item',
        $itemId,
        ['role' => 'PRIMARY_' . $departmentCode, 'trigger_status' => $newStatus],
        'Order automatically taken by first item status change'
    );
}

if ($autoPreparedAssigned || $autoCheckedAssigned) {
    log_order_activity(
        $conn,
        $orderId,
        $userId,
        'item_auto_assigned',
        'order_item',
        $itemId,
        [
            'trigger_status' => $newStatus,
            'prepared' => $autoPreparedAssigned,
            'checked' => $autoCheckedAssigned,
        ],
        'Item workflow position assigned by status change'
    );
}

$plasticsGateReleased = [];
if ($itemType === 'P') {
    $plasticsGateReleased = ordersReleasePlasticsDependantsIfReady($conn, $orderId, $userId);
}

recalculateOrderWorkflow($conn, $orderId);
$conn->commit();

// Po prepočte načítame aktuálny traffic_summary_json a vrátime ho v odpovedi
// — JS ho priamo aplikuje na badge v riadku tabuľky bez extra requestu
$trafficStmt = $conn->prepare("SELECT traffic_summary_json, status, status_override FROM orders WHERE id = ? LIMIT 1");
$trafficStmt->bind_param('i', $orderId);
$trafficStmt->execute();
$trafficRow = $trafficStmt->get_result()->fetch_assoc();
$trafficStmt->close();

$trafficSummary = null;
if (!empty($trafficRow['traffic_summary_json'])) {
    $decoded = json_decode((string)$trafficRow['traffic_summary_json'], true);
    if (is_array($decoded)) {
        $trafficSummary = $decoded;
    }
}

$orderStatus = strtoupper((string)($trafficRow['status'] ?? ''));
$orderStatusLabel = ordersGetStatusLabel($conn, 'order', $orderStatus);
$orderStatusColor = ordersGetStatusColor($conn, 'order', $orderStatus) ?: '#6c757d';
$orderStatusOverride = (int)($trafficRow['status_override'] ?? 0) === 1;
$departmentStatuses = [];
$departmentColors = [];
$departmentLabels = [];

$deptGroups = ordersBuildWorkflowGroups($conn, $orderId);
$departmentStatuses = ordersResolveDepartmentStatusesFromGroups($conn, $deptGroups);

foreach ($departmentStatuses as $department => $statusCode) {
    $departmentLabels[$department] = ordersGetStatusLabel($conn, 'item', $statusCode, $department);
    $departmentColors[$department] = ordersGetStatusColor($conn, 'item', $statusCode, $department);
}

$permission = (int) ($_SESSION['permission'] ?? 0);
if (auth_can('orders.manage')) {
    $permission = max($permission, 400);
}
$avatarsHtml = render_assigned_users_html($conn, $orderId);
$takeAssignHtml = $departmentCode !== ''
    ? render_order_take_assign_html($conn, $orderId, $departmentCode, $permission, $userId)
    : '';

echo json_encode([
    'success'         => true,
    'order_id'        => $orderId,
    'traffic_summary' => $trafficSummary,
    'order_status'    => $orderStatus,
    'order_status_label' => $orderStatusLabel,
    'order_status_color' => $orderStatusColor,
    'status_html' => ordersRenderStatusChip($conn, $orderStatus, 'xs'),
    'status_override' => $orderStatusOverride,
    'department_statuses' => $departmentStatuses,
    'department_labels' => $departmentLabels,
    'department_colors' => $departmentColors,
    'auto_primary_assigned' => $autoPrimaryAssigned,
    'auto_item_assigned' => $autoItemAssigned,
    'auto_prepared_assigned' => $autoPreparedAssigned,
    'auto_checked_assigned' => $autoCheckedAssigned,
    'stock_check_release' => $isStockCheckRelease,
    'plastics_gate_released' => $plasticsGateReleased,
    'avatars_html' => $avatarsHtml,
    'take_assign_html' => $takeAssignHtml,
    'dept_code' => $departmentCode,
], JSON_UNESCAPED_UNICODE);
