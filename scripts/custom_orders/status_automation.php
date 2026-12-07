<?php
declare(strict_types=1);

require_once __DIR__ . '/export_lock.php';

/** Use database wall-clock values; PHP's server timezone must not move deadlines. */
function customOrdersStatusDate(string $value): ?DateTimeImmutable
{
  $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
  return $date && $date->format('Y-m-d H:i:s') === $value ? $date : null;
}

function customOrdersStatusDeadline(string $changedAt, int $months): ?string
{
  $date = customOrdersStatusDate($changedAt);
  if (!$date || $months < 1) return null;
  // PHP's plain +1 month overflows Jan 31 into March. Clamp to February's end.
  $target = $date->setDate((int) $date->format('Y'), (int) $date->format('m'), 1)
    ->modify('+' . $months . ' months');
  $target = $target->setDate((int) $target->format('Y'), (int) $target->format('m'),
    min((int) $date->format('d'), (int) $target->format('t')));
  return $target->format('Y-m-d H:i:s');
}

/** Activities must be newest first. Only the order header, never item status, counts. */
function customOrdersLastStatusChange(iterable $activities, string $currentStatus): ?string
{
  foreach ($activities as $activity) {
    if (($activity['action'] ?? '') !== 'header_updated') continue;
    $payload = json_decode((string) ($activity['payload'] ?? ''), true);
    if (!is_array($payload)) return null; // Unknown history cannot establish a deadline.
    if (isset($payload['status']) && $payload['status'] !== $currentStatus) return null;
    if (array_key_exists('changes', $payload)) {
      if (!is_array($payload['changes'])) return null;
      foreach ($payload['changes'] as $change) {
        if (!is_array($change) || ($change['field'] ?? '') !== 'status') continue;
        if (!isset($change['from'], $change['to'])) return null;
        if ($change['from'] === $change['to']) continue;
        if ($change['to'] !== $currentStatus) return null;
        $at = (string) ($activity['created_at'] ?? '');
        return customOrdersStatusDate($at) ? $at : null;
      }
      continue; // Header edits / re-saving the same status do not restart the clock.
    }
    // Older versions logged only the status, without a field diff. The latest
    // observation is a conservative start (may delay, never accelerate expiry).
    if (($payload['status'] ?? '') === $currentStatus) {
      $at = (string) ($activity['created_at'] ?? '');
      return customOrdersStatusDate($at) ? $at : null;
    }
  }
  return null;
}

function customOrdersLockStatusOrder(mysqli $conn, int $orderId): ?array
{
  $stmt = $conn->prepare('SELECT * FROM custom_orders WHERE id = ? FOR UPDATE');
  if (!$stmt) throw new RuntimeException('Could not lock custom order.');
  $stmt->bind_param('i', $orderId);
  if (!$stmt->execute()) throw new RuntimeException('Could not read custom order.');
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();
  return $row;
}

function customOrdersStatusHistory(mysqli $conn, int $orderId): Generator
{
  $stmt = $conn->prepare("SELECT action, payload, created_at FROM custom_order_activity
    WHERE custom_order_id = ? AND action = 'header_updated' ORDER BY created_at DESC, id DESC");
  if (!$stmt) throw new RuntimeException('Could not read status history.');
  try {
    $stmt->bind_param('i', $orderId);
    if (!$stmt->execute()) throw new RuntimeException('Could not read status history.');
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) yield $row;
  } finally {
    $stmt->close();
  }
}

/** One transaction per order: concurrent cron/manual changes recheck the locked row. */
function customOrdersAutomateStatus(mysqli $conn, int $orderId, bool $apply): array
{
  $rules = ['DRAFT_SENT' => [1, 'CONTACT_CUSTOMER'], 'CUSTOMER_CONTACTED' => [2, 'DEAD']];
  $conn->begin_transaction();
  try {
    $order = customOrdersLockStatusOrder($conn, $orderId);
    $status = (string) ($order['status'] ?? '');
    if (!$order || !isset($rules[$status]) || customOrdersIsExported($order)) {
      $conn->commit();
      return ['id' => $orderId, 'result' => 'ineligible'];
    }
    [$months, $target] = $rules[$status];
    $changedAt = customOrdersLastStatusChange(customOrdersStatusHistory($conn, $orderId), $status);
    $result = ['id' => $orderId, 'from' => $status, 'to' => $target, 'changed_at' => $changedAt];
    if ($changedAt === null) {
      $conn->commit();
      return $result + ['result' => 'missing_history'];
    }
    $dueAt = customOrdersStatusDeadline($changedAt, $months);
    $now = (string) $conn->query('SELECT NOW()')->fetch_row()[0];
    $result['due_at'] = $dueAt;
    if ($dueAt > $now) {
      $conn->commit();
      return $result + ['result' => 'not_due'];
    }
    if (!$apply) {
      $conn->commit();
      return $result + ['result' => 'due'];
    }
    $update = $conn->prepare('UPDATE custom_orders SET status = ?, updated_by = NULL, updated_at = ? WHERE id = ?');
    if (!$update) throw new RuntimeException('Could not prepare automatic status update.');
    $update->bind_param('ssi', $target, $now, $orderId);
    if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('Could not update custom order.');
    $update->close();
    $payload = json_encode([
      'source' => 'status_automation', 'status' => $target,
      'previous_status_changed_at' => $changedAt, 'due_at' => $dueAt, 'calendar_months' => $months,
      'changes' => [['field' => 'status', 'label' => 'Status', 'from' => $status, 'to' => $target]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $note = 'Automatic status change after ' . $months . ' calendar month(s)';
    $audit = $conn->prepare("INSERT INTO custom_order_activity
      (custom_order_id, actor_employee_id, action, payload, note, created_at)
      VALUES (?, NULL, 'header_updated', ?, ?, ?)");
    if (!$audit) throw new RuntimeException('Could not prepare automatic status history.');
    $audit->bind_param('isss', $orderId, $payload, $note, $now);
    if (!$audit->execute()) throw new RuntimeException('Could not record automatic status history.');
    $audit->close();
    $conn->commit();
    return $result + ['result' => 'changed'];
  } catch (Throwable $e) {
    $conn->rollback();
    throw $e;
  }
}

function customOrdersRunStatusAutomation(mysqli $conn, bool $apply, callable $report): array
{
  $counts = ['changed' => 0, 'due' => 0, 'not_due' => 0, 'missing_history' => 0, 'ineligible' => 0];
  $lastId = 0;
  do {
    $rows = $conn->query("SELECT id FROM custom_orders
      WHERE id > {$lastId} AND status IN ('DRAFT_SENT', 'CUSTOMER_CONTACTED')
        AND COALESCE(production_order_id, 0) <= 0 AND exported_at IS NULL
      ORDER BY id LIMIT 250")->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $row) {
      $lastId = (int) $row['id'];
      $result = customOrdersAutomateStatus($conn, $lastId, $apply);
      $counts[$result['result']]++;
      $report($result);
    }
  } while (count($rows) === 250);
  return $counts;
}
