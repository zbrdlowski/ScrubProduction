<?php
declare(strict_types=1);

function ordersPriorityStatus(string $status): string
{
    return strtoupper(trim($status));
}

function ordersPriorityExcludedOrderStatuses(): array
{
    return ['READY_TO_SHIP', 'READY_TO_INVOICE', 'READY_FOR_LABEL', 'READY_FOR_INVOICE',
        'SHIPPED', 'DELIVERED', 'CANCELLED', 'PENDING'];
}

function ordersPriorityExcludedItemStatuses(): array
{
    return ['ON_THE_WAY', 'OUT_OF_STOCK_ORDERED', 'OUT_OF_STOCK_ORDERED_COMM',
        'PREORDER_ORDERED', 'ABO_ORDERED', 'BARTOS_PRODUCTION'];
}

function ordersPriorityHolidays(?string $path = null): array
{
    $sviatky = [];
    ob_start();
    try {
        require $path ?? dirname(__DIR__) . '/sviatky.php';
    } finally {
        ob_end_clean();
    }
    if (!$sviatky || !is_array($sviatky)) throw new RuntimeException('Missing holiday calendar in sviatky.php.');
    foreach ($sviatky as $holiday) {
        if (!is_string($holiday) || !preg_match('/^(\d{2})-(\d{2})$/', $holiday, $parts)
            || !checkdate((int) $parts[2], (int) $parts[1], 2000)) {
            throw new RuntimeException('Invalid holiday in sviatky.php; expected DD-MM.');
        }
    }
    return array_fill_keys($sviatky, true);
}

/** Treat stored DATETIME and NOW() as database wall time, independent of PHP timezone. */
function ordersPriorityDateTime(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    return $date && $date->format('Y-m-d H:i:s') === $value ? $date : null;
}

function ordersPriorityIsWorkday(DateTimeImmutable $day, array $holidays): bool
{
    return (int) $day->format('N') < 6 && !isset($holidays[$day->format('d-m')]);
}

function ordersPriorityAddWorkdays(DateTimeImmutable $date, int $days, array $holidays): DateTimeImmutable
{
    if ($days < 1) throw new InvalidArgumentException('Workday interval must be positive.');
    while ($days > 0) {
        $date = $date->modify('+1 day');
        if (ordersPriorityIsWorkday($date, $holidays)) $days--;
    }
    return $date;
}

/** Histories are newest first; re-saving the same value does not restart the clock. */
function ordersPriorityLastItemChange(array $history, string $status): ?string
{
    $observation = null;
    foreach ($history as $event) {
        $old = ordersPriorityStatus((string) ($event['old_status'] ?? ''));
        $new = ordersPriorityStatus((string) ($event['new_status'] ?? ''));
        $at = (string) ($event['changed_at'] ?? '');
        if ($new !== $status || !ordersPriorityDateTime($at)) return null;
        if ($old !== $new) return $at;
        // With no actual transition, the earliest matching observation proves
        // the item already had this status then. It cannot accelerate expiry.
        $observation = $at;
    }
    return $observation;
}

/** All remaining items must have a known clock; activity on ANY one resets the order. */
function ordersPriorityOrderClock(array $items, array $history, array $created = []): array
{
    $latest = null;
    $missing = [];
    $count = 0;
    foreach ($items as $item) {
        $status = ordersPriorityStatus((string) ($item['status'] ?? ''));
        if (!empty($item['deleted_at']) || $status === '' || in_array($status, ordersPriorityExcludedItemStatuses(), true)) continue;
        $count++;
        $id = (int) $item['id'];
        $events = $history[$id] ?? [];
        $at = ordersPriorityLastItemChange($events, $status);
        // A creation event is a baseline only when no status history exists.
        if (!$events && isset($created[$id])) {
            $payload = json_decode((string) $created[$id]['payload'], true);
            if (is_array($payload) && ordersPriorityStatus((string) ($payload['status'] ?? '')) === $status
                && ordersPriorityDateTime((string) $created[$id]['created_at'])) {
                $at = $created[$id]['created_at'];
            }
        }
        if ($at === null) $missing[] = $id;
        elseif ($latest === null || $at > $latest) $latest = $at;
    }
    return ['eligible_items' => $count, 'missing_item_ids' => $missing, 'last_item_change_at' => $latest];
}

function ordersPriorityPlan(array $order, array $clock, string $now, array $holidays): array
{
    $result = ['order_id' => (int) $order['id']];
    if ((int) ($order['status_override'] ?? 0) !== 0
        || in_array(ordersPriorityStatus((string) $order['status']), ordersPriorityExcludedOrderStatuses(), true)) {
        return $result + ['result' => 'excluded'];
    }
    $result += $clock;
    if (!$clock['eligible_items']) return $result + ['result' => 'no_items'];
    if ($clock['missing_item_ids'] || !$clock['last_item_change_at']) return $result + ['result' => 'missing_history'];
    $current = ordersPriorityDateTime($now);
    $changed = ordersPriorityDateTime($clock['last_item_change_at']);
    if (!$current || !$changed) throw new RuntimeException('Invalid database clock.');
    $due = ordersPriorityAddWorkdays($changed, 7, $holidays);
    $result['due_at'] = $due->format('Y-m-d H:i:s');
    if ($due > $current) return $result + ['result' => 'not_due'];
    $deadline = ordersPriorityAddWorkdays($current, 1, $holidays)->format('Y-m-d');
    $result['priority_date'] = $deadline;
    $priority = (int) ($order['priority'] ?? 0);
    $oldDate = (string) ($order['priority_date'] ?? '');
    if ($priority > 10 || ($priority === 10 && $oldDate !== '' && $oldDate <= $deadline)) {
        return $result + ['result' => 'preserved_priority'];
    }
    return $result + ['result' => 'due'];
}

function ordersPriorityLock(mysqli $conn, int $orderId): ?array
{
    $stmt = $conn->prepare('SELECT id, status, status_override, priority, priority_date FROM orders WHERE id = ? FOR UPDATE');
    if (!$stmt) throw new RuntimeException('Could not lock order priority.');
    $stmt->bind_param('i', $orderId);
    if (!$stmt->execute()) throw new RuntimeException('Could not read order priority.');
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $order;
}

function ordersPriorityWrite(mysqli $conn, array $order, int $priority, ?string $date, ?int $actorId, array $extra): void
{
    $id = (int) $order['id'];
    $stmt = $conn->prepare('UPDATE orders SET priority = ?, priority_date = ? WHERE id = ?');
    if (!$stmt) throw new RuntimeException('Could not prepare priority update.');
    $stmt->bind_param('isi', $priority, $date, $id);
    if (!$stmt->execute()) throw new RuntimeException('Could not save order priority.');
    $stmt->close();
    $labels = [0 => 'Normal', 10 => 'Deadline', 20 => 'Priority'];
    $old = (int) $order['priority'];
    $payload = json_encode($extra + [
        'old' => $old, 'new' => $priority, 'old_date' => $order['priority_date'], 'new_date' => $date,
        'old_label' => $labels[$old] ?? (string) $old, 'new_label' => $labels[$priority] ?? (string) $priority,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $note = ($extra['source'] ?? '') === 'inactivity_cron' ? 'Pushed by Ai: no item status change for 7 working days'
        : 'Priority changed: ' . ($labels[$old] ?? $old) . ' -> ' . ($labels[$priority] ?? $priority);
    $stmt = $conn->prepare("INSERT INTO order_activity (order_id, actor_employee_id, action, entity_type, entity_id, payload, note)
        VALUES (?, ?, 'priority_changed', 'order', ?, ?, ?)");
    if (!$stmt) throw new RuntimeException('Could not prepare priority history.');
    $stmt->bind_param('iiiss', $id, $actorId, $id, $payload, $note);
    if (!$stmt->execute()) throw new RuntimeException('Could not save priority history.');
    $stmt->close();
}

function ordersPrioritySaveManual(mysqli $conn, int $orderId, int $priority, ?string $date, int $actorId): void
{
    $conn->begin_transaction();
    try {
        $order = ordersPriorityLock($conn, $orderId);
        if (!$order) throw new RuntimeException('Order not found.');
        // Even saving the same priority explicitly hands control back to the user.
        ordersPriorityWrite($conn, $order, $priority, $date, $actorId, ['source' => 'manual']);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function ordersPriorityAutomateOrder(mysqli $conn, int $orderId, bool $apply, array $holidays): array
{
    $conn->begin_transaction();
    try {
        // Same lock order as update_item_status.php: parent before children.
        $order = ordersPriorityLock($conn, $orderId);
        if (!$order || (int) $order['status_override'] !== 0
            || in_array(ordersPriorityStatus($order['status']), ordersPriorityExcludedOrderStatuses(), true)) {
            $conn->commit();
            return ['order_id' => $orderId, 'result' => 'excluded'];
        }
        $stmt = $conn->prepare('SELECT id, status, deleted_at FROM order_items WHERE order_id = ? AND deleted_at IS NULL ORDER BY id FOR UPDATE');
        $stmt->bind_param('i', $orderId); $stmt->execute();
        $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        $stmt = $conn->prepare('SELECT h.order_item_id, h.old_status, h.new_status, h.changed_at
            FROM order_item_statuses h INNER JOIN order_items i ON i.id = h.order_item_id
            WHERE i.order_id = ? AND i.deleted_at IS NULL ORDER BY h.id DESC');
        $stmt->bind_param('i', $orderId); $stmt->execute();
        $history = [];
        foreach ($stmt->get_result() as $row) $history[(int) $row['order_item_id']][] = $row;
        $stmt->close();
        $stmt = $conn->prepare("SELECT entity_id, payload, created_at FROM order_activity
            WHERE order_id = ? AND action = 'item_added' AND entity_type = 'order_item' ORDER BY id DESC");
        $stmt->bind_param('i', $orderId); $stmt->execute();
        $created = [];
        foreach ($stmt->get_result() as $row) $created[(int) $row['entity_id']] = $row;
        $stmt->close();
        $clock = ordersPriorityOrderClock($items, $history, $created);
        $now = (string) $conn->query('SELECT NOW()')->fetch_row()[0];
        $result = ordersPriorityPlan($order, $clock, $now, $holidays);
        if ($result['result'] === 'due' && $apply) {
            ordersPriorityWrite($conn, $order, 10, $result['priority_date'], null, [
                'source' => 'inactivity_cron', 'working_days' => 7,
                'last_item_change_at' => $clock['last_item_change_at'], 'due_at' => $result['due_at'],
                'eligible_items' => $clock['eligible_items'],
            ]);
            $result['result'] = 'changed';
        }
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function ordersPriorityRunAutomation(mysqli $conn, bool $apply, array $holidays, callable $report): array
{
    $counts = array_fill_keys(['changed', 'due', 'not_due', 'preserved_priority', 'missing_history', 'no_items', 'excluded'], 0);
    $lastId = 0;
    $excluded = "'" . implode("','", ordersPriorityExcludedOrderStatuses()) . "'";
    do {
        $rows = $conn->query("SELECT id FROM orders WHERE id > {$lastId} AND COALESCE(status_override, 0) = 0
            AND UPPER(TRIM(status)) NOT IN ({$excluded}) ORDER BY id LIMIT 200")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            $lastId = (int) $row['id'];
            $result = ordersPriorityAutomateOrder($conn, $lastId, $apply, $holidays);
            $counts[$result['result']]++;
            $report($result);
        }
    } while (count($rows) === 200);
    return $counts;
}

/** Latest priority action identifies the origin of the CURRENT priority, including manual resets. */
function ordersPriorityAiMap(mysqli $conn, array $orders): array
{
    $byId = [];
    foreach ($orders as $order) if ((int) ($order['id'] ?? 0) > 0) $byId[(int) $order['id']] = $order;
    if (!$byId) return [];
    $ids = implode(',', array_keys($byId));
    $result = $conn->query("SELECT a.order_id, a.actor_employee_id, a.payload FROM order_activity a
        WHERE a.order_id IN ({$ids}) AND a.action = 'priority_changed'
          AND a.id = (SELECT MAX(last_action.id) FROM order_activity last_action
              WHERE last_action.order_id = a.order_id AND last_action.action = 'priority_changed')");
    $map = [];
    foreach ($result as $row) {
        $payload = json_decode((string) $row['payload'], true);
        $order = $byId[(int) $row['order_id']];
        if (is_array($payload) && ($payload['source'] ?? '') === 'inactivity_cron'
            && $row['actor_employee_id'] === null && (int) $order['priority'] === 10
            && (int) ($payload['new'] ?? 0) === 10
            && !empty($payload['new_date']) && $payload['new_date'] === $order['priority_date']) {
            $map[(int) $row['order_id']] = true;
        }
    }
    return $map;
}

function ordersPriorityAiIndicator(bool $pushed): string
{
    return $pushed ? '<span class="orders-ai-priority-warning" title="Pushed by Ai" aria-label="Pushed by Ai" tabindex="0">!</span>' : '';
}
