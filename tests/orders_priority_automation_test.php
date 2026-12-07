<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/orders_priority_automation.php';

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) throw new RuntimeException($message);
};
$holidays = ordersPriorityHolidays(getenv('ORDERS_PRIORITY_TEST_CALENDAR') ?: null);
foreach ([
    ['2026-11-26 10:15:00', 7, '2026-12-07 10:15:00'],
    ['2026-09-14 10:15:00', 7, '2026-09-24 10:15:00'],
    ['2026-12-18 10:15:00', 7, '2026-12-31 10:15:00'],
    ['2026-12-23 10:15:00', 7, '2027-01-07 10:15:00'],
    ['2026-12-04 10:15:00', 1, '2026-12-07 10:15:00'],
    ['2026-12-05 10:15:00', 1, '2026-12-07 10:15:00'],
    ['2026-12-23 10:15:00', 1, '2026-12-28 10:15:00'],
    ['2026-12-31 10:15:00', 1, '2027-01-04 10:15:00'],
    ['2026-09-14 10:15:00', 1, '2026-09-16 10:15:00'],
] as [$start, $days, $expected]) {
    $assert(ordersPriorityAddWorkdays(ordersPriorityDateTime($start), $days, $holidays)->format('Y-m-d H:i:s') === $expected,
        'Business calendar: ' . $start);
}
$assert(ordersPriorityDateTime('2026-02-30 00:00:00') === null, 'Reject invalid dates');
$event = static function (string $old, string $new, string $at): array {
    return ['old_status' => $old, 'new_status' => $new, 'changed_at' => $at];
};
$oldEvent = $event('NEW', 'IN_PROGRESS', '2026-11-26 10:00:00');
$same = $event('IN_PROGRESS', 'IN_PROGRESS', '2026-12-06 10:00:00');
$assert(ordersPriorityLastItemChange([$same, $oldEvent], 'IN_PROGRESS') === $oldEvent['changed_at'], 'No-op save must not restart clock');
$assert(ordersPriorityLastItemChange([$same, $event('IN_PROGRESS', 'IN_PROGRESS', '2026-11-26 10:00:00')], 'IN_PROGRESS') === $oldEvent['changed_at'], 'Use earliest proven observation without transitions');
$assert(ordersPriorityLastItemChange([$oldEvent], 'NEW') === null, 'History must match current status');
$assert(ordersPriorityLastItemChange([$event('READY', 'IN_PROGRESS', '2026-12-06 10:00:00'), $oldEvent], 'IN_PROGRESS') === '2026-12-06 10:00:00', 'Return to same status starts new clock');
$items = [['id' => 1, 'status' => 'IN_PROGRESS'], ['id' => 2, 'status' => 'PRINTING']];
$history = [1 => [$oldEvent], 2 => [$event('NEW', 'PRINTING', '2026-12-01 10:00:00')]];
$clock = ordersPriorityOrderClock($items, $history);
$assert($clock['last_item_change_at'] === '2026-12-01 10:00:00', 'Most recent of ALL eligible items resets order');
$order = ['id' => 1, 'status' => 'IN_PROGRESS', 'status_override' => 0, 'priority' => 0, 'priority_date' => null];
$assert(ordersPriorityPlan($order, $clock, '2026-12-07 10:00:00', $holidays)['result'] === 'not_due', 'One stale item is insufficient');
foreach (ordersPriorityExcludedItemStatuses() as $excluded) {
    $items[1]['status'] = $excluded;
    $clock = ordersPriorityOrderClock($items, $history);
    $assert($clock['eligible_items'] === 1 && $clock['last_item_change_at'] === '2026-11-26 10:00:00', 'Exclude item status ' . $excluded);
}
$items[1]['status'] = 'PRINTING'; $items[1]['deleted_at'] = '2026-12-01 11:00:00';
$assert(ordersPriorityOrderClock($items, $history)['eligible_items'] === 1, 'Deleted items are ignored');
$clock = ordersPriorityOrderClock([$items[0]], $history);
$assert(ordersPriorityPlan($order, $clock, '2026-12-07 09:59:59', $holidays)['result'] === 'not_due', 'Do not expire a second early');
$plan = ordersPriorityPlan($order, $clock, '2026-12-07 10:00:00', $holidays);
$assert($plan['result'] === 'due' && $plan['priority_date'] === '2026-12-08', 'Seven full working days, next working day deadline');
foreach (ordersPriorityExcludedOrderStatuses() as $status) {
    $assert(ordersPriorityPlan(array_replace($order, ['status' => $status]), $clock, '2026-12-07 10:00:00', $holidays)['result'] === 'excluded', 'Exclude order status ' . $status);
}
$assert(ordersPriorityPlan(array_replace($order, ['status_override' => 1]), $clock, '2026-12-07 10:00:00', $holidays)['result'] === 'excluded', 'Manual overall override');
foreach ([[20, null], [20, '2027-01-01'], [10, '2026-12-01'], [10, '2026-12-08']] as [$priority, $date]) {
    $assert(ordersPriorityPlan(array_replace($order, ['priority' => $priority, 'priority_date' => $date]), $clock, '2026-12-07 10:00:00', $holidays)['result'] === 'preserved_priority', 'Protect higher priority and earlier/equal deadline');
}
$assert(ordersPriorityPlan(array_replace($order, ['priority' => 10, 'priority_date' => '2026-12-20']), $clock, '2026-12-07 10:00:00', $holidays)['result'] === 'due', 'Bring a later Deadline forward');
$unknown = ordersPriorityOrderClock([['id' => 1, 'status' => 'IN_PROGRESS'], ['id' => 2, 'status' => 'NEW']], [1 => [$oldEvent]]);
$assert(ordersPriorityPlan($order, $unknown, '2026-12-07 10:00:00', $holidays)['result'] === 'missing_history', 'One unknown item prevents premature escalation');
$created = [2 => ['payload' => '{"status":"NEW"}', 'created_at' => '2026-12-01 10:00:00']];
$assert(ordersPriorityOrderClock([['id' => 2, 'status' => 'NEW']], [], $created)['last_item_change_at'] === '2026-12-01 10:00:00', 'Matching item creation establishes initial status');
$assert(ordersPriorityOrderClock([['id' => 2, 'status' => 'READY']], [], $created)['missing_item_ids'] === [2], 'Creation status mismatch is unknown');
$assert(ordersPriorityAiIndicator(false) === '' && strpos(ordersPriorityAiIndicator(true), 'title="Pushed by Ai"') !== false, 'Exact indicator tooltip, no false badge');

$page = file_get_contents(dirname(__DIR__) . '/includes/orders.php');
$assert(strpos($page, "(\$isSuperAdmin ? 14 : 13) + (\$isPendingContactView ? 1 : 0)") !== false, 'Update detail/group colspans for all views');
$assert((bool) preg_match('/<th class="text-center">Status<\/th>\s*<th class="orders-ai-priority-column"/', $page), 'Indicator column follows overall status');

if (!in_array('--database', $argv, true)) {
    echo "orders_priority_automation: {$checks} unit checks passed\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(getenv('ORDER_PRIORITY_TEST_HOST') ?: '127.0.0.1', getenv('ORDER_PRIORITY_TEST_USER') ?: 'root',
    getenv('ORDER_PRIORITY_TEST_PASSWORD') ?: '', getenv('ORDER_PRIORITY_TEST_DATABASE') ?: 'mysql',
    (int) (getenv('ORDER_PRIORITY_TEST_PORT') ?: 13317));
$conn->set_charset('utf8mb4');
$conn->query("SET time_zone = '+00:00'");
$setTime = static function (string $date) use ($conn): void {
    $conn->query('SET timestamp = ' . ordersPriorityDateTime($date)->getTimestamp());
};
$setTime('2026-12-07 10:00:00');
// Every mutation below targets connection-local temporary tables only.
$conn->query("CREATE TEMPORARY TABLE orders (id BIGINT PRIMARY KEY, status VARCHAR(32), status_override TINYINT DEFAULT 0,
    priority INT DEFAULT 0, priority_date DATE NULL, note TEXT) ENGINE=InnoDB");
$conn->query("CREATE TEMPORARY TABLE order_items (id BIGINT PRIMARY KEY, order_id BIGINT, status VARCHAR(50),
    updated_at DATETIME, deleted_at DATETIME NULL, KEY (order_id)) ENGINE=InnoDB");
$conn->query("CREATE TEMPORARY TABLE order_item_statuses (id INT AUTO_INCREMENT PRIMARY KEY, order_item_id BIGINT,
    old_status VARCHAR(50), new_status VARCHAR(50), changed_at DATETIME, KEY (order_item_id)) ENGINE=InnoDB");
$conn->query("CREATE TEMPORARY TABLE order_activity (id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT, actor_employee_id INT NULL,
    action VARCHAR(64), entity_type VARCHAR(64), entity_id BIGINT, payload LONGTEXT CHECK (JSON_VALID(payload)),
    note VARCHAR(255), created_at DATETIME DEFAULT CURRENT_TIMESTAMP, KEY (order_id)) ENGINE=InnoDB");
$addOrder = static function (int $id, string $status = 'IN_PROGRESS', int $override = 0, int $priority = 0, ?string $date = null) use ($conn): void {
    $stmt = $conn->prepare("INSERT INTO orders (id,status,status_override,priority,priority_date,note) VALUES (?,?,?,?,?,'Keep this note')");
    $stmt->bind_param('isiis', $id, $status, $override, $priority, $date); $stmt->execute(); $stmt->close();
};
$addItem = static function (int $id, int $orderId, string $status = 'IN_PROGRESS', ?string $at = '2026-11-26 10:00:00') use ($conn): void {
    $stmt = $conn->prepare("INSERT INTO order_items (id,order_id,status,updated_at) VALUES (?,?,?,'2099-01-01 10:00:00')");
    $stmt->bind_param('iis', $id, $orderId, $status); $stmt->execute(); $stmt->close();
    if ($at !== null) {
        $stmt = $conn->prepare("INSERT INTO order_item_statuses (order_item_id,old_status,new_status,changed_at) VALUES (?,'NEW',?,?)");
        $stmt->bind_param('iss', $id, $status, $at); $stmt->execute(); $stmt->close();
    }
};
for ($id = 1; $id <= 12; $id++) {
    $addOrder($id, $id === 4 ? 'READY_TO_SHIP' : ($id === 5 ? 'READY_TO_INVOICE' : 'IN_PROGRESS'), $id === 3 ? 1 : 0,
        $id === 8 ? 20 : (in_array($id, [9, 10], true) ? 10 : 0), $id === 9 ? '2026-12-01' : ($id === 10 ? '2026-12-20' : null));
    $addItem($id * 10, $id, $id === 6 ? 'ON_THE_WAY' : 'IN_PROGRESS', $id === 7 ? null : '2026-11-26 10:00:00');
}
$addItem(21, 2, 'PRINTING', '2026-12-01 10:00:00');
$addItem(121, 12, 'ON_THE_WAY', '2026-12-06 10:00:00');
$conn->query("INSERT INTO order_item_statuses (order_item_id, old_status, new_status, changed_at)
    VALUES (10, 'IN_PROGRESS', 'IN_PROGRESS', '2026-12-06 10:00:00')");
$conn->query("UPDATE order_items SET deleted_at = '2026-12-01 10:00:00' WHERE order_id = 11");
$snapshot = static function (string $table) use ($conn): array {
    return $conn->query("SELECT * FROM `$table` ORDER BY id")->fetch_all(MYSQLI_ASSOC);
};
$before = $snapshot('orders'); $itemsBefore = $snapshot('order_items'); $historyBefore = $snapshot('order_item_statuses');
$report = static function (array $row): void {};
$preview = ordersPriorityRunAutomation($conn, false, $holidays, $report);
$assert($preview['due'] === 3 && $preview['not_due'] === 1 && $preview['missing_history'] === 1 && $preview['preserved_priority'] === 2, 'Preview all eligibility and exclusions');
$assert($snapshot('orders') === $before && $snapshot('order_activity') === [], 'Preview must not mutate');
$assert(ordersPriorityRunAutomation($conn, true, $holidays, $report)['changed'] === 3, 'Apply eligible priorities');
$after = $snapshot('orders'); $audit = $snapshot('order_activity');
foreach ($after as $i => $row) {
    $old = $before[$i];
    if (in_array((int) $row['id'], [1, 10, 12], true)) {
        $assert((int) $row['priority'] === 10 && $row['priority_date'] === '2026-12-08', 'Correct Deadline');
        unset($row['priority'], $row['priority_date'], $old['priority'], $old['priority_date']);
    }
    $assert($row === $old, 'Preserve every other field and excluded order');
}
$assert($snapshot('order_items') === $itemsBefore && $snapshot('order_item_statuses') === $historyBefore, 'Never change item statuses or their histories');
$assert(count($audit) === 3, 'Exactly one audit per automatic push');
foreach ($audit as $entry) {
    $payload = json_decode($entry['payload'], true);
    $assert($entry['actor_employee_id'] === null && $payload['source'] === 'inactivity_cron' && $payload['new_date'] === '2026-12-08', 'Record system origin and deadline');
    $assert($payload['last_item_change_at'] === '2026-11-26 10:00:00' && $payload['working_days'] === 7, 'Record eligibility evidence');
}
$assert(array_keys(ordersPriorityAiMap($conn, $after)) === [1, 10, 12], 'Only actually pushed priorities receive AI indicator');
ordersPriorityRunAutomation($conn, true, $holidays, $report);
$assert($snapshot('orders') === $after && $snapshot('order_activity') === $audit, 'Repeated cron must not duplicate changes');
$setTime('2026-12-09 10:00:00');
$assert(ordersPriorityAutomateOrder($conn, 1, true, $holidays)['result'] === 'preserved_priority', 'Do not slide deadline forward next day');
$assert($snapshot('orders') === $after, 'Original deadline remains fixed');

// Manual save clears the provenance marker, including an explicit same-value save.
ordersPrioritySaveManual($conn, 1, 10, '2026-12-08', 7);
$assert(!isset(ordersPriorityAiMap($conn, $snapshot('orders'))[1]), 'Manual save removes AI marker');
$assert(isset(ordersPriorityAiMap($conn, $snapshot('orders'))[10]), 'Unrelated AI marker remains');
$conn->query("UPDATE orders SET priority_date = '2026-12-07' WHERE id = 10");
$assert(!isset(ordersPriorityAiMap($conn, $snapshot('orders'))[10]), 'Do not label a different current deadline as automatic');

// Recheck after a preview, as worker status updates/manual priority can occur meanwhile.
$setTime('2026-12-11 10:00:00');
$assert(ordersPriorityAutomateOrder($conn, 2, false, $holidays)['result'] === 'due', 'Second item eventually expires');
ordersPrioritySaveManual($conn, 2, 20, '2026-12-30', 7);
$assert(ordersPriorityAutomateOrder($conn, 2, true, $holidays)['result'] === 'preserved_priority', 'Recheck manual priority after preview');
ordersPrioritySaveManual($conn, 2, 0, null, 7);
$conn->query("UPDATE order_items SET status = 'READY' WHERE id = 21");
$conn->query("INSERT INTO order_item_statuses (order_item_id, old_status, new_status, changed_at) VALUES (21,'PRINTING','READY','2026-12-11 09:00:00')");
$assert(ordersPriorityAutomateOrder($conn, 2, true, $holidays)['result'] === 'not_due', 'Recheck item activity after preview');
$conn->query('UPDATE orders SET status_override = 1 WHERE id = 2');
$assert(ordersPriorityAutomateOrder($conn, 2, true, $holidays)['result'] === 'excluded', 'Recheck overall override under lock');

// Audit failure must roll back both automatic and manual updates.
$addOrder(30); $addItem(300, 30);
$conn->query('ALTER TABLE order_activity ADD CONSTRAINT test_reject_30 CHECK (order_id <> 30)');
$failureBefore = $snapshot('orders'); $auditBefore = $snapshot('order_activity');
$failed = false;
try { ordersPriorityAutomateOrder($conn, 30, true, $holidays); } catch (mysqli_sql_exception $e) { $failed = true; }
$assert($failed && $snapshot('orders') === $failureBefore && $snapshot('order_activity') === $auditBefore, 'Automatic audit failure rolls back priority');
$failed = false;
try { ordersPrioritySaveManual($conn, 30, 20, '2026-12-14', 7); } catch (mysqli_sql_exception $e) { $failed = true; }
$assert($failed && $snapshot('orders') === $failureBefore, 'Manual audit failure rolls back priority');

// Multiple pages, missing-history creation baseline, and SQL/JSON integration.
foreach (['order_activity', 'order_item_statuses', 'order_items', 'orders'] as $table) $conn->query("DELETE FROM `$table`");
for ($id = 100; $id <= 300; $id++) { $addOrder($id); $addItem($id * 10, $id); }
$assert(ordersPriorityRunAutomation($conn, true, $holidays, $report)['changed'] === 201, 'Process every candidate page');
$assert(ordersPriorityRunAutomation($conn, true, $holidays, $report)['changed'] === 0, 'Paged rerun is idempotent');
$addOrder(400); $addItem(4000, 400, 'NEW', null);
$conn->query("INSERT INTO order_activity (order_id,action,entity_type,entity_id,payload,created_at)
    VALUES (400,'item_added','order_item',4000,'{\"status\":\"NEW\"}','2026-11-26 10:00:00')");
$assert(ordersPriorityAutomateOrder($conn, 400, true, $holidays)['result'] === 'changed', 'Use matching audited initial status without a later transition');
echo "orders_priority_automation: {$checks} checks passed, including database integration\n";
