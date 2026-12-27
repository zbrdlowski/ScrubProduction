<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../includes/conn.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/orders_quick_item_status.php';
require_once __DIR__ . '/../../includes/orders_product_filters.php';
require_once __DIR__ . '/../../includes/orders_workflow_helpers.php';
require_once __DIR__ . '/../product_builder/transfers.php';

$scope = ordersQuickItemStatusScope();
if ($scope === '') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'You cannot edit item statuses from the order list.']);
    exit;
}

$orderId = (int) ($_GET['order_id'] ?? 0);
if ($orderId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid order ID.']);
    exit;
}

$bufferLevel = ob_get_level();
try {
    $stmt = $conn->prepare('SELECT i.id, i.line_no, i.item_type_code, i.title, i.sku, i.custom_label, i.qty,
            i.status, i.options_json, i.internal_options_json
        FROM order_items i JOIN orders o ON o.id = i.order_id
        WHERE i.order_id = ? AND i.deleted_at IS NULL
        ORDER BY COALESCE(i.line_no, 999999), i.id');
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $items = array_filter($stmt->get_result()->fetch_all(MYSQLI_ASSOC),
        static fn(array $item): bool => ordersQuickItemStatusAllows($item, $scope));
    $stmt->close();

    $showDepartments = $scope === ORDERS_QUICK_ITEM_STATUS_ALL;
    $departmentLabels = ['G' => 'Graphics', 'P' => 'Plastics', 'S' => 'Seat Covers', 'F' => 'Fitting'];
    if ($showDepartments) {
        $itemsByDepartment = array_fill_keys(array_keys($departmentLabels), []);
        foreach ($items as $item) {
            $department = ordersNormalizeDepartmentCode((string) $item['item_type_code']);
            $itemsByDepartment[$department][] = $item;
        }
        $items = array_merge(...array_values($itemsByDepartment));
    }

    $hasGraphics = (bool) array_filter($items,
        static fn(array $item): bool => ordersNormalizeDepartmentCode((string) $item['item_type_code']) === 'G');
    $transfersReady = $hasGraphics && pb_transfers_ready($pdo);
    $canOpenTransfer = $transfersReady && auth_can('products.view');
    $transfers = [];
    if ($transfersReady) {
        $_SESSION['orders_transfer_csrf'] ??= bin2hex(random_bytes(32));
        $transferStmt = $pdo->prepare('SELECT order_item_id, id, status FROM product_builder_transfers WHERE order_id = ?');
        $transferStmt->execute([$orderId]);
        foreach ($transferStmt->fetchAll(PDO::FETCH_ASSOC) as $transfer) {
            $transfers[(int) $transfer['order_item_id']] = $transfer;
        }
    }

    $itemTypeLabels = ordersItemTypeFilterLabels();
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ob_start();
    if (!$items): ?>
        <p class="text-muted mb-0">No editable items in this order.</p>
    <?php endif;
    $previousDepartment = null;
    foreach ($items as $item):
        $itemId = (int) $item['id'];
        $itemType = strtoupper(trim((string) $item['item_type_code']));
        $department = ordersNormalizeDepartmentCode($itemType);
        $sku = trim((string) ($item['custom_label'] ?? '')) ?: trim((string) ($item['sku'] ?? ''));
        $title = trim((string) ($item['title'] ?? '')) ?: ($sku ?: 'Item');
        $statusLabels = ordersGetItemStatusLabelsForItem($conn, $item);
        $currentStatus = ordersItemEffectiveWorkflowStatus($conn, $department, $item);
        $statusLabels[$currentStatus] ??= ordersGetStatusLabel($conn, 'item', $currentStatus, $department);
        $transfer = $transfers[$itemId] ?? null;
        if ($showDepartments && $department !== $previousDepartment): ?>
            <h6 class="orders-quick-status-department mb-0 font-weight-bold"><?= $escape($departmentLabels[$department] ?? $department) ?></h6>
        <?php endif;
        $previousDepartment = $department;
        ?>
        <div class="orders-quick-status-item" data-quick-status-item data-item-type="<?= $escape($itemType) ?>">
            <div class="orders-quick-status-item-name">
                <label class="mb-0" for="quick-item-status-<?= $itemId ?>"><?= $escape($title) ?></label>
                <div class="small text-muted" id="quick-item-meta-<?= $itemId ?>">
                    <?php if ($showDepartments): ?><?= $escape($itemTypeLabels[$itemType] ?? $itemType) ?> · <?php endif; ?>
                    #<?= $itemId ?><?= $sku !== '' ? ' · ' . $escape($sku) : '' ?> · <?= (int) $item['qty'] ?>×
                </div>
            </div>
            <div class="orders-quick-status-item-controls">
                <select id="quick-item-status-<?= $itemId ?>" class="form-control form-control-sm item-status-select"
                    aria-describedby="quick-item-meta-<?= $itemId ?>" data-item-id="<?= $itemId ?>"<?= count($statusLabels) <= 1 ? ' disabled' : '' ?>>
                    <?php foreach ($statusLabels as $code => $label): ?>
                        <option value="<?= $escape((string) $code) ?>"<?= (string) $code === $currentStatus ? ' selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="small" data-quick-status-result role="status" aria-live="polite"></div>
                <?php if ($transfersReady && $itemType === 'G'): ?>
                    <div class="mt-1" data-quick-status-transfer<?= !$transfer && $currentStatus !== 'RTP_READY' ? ' hidden' : '' ?>>
                        <button type="button" class="btn btn-xs <?= $transfer ? 'btn-success' : 'btn-outline-info' ?> btn-transfer-graphics"
                            data-can-open="<?= $canOpenTransfer ? '1' : '0' ?>" data-item-id="<?= $itemId ?>"
                            data-order-id="<?= $orderId ?>" data-csrf="<?= $escape($_SESSION['orders_transfer_csrf']) ?>"<?= $transfer ? ' disabled' : '' ?>>
                            <?= $transfer ? 'Transferred' : 'Transfer' ?>
                        </button>
                        <small class="d-block text-muted graphics-transfer-state" role="status"><?= $transfer ? $escape(ucfirst($transfer['status'])) : '' ?></small>
                        <?php if ($transfer && $canOpenTransfer): ?>
                            <a href="index.php?page=product_transfers&amp;transfer=<?= (int) $transfer['id'] ?>" target="_blank" rel="noopener" class="small">Transfer D-base ↗</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach;
    $html = ob_get_clean();
    echo json_encode(['ok' => true, 'html' => $html, 'count' => count($items)], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    if (ob_get_level() > $bufferLevel) ob_end_clean();
    error_log('Order item status list: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to load item statuses.']);
}
