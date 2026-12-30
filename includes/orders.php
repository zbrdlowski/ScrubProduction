<?php
declare(strict_types=1);
/** @var mysqli $conn */
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/render_assigned_users.php';
require_once __DIR__ . '/orders_status_helpers.php';
require_once __DIR__ . '/orders_workflow_helpers.php';
require_once __DIR__ . '/orders_customs_helpers.php';
require_once __DIR__ . '/orders_multishipping_helpers.php';
require_once __DIR__ . '/orders_product_filters.php';
require_once __DIR__ . '/orders_pending_contact_helpers.php';
require_once __DIR__ . '/orders_priority_automation.php';
require_once __DIR__ . '/orders_quick_item_status.php';
require_once __DIR__ . '/shipping_methods.php';

if (!isset($conn) || !$conn instanceof mysqli) {
  echo '<div class="alert alert-danger">Database connection error.</div>';
  return;
}

function countryFlag($code)
{
  $code = strtoupper($code);
  if (strlen($code) !== 2)
    return '🏳️';

  return mb_convert_encoding(
    '&#' . (127397 + ord($code[0])) . ';&#' . (127397 + ord($code[1])) . ';',
    'UTF-8',
    'HTML-ENTITIES'
  );
}
function normalizeTypesOrder(string $types): string
{
  $weights = [
    'G' => 1,
    'F' => 2,
    'P' => 3,
    'S' => 4
  ];

  $typesArr = str_split(strtoupper($types));

  usort($typesArr, function ($a, $b) use ($weights) {
    $wa = $weights[$a] ?? 99;
    $wb = $weights[$b] ?? 99;
    return $wa <=> $wb;
  });

  return implode('', $typesArr);
}

function ordersWorkflowPeopleFromRow(array $row): array
{
  $people = [];

  $addPerson = static function (int $employeeId, string $firstName, string $lastName, string $photo, string $role) use (&$people): void {
    if ($employeeId <= 0) {
      return;
    }

    if (!isset($people[$employeeId])) {
      $fullName = trim($firstName . ' ' . $lastName);
      $people[$employeeId] = [
        'id' => $employeeId,
        'name' => $fullName !== '' ? $fullName : ('Employee #' . $employeeId),
        'photo' => trim($photo),
        'roles' => [],
      ];
    }

    $people[$employeeId]['roles'][$role] = true;
  };

  // Custom-order owner is shown only for an order that is actually linked back
  // to custom_orders through production_order_id.
  $addPerson(
    (int) ($row['custom_owner_id'] ?? 0),
    (string) ($row['custom_owner_firstname'] ?? ''),
    (string) ($row['custom_owner_lastname'] ?? ''),
    (string) ($row['custom_owner_photo'] ?? ''),
    'owner'
  );

  if (
    (int) ($row['status_override'] ?? 0) === 1
    && trim((string) ($row['status_override_note'] ?? '')) === 'Manual status change'
  ) {
    $addPerson(
      (int) ($row['status_override_by'] ?? 0),
      (string) ($row['status_override_firstname'] ?? ''),
      (string) ($row['status_override_lastname'] ?? ''),
      (string) ($row['status_override_photo'] ?? ''),
      'override'
    );
  }

  return array_values($people);
}

function ordersRenderWorkflowPeople(array $row): string
{
  $people = ordersWorkflowPeopleFromRow($row);
  if (!$people) {
    return '';
  }

  $html = '<div class="order-workflow-people">';
  foreach ($people as $person) {
    $roles = array_keys($person['roles'] ?? []);
    $roleLabels = [];
    if (in_array('owner', $roles, true)) {
      $roleLabels[] = 'Custom order owner';
    }
    if (in_array('override', $roles, true)) {
      $roleLabels[] = 'Manual workflow override';
    }

    $name = (string) ($person['name'] ?? 'Employee');
    $title = $name . ($roleLabels ? ' · ' . implode(' · ', $roleLabels) : '');
    $class = 'order-workflow-person';
    foreach ($roles as $role) {
      $class .= ' is-' . $role;
    }

    $photo = trim((string) ($person['photo'] ?? ''));
    if ($photo !== '') {
      $html .= '<img src="images/' . htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') . '"'
        . ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"'
        . ' alt="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"'
        . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">';
      continue;
    }

    $initials = '';
    foreach (preg_split('/\\s+/u', trim($name)) ?: [] as $namePart) {
      if ($namePart !== '') {
        $initials .= mb_strtoupper(mb_substr($namePart, 0, 1));
      }
      if (mb_strlen($initials) >= 2) {
        break;
      }
    }
    $html .= '<span class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"'
      . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
      . htmlspecialchars($initials !== '' ? $initials : '?', ENT_QUOTES, 'UTF-8')
      . '</span>';
  }
  return $html . '</div>';
}

function ordersFollowupTypeLabel(string $type): string
{
  $type = strtoupper(trim($type));
  $map = [
    'REPEAT' => 'Repeat Order',
    'WARRANTY' => 'Warranty Claim',
    'CRASH' => 'Crash Replacement',
    'SPLIT' => 'Order Split',
  ];

  return $map[$type] ?? $type;
}

function ordersExternalOrderDisplay(string $externalOrderId, ?string $sourceMetaJson = null): string
{
  $externalOrderId = trim($externalOrderId);
  if ($externalOrderId === '') {
    return '';
  }

  $sourceMeta = json_decode((string) $sourceMetaJson, true);
  if (is_array($sourceMeta) && !empty($sourceMeta['_followup']) && is_array($sourceMeta['_followup'])) {
    $followup = $sourceMeta['_followup'];
    $label = ordersFollowupTypeLabel((string) ($followup['type'] ?? ''));
    $parentOrderNumber = trim((string) ($followup['parent_order_number'] ?? ''));
    if ($parentOrderNumber !== '') {
      return $label . ' from ' . $parentOrderNumber;
    }

    $parentOrderId = (int) ($followup['parent_order_id'] ?? 0);
    if ($parentOrderId > 0) {
      return $label . ' from order #' . $parentOrderId;
    }

    return $label;
  }

  if (preg_match('/^FOLLOWUP:(\d+):([A-Z_]+):\d+$/i', $externalOrderId, $m)) {
    $label = ordersFollowupTypeLabel((string) $m[2]);
    return $label . ' from order #' . (int) $m[1];
  }

  return $externalOrderId;
}

// Statusy, pri ktorych sa ma v stlpci Detail namiesto assign/take tlacidiel
// zobrazit datum zmeny statusu. Pre dalsie statusy neskor staci doplnit mapu.
$statusDateDetailRules = [
  'SHIPPED' => [
    'label' => 'Shipped',
    'empty' => 'Shipped date not found',
  ],
  'DELIVERED' => [
    'label' => 'Delivered',
    'empty' => 'Delivered date not found',
  ],
  // 'READY_TO_SHIP' => ['label' => 'Ready to Ship', 'empty' => 'Ready to Ship date not found'],
];

function ordersGetTableColumns(mysqli $conn, string $table): array
{
  $cols = [];
  $sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?";
  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return $cols;
  }
  $stmt->bind_param('s', $table);
  $stmt->execute();
  $res = $stmt->get_result();
  while ($row = $res->fetch_assoc()) {
    $cols[] = (string) $row['COLUMN_NAME'];
  }
  $stmt->close();
  return $cols;
}

function ordersFirstExistingColumn(array $columns, array $candidates): string
{
  foreach ($candidates as $candidate) {
    if (in_array($candidate, $columns, true)) {
      return $candidate;
    }
  }
  return '';
}

function ordersStatusDateColumnCandidates(string $status): array
{
  $base = strtolower($status);
  $base = preg_replace('/[^a-z0-9]+/', '_', $base) ?: $base;
  return [
    $base . '_at',
    $base . '_date',
    $base . '_on',
    $base . '_status_at',
    $base . '_status_date',
  ];
}

function ordersNormalizeDateFilter(?string $value): string
{
  $value = trim((string) $value);
  if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
    return '';
  }

  $dt = DateTime::createFromFormat('!Y-m-d', $value);
  if (!$dt || $dt->format('Y-m-d') !== $value) {
    return '';
  }

  return $value;
}

function ordersBuildStatusDateFilter(mysqli $conn, string $status, string $from, string $to): array
{
  $status = strtoupper(trim($status));
  if ($status === '' || ($from === '' && $to === '')) {
    return ['', '', []];
  }

  $clauses = [];
  $types = '';
  $params = [];

  $appendClause = static function (string $sql, string $localTypes = '', array $localParams = []) use (&$clauses, &$types, &$params): void {
    $clauses[] = $sql;
    $types .= $localTypes;
    array_push($params, ...$localParams);
  };

  $dateRangeSql = static function (string $columnSql) use ($from, $to): array {
    $parts = [];
    $localTypes = '';
    $localParams = [];

    if ($from !== '') {
      $parts[] = "DATE($columnSql) >= ?";
      $localTypes .= 's';
      $localParams[] = $from;
    }

    if ($to !== '') {
      $parts[] = "DATE($columnSql) <= ?";
      $localTypes .= 's';
      $localParams[] = $to;
    }

    return [implode(' AND ', $parts), $localTypes, $localParams];
  };

  $orderCols = ordersGetTableColumns($conn, 'orders');
  $directCol = ordersFirstExistingColumn($orderCols, ordersStatusDateColumnCandidates($status));
  if ($directCol !== '') {
    [$rangeSql, $rangeTypes, $rangeParams] = $dateRangeSql("o.`$directCol`");
    $appendClause("(o.`$directCol` IS NOT NULL AND $rangeSql)", $rangeTypes, $rangeParams);
  }

  $historyCols = ordersGetTableColumns($conn, 'order_status_history');
  if (
    in_array('order_id', $historyCols, true)
    && in_array('new_status', $historyCols, true)
    && in_array('changed_at', $historyCols, true)
  ) {
    [$rangeSql, $rangeTypes, $rangeParams] = $dateRangeSql('osh.`changed_at`');
    $appendClause(
      "EXISTS (
        SELECT 1
        FROM order_status_history osh
        WHERE osh.order_id = o.id
          AND UPPER(TRIM(COALESCE(osh.`new_status`, ''))) = ?
          AND $rangeSql
      )",
      's' . $rangeTypes,
      array_merge([$status], $rangeParams)
    );
  }

  $activityCols = ordersGetTableColumns($conn, 'order_activity');
  if ($activityCols && in_array('order_id', $activityCols, true)) {
    $dateCol = ordersFirstExistingColumn($activityCols, ['created_at', 'activity_at', 'logged_at', 'changed_at', 'event_at', 'updated_at']);
    $newValueCol = ordersFirstExistingColumn($activityCols, ['new_value', 'new_status', 'status_to', 'to_status', 'value_after', 'after_value', 'status']);
    $fieldCol = ordersFirstExistingColumn($activityCols, ['field_name', 'field', 'changed_field', 'column_name']);
    $actionCol = ordersFirstExistingColumn($activityCols, ['action', 'event', 'type', 'activity_type']);

    if ($dateCol !== '' && $newValueCol !== '') {
      $extra = '';
      if ($fieldCol !== '') {
        $extra = " AND (LOWER(TRIM(COALESCE(oaf.`$fieldCol`, ''))) IN ('status','order_status') OR oaf.`$fieldCol` IS NULL OR oaf.`$fieldCol` = '')";
      }
      [$rangeSql, $rangeTypes, $rangeParams] = $dateRangeSql("oaf.`$dateCol`");
      $appendClause(
        "EXISTS (
          SELECT 1
          FROM order_activity oaf
          WHERE oaf.order_id = o.id
            AND UPPER(TRIM(COALESCE(oaf.`$newValueCol`, ''))) = ?
            $extra
            AND $rangeSql
        )",
        's' . $rangeTypes,
        array_merge([$status], $rangeParams)
      );
    }

    if ($dateCol !== '' && $actionCol !== '') {
      [$rangeSql, $rangeTypes, $rangeParams] = $dateRangeSql("oaa.`$dateCol`");
      $appendClause(
        "EXISTS (
          SELECT 1
          FROM order_activity oaa
          WHERE oaa.order_id = o.id
            AND UPPER(COALESCE(oaa.`$actionCol`, '')) LIKE ?
            AND $rangeSql
        )",
        's' . $rangeTypes,
        array_merge(['%' . $status . '%'], $rangeParams)
      );
    }
  }

  if (!$clauses) {
    return ['0=1', '', []];
  }

  return ['(' . implode(' OR ', $clauses) . ')', $types, $params];
}

function ordersFetchStatusEventDates(mysqli $conn, array $orderIds, array $statuses): array
{
  $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), fn($v) => $v > 0)));
  $statuses = array_values(array_unique(array_filter(array_map(fn($v) => strtoupper(trim((string) $v)), $statuses))));

  if (!$orderIds || !$statuses) {
    return [];
  }

  $out = [];
  foreach ($orderIds as $oid) {
    $out[$oid] = [];
  }

  // 1) Ak niekedy pribudnu priame stlpce v orders (napr. shipped_at), pouziju sa prednostne.
  $orderCols = ordersGetTableColumns($conn, 'orders');
  foreach ($statuses as $status) {
    $directCol = ordersFirstExistingColumn($orderCols, ordersStatusDateColumnCandidates($status));
    if ($directCol === '') {
      continue;
    }

    $idPh = implode(',', array_fill(0, count($orderIds), '?'));
    $sql = "SELECT id, `$directCol` AS status_date FROM orders WHERE id IN ($idPh) AND `$directCol` IS NOT NULL";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
      continue;
    }
    $types = str_repeat('i', count($orderIds));
    $stmt->bind_param($types, ...$orderIds);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
      $oid = (int) $row['id'];
      if (!empty($row['status_date'])) {
        $out[$oid][$status] = (string) $row['status_date'];
      }
    }
    $stmt->close();
  }

  // 2) Preferovany zdroj: samostatna historia zmien statusov.
  // Vytvor ju cez SQL migration order_status_history_migration.sql.
  $historyCols = ordersGetTableColumns($conn, 'order_status_history');
  if (
    in_array('order_id', $historyCols, true)
    && in_array('new_status', $historyCols, true)
    && in_array('changed_at', $historyCols, true)
  ) {
    $idPh = implode(',', array_fill(0, count($orderIds), '?'));
    $statusPh = implode(',', array_fill(0, count($statuses), '?'));
    $sql = "SELECT order_id, UPPER(new_status) AS status_code, MAX(changed_at) AS status_date
            FROM order_status_history
            WHERE order_id IN ($idPh)
              AND UPPER(new_status) IN ($statusPh)
            GROUP BY order_id, UPPER(new_status)";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
      $types = str_repeat('i', count($orderIds)) . str_repeat('s', count($statuses));
      $params = array_merge($orderIds, $statuses);
      $stmt->bind_param($types, ...$params);
      $stmt->execute();
      $res = $stmt->get_result();
      while ($row = $res->fetch_assoc()) {
        $oid = (int) $row['order_id'];
        $status = strtoupper((string) $row['status_code']);
        if (!empty($row['status_date'])) {
          $out[$oid][$status] = (string) $row['status_date'];
        }
      }
      $stmt->close();
    }
  }

  // 3) Fallback na activity log, kde sa bezpecne zisti schema cez INFORMATION_SCHEMA.
  $activityCols = ordersGetTableColumns($conn, 'order_activity');
  if (!$activityCols || !in_array('order_id', $activityCols, true)) {
    return $out;
  }

  $dateCol = ordersFirstExistingColumn($activityCols, ['created_at', 'activity_at', 'logged_at', 'changed_at', 'event_at', 'updated_at']);
  if ($dateCol === '') {
    return $out;
  }

  $newValueCol = ordersFirstExistingColumn($activityCols, ['new_value', 'new_status', 'status_to', 'to_status', 'value_after', 'after_value', 'status']);
  $fieldCol = ordersFirstExistingColumn($activityCols, ['field_name', 'field', 'changed_field', 'column_name']);
  $actionCol = ordersFirstExistingColumn($activityCols, ['action', 'event', 'type', 'activity_type']);

  $idPh = implode(',', array_fill(0, count($orderIds), '?'));
  $statusPh = implode(',', array_fill(0, count($statuses), '?'));

  $queries = [];
  if ($newValueCol !== '') {
    $extra = '';
    if ($fieldCol !== '') {
      $extra = " AND (LOWER(`$fieldCol`) IN ('status','order_status') OR `$fieldCol` IS NULL OR `$fieldCol` = '')";
    }
    $queries[] = [
      "SELECT order_id, UPPER(`$newValueCol`) AS status_code, MAX(`$dateCol`) AS status_date
       FROM order_activity
       WHERE order_id IN ($idPh)
         AND UPPER(`$newValueCol`) IN ($statusPh)
         $extra
       GROUP BY order_id, UPPER(`$newValueCol`)",
      str_repeat('i', count($orderIds)) . str_repeat('s', count($statuses)),
      array_merge($orderIds, $statuses),
    ];
  }

  if ($actionCol !== '') {
    $likeParts = [];
    $likeParams = [];
    foreach ($statuses as $status) {
      $likeParts[] = "UPPER(`$actionCol`) LIKE ?";
      $likeParams[] = '%' . $status . '%';
    }
    $queries[] = [
      "SELECT order_id, MAX(`$dateCol`) AS status_date
       FROM order_activity
       WHERE order_id IN ($idPh)
         AND (" . implode(' OR ', $likeParts) . ")
       GROUP BY order_id",
      str_repeat('i', count($orderIds)) . str_repeat('s', count($likeParams)),
      array_merge($orderIds, $likeParams),
    ];
  }

  foreach ($queries as [$sql, $types, $params]) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
      continue;
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
      $oid = (int) $row['order_id'];
      if (empty($row['status_date'])) {
        continue;
      }

      if (!empty($row['status_code'])) {
        $status = strtoupper((string) $row['status_code']);
        if (empty($out[$oid][$status])) {
          $out[$oid][$status] = (string) $row['status_date'];
        }
      } else {
        foreach ($statuses as $status) {
          if (empty($out[$oid][$status])) {
            $out[$oid][$status] = (string) $row['status_date'];
          }
        }
      }
    }
    $stmt->close();
  }

  return $out;
}

function ordersFormatDetailStatusDate(?string $dateRaw): string
{
  $dateRaw = trim((string) $dateRaw);
  if ($dateRaw === '') {
    return '';
  }

  try {
    $dt = new DateTime($dateRaw);
    return $dt->format('d.m.Y H:i');
  } catch (Throwable $e) {
    return $dateRaw;
  }
}

function ordersFormatDateValue(?string $dateRaw, string $format): string
{
  $dateRaw = trim((string) $dateRaw);
  if ($dateRaw === '') {
    return '';
  }

  try {
    return (new DateTime($dateRaw))->format($format);
  } catch (Throwable $e) {
    return $dateRaw;
  }
}

$dpt = (int) ($_SESSION['dpt'] ?? 0);
$allAccess = in_array($dpt, [1, 3, 4, 5, 7], true);

// --- Filters (GET) ---
$page = 'orders';
$fDept = isset($_GET['dept']) ? (int) $_GET['dept'] : -1;
$fCat = isset($_GET['cat']) ? trim((string) $_GET['cat']) : '';
$fType = isset($_GET['type']) ? strtoupper(trim((string) $_GET['type'])) : '';
$fQ = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$fCustomerId = isset($_GET['customer_id']) ? max(0, (int) $_GET['customer_id']) : 0;
$fCustomerScope = $fCustomerId > 0 && strtolower(trim((string) ($_GET['customer_scope'] ?? 'open'))) === 'all'
  ? 'all'
  : ($fCustomerId > 0 ? 'open' : '');
$filteredCustomerName = '';

if ($fCustomerId > 0) {
  $customerFilterStmt = $conn->prepare('SELECT name, email FROM customers WHERE id = ? LIMIT 1');
  if ($customerFilterStmt) {
    $customerFilterStmt->bind_param('i', $fCustomerId);
    $customerFilterStmt->execute();
    $customerFilterRow = $customerFilterStmt->get_result()->fetch_assoc();
    $customerFilterStmt->close();
    if ($customerFilterRow) {
      $filteredCustomerName = trim((string) ($customerFilterRow['name'] ?? ''));
      if ($filteredCustomerName === '') {
        $filteredCustomerName = trim((string) ($customerFilterRow['email'] ?? ''));
      }
      if ($filteredCustomerName === '') {
        $filteredCustomerName = 'Customer #' . $fCustomerId;
      }
    } else {
      $fCustomerId = 0;
      $fCustomerScope = '';
    }
  }
}

// ── Nové filtre ──────────────────────────────────────────────────────────────
$fStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
$fItemStatus = isset($_GET['item_status']) ? strtoupper(trim((string) $_GET['item_status'])) : '';
$fItemDepartment = isset($_GET['item_department']) ? ordersNormalizeDepartmentCode((string) $_GET['item_department']) : '';
// The dropdown carries both values because departments can share status codes.
// Keep accepting the separate parameters used by badges and existing links.
if (strpos($fItemStatus, '|') !== false) {
  [$itemStatusDepartment, $fItemStatus] = explode('|', $fItemStatus, 2);
  $fItemDepartment = ordersNormalizeDepartmentCode($itemStatusDepartment);
}
$fTrafficDepartment = isset($_GET['traffic_department']) ? ordersNormalizeDepartmentCode((string) $_GET['traffic_department']) : '';
$fTrafficState = isset($_GET['traffic_state']) ? strtolower(trim((string) $_GET['traffic_state'])) : '';
$fSource = isset($_GET['source']) ? trim((string) $_GET['source']) : '';

// Špeciálny parameter pre pracovné queue — vylúčenie viacerých overall statusov.
// Hodnoty oddelené čiarkou, napr. "PENDING,SHIPPED"
$fExcludeStatuses = isset($_GET['exclude_status']) ? trim((string) $_GET['exclude_status']) : '';
$defaultHiddenOrderStatuses = ['SHIPPED', 'CANCELLED', 'PENDING', 'DELIVERED'];

$fCountry = isset($_GET['country']) ? strtoupper(trim((string) $_GET['country'])) : '';
$fPayment = isset($_GET['payment']) ? trim((string) $_GET['payment']) : '';
$fShipping = isset($_GET['shipping']) ? trim((string) $_GET['shipping']) : '';
$fPriority = isset($_GET['priority']) ? trim((string) $_GET['priority']) : '';
$fPriorityDue = isset($_GET['priority_due']) ? strtolower(trim((string) $_GET['priority_due'])) : '';
$fPriorityDue = in_array($fPriorityDue, ['1', 'true', 'today', 'due'], true) ? '1' : '';
if ($fPriorityDue === '') {
  unset($_GET['priority_due']);
} else {
  $_GET['priority_due'] = '1';
}
$fDateFrom = ordersNormalizeDateFilter($_GET['date_from'] ?? '');
$fDateTo = ordersNormalizeDateFilter($_GET['date_to'] ?? '');
$fDateMode = strtolower(trim((string) ($_GET['date_mode'] ?? 'order')));
if (!in_array($fDateMode, ['order', 'status'], true)) {
  $fDateMode = 'order';
}

$legacyStatusDateFrom = ordersNormalizeDateFilter($_GET['status_date_from'] ?? '');
$legacyStatusDateTo = ordersNormalizeDateFilter($_GET['status_date_to'] ?? '');
if (($legacyStatusDateFrom !== '' || $legacyStatusDateTo !== '') && $fDateFrom === '' && $fDateTo === '') {
  $fDateFrom = $legacyStatusDateFrom;
  $fDateTo = $legacyStatusDateTo;
  $fDateMode = 'status';
}
unset($_GET['status_date_from'], $_GET['status_date_to']);

if ($fDateFrom !== '' && $fDateTo !== '' && $fDateFrom > $fDateTo) {
  [$fDateFrom, $fDateTo] = [$fDateTo, $fDateFrom];
}
$_GET['date_from'] = $fDateFrom;
$_GET['date_to'] = $fDateTo;
$fWorker = isset($_GET['worker']) ? (int) $_GET['worker'] : 0;
// ── Print settings filters ─────────────────────────────────────────────────
$fPrinter = isset($_GET['print_printer']) ? trim((string) $_GET['print_printer']) : '';
$fPrintMat = isset($_GET['print_material']) ? trim((string) $_GET['print_material']) : '';
$fPrintFin = isset($_GET['print_finish']) ? trim((string) $_GET['print_finish']) : '';

// Reuse the quick print filter conditions for the list and the status counts.
$printOptionsWhere = [];
$printOptionsParams = [];
foreach ([
  [$fPrintMat, '_print_material', '"base-material"', 'base_material', 'material'],
  [$fPrintFin, '_print_finish', '"graphics-finish"', 'graphics_finish', 'finish'],
] as [$value, $internalKey, $legacyKey, $legacyAlias, $shortKey]) {
  if ($value === '') {
    continue;
  }
  $printOptionsWhere[] = "EXISTS (
    SELECT 1 FROM order_items opi
    WHERE opi.order_id = o.id
      AND opi.deleted_at IS NULL
      AND opi.item_type_code = 'G'
      AND (
        JSON_UNQUOTE(JSON_EXTRACT(opi.internal_options_json, '$.$internalKey')) LIKE CONCAT('%', ?, '%')
        OR JSON_UNQUOTE(JSON_EXTRACT(opi.options_json, '$.$legacyKey')) LIKE CONCAT('%', ?, '%')
        OR JSON_UNQUOTE(JSON_EXTRACT(opi.options_json, '$.$legacyAlias')) LIKE CONCAT('%', ?, '%')
        OR JSON_UNQUOTE(JSON_EXTRACT(opi.options_json, '$.$shortKey')) LIKE CONCAT('%', ?, '%')
      )
  )";
  array_push($printOptionsParams, $value, $value, $value, $value);
}
$printOptionsTypes = str_repeat('s', count($printOptionsParams));

$fItemFeature = isset($_GET['item_feature']) ? strtolower(trim((string) $_GET['item_feature'])) : '';
$itemFeatureOptions = [
  'grip' => 'Grip selected',
  'printed_ribs' => 'Printed Ribs',
  'patch' => 'Patch',
];
if ($fItemFeature !== '' && !isset($itemFeatureOptions[$fItemFeature])) {
  $fItemFeature = '';
}
$printedRibsFilterActive = $fItemFeature === 'printed_ribs';

$itemFeatureJsonValueSql = static function (string $columnExpr, string $jsonPath): string {
  return "TRIM(LOWER(COALESCE(CASE WHEN JSON_VALID($columnExpr) THEN JSON_UNQUOTE(JSON_EXTRACT($columnExpr, '$jsonPath')) ELSE '' END, '')))";
};
$itemFeaturePositiveSql = static function (string $valueSql, array $excludeContains = []): string {
  $sql = "($valueSql NOT IN ('', 'null', 'no', 'nie', 'nein', 'non', 'false', '0', 'n/a', '-', 'x', 'select', 'select...')";
  foreach ($excludeContains as $needle) {
    $needle = str_replace("'", "''", strtolower((string) $needle));
    $sql .= " AND $valueSql NOT LIKE '%$needle%'";
  }
  return $sql . ')';
};

if ($printedRibsFilterActive) {
  $printedRibsValues = [
    $itemFeatureJsonValueSql('oif.internal_options_json', '$._seat_printed_ribs'),
    $itemFeatureJsonValueSql('oif.options_json', '$."printed-ribs"'),
    $itemFeatureJsonValueSql('oif.options_json', '$.printed_ribs'),
  ];
  $printedRibsConditionSql = implode(' OR ', array_map($itemFeaturePositiveSql, $printedRibsValues));
  $printOptionsWhere[] = "EXISTS (
    SELECT 1 FROM order_items oif
    WHERE oif.order_id = o.id
      AND oif.deleted_at IS NULL
      AND UPPER(TRIM(COALESCE(oif.item_type_code, ''))) = 'S'
      AND (
        UPPER(TRIM(COALESCE(oif.custom_label, ''))) LIKE 'S_RIDGE%'
        OR $printedRibsConditionSql
      )
  )";
}
// ── koniec print settings filtrov ─────────────────────────────────────────
// ── koniec nových filtrov ─────────────────────────────────────────────────

// ── Print settings filter options ──────────────────────────────────────────
$printPrinterOptions = [];
$printMaterialOptions = [];
$printFinishOptions = [];

$psRes = $conn->query("
  SELECT
    DISTINCT JSON_UNQUOTE(JSON_EXTRACT(internal_options_json, '$._printer'))       AS printer,
             JSON_UNQUOTE(JSON_EXTRACT(internal_options_json, '$._print_material')) AS material,
             JSON_UNQUOTE(JSON_EXTRACT(internal_options_json, '$._print_finish'))   AS finish
  FROM order_items
  WHERE deleted_at IS NULL
    AND item_type_code = 'G'
    AND internal_options_json IS NOT NULL
    AND internal_options_json != ''
    AND internal_options_json != '{}'
");
if ($psRes) {
  while ($psRow = $psRes->fetch_assoc()) {
    $v = trim((string) ($psRow['printer'] ?? ''));
    if ($v !== '' && $v !== 'null' && !in_array($v, $printPrinterOptions, true))
      $printPrinterOptions[] = $v;
    $v = trim((string) ($psRow['material'] ?? ''));
    if ($v !== '' && $v !== 'null' && !in_array($v, $printMaterialOptions, true))
      $printMaterialOptions[] = $v;
    $v = trim((string) ($psRow['finish'] ?? ''));
    if ($v !== '' && $v !== 'null' && !in_array($v, $printFinishOptions, true))
      $printFinishOptions[] = $v;
  }
  $psRes->free();
}
// Also pull production aliases and older custom-order keys from options_json
$psRes2 = $conn->query("
  SELECT DISTINCT
    COALESCE(
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.\"base-material\"')), ''),
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.base_material')), ''),
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.material')), '')
    ) AS material,
    COALESCE(
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.\"graphics-finish\"')), ''),
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.graphics_finish')), ''),
      NULLIF(JSON_UNQUOTE(JSON_EXTRACT(options_json, '$.finish')), '')
    ) AS finish
  FROM order_items
  WHERE deleted_at IS NULL AND item_type_code = 'G'
    AND options_json IS NOT NULL AND options_json != ''
");
if ($psRes2) {
  while ($psRow2 = $psRes2->fetch_assoc()) {
    $v = trim((string) ($psRow2['material'] ?? ''));
    if ($v !== '' && $v !== 'null' && !in_array($v, $printMaterialOptions, true))
      $printMaterialOptions[] = $v;
    $v = trim((string) ($psRow2['finish'] ?? ''));
    if ($v !== '' && $v !== 'null' && !in_array($v, $printFinishOptions, true))
      $printFinishOptions[] = $v;
  }
  $psRes2->free();
}
sort($printPrinterOptions);
sort($printMaterialOptions);
sort($printFinishOptions);
// ── koniec print settings filter options ──────────────────────────────────

$workerOptions = [];
$workerRes = $conn->query("SELECT
    e.id,
    TRIM(CONCAT(e.firstname, ' ', e.lastname)) AS emp_name
  FROM employees e
  WHERE EXISTS (
    SELECT 1
    FROM order_assignments oa
    WHERE oa.employee_id = e.id
      AND oa.removed_at IS NULL
  )
  OR EXISTS (
    SELECT 1
    FROM order_item_assignments oia
    WHERE oia.employee_id = e.id
      AND oia.removed_at IS NULL
  )
  ORDER BY e.firstname, e.lastname, e.id
");
if ($workerRes) {
  while ($workerRow = $workerRes->fetch_assoc()) {
    $workerId = (int) ($workerRow['id'] ?? 0);
    $workerName = trim((string) ($workerRow['emp_name'] ?? ''));
    if ($workerId > 0 && $workerName !== '') {
      $workerOptions[$workerId] = $workerName;
    }
  }
  $workerRes->free();
}
if ($fWorker <= 0 || !isset($workerOptions[$fWorker])) {
  $fWorker = 0;
}

$orderStatusLabels = ordersGetOrderStatusLabels($conn, true);
$allowedStatuses = array_keys($orderStatusLabels);
if ($fStatus !== '' && !in_array($fStatus, $allowedStatuses, true))
  $fStatus = '';
if ($fStatus === '') {
  $fDateMode = 'order';
}

// Bez vedomého filtra zobrazujeme iba Open Orders. Konkrétny status alebo
// fulltextové vyhľadávanie je explicitná požiadavka používateľa, preto pri
// nich dovolíme nájsť aj SHIPPED/CANCELLED/PENDING/DELIVERED objednávky.
// Ostatné aktívne filtre pritom search zachováva.
if ($fCustomerId > 0 && $fCustomerScope === 'all') {
  $fExcludeStatuses = '';
} elseif ($fCustomerId > 0 && $fCustomerScope === 'open' && $fStatus === '') {
  $fExcludeStatuses = implode(',', $defaultHiddenOrderStatuses);
} elseif ($fStatus !== '' || $fQ !== '') {
  $fExcludeStatuses = '';
} else {
  $excludedStatuses = array_filter(array_map(static function ($status) {
    return strtoupper(trim((string) $status));
  }, explode(',', $fExcludeStatuses)));
  $fExcludeStatuses = implode(',', array_values(array_unique(array_merge($excludedStatuses, $defaultHiddenOrderStatuses))));
}

$detailColumnTitle = 'Detail';
$detailStatusCode = strtoupper(trim((string) $fStatus));
$dateModeStatusLabel = '';

if ($detailStatusCode !== '' && isset($statusDateDetailRules[$detailStatusCode])) {
  $detailColumnTitle =
    ($statusDateDetailRules[$detailStatusCode]['label'] ?? str_replace('_', ' ', $detailStatusCode))
    . ' At';
  $dateModeStatusLabel = $detailColumnTitle;
}

if ($fDateMode === 'status' && ($dateModeStatusLabel === '' || ($fDateFrom === '' && $fDateTo === ''))) {
  $fDateMode = 'order';
}
if ($fDateMode === 'order') {
  unset($_GET['date_mode']);
} else {
  $_GET['date_mode'] = $fDateMode;
}

// ── Počty objednávok pre jednotlivé taby ──────────────────────────────────────────────────────────
$pendingContactsReady = pendingContactsSchemaReady($conn);
$isPendingContactView = $pendingContactsReady && $fStatus === 'PENDING';
$pendingContactSqlParts = pendingContactSql();
$fPendingContact = is_string($_GET['pending_contact'] ?? null) ? $_GET['pending_contact'] : 'all';
if (!$isPendingContactView || !isset(pendingContactFilters()[$fPendingContact])) $fPendingContact = 'all';
if ($fPendingContact === 'all') unset($_GET['pending_contact']);
else $_GET['pending_contact'] = $fPendingContact;
$pendingContactJoinSql = $isPendingContactView ? $pendingContactSqlParts['join'] : '';
$pendingContactSelectSql = $isPendingContactView ? $pendingContactSqlParts['select'] . ',' : '';
$pendingContactCounts = array_fill_keys(array_keys(pendingContactFilters()), 0);
$pendingGlobalCounts = $pendingContactsReady
  ? pendingContactCounts($conn, 'FROM orders o', "WHERE UPPER(TRIM(o.status)) = 'PENDING'")
  : $pendingContactCounts;
$tabCountWhere = $printOptionsWhere;
$tabCountParams = $printOptionsParams;
$tabCountTypes = $printOptionsTypes;
if ($fCustomerId > 0) {
  $tabCountWhere[] = 'o.customer_id = ?';
  $tabCountParams[] = $fCustomerId;
  $tabCountTypes .= 'i';
}
$quickTabCounts = ordersGetOrderStatusCounts($conn, $tabCountWhere, $tabCountTypes, $tabCountParams);
$itemQuickTabCounts = $printOptionsWhere
  ? ordersGetItemStatusCounts($conn, $tabCountWhere, $tabCountTypes, $tabCountParams)
  : ordersGetItemStatusCounts($conn);
// Product tabs are temporarily disabled pending team feedback; keep the Item Type filter.
// $productQuickTabCounts = ordersGetProductFamilyCounts($conn, $defaultHiddenOrderStatuses, $fCustomerId);
$openOrdersCount = 0;
foreach ($quickTabCounts as $statusCode => $statusCount) {
  if (!in_array($statusCode, $defaultHiddenOrderStatuses, true)) {
    $openOrdersCount += (int)$statusCount;
  }
}


$itemDepartmentLabels = [
  'G' => 'Item - Graphics (G)',
  'S' => 'Item - Seat Cover (S)',
  'P' => 'Item - Plastics (P)',
  'F' => 'Item - Fitting (F)',
];
$allowedItemDepartments = ['G', 'S', 'P', 'F'];
$itemStatusFilterOptions = [];
foreach ($allowedItemDepartments as $itemDepartment) {
  $itemStatusFilterOptions[$itemDepartment] = ordersGetItemStatusLabels($conn, $itemDepartment, false);
}
if (!in_array($fItemDepartment, $allowedItemDepartments, true)) {
  $fItemDepartment = '';
  $fItemStatus = '';
}
if ($fItemDepartment !== '') {
  $allowedItemStatuses = array_keys($itemStatusFilterOptions[$fItemDepartment]);
  if (!in_array($fItemStatus, $allowedItemStatuses, true)) {
    $fItemStatus = '';
  }
} else {
  $fItemStatus = '';
}

// Normalize dropdown submissions for quick tabs and links built from $_GET.
$fItemStatusFilter = '';
if ($fItemStatus !== '' && $fItemDepartment !== '') {
  $fItemStatusFilter = $fItemDepartment . '|' . $fItemStatus;
  $_GET['item_status'] = $fItemStatus;
  $_GET['item_department'] = $fItemDepartment;
} else {
  $fItemDepartment = '';
  unset($_GET['item_status'], $_GET['item_department']);
}

$allowedTrafficDepartments = ['G', 'P', 'F', 'S'];
$allowedTrafficStates = ['active', 'unfinished'];
if (!in_array($fTrafficDepartment, $allowedTrafficDepartments, true)
  || !in_array($fTrafficState, $allowedTrafficStates, true)) {
  $fTrafficDepartment = '';
  $fTrafficState = '';
}


// ─────────────────────────────────────────────────────────────────────────────

$allowedSources = ['EBAY', 'SHOPTET', 'MX_LOCKER', 'SO'];
if ($fSource !== '' && !in_array($fSource, $allowedSources, true))
  $fSource = '';

$priorityOptions = [
  0 => 'Normal',
  10 => 'Deadline',
  20 => 'Priority',
];
$allowedPriorities = array_map('strval', array_keys($priorityOptions));
if ($fPriority !== '' && !in_array($fPriority, $allowedPriorities, true))
  $fPriority = '';

$allowedCats = ['GRAPHICS', 'PLASTICS', 'SEATCOVER', 'FITTING'];
if ($fCat !== '' && !in_array($fCat, $allowedCats, true))
  $fCat = '';

$itemTypeFilterLabels = ordersItemTypeFilterLabels();
$allowedTypes = array_keys($itemTypeFilterLabels);
if ($fType !== '' && !in_array($fType, $allowedTypes, true))
  $fType = '';
if ($fType !== '') {
  $_GET['type'] = $fType;
} else {
  unset($_GET['type']);
}
$productFamilyWhere = [];
foreach (['T', 'M', 'TM'] as $productFamily) {
  $productFamilyWhere[$productFamily] = ordersProductFamilyWhere($productFamily);
}

$deptFilter = [
  2 => ['GRAPHICS'],
  6 => ['PLASTICS'],
  8 => ['SEATCOVER'],
];

$deptTypeFilter = [
  9 => ['F'],
];

$effectiveDept = $dpt;
$deptCodeMap = [2 => 'GRAPHICS', 6 => 'PLASTICS', 8 => 'SEATCOVER', 9 => 'FITTING'];

if ($fDept > 0) {
  $effectiveDept = $fDept;
}

$uiDept = $effectiveDept;
$uiDeptCode = $deptCodeMap[$uiDept] ?? null;
$rolePrimaryUI = $uiDeptCode ? ('PRIMARY_' . $uiDeptCode) : null;

$meUserId = (int) ($_SESSION['user_id'] ?? 0);
$perm = (int) ($_SESSION['permission'] ?? 0);
$isSuperAdmin = auth_can('orders.admin');
$ordersCanManage = auth_can('orders.manage');
$canChooseFedexShippingScope = $isSuperAdmin || auth_can('orders.shipping');
$defaultFedexShippingScope = ordersShippingScopeFromDepartment($dpt);
if ($ordersCanManage) {
  $perm = max($perm, 400);
}
$quickItemStatusScope = ordersQuickItemStatusScope();
if ($quickItemStatusScope !== '') {
  $_SESSION['orders_quick_status_csrf'] ??= bin2hex(random_bytes(32));
}
$ordersTableColumnCount = ($isSuperAdmin ? 12 : 11) + ($isPendingContactView ? 1 : 0) + ($quickItemStatusScope !== '' ? 1 : 0);

$aclCats = [];
$aclTypes = [];

if ($fDept === -1) {
  // "All Orders" — vedomé obídenie department ACL (napr. telefonát od zákazníka
  // mimo vlastného oddelenia, alebo hromadný export naprieč departmentmi).
  $aclCats = [];
  $aclTypes = [];
} elseif ($fDept > 0) {
  // Konkretny vyber z dropdownu (napr. "Seat Covers") - respektuje sa pre kohokolvek,
  // rovnako ako "All Orders". Detail objednavky uz tiez nie je blokovany podla dept,
  // takze niet dovodu blokovat ani tento explicitny filter.
  $aclCats = $deptFilter[$fDept] ?? [];
  $aclTypes = $deptTypeFilter[$fDept] ?? [];
} else {
  // Auto (dept=0) - podla vlastneho oddelenia prihlaseneho usera.
  $aclCats = $deptFilter[$dpt] ?? [];
  $aclTypes = $deptTypeFilter[$dpt] ?? [];
}
$fitWhere = "EXISTS (
  SELECT 1
  FROM order_items oifit
  WHERE oifit.order_id = o.id
    AND oifit.deleted_at IS NULL
    AND (
      UPPER(TRIM(COALESCE(oifit.item_type_code, ''))) = 'F'
      OR UPPER(COALESCE(oifit.sku, '')) LIKE 'GFP%'
      OR UPPER(COALESCE(oifit.custom_label, '')) LIKE 'GFP%'

      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'y%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'o%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'j%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 's%')

      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'y%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'o%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'j%')
      OR LOWER(COALESCE(oifit.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 's%')
    )
)";
$where = [];
$types = '';
$params = [];

if (!empty($aclCats)) {
  $ph = implode(',', array_fill(0, count($aclCats), '?'));
  $where[] = "EXISTS (
    SELECT 1
    FROM order_categories ocx
    JOIN categories cx ON cx.id = ocx.category_id
    WHERE ocx.order_id = o.id AND cx.code IN ($ph)
  )";
  $types .= str_repeat('s', count($aclCats));
  foreach ($aclCats as $c)
    $params[] = $c;
}

if (!empty($aclTypes)) {
  if (in_array('F', $aclTypes, true)) {
    $where[] = $fitWhere;
  }
}

if ($fCat !== '') {
  if ($fCat === 'FITTING') {
    $where[] = $fitWhere;
  } else {
    $where[] = "EXISTS (
      SELECT 1
      FROM order_categories ocf
      JOIN categories cf ON cf.id = ocf.category_id
      WHERE ocf.order_id = o.id AND cf.code = ?
    )";
    $types .= 's';
    $params[] = $fCat;
  }
}

if ($fType !== '') {
  if (isset($productFamilyWhere[$fType])) {
    $where[] = $productFamilyWhere[$fType];
  } elseif (isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$fType])) {
    $where[] = "EXISTS (
      SELECT 1 FROM order_items oit
      WHERE oit.order_id = o.id
        AND oit.deleted_at IS NULL
        AND UPPER(TRIM(COALESCE(oit.item_type_code, ''))) = 'G'
        AND CASE WHEN JSON_VALID(oit.internal_options_json)
          THEN UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(oit.internal_options_json, '$._subcat'))))
          ELSE ''
        END = ?
    )";
    $types .= 's';
    $params[] = $fType;
  } elseif ($fType === '(NULL)') {
    $where[] = "EXISTS (
      SELECT 1
      FROM order_items oit
      WHERE oit.order_id = o.id
        AND oit.deleted_at IS NULL
        AND (oit.item_type_code IS NULL OR TRIM(oit.item_type_code) = '')
    )";
  } else {
    if (strtoupper($fType) === 'F') {
      $where[] = $fitWhere;
    } else {
      $where[] = "EXISTS (
      SELECT 1
      FROM order_items oit
      WHERE oit.order_id = o.id
        AND oit.deleted_at IS NULL
        AND UPPER(TRIM(COALESCE(oit.item_type_code, ''))) = ?
    )";
      $types .= 's';
      $params[] = strtoupper($fType);
    }
  }
}

if ($fCustomerId > 0) {
  $where[] = 'o.customer_id = ?';
  $types .= 'i';
  $params[] = $fCustomerId;
}

if ($fQ !== '') {
  $where[] = "(
    o.order_number LIKE CONCAT('%', ?, '%')
    OR o.external_order_id LIKE CONCAT('%', ?, '%')
    OR cu.name LIKE CONCAT('%', ?, '%')
    OR cu.email LIKE CONCAT('%', ?, '%')

    OR EXISTS (
      SELECT 1
      FROM order_invoices oi_q
      WHERE oi_q.order_id = o.id
        AND oi_q.deleted_at IS NULL
        AND oi_q.invoice_number LIKE CONCAT('%', ?, '%')
    )

    OR EXISTS (
      SELECT 1
      FROM order_tracking_numbers otn_q
      WHERE otn_q.order_id = o.id
        AND otn_q.deleted_at IS NULL
        AND otn_q.tracking_number LIKE CONCAT('%', ?, '%')
    )

    OR EXISTS (
      SELECT 1
      FROM order_items item_q
      WHERE item_q.order_id = o.id
        AND item_q.deleted_at IS NULL
        AND (
          item_q.title LIKE CONCAT('%', ?, '%')
          OR item_q.sku LIKE CONCAT('%', ?, '%')
          OR item_q.custom_label LIKE CONCAT('%', ?, '%')
        )
    )
  )";

  $types .= 'sssssssss';
  array_push($params, $fQ, $fQ, $fQ, $fQ, $fQ, $fQ, $fQ, $fQ, $fQ);
}

if ($fWorker > 0) {
  $where[] = "(
    EXISTS (
      SELECT 1
      FROM order_assignments oaw
      WHERE oaw.order_id = o.id
        AND oaw.employee_id = ?
        AND oaw.removed_at IS NULL
    )
    OR EXISTS (
      SELECT 1
      FROM order_item_assignments oiaw
      JOIN order_items oiw ON oiw.id = oiaw.item_id
      WHERE oiw.order_id = o.id
        AND oiw.deleted_at IS NULL
        AND oiaw.employee_id = ?
        AND oiaw.removed_at IS NULL
    )
  )";
  $types .= 'ii';
  array_push($params, $fWorker, $fWorker);
}

// ── Nové WHERE podmienky ─────────────────────────────────────────────────────
// Pridaj ďalšie filtre sem podľa potreby — každý blok je samostatný a nezávislý

// Order status
if ($fStatus !== '') {
  $where[] = 'o.status = ?';
  $types .= 's';
  $params[] = $fStatus;
}

// Department item status. Match the order when at least one item in the
// selected department currently has this status. T/M are legacy Plastics.
if ($fItemDepartment !== '' && $fItemStatus !== '') {
  $itemDepartmentSql = $fItemDepartment === 'P'
    ? "UPPER(TRIM(COALESCE(oist.item_type_code, ''))) IN ('P', 'T', 'M')"
    : "UPPER(TRIM(COALESCE(oist.item_type_code, ''))) = ?";
  $itemDefaultStatus = ordersGetDefaultItemStatusCode($conn, $fItemDepartment, true);
  $itemEffectiveStatusSql = "CASE
      WHEN UPPER(TRIM(COALESCE(oist.status, ''))) IN ('', 'NEW') THEN ?
      ELSE UPPER(TRIM(COALESCE(oist.status, 'NEW')))
    END";
  $where[] = "EXISTS (
    SELECT 1
    FROM order_items oist
    WHERE oist.order_id = o.id
      AND oist.deleted_at IS NULL
      AND $itemDepartmentSql
      AND $itemEffectiveStatusSql = ?
  )";
  if ($fItemDepartment !== 'P') {
    $types .= 's';
    $params[] = $fItemDepartment;
  }
  $types .= 'ss';
  $params[] = $itemDefaultStatus;
  $params[] = $fItemStatus;
}

// Dashboard shortcuts for department traffic. "Active" matches every order
// represented in the department summary; "unfinished" narrows it to orange/red.
if ($fTrafficDepartment !== '' && $fTrafficState !== '') {
  if ($fTrafficState === 'unfinished') {
    $where[] = "(o.traffic_summary_json LIKE ? OR o.traffic_summary_json LIKE ?)";
    $types .= 'ss';
    $params[] = '%"' . $fTrafficDepartment . '":"ORANGE"%';
    $params[] = '%"' . $fTrafficDepartment . '":"RED"%';
  } else {
    $where[] = 'o.traffic_summary_json LIKE ?';
    $types .= 's';
    $params[] = '%"' . $fTrafficDepartment . '":%';
  }
}

// Exclude statuses (pre Open Orders tab)
if ($fExcludeStatuses !== '') {
  $excList = array_filter(array_map('trim', explode(',', $fExcludeStatuses)));
  if ($excList) {
    $placeholders = implode(',', array_fill(0, count($excList), '?'));
    $where[] = "o.status NOT IN ($placeholders)";
    $types .= str_repeat('s', count($excList));
    array_push($params, ...$excList);
  }
}

// Order source (EBAY, SHOPTET, MX_LOCKER)
if ($fSource !== '') {
  $where[] = 'os.code = ?';
  $types .= 's';
  $params[] = $fSource;
}

// Country (z adresy)
if ($fCountry !== '') {
  $where[] = "UPPER(COALESCE(oa_ship.country, oa_bill.country, '')) = ?";
  $types .= 's';
  $params[] = $fCountry;
}

// Payment method (LIKE pre flexibilitu)
if ($fPayment !== '') {
  $where[] = 'o.payment_method LIKE CONCAT(\'%\', ?, \'%\')';
  $types .= 's';
  $params[] = $fPayment;
}

// Shipping method (LIKE)
if ($fShipping !== '') {
  $where[] = 'o.shipping_method LIKE CONCAT(\'%\', ?, \'%\')';
  $types .= 's';
  $params[] = $fShipping;
}

// Priority
if ($fPriority !== '') {
  $where[] = 'o.priority = ?';
  $types .= 'i';
  $params[] = (int) $fPriority;
}
if ($fPriorityDue !== '') {
  $priorityDueToday = (new DateTimeImmutable('today', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
  $where[] = 'o.priority_date IS NOT NULL AND o.priority_date <= ?';
  $types .= 's';
  $params[] = $priorityDueToday;
}

// Date range. By default it uses order creation date; for statuses that show
// a status date in the last column it can use that event date instead.
if ($fDateFrom !== '' || $fDateTo !== '') {
  if ($fDateMode === 'status') {
    [$dateFilterSql, $dateFilterTypes, $dateFilterParams] = ordersBuildStatusDateFilter($conn, $detailStatusCode, $fDateFrom, $fDateTo);
    if ($dateFilterSql !== '') {
      $where[] = $dateFilterSql;
      $types .= $dateFilterTypes;
      array_push($params, ...$dateFilterParams);
    }
  } else {
    if ($fDateFrom !== '') {
      $where[] = 'DATE(o.order_date) >= ?';
      $types .= 's';
      $params[] = $fDateFrom;
    }
    if ($fDateTo !== '') {
      $where[] = 'DATE(o.order_date) <= ?';
      $types .= 's';
      $params[] = $fDateTo;
    }
  }
}
// ── koniec nových WHERE podmienok ───────────────────────────────────────────

// Printer is a list filter. The quick print filters also apply to status tabs.
if ($fPrinter !== '') {
  $where[] = "EXISTS (
    SELECT 1 FROM order_items oips
    WHERE oips.order_id = o.id
      AND oips.deleted_at IS NULL
      AND oips.item_type_code = 'G'
      AND JSON_UNQUOTE(JSON_EXTRACT(oips.internal_options_json, '$._printer')) LIKE CONCAT('%', ?, '%')
  )";
  $types .= 's';
  $params[] = $fPrinter;
}
array_push($where, ...$printOptionsWhere);
$types .= $printOptionsTypes;
array_push($params, ...$printOptionsParams);

// Other item option filters only apply to the list.
if ($fItemFeature === 'grip') {
  $gripInternalSql = $itemFeatureJsonValueSql('oif.internal_options_json', '$._print_grip');
  $gripSourceSql = $itemFeatureJsonValueSql('oif.options_json', '$."grip"');
  $gripConditionSql = $itemFeaturePositiveSql($gripInternalSql) . ' OR ' . $itemFeaturePositiveSql($gripSourceSql);
  $where[] = "EXISTS (
    SELECT 1 FROM order_items oif
    WHERE oif.order_id = o.id
      AND oif.deleted_at IS NULL
      AND UPPER(TRIM(COALESCE(oif.item_type_code, ''))) = 'G'
      AND ($gripConditionSql)
  )";
} elseif ($fItemFeature === 'patch') {
  $patchAutoSql = $itemFeatureJsonValueSql('oif.options_json', '$._auto_generated');
  $patchSourceSql = $itemFeatureJsonValueSql('oif.options_json', '$."patch-style"');
  $patchInternalSql = $itemFeatureJsonValueSql('oif.internal_options_json', '$._seat_patch_applied');
  $patchValueConditionSql = $itemFeaturePositiveSql($patchSourceSql, ['no patch', 'kein patch']) . ' OR ' . $itemFeaturePositiveSql($patchInternalSql, ['no patch', 'kein patch']);
  $where[] = "EXISTS (
    SELECT 1 FROM order_items oif
    WHERE oif.order_id = o.id
      AND oif.deleted_at IS NULL
      AND (
        $patchAutoSql = 'seat_patch_auto_graphics'
        OR (
          UPPER(TRIM(COALESCE(oif.item_type_code, ''))) = 'S'
          AND ($patchValueConditionSql)
        )
        OR (
          LOWER(COALESCE(oif.title, '')) LIKE '%patch%'
          AND LOWER(COALESCE(oif.title, '')) NOT LIKE '%no patch%'
          AND LOWER(COALESCE(oif.title, '')) NOT LIKE '%kein patch%'
        )
      )
  )";
}

$baseOrdersFromSql = "FROM orders o
JOIN order_sources os ON os.id = o.source_id
LEFT JOIN customers cu ON cu.id = o.customer_id
LEFT JOIN order_addresses oa_ship
  ON oa_ship.order_id = o.id AND UPPER(oa_ship.type) = 'SHIPPING'
LEFT JOIN order_addresses oa_bill
  ON oa_bill.order_id = o.id AND UPPER(oa_bill.type) = 'BILLING'";
if ($isPendingContactView) {
  // Counts respect all other filters and include every match, before LIMIT 1000.
  $pendingContactCounts = pendingContactCounts($conn, $baseOrdersFromSql,
    $where ? 'WHERE ' . implode(' AND ', $where) : '', $types, $params);
  if ($fPendingContact !== 'all') $where[] = pendingContactFilterSql($fPendingContact);
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$ordersFilteredTotal = null;
$ordersCountSql = "SELECT COUNT(DISTINCT o.id) AS result_count
$baseOrdersFromSql
$pendingContactJoinSql
$whereSql";

$ordersCountStmt = $conn->prepare($ordersCountSql);
if ($ordersCountStmt) {
  if ($types !== '') {
    $ordersCountStmt->bind_param($types, ...$params);
  }
  if ($ordersCountStmt->execute()) {
    $ordersCountRow = $ordersCountStmt->get_result()->fetch_assoc();
    $ordersFilteredTotal = (int) ($ordersCountRow['result_count'] ?? 0);
  }
  $ordersCountStmt->close();
}

$sql = " SELECT
  {$pendingContactSelectSql}
  o.id,
  o.customer_id,
  o.order_number,
  o.external_order_id,
  o.order_date,
  o.production_started_at,
  o.imported_at,
  o.status,
  o.status_override,
  o.status_override_by,
  o.status_override_note,
  o.priority,
  o.priority_date,
  o.traffic_light,
  o.traffic_blocker,
  o.traffic_summary_json,
  o.source_meta,
  o.manual_types_override,
  o.payment_method,
  o.shipping_method,
  o.customs_identifier,
  os.code AS source_code,
  cu.name AS customer_name,
  cu.email AS customer_email,
  COALESCE(oa_ship.country, oa_bill.country) AS country_code,
  COALESCE(oa_bill.company, '') AS billing_company,
  COALESCE(oa_bill.company_id, '') AS billing_company_id,
  co.owner_employee_id AS custom_owner_id,
  custom_owner.firstname AS custom_owner_firstname,
  custom_owner.lastname AS custom_owner_lastname,
  custom_owner.photo AS custom_owner_photo,
  status_override_employee.firstname AS status_override_firstname,
  status_override_employee.lastname AS status_override_lastname,
  status_override_employee.photo AS status_override_photo,

  (
    SELECT GROUP_CONCAT(DISTINCT c.code ORDER BY c.code SEPARATOR ', ')
    FROM order_categories oc
    JOIN categories c ON c.id = oc.category_id
    WHERE oc.order_id = o.id
  ) AS categories,

  (
    SELECT GROUP_CONCAT(DISTINCT oi.item_type_code ORDER BY oi.item_type_code SEPARATOR ', ')
    FROM order_items oi
    WHERE oi.order_id = o.id
      AND oi.deleted_at IS NULL
      AND oi.item_type_code IS NOT NULL
      AND oi.item_type_code <> ''
  ) AS item_types,

EXISTS (
  SELECT 1
  FROM order_items oigfp
  WHERE oigfp.order_id = o.id
    AND (
      UPPER(COALESCE(oigfp.sku, '')) LIKE 'GFP%'
      OR UPPER(COALESCE(oigfp.custom_label, '')) LIKE 'GFP%'

      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'y%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'o%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 'j%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%applyinggraphics', CHAR(34), ':', CHAR(34), 's%')

      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'y%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'o%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 'j%')
      OR LOWER(COALESCE(oigfp.options_json, '')) LIKE CONCAT('%fitting', CHAR(34), ':', CHAR(34), 's%')
    )
) AS has_gfp,

  {$productFamilyWhere['TM']} AS has_tm,

  (
    SELECT oa.employee_id
    FROM order_assignments oa
    WHERE oa.order_id = o.id
      AND oa.role = ?
      AND oa.removed_at IS NULL
    LIMIT 1
  ) AS primary_emp_id,

  (
    SELECT CONCAT(e.firstname,' ',e.lastname)
    FROM order_assignments oa
    JOIN employees e ON e.id = oa.employee_id
    WHERE oa.order_id = o.id
      AND oa.role = ?
      AND oa.removed_at IS NULL
    LIMIT 1
  ) AS primary_emp_name,

(
  SELECT GROUP_CONCAT(
        CONCAT(
        oa.id, '|',
        e.id, '|',
        e.firstname, ' ', e.lastname, '|',
        oa.role, '|',
        oa.state, '|',
        COALESCE(e.photo, '')
      )
    ORDER BY
    CASE oa.role
    WHEN 'PRIMARY_GRAPHICS' THEN 10
    WHEN 'COLLAB_GRAPHICS' THEN 11
    WHEN 'PRIMARY_FITTING' THEN 20
    WHEN 'COLLAB_FITTING' THEN 21
    WHEN 'PRIMARY_PLASTICS' THEN 30
    WHEN 'COLLAB_PLASTICS' THEN 31
    WHEN 'PRIMARY_SEATCOVER' THEN 40
    WHEN 'COLLAB_SEATCOVER' THEN 41
    ELSE 99
  END,
  e.firstname,
  e.lastname
    SEPARATOR ';;'
  )
  FROM order_assignments oa
  JOIN employees e ON e.id = oa.employee_id
  WHERE oa.order_id = o.id
    AND oa.removed_at IS NULL
) AS assigned_users,

(
  SELECT GROUP_CONCAT(DISTINCT
      CONCAT(
        0, '|',
        e.id, '|',
        e.firstname, ' ', e.lastname, '|',
        CASE
          WHEN UPPER(oi.item_type_code) = 'G' THEN 'ITEM_GRAPHICS'
          WHEN UPPER(oi.item_type_code) IN ('P', 'T', 'M') THEN 'ITEM_PLASTICS'
          WHEN UPPER(oi.item_type_code) = 'S' THEN 'ITEM_SEATCOVER'
          WHEN UPPER(oi.item_type_code) = 'F' THEN 'ITEM_FITTING'
          ELSE 'ITEM'
        END, '|',
        'ITEM', '|',
        COALESCE(e.photo, '')
      )
      ORDER BY
        CASE
          WHEN UPPER(oi.item_type_code) = 'G' THEN 12
          WHEN UPPER(oi.item_type_code) = 'F' THEN 22
          WHEN UPPER(oi.item_type_code) IN ('P', 'T', 'M') THEN 32
          WHEN UPPER(oi.item_type_code) = 'S' THEN 42
          ELSE 98
        END,
        e.firstname,
        e.lastname
      SEPARATOR ';;'
    )
  FROM order_item_assignments oia
  JOIN order_items oi ON oi.id = oia.item_id
  JOIN employees e ON e.id = oia.employee_id
  WHERE oi.order_id = o.id
    AND oi.deleted_at IS NULL
    AND oia.removed_at IS NULL
    AND NOT EXISTS (
      SELECT 1
      FROM order_assignments oa_dup
      WHERE oa_dup.order_id = o.id
        AND oa_dup.employee_id = oia.employee_id
        AND oa_dup.removed_at IS NULL
    )
) AS item_assigned_users

FROM orders o
JOIN order_sources os ON os.id = o.source_id
LEFT JOIN customers cu ON cu.id = o.customer_id
LEFT JOIN order_addresses oa_ship
  ON oa_ship.order_id = o.id AND UPPER(oa_ship.type) = 'SHIPPING'
LEFT JOIN order_addresses oa_bill
  ON oa_bill.order_id = o.id AND UPPER(oa_bill.type) = 'BILLING'
LEFT JOIN custom_orders co
  ON co.production_order_id = o.id
  AND UPPER(os.code) = 'CUSTOM'
LEFT JOIN employees custom_owner
  ON custom_owner.id = co.owner_employee_id
LEFT JOIN employees status_override_employee
  ON status_override_employee.id = o.status_override_by
  AND o.status_override = 1
  AND o.status_override_note = 'Manual status change'
$pendingContactJoinSql
$whereSql

ORDER BY
  CASE
    WHEN o.priority >= 20 THEN 0
    WHEN o.priority >= 10 THEN 1
    ELSE 2
  END ASC,

  CASE
    WHEN o.priority > 0 AND o.priority_date IS NOT NULL THEN 0
    WHEN o.priority > 0 THEN 1
    ELSE 2
  END ASC,

  CASE
    WHEN o.priority > 0 AND o.priority_date IS NOT NULL THEN o.priority_date
    WHEN o.priority > 0 THEN COALESCE(o.production_started_at, o.order_date)
    ELSE NULL
  END ASC,

  COALESCE(o.imported_at, '9999-12-31 23:59:59') ASC,
  COALESCE(o.production_started_at, o.order_date) ASC,
  o.order_date ASC,
  o.id ASC
LIMIT 1000";

if ($isPendingContactView) {
  $sql = preg_replace('/\RORDER BY\R/', "\nORDER BY\n  " . $pendingContactSqlParts['sort'] . ",\n", $sql, 1);
}
$stmt = $conn->prepare($sql);
if (!$stmt) {
  echo '<div class="alert alert-danger">SQL prepare error: ' . htmlspecialchars($conn->error) . '</div>';
  return;
}
// Bind params in correct placeholder order:
// 1) role placeholders in SELECT (2x) come FIRST
// 2) then all WHERE params ($types/$params built above)
$roleVal = $rolePrimaryUI ? $rolePrimaryUI : '__NO_ROLE__';
$bindTypes = 'ss' . $types;
$bindParams = array_merge([$roleVal, $roleVal], $params);
$stmt->bind_param($bindTypes, ...$bindParams);

$stmt->execute();
$res = $stmt->get_result();

$orderRows = [];
$orderIds = [];
while ($row = $res->fetch_assoc()) {
  $orderRows[] = $row;
  $orderIds[] = (int) ($row['id'] ?? 0);
}
if ($ordersFilteredTotal === null) {
  $ordersFilteredTotal = count($orderRows);
}
$ordersAiPriorityMap = ordersPriorityAiMap($conn, $orderRows);

try {
  $orderMultishippingMap = ordersMultishippingMap($conn, $orderIds);
} catch (Throwable $e) {
  $orderMultishippingMap = [];
  echo '<div class="alert alert-danger">Multishipping initialization failed: '
    . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
}

// Order Split grouping: force SPLIT follow-up rows (Q1, Q2, ...) to sit directly
// under their parent order in the rendered list, regardless of where date/id-based
// sorting would otherwise place other unrelated orders in between.
$existingOrderIds = [];
foreach ($orderRows as $row) {
  $existingOrderIds[(int) ($row['id'] ?? 0)] = true;
}

$splitChildrenByParent = [];
$movedSplitChildIds = [];
foreach ($orderRows as $row) {
  $rowMeta = json_decode((string) ($row['source_meta'] ?? ''), true);
  $rowFollowupMeta = (is_array($rowMeta) && !empty($rowMeta['_followup']) && is_array($rowMeta['_followup']))
    ? $rowMeta['_followup']
    : null;
  if (!$rowFollowupMeta || strtoupper((string) ($rowFollowupMeta['type'] ?? '')) !== 'SPLIT') {
    continue;
  }

  $parentId = (int) ($rowFollowupMeta['parent_order_id'] ?? 0);
  if ($parentId > 0 && isset($existingOrderIds[$parentId])) {
    $splitChildrenByParent[$parentId][] = $row;
    $movedSplitChildIds[(int) ($row['id'] ?? 0)] = true;
  }
}

if (!$isPendingContactView && $movedSplitChildIds) {
  $groupedOrderRows = [];
  foreach ($orderRows as $row) {
    $rowId = (int) ($row['id'] ?? 0);
    if (isset($movedSplitChildIds[$rowId])) {
      continue; // re-inserted right after its parent below
    }

    $groupedOrderRows[] = $row;
    if (isset($splitChildrenByParent[$rowId])) {
      foreach ($splitChildrenByParent[$rowId] as $childRow) {
        $groupedOrderRows[] = $childRow;
      }
    }
  }
  $orderRows = $groupedOrderRows;
}

$detailStatusDateRule = $statusDateDetailRules[$detailStatusCode] ?? null;
$detailStatusDates = $detailStatusDateRule
  ? ordersFetchStatusEventDates($conn, $orderIds, [$detailStatusCode])
  : [];

// Počet otvorených objednávok zákazníka musí byť stabilný a nezávislý od
// aktuálneho status tabu či fulltextového vyhľadávania. Používame customer_id,
// aby sa nespojili dvaja rôzni zákazníci s rovnakým menom.
$customerOpenOrderCounts = [];
$visibleCustomerIds = array_values(array_unique(array_filter(array_map(
  static fn(array $row): int => (int) ($row['customer_id'] ?? 0),
  $orderRows
))));
if ($visibleCustomerIds) {
  $customerPlaceholders = implode(',', array_fill(0, count($visibleCustomerIds), '?'));
  $statusPlaceholders = implode(',', array_fill(0, count($defaultHiddenOrderStatuses), '?'));
  $countTypes = str_repeat('i', count($visibleCustomerIds)) . str_repeat('s', count($defaultHiddenOrderStatuses));
  $countParams = array_merge($visibleCustomerIds, $defaultHiddenOrderStatuses);
  $customerCountStmt = $conn->prepare("SELECT customer_id, COUNT(*) AS open_count
    FROM orders
    WHERE customer_id IN ($customerPlaceholders)
      AND status NOT IN ($statusPlaceholders)
    GROUP BY customer_id");
  if ($customerCountStmt) {
    $customerCountStmt->bind_param($countTypes, ...$countParams);
    $customerCountStmt->execute();
    $customerCountResult = $customerCountStmt->get_result();
    while ($customerCountRow = $customerCountResult->fetch_assoc()) {
      $customerOpenOrderCounts[(int) $customerCountRow['customer_id']] = (int) $customerCountRow['open_count'];
    }
    $customerCountStmt->close();
  }
}

$orderDepartmentStatusMap = [];
$quickItemCountsByOrder = [];
if ($orderIds) {
  $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
  $types = str_repeat('i', count($orderIds));
  $stmtDeptStatuses = $conn->prepare("
    SELECT order_id, item_type_code, status, sku, title, custom_label, options_json, internal_options_json
    FROM order_items
    WHERE deleted_at IS NULL
      AND order_id IN ($placeholders)
      AND item_type_code IS NOT NULL
      AND item_type_code <> ''
    ORDER BY order_id ASC, id ASC
  ");

  if ($stmtDeptStatuses) {
    $stmtDeptStatuses->bind_param($types, ...$orderIds);
    $stmtDeptStatuses->execute();
    $resDeptStatuses = $stmtDeptStatuses->get_result();

    $groupsByOrder = [];
    while ($deptRow = $resDeptStatuses->fetch_assoc()) {
      if (ordersIsDiscountItem($deptRow)) {
        continue;
      }
      $orderId = (int)($deptRow['order_id'] ?? 0);
      $itemType = ordersNormalizeDepartmentCode((string)($deptRow['item_type_code'] ?? ''));

      if ($orderId <= 0 || $itemType === '') {
        continue;
      }

      if (!isset($groupsByOrder[$orderId])) {
        $groupsByOrder[$orderId] = [];
      }
      if (!isset($groupsByOrder[$orderId][$itemType])) {
        $groupsByOrder[$orderId][$itemType] = [];
      }

      $groupsByOrder[$orderId][$itemType][] = [
        'status' => strtoupper((string)($deptRow['status'] ?? 'NEW')),
        'sku' => $deptRow['sku'] ?? null,
        'custom_label' => $deptRow['custom_label'] ?? null,
        'options_json' => $deptRow['options_json'] ?? null,
        'internal_options_json' => $deptRow['internal_options_json'] ?? null,
      ];
    }

    $stmtDeptStatuses->close();

    foreach ($groupsByOrder as $orderId => $groups) {
      $orderDepartmentStatusMap[$orderId] = ordersResolveDepartmentStatusesFromGroups($conn, $groups);
      $quickItemCountsByOrder[$orderId] = $quickItemStatusScope === ORDERS_QUICK_ITEM_STATUS_ALL
        ? array_sum(array_map('count', $groups))
        : count($groups[$quickItemStatusScope] ?? []);
    }
  }
}

$deptOptions = [
  -1 => '🌐 All Orders',
  2 => 'Graphics',
  6 => 'Plastics',
  8 => 'Seat Covers',
  9 => 'Fitting',
];
?>
<style>
  .orders-quick-status-department {
    padding: .5rem .75rem;
    border-left: 3px solid #17a2b8;
    background: rgba(23, 162, 184, .12);
  }

  .orders-quick-status-item + .orders-quick-status-department {
    margin-top: .5rem;
  }

  .orders-quick-status-item {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(11rem, 34%);
    align-items: start;
    gap: .5rem 1rem;
    padding: .8rem 0;
  }

  .orders-quick-status-item + .orders-quick-status-item {
    border-top: 1px solid rgba(255, 255, 255, .15);
  }

  .orders-quick-status-item-name {
    overflow-wrap: anywhere;
  }

  @media (max-width: 575.98px) {
    .orders-quick-status-item {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  table td,
  table th {
    vertical-align: middle;
  }

  /* Indikátor duplicitného zákazníka */
  .order-dup-customer-badge {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    font-size: 0.68rem;
    font-weight: 600;
    color: #fd7e14;
    background: rgba(253, 126, 20, 0.15);
    border: 1px solid rgba(253, 126, 20, 0.4);
    border-radius: 10px;
    padding: 1px 6px 1px 5px;
    text-decoration: none;
    white-space: nowrap;
    vertical-align: middle;
    line-height: 1.5;
  }
  .order-dup-customer-badge:hover {
    background: rgba(253, 126, 20, 0.28);
    color: #ffab5e;
    text-decoration: none;
  }
  .order-dup-customer-badge.is-multishipping-trigger {
    color: #67d5e8;
    background: rgba(23, 162, 184, .16);
    border-color: rgba(23, 162, 184, .55);
    cursor: pointer;
  }
  .order-dup-customer-badge.is-multishipping-trigger:hover,
  .order-dup-customer-badge.is-multishipping-trigger:focus-visible {
    color: #a5edf7;
    background: rgba(23, 162, 184, .30);
    border-color: rgba(103, 213, 232, .85);
    text-decoration: none;
  }

  .order-multishipping-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    border: 1px solid rgba(23, 162, 184, .55);
    border-radius: 10px;
    padding: 1px 7px;
    background: rgba(23, 162, 184, .16);
    color: #67d5e8;
    font-size: .68rem;
    font-weight: 700;
    line-height: 1.5;
    white-space: nowrap;
    cursor: pointer;
  }
  .order-multishipping-badge.is-member {
    border-color: rgba(255, 193, 7, .55);
    background: rgba(255, 193, 7, .13);
    color: #ffd55c;
  }
  .order-multishipping-badge:hover { filter: brightness(1.18); }
  .multishipping-candidate {
    border: 1px solid #495057;
    border-radius: 6px;
    padding: 10px 12px;
    margin-bottom: 8px;
    background: rgba(255,255,255,.025);
  }
  .multishipping-candidate.is-blocked { opacity: .62; }

  .tm-highlight {
    background: rgba(255, 193, 7, 0.12) !important;
  }

  .badge-type {
    font-size: 0.85rem;
    padding: .35em .55em;
  }

  .order-detail-row td {
    padding: 0 !important;
    border-top: none !important;
  }

  .detail-wrap {
    display: none;
  }

  /* Detail table - force "air" */
  .detail-wrap table.table-detail>thead>tr>th,
  .detail-wrap table.table-detail>tbody>tr>td {
    padding: .75rem 1rem !important;
    line-height: 1.35 !important;
    vertical-align: middle !important;
  }

  /* trochu väčšie riadky aj vizuálne */
  .detail-wrap table.table-detail>tbody>tr {
    height: 44px;
  }

  /* dark mode borders + head bg */
  .dark-mode .detail-wrap table.table-detail {
    color: #e9ecef;
  }

  .dark-mode .detail-wrap table.table-detail th,
  .dark-mode .detail-wrap table.table-detail td {
    border-color: rgba(255, 255, 255, .12) !important;
  }

  .dark-mode .detail-wrap table.table-detail thead th {
    background: rgba(255, 255, 255, .06) !important;
  }

  /* Väčšie badge iba v order detail */
  .detail-wrap .badge {
    font-size: 1rem !important;
    /* väčší text */
    padding: .55em .9em !important;
    /* viac priestoru */
    border-radius: 10px;
    font-weight: 600;
  }

  .btn-order-action {
    min-width: 72px;
  }

  .order-row {
    cursor: pointer;
    transition: opacity .2s;
  }

  #ordersTable > tbody > .order-row > td {
    transition: background-color 140ms ease;
  }

  @media (hover: hover) {
    #ordersTable > tbody > .order-row:hover > td {
      background-color: rgba(255, 255, 255, 0.075);
    }
  }

  .order-row .btn-toggle-detail:focus-visible {
    outline: 2px solid #3f9eff;
    outline-offset: 2px;
  }

  /* Keď je v tabuľke otvorený riadok — ostatné sa stlmia */
  #ordersTable.table-has-open .order-row:not(.order-row-open) {
    opacity: 0.35;
  }

  #ordersTable.table-has-open .order-detail-row {
    opacity: 1 !important;
  }

  /* Otvorený riadok — výrazný highlight */
  #ordersTable .order-row.order-row-open>td {
    background-image: linear-gradient(90deg, rgba(63, 158, 255, 0.24), rgba(63, 158, 255, 0.11)) !important;
    border-top: 1px solid rgba(63, 158, 255, 0.45) !important;
    border-bottom: 1px solid rgba(63, 158, 255, 0.45) !important;
    box-shadow: inset 4px 0 0 #3f9eff;
    opacity: 1 !important;
  }

  #ordersTable .order-row.order-row-open>td:first-child {
    border-left: 1px solid rgba(63, 158, 255, 0.45) !important;
  }

  #ordersTable .order-row.order-row-open>td:last-child {
    border-right: 1px solid rgba(63, 158, 255, 0.45) !important;
  }

  /* Detail riadok pod otvoreným — vizuálne "lepí" sa naň */
  #ordersTable .order-row-open+.order-detail-row>td {
    border-top: none !important;
    background: rgba(63, 158, 255, 0.035);
    box-shadow: inset 4px 0 0 #3f9eff, 0 3px 0 rgba(63, 158, 255, 0.22);
  }

  .orders-import-day-separator-row>td {
    padding: 7px 0 6px !important;
    border-top: 0 !important;
    border-bottom: 0 !important;
    background: #171b20 !important;
  }

  .orders-import-day-separator {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #9ed6ff;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    white-space: nowrap;
  }

  .orders-import-day-separator::before,
  .orders-import-day-separator::after {
    content: "";
    flex: 1 1 auto;
    height: 1px;
    background: linear-gradient(90deg, rgba(63, 158, 255, .12), rgba(63, 158, 255, .72));
  }

  .orders-import-day-separator::after {
    background: linear-gradient(90deg, rgba(63, 158, 255, .72), rgba(63, 158, 255, .12));
  }

  .btn-copy-inline {
    background: transparent;
    border: none;
    color: #adb5bd;
    cursor: pointer;
    padding: 0 4px;
  }

  .btn-copy-inline:hover {
    color: #17a2b8;
  }

  .btn-copy-inline.copy-success {
    color: #5ee28a !important;
    text-shadow: 0 0 8px rgba(94, 226, 138, .55);
  }

  .btn-delete-tracking:hover {
    background: #dc3545;
    color: white;
  }

  .production-note-textarea {
    background: rgba(255, 255, 255, 0.06) !important;
    border: 1px solid rgba(255, 255, 255, 0.2) !important;
    color: #fff !important;
  }

  .production-note-textarea:focus {
    background: rgba(255, 255, 255, 0.10) !important;
    border-color: #17a2b8 !important;
    box-shadow: 0 0 0 0.1rem rgba(23, 162, 184, .25);
  }

  .assigned-users {
    display: flex;
    align-items: center;
    justify-content: center;
    /* 👈 toto pridaj */
    gap: 4px;
    white-space: nowrap;
    width: 100%;
  }

  .order-workflow-people {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    min-width: 34px;
    white-space: nowrap;
  }

  .order-workflow-person {
    width: 28px;
    height: 28px;
    flex: 0 0 28px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 2px solid rgba(23, 162, 184, .9);
    border-radius: 50%;
    background: #33414a;
    color: #fff;
    object-fit: cover;
    font-size: .68rem;
    font-weight: 800;
    line-height: 1;
    box-shadow: 0 0 0 2px rgba(23, 162, 184, .12);
  }

  .order-workflow-person.is-override {
    border-color: #ffc107;
    box-shadow: 0 0 0 2px rgba(255, 193, 7, .14);
  }

  .order-workflow-person.is-owner.is-override {
    border-color: #9b7cff;
    box-shadow: 0 0 0 2px rgba(155, 124, 255, .18);
  }

  .assigned-avatar,
  .assigned-more {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.72rem;
    font-weight: 700;
    cursor: default;
    border: 1px solid rgba(255, 255, 255, .22);
  }

  .assigned-primary {
    background: rgba(23, 162, 184, .35);
    color: #fff;
  }

  .assigned-collab {
    background: rgba(108, 117, 125, .45);
    color: #fff;
  }

  .assigned-more {
    background: rgba(255, 255, 255, .12);
    color: #ddd;
  }

  .assigned-photo {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    object-fit: cover;
    border: 1px solid rgba(255, 255, 255, .22);
  }

  .assigned-photo.assigned-primary {
    border-color: #17a2b8;
  }

  .assigned-photo.assigned-collab {
    border-color: rgba(255, 255, 255, .35);
  }

  .assigned-photo.is-mine,
  .assigned-avatar.is-mine {
    border: 2px solid #35d07f;
    box-shadow: 0 0 0 2px rgba(53, 208, 127, .18);
  }

  .order-in-progress {
    background: rgba(23, 162, 184, 0.12) !important;
    box-shadow: inset 4px 0 0 #17a2b8;
  }

  .order-priority-high {
    background: rgba(255, 193, 7, 0.10) !important;
    box-shadow: inset 4px 0 0 rgba(255, 193, 7, 0.65);
  }

  .order-priority-urgent {
    background: rgba(220, 53, 69, 0.12) !important;
    box-shadow: inset 4px 0 0 rgba(220, 53, 69, 0.75);
  }

  .order-pending {
    background: rgba(111, 66, 193, 0.10) !important;
    box-shadow: inset 4px 0 0 rgba(111, 66, 193, 0.70);
    opacity: 0.82;
  }

  #ordersTable .order-row.order-customs-id-missing:not(.order-row-open)>td {
    background-image: linear-gradient(90deg, rgba(220, 53, 69, .25), rgba(255, 193, 7, .16)) !important;
    border-top-color: rgba(255, 87, 87, .72) !important;
    border-bottom-color: rgba(255, 87, 87, .72) !important;
  }

  #ordersTable .order-row.order-customs-id-missing:not(.order-row-open)>td:first-child {
    box-shadow: inset 6px 0 0 #ff3b3b;
  }

  .order-customs-id-warning {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    margin-top: 3px;
    padding: 2px 6px;
    border: 1px solid rgba(255, 87, 87, .85);
    border-radius: 999px;
    background: rgba(220, 53, 69, .28);
    color: #fff;
    font-size: .68rem;
    font-weight: 800;
    line-height: 1.2;
    white-space: nowrap;
  }

  /* Order Split (Q1, Q2, ...) child rows: visually attach to the parent order above them */
  .order-split-child-row {
    background: rgba(255, 193, 7, 0.07) !important;
    box-shadow: inset 4px 0 0 rgba(255, 193, 7, 0.55);
  }

  .order-split-child-row>td {
    border-top: none !important;
  }

  .order-split-arrow {
    color: #ffc107;
    font-weight: 700;
    margin-right: 4px;
  }

  .btn-outline-pending {
    color: #a78bfa;
    border-color: #6f42c1;
    background: transparent;
  }

  .btn-outline-pending:hover {
    background: rgba(111, 66, 193, 0.20);
    border-color: #a78bfa;
    color: #c4b5fd;
  }

  .orders-status-cell {
    vertical-align: middle !important;
  }

  .orders-status-layout {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .orders-status-content {
    flex: 1;
  }

  .orders-ai-priority-warning {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    border: 1px solid #ffc107;
    border-radius: 50%;
    background: #ffc107;
    color: #212529;
    font-size: 15px;
    font-weight: 800;
    line-height: 1;
    cursor: help;
  }

  .orders-priority-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 28px;
    padding: 4px 10px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    border-width: 1px;
    border-radius: .2rem;
  }

  .orders-status-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 28px;
    padding: 4px 12px;
    border: 1px solid transparent;
    border-radius: .2rem;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.2;
    white-space: nowrap;
    box-shadow: inset 0 -1px 0 rgba(0, 0, 0, .14);
  }

  .orders-priority-chip.badge-danger {
    color: #dc3545;
    background: transparent;
    border: 1px solid #dc3545;
  }

  .orders-priority-chip.badge-warning {
    color: #ffc107;
    background: transparent;
    border: 1px solid #ffc107;
  }

  .orders-priority-chip.badge-success {
    color: #6b6767;
    background: transparent;
    border: 1px solid #6b6767;
  }

  .orders-priority-chip.priority-badge-clickable {
    cursor: pointer;
  }

  .assigned-avatar-wrap {
    position: relative;
    display: inline-flex;
    width: 28px;
    height: 28px;
  }

  .btn-remove-assignment {
    position: absolute;
    top: -6px;
    right: -6px;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    border: 1px solid rgba(255, 255, 255, .45);
    background: #dc3545;
    color: #fff;
    font-size: 11px;
    line-height: 13px;
    padding: 0;
    display: none;
    cursor: pointer;
  }

  .assigned-avatar-wrap:hover .btn-remove-assignment {
    display: block;
  }

  .table td,
  .table th {
    vertical-align: middle !important;
  }

  /* ── Quick-tab lišta ─────────────────────────────────────────────────── */
  .orders-quicktabs {
    display: flex;
    align-items: flex-end;
    flex-wrap: nowrap;
    overflow-x: auto;
    overflow-y: hidden;
    background: transparent;
    padding: 8px 12px 0 12px;
    gap: 3px;
    border-bottom: 2px solid rgba(255, 255, 255, 0.12);
    z-index: 900;
  }

  .orders-quicktabs .qtab {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 16px;
    font-size: 12.5px;
    font-weight: 400;
    color: rgba(255, 255, 255, 0.45);
    background: rgba(255, 255, 255, 0.05);
    border: 1px solid rgba(255, 255, 255, 0.10);
    border-bottom: none;
    border-radius: 5px 5px 0 0;
    cursor: pointer;
    text-decoration: none;
    white-space: nowrap;
    margin-bottom: -2px;
    transition: background .15s, color .15s, border-color .15s;
  }

  .orders-quicktabs .qtab:hover {
    background: rgba(255, 255, 255, 0.10);
    color: rgba(255, 255, 255, 0.75);
    border-color: rgba(255, 255, 255, 0.18);
    text-decoration: none;
  }

  .orders-quicktabs .qtab.active {
    font-weight: 600;
    color: #fff;
    background: rgba(255, 255, 255, 0.10);
    border-color: rgba(255, 255, 255, 0.20);
    border-bottom: 2px solid var(--status-color, #3f9eff);
    padding-bottom: 9px;
    text-decoration: none;
  }

  .orders-quicktabs .qtab .qtab-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 9px;
    font-size: 10px;
    font-weight: 700;
    background: var(--status-color, #dc3545);
    color: var(--status-text-color, #fff);
  }

  .orders-quicktabs .qtab.is-empty {
    opacity: .38;
    filter: saturate(.35);
  }

  .orders-quicktabs .qtab.is-empty:hover,
  .orders-quicktabs .qtab.is-empty:focus {
    opacity: .7;
    filter: saturate(.7);
  }

  .orders-quicktabs .qtab.is-empty.active {
    opacity: .82;
    filter: saturate(.8);
  }

  .orders-quicktabs .qtab.has-orders {
    color: rgba(255, 255, 255, .88);
    background: rgba(255, 255, 255, .085);
    border-color: rgba(255, 255, 255, .17);
    box-shadow: inset 0 2px 0 color-mix(in srgb, var(--status-color, #6c757d) 60%, transparent);
  }

  .orders-quicktabs .qtab.has-orders .qtab-badge {
    box-shadow: 0 0 0 2px rgba(255, 255, 255, .10),
                0 0 8px color-mix(in srgb, var(--status-color, #6c757d) 55%, transparent);
  }

  .orders-tab-stack {
    position: sticky;
    top: calc(var(--orders-sticky-top) + var(--orders-header-h));
    z-index: 1000;
    background: #343a40;
  }

  .orders-tab-stack .orders-quicktabs {
    position: static;
    top: auto;
  }

  .orders-item-tabs {
    padding-top: 4px;
    background: rgba(0, 0, 0, .12);
  }

  .orders-product-tabs {
    flex-wrap: wrap;
    padding-top: 4px;
    padding-bottom: 4px;
  }

  .orders-product-tabs .qtab {
    margin-bottom: 0;
    color: rgba(255, 255, 255, .88);
  }

  .orders-tab-row-label {
    position: sticky;
    left: 0;
    z-index: 2;
    align-self: stretch;
    display: inline-flex;
    align-items: center;
    padding: 0 10px;
    color: rgba(255, 255, 255, .58);
    background: #343a40;
    border-right: 1px solid rgba(255, 255, 255, .12);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .08em;
    text-transform: uppercase;
    white-space: nowrap;
  }

  .orders-item-tabs .orders-tab-row-label {
    background: #30353a;
  }

  /* Department status rows use a compact grid for every department, so
     custom status lists do not create a horizontal scrollbar. */
  .orders-item-tabs {
    display: grid;
    grid-template-columns: auto repeat(12, minmax(0, 1fr));
    grid-auto-flow: row;
    align-items: stretch;
    gap: 3px;
    overflow: visible;
    padding-bottom: 4px;
  }

  .orders-item-tabs .orders-tab-row-label {
    grid-column: 1;
    grid-row: 1 / span var(--orders-item-tab-rows, 1);
  }

  .orders-item-tabs .qtab {
    min-width: 0;
    justify-content: center;
    padding: 7px 5px;
    margin-bottom: 0;
    white-space: normal;
    text-align: center;
    line-height: 1.15;
  }

  .orders-quicktabs .qtab.orders-print-filter-tab {
    --status-color: #17a2b8;
    --status-text-color: #102529;
    flex-direction: column;
    gap: 3px;
    color: #e2f5f8;
    background: rgba(23, 162, 184, .14);
    border-color: rgba(23, 162, 184, .45);
  }

  .orders-quicktabs .qtab.orders-print-filter-tab:hover,
  .orders-quicktabs .qtab.orders-print-filter-tab.active {
    background: rgba(23, 162, 184, .25);
  }

  .orders-print-filter-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 2px 4px;
    max-width: 100%;
  }

  .orders-print-filter-selection {
    max-width: 100%;
    overflow-wrap: anywhere;
    font-size: 11px;
    color: #c4eaf0;
  }

  @media (max-width: 1399.98px) {
    .orders-item-tabs {
      grid-template-columns: auto repeat(6, minmax(0, 1fr));
    }

    .orders-item-tabs .orders-tab-row-label {
      grid-row: 1 / span var(--orders-item-tab-rows-medium, 1);
    }

    .orders-overall-tabs {
      display: grid;
      grid-template-columns: auto repeat(8, minmax(0, 1fr));
      grid-auto-flow: row;
      align-items: stretch;
      gap: 3px;
      overflow: visible;
      padding-bottom: 4px;
    }

    .orders-overall-tabs .orders-tab-row-label {
      grid-column: 1;
      grid-row: 1 / span var(--orders-overall-tab-rows-medium, 1);
    }

    .orders-overall-tabs .qtab {
      min-width: 0;
      justify-content: center;
      padding: 7px 5px;
      margin-bottom: 0;
      white-space: normal;
      text-align: center;
      line-height: 1.15;
    }
  }

  @media (max-width: 1199.98px) {
    .orders-overall-tabs {
      grid-template-columns: auto repeat(6, minmax(0, 1fr));
    }

    .orders-overall-tabs .orders-tab-row-label {
      grid-row: 1 / span var(--orders-overall-tab-rows-narrow, 1);
    }
  }

  @media (max-width: 767.98px) {
    .orders-overall-tabs,
    .orders-item-tabs {
      grid-template-columns: auto repeat(3, minmax(0, 1fr));
    }

    .orders-overall-tabs .orders-tab-row-label {
      grid-row: 1 / span var(--orders-overall-tab-rows-small, 1);
    }

    .orders-item-tabs .orders-tab-row-label {
      grid-row: 1 / span var(--orders-item-tab-rows-small, 1);
    }
  }

  .orders-quicktabs .qtab .qtab-badge.badge-purple {
    background: #6f42c1;
  }

  .orders-quicktabs .qtab .qtab-badge.badge-info {
    background: #17a2b8;
  }

  /* ── Filter collapse bar ────────────────────────────────────────────── */
  .orders-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 6px 12px;
    background: rgba(0, 0, 0, .12);
    border-bottom: 1px solid rgba(255, 255, 255, .06);
    min-height: 38px;
    flex-wrap: wrap;
    gap: 6px;
    z-index: 898;
  }

  .orders-toolbar .active-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
    flex: 1;
  }

  /* Include contact filters in the measured sticky toolbar, even when they wrap. */
  .orders-toolbar .pending-contact-filters {
    flex-basis: 100%;
    margin: 0;
  }

  #ordersFilterCollapse {
    border-bottom: 1px solid rgba(255, 255, 255, .07);
  }

  /* ── Sticky thead ───────────────────────────────────────────────────── */
  :root {
    --orders-sticky-top: 50px;
    --orders-header-h: 58px;
    --orders-tabs-h: 42px;
    --orders-toolbar-h: 38px;
    --orders-table-head-top: calc(var(--orders-sticky-top) + var(--orders-header-h) + var(--orders-tabs-h) + var(--orders-toolbar-h));
  }

  /* Vypnute scroll anchoring - prehliadac by inak pri zbaleni/rozbaleni
     filtra sam potichu upravoval scroll poziciu (aby "vizualne" nic neskoclo),
     co v kombinacii so sticky theadom sposobovalo, ze hlavicka skoncila
     na nespravnom mieste (napr. medzi riadkami tabulky). */
  .orders-search-header,
  .orders-tab-stack,
  .orders-quicktabs,
  .orders-toolbar,
  #ordersFilterCollapse,
  #ordersTableWrap {
    overflow-anchor: none;
  }

  /* Search header (hore, nad quick tabs) sticky */
  .orders-search-header {
    position: sticky;
    top: var(--orders-sticky-top);
    z-index: 1001;
    background: #343a40;
  }

  .orders-search-header .orders-page-title {
    font-size: 1.75rem;
    font-weight: 500;
    line-height: 1.2;
  }

  /* Quick tabs sticky pod search headerom */
  .orders-quicktabs {
    position: static;
    background: #343a40;
  }

  /* Filter toolbar sticky pod tabs */
  .orders-toolbar {
    position: sticky;
    top: calc(var(--orders-sticky-top) + var(--orders-header-h) + var(--orders-tabs-h));
    z-index: 999;
    background: #2f343a;
  }

  /* Rozbalený filter - NIE je sticky, scrolluje sa spolu s tabuľkou.
     Prilepené (sticky) ostávajú len search header, quick tabs a toolbar. */
  #ordersFilterCollapse {
    background: #2f343a;
  }

  /* Table wrapper bez vnútorného scrollbaru */
  #ordersTableWrap {
    overflow-x: visible;
    overflow-y: visible;
    max-height: none;
    margin-top: -2px;
  }

  /* Table header sticky pod tabs + toolbar.
   Rozbalený filter už nie je sticky, takže neovplyvňuje offset thead-u. */
  #ordersTableWrap>table#ordersTable>thead>tr>th {
    position: sticky;
    top: var(--orders-table-head-top);
    z-index: 897;
    background: #343a40;
    color: #fff;
    box-shadow: 0 1px 0 rgba(255, 255, 255, .12);
  }

  /* ────────────────────────────────────────────────────────────────────── */
</style>

<div class="card card-dark">
  <div class="card-header orders-search-header d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
    <h3 class="card-title orders-page-title mb-0">
      Orders
      <?php if ($dpt === 6): ?><span class="badge badge-warning ml-2">T/M highlighted</span><?php endif; ?>
    </h3>

    <form method="get" class="mb-0" style="min-width:320px; max-width:520px; flex:1;">
      <input type="hidden" name="page" value="<?= htmlspecialchars($page) ?>" />
      <?php if ($isPendingContactView): ?>
        <input type="hidden" name="status" value="PENDING">
        <input type="hidden" name="pending_contact" value="<?= pendingContactEscape($fPendingContact) ?>">
      <?php endif; ?>

      <div class="input-group input-group-sm <?= fActive($fQ) ?>">
        <input class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($fQ) ?>"
          placeholder="Order #, product, SKU, customer, email, invoice, tracking…" />

        <div class="input-group-append">
          <button class="btn btn-primary btn-sm" type="submit">
            <i class="fas fa-search"></i>
          </button>

          <?php if ($fQ !== ''): ?>
            <?php
            $clearQ = $_GET;
            unset($clearQ['q']);
            $clearQ['page'] = $page;
            ?>
            <a class="btn btn-secondary btn-sm" href="?<?= htmlspecialchars(http_build_query($clearQ)) ?>">
              <i class="fas fa-times"></i>
            </a>
          <?php endif; ?>
        </div>
      </div>
    </form>
  </div>

  <?php
  // ── Quick-tab helpers ────────────────────────────────────────────────────
  // Quick print filters are shared across status tabs.
  function qtabIsActive(array $tabParams): bool
  {
    global $fExcludeStatuses, $printedRibsFilterActive;
    $filterKeys = ['status', 'date_mode', 'item_status', 'item_department', 'traffic_department', 'traffic_state', 'exclude_status', 'source', 'country', 'payment', 'shipping', 'priority', 'priority_due', 'date_from', 'date_to', 'worker', 'dept', 'cat', 'type', 'q', 'print_printer', 'item_feature', 'pending_contact'];
    foreach ($tabParams as $k => $v) {
      $actualValue = $k === 'exclude_status' ? $fExcludeStatuses : ($_GET[$k] ?? '');
      if ((string)$actualValue !== (string)$v)
        return false;
    }
    foreach ($filterKeys as $k) {
      if (array_key_exists($k, $tabParams) || ($k === 'item_feature' && $printedRibsFilterActive)) {
        continue;
      }
      if (!empty($_GET[$k]))
        return false;
    }
    return true;
  }
  function qtabUrl(array $tabParams): string
  {
    global $printedRibsFilterActive;
    $current = $_GET;
    foreach (['status', 'date_mode', 'item_status', 'item_department', 'traffic_department', 'traffic_state', 'exclude_status', 'source', 'country', 'payment', 'shipping', 'priority', 'priority_due', 'date_from', 'date_to', 'worker', 'dept', 'cat', 'type', 'q', 'print_printer', 'pending_contact'] as $k) {
      unset($current[$k]);
    }
    if (!$printedRibsFilterActive) {
      unset($current['item_feature']);
    }
    if (isset($tabParams['exclude_status']) && !empty($current['customer_id'])) {
      $current['customer_scope'] = 'open';
    }
    $qs = http_build_query(array_merge($current, $tabParams));
    return '?' . ($qs ?: '');
  }
  // taby v hornej časti
  $quickTabs = [
    ['id' => 'open_orders', 'label' => 'Open Orders', 'params' => ['exclude_status' => implode(',', $defaultHiddenOrderStatuses)], 'count' => $openOrdersCount, 'color' => '#6c757d', 'text_color' => ordersContrastColor('#6c757d')],
  ];
  foreach (ordersGetOrderTabBarStatusDefinitions($conn, (int)$dpt) as $code => $meta) {
    $quickTabs[] = [
      'id' => 'order_' . strtolower($code),
      'label' => (string)($meta['label'] ?? $code),
      'params' => ['status' => $code],
      'count' => (int)($quickTabCounts[$code] ?? 0),
      'color' => (string)($meta['color'] ?? '#6c757d'),
      'text_color' => ordersContrastColor((string)($meta['color'] ?? '#6c757d')),
    ];
  }
/*
  if ($pendingContactsReady) {
    $pendingShortcut = [
      'id' => 'pending_contact_todo', 'label' => 'Pending: to contact',
      'params' => ['status' => 'PENDING', 'pending_contact' => 'todo'],
      'count' => $pendingGlobalCounts['todo'], 'color' => '#ffc107', 'text_color' => '#212529',
    ];
    // Place the contact shortcut immediately after the Pending status tab.
    $pendingTabIndex = array_search('order_pending', array_column($quickTabs, 'id'), true);
    array_splice($quickTabs, $pendingTabIndex === false ? count($quickTabs) : $pendingTabIndex + 1, 0, [$pendingShortcut]);
  }
*/
  $itemQuickTabs = [];
  $itemQuickTabDefinitions = ordersGetItemTabBarStatusDefinitionsForPosition($conn, (int)$dpt);
  $itemQuickTabDepartments = [];
  foreach ($itemQuickTabDefinitions as $meta) {
    $department = ordersNormalizeDepartmentCode((string)($meta['department'] ?? ''));
    if ($department !== '') {
      $itemQuickTabDepartments[$department] = true;
    }
  }
  $showDepartmentInItemTabLabel = count($itemQuickTabDepartments) !== 1;

  foreach ($itemQuickTabDefinitions as $meta) {
    $department = ordersNormalizeDepartmentCode((string)($meta['department'] ?? ''));
    $code = strtoupper(trim((string)($meta['code'] ?? '')));
    if ($department === '' || $code === '') {
      continue;
    }

    $itemQuickTabs[] = [
      'id' => 'item_' . strtolower($department . '_' . $code),
      'label' => ($showDepartmentInItemTabLabel ? $department . ' - ' : '') . (string)($meta['label'] ?? $code),
      'params' => ['item_department' => $department, 'item_status' => $code, 'exclude_status' => implode(',', $defaultHiddenOrderStatuses)],
      'count' => (int)($itemQuickTabCounts[$department][$code] ?? 0),
      'color' => (string)($meta['color'] ?? '#6c757d'),
      'text_color' => ordersContrastColor((string)($meta['color'] ?? '#6c757d')),
    ];
  }

  $itemQuickTabGroupLabel = 'Item Statuses';
  if (count($itemQuickTabDepartments) === 1) {
    $onlyItemQuickTabDepartment = (string)array_key_first($itemQuickTabDepartments);
    $itemQuickTabGroupLabel = $itemDepartmentLabels[$onlyItemQuickTabDepartment] ?? $onlyItemQuickTabDepartment;
  }
  $quickTabCount = count($quickTabs);
  $quickTabRowsMedium = max(1, (int) ceil($quickTabCount / 8));
  $quickTabRowsNarrow = max(1, (int) ceil($quickTabCount / 6));
  $quickTabRowsSmall = max(1, (int) ceil($quickTabCount / 3));

  $showPrintFilterTab = in_array($dpt, [2, 4], true); // Graphics and Production
  $printFilterCount = (int) ($fPrintMat !== '') + (int) ($fPrintFin !== '') + (int) $printedRibsFilterActive;
  $printFilterMaterial = $fPrintMat !== '' ? $fPrintMat : 'All';
  $printFilterFinish = $fPrintFin !== '' ? $fPrintFin : 'All';
  $printFilterSelection = [];
  if ($fPrintMat !== '' || $fPrintFin !== '') {
    $printFilterSelection[] = "$printFilterMaterial / $printFilterFinish";
  }
  if ($printedRibsFilterActive) {
    $printFilterSelection[] = 'Printed Ribs';
  }
  $printFilterLabel = "Print filters. Material: $printFilterMaterial. Finish: $printFilterFinish"
    . ($printedRibsFilterActive ? '. Printed Ribs selected' : '');
  $itemQuickTabCount = count($itemQuickTabs) + (int) $showPrintFilterTab;
  $itemQuickTabRows = max(1, (int) ceil($itemQuickTabCount / 12));
  $itemQuickTabRowsMedium = max(1, (int) ceil($itemQuickTabCount / 6));
  $itemQuickTabRowsSmall = max(1, (int) ceil($itemQuickTabCount / 3));

  /* Product tabs temporarily disabled pending team feedback.
  $productQuickTabs = [];
  foreach (['T' => 'TFP / Trim Kits', 'M' => 'Bike Mats', 'TM' => 'TFP + Bike Mats'] as $typeCode => $label) {
    $productQuickTabs[] = [
      'label' => $label,
      'params' => ['type' => $typeCode, 'exclude_status' => implode(',', $defaultHiddenOrderStatuses)],
      'count' => $productQuickTabCounts[$typeCode],
    ];
  }
  */
  ?>

  <div class="orders-tab-stack">
    <div class="orders-quicktabs orders-overall-tabs"
      style="--orders-overall-tab-rows-medium: <?= (int) $quickTabRowsMedium ?>; --orders-overall-tab-rows-narrow: <?= (int) $quickTabRowsNarrow ?>; --orders-overall-tab-rows-small: <?= (int) $quickTabRowsSmall ?>;"
      aria-label="Overall order statuses">
      <span class="orders-tab-row-label">Overall</span>
      <?php foreach ($quickTabs as $tab): ?>
        <a href="<?= htmlspecialchars(qtabUrl($tab['params'])) ?>"
          class="qtab <?= qtabIsActive($tab['params']) ? 'active' : '' ?> <?= (int)$tab['count'] === 0 ? 'is-empty' : 'has-orders' ?>"
          style="--status-color:<?= htmlspecialchars($tab['color'], ENT_QUOTES, 'UTF-8') ?>;--status-text-color:<?= htmlspecialchars($tab['text_color'], ENT_QUOTES, 'UTF-8') ?>">
          <?= htmlspecialchars($tab['label']) ?>
          <span class="qtab-badge"><?= (int)$tab['count'] ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <?php if ($itemQuickTabs || $showPrintFilterTab): ?>
      <div class="orders-quicktabs orders-item-tabs"
        style="--orders-item-tab-rows: <?= (int) $itemQuickTabRows ?>; --orders-item-tab-rows-medium: <?= (int) $itemQuickTabRowsMedium ?>; --orders-item-tab-rows-small: <?= (int) $itemQuickTabRowsSmall ?>;"
        aria-label="<?= $showPrintFilterTab ? 'Department item statuses and print filters' : 'Department item statuses' ?>">
        <span class="orders-tab-row-label"><?= htmlspecialchars($itemQuickTabs ? $itemQuickTabGroupLabel : ($dpt === 2 ? 'Graphics' : 'Production')) ?></span>
        <?php if ($showPrintFilterTab): ?>
          <button type="button" class="qtab orders-print-filter-tab<?= $printFilterCount > 0 ? ' active' : '' ?>"
            id="ordersPrintFilterTab" aria-haspopup="dialog" aria-controls="ordersPrintFiltersModal"
            <?php if ($printFilterCount > 0): ?>
              aria-label="<?= htmlspecialchars($printFilterLabel, ENT_QUOTES, 'UTF-8') ?>"
            <?php endif; ?>>
            <span class="orders-print-filter-heading">
              <i class="fas fa-print" aria-hidden="true"></i>
              <span>Print filters</span>
              <?php if ($printFilterCount > 0): ?>
                <span class="qtab-badge" aria-hidden="true"><?= $printFilterCount ?></span>
              <?php endif; ?>
            </span>
            <?php if ($printFilterCount > 0): ?>
              <span class="orders-print-filter-selection"><?= htmlspecialchars(implode(' · ', $printFilterSelection), ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php foreach ($itemQuickTabs as $tab): ?>
          <a href="<?= htmlspecialchars(qtabUrl($tab['params'])) ?>"
            class="qtab <?= qtabIsActive($tab['params']) ? 'active' : '' ?> <?= (int)$tab['count'] === 0 ? 'is-empty' : 'has-orders' ?>"
            style="--status-color:<?= htmlspecialchars($tab['color'], ENT_QUOTES, 'UTF-8') ?>;--status-text-color:<?= htmlspecialchars($tab['text_color'], ENT_QUOTES, 'UTF-8') ?>">
            <?= htmlspecialchars($tab['label']) ?>
            <span class="qtab-badge"><?= (int)$tab['count'] ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php /* Product tabs temporarily disabled pending team feedback.
    <div class="orders-quicktabs orders-product-tabs" aria-label="Product filters for open orders">
      <span class="orders-tab-row-label">Products</span>
      <?php foreach ($productQuickTabs as $tab): ?>
        <a href="<?= htmlspecialchars(qtabUrl($tab['params']), ENT_QUOTES, 'UTF-8') ?>"
          class="qtab <?= qtabIsActive($tab['params']) ? 'active' : '' ?> <?= (int)$tab['count'] === 0 ? 'is-empty' : 'has-orders' ?>"
          style="--status-color:#ffc107;--status-text-color:#212529" title="Open orders: <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>">
          <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
          <span class="qtab-badge"><?= (int)$tab['count'] ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    */ ?>
  </div>

  <div class="card-body">

    <?php
    // ── Pomocná funkcia pre <option> ─────────────────────────────────────────
    function fOpt(string $val, string $label, string $current): string
    {
      $sel = ($current === $val) ? ' selected' : '';
      return '<option value="' . htmlspecialchars($val) . '"' . $sel . '>' . htmlspecialchars($label) . '</option>';
    }


    // ── Zostavenie zoznamu aktívnych filtrov pre badge ───────────────────────
    // Každý záznam: [ 'label' => 'Status', 'value' => 'IN_PROGRESS', 'display' => 'In Progress' ]
    // Ak chceš pridať nový filter do badgu, pridaj sem ďalší riadok.
    $activeFilterBadges = [];
    if ($fPendingContact !== 'all')
      $activeFilterBadges[] = ['label' => 'Contact', 'display' => pendingContactFilters()[$fPendingContact]];
    if ($fStatus !== '')
      $activeFilterBadges[] = ['label' => 'Status', 'display' => str_replace('_', ' ', $fStatus)];
    if ($fDateMode === 'status' && ($fDateFrom !== '' || $fDateTo !== '') && $dateModeStatusLabel !== '')
      $activeFilterBadges[] = ['label' => 'Date by', 'display' => $dateModeStatusLabel];
    if ($fItemStatus !== '' && $fItemDepartment !== '')
      $activeFilterBadges[] = [
        'label' => $fItemDepartment . ' item status',
        'display' => ordersGetStatusLabel($conn, 'item', $fItemStatus, $fItemDepartment),
      ];
    if ($fTrafficDepartment !== '' && $fTrafficState !== '')
      $activeFilterBadges[] = [
        'label' => $fTrafficDepartment . ' traffic',
        'display' => $fTrafficState === 'unfinished' ? 'Unfinished work' : 'Active work',
      ];
    if ($fSource !== '')
      $activeFilterBadges[] = ['label' => 'Source', 'display' => $fSource];
    if ($fPriority !== '')
      $activeFilterBadges[] = ['label' => 'Priority', 'display' => ($priorityOptions[(int) $fPriority] ?? $fPriority)];
    if ($fPriorityDue !== '')
      $activeFilterBadges[] = ['label' => 'Priority date', 'display' => 'Today / overdue'];
    if ($fQ !== '')
      $activeFilterBadges[] = ['label' => 'Search', 'display' => '"' . $fQ . '"'];
    if ($fCustomerId > 0)
      $activeFilterBadges[] = [
        'label' => 'Customer',
        'display' => $filteredCustomerName . ($fCustomerScope === 'all' ? ' · All history' : ' · Open only'),
      ];
    if ($fCat !== '')
      $activeFilterBadges[] = ['label' => 'Category', 'display' => $fCat];
    if ($fType !== '')
      $activeFilterBadges[] = ['label' => 'Type', 'display' => $itemTypeFilterLabels[$fType]];
    if ($fWorker > 0)
      $activeFilterBadges[] = ['label' => 'Worker', 'display' => ($workerOptions[$fWorker] ?? ('#' . $fWorker))];
    if ($fCountry !== '')
      $activeFilterBadges[] = ['label' => 'Country', 'display' => $fCountry];
    if ($fPayment !== '')
      $activeFilterBadges[] = ['label' => 'Payment', 'display' => $fPayment];
    if ($fShipping !== '')
      $activeFilterBadges[] = ['label' => 'Shipping', 'display' => $fShipping];
    if ($fDateFrom !== '')
      $activeFilterBadges[] = ['label' => 'From', 'display' => $fDateFrom];
    if ($fDateTo !== '')
      $activeFilterBadges[] = ['label' => 'To', 'display' => $fDateTo];
    if ($fDept > 0)
      $activeFilterBadges[] = ['label' => 'Dept', 'display' => ($deptOptions[$fDept] ?? $fDept)];
    if ($fPrinter !== '')
      $activeFilterBadges[] = ['label' => '🖨️ Printer', 'display' => $fPrinter];
    if ($fPrintMat !== '')
      $activeFilterBadges[] = ['label' => '🧱 Material', 'display' => $fPrintMat];
    if ($fPrintFin !== '')
      $activeFilterBadges[] = ['label' => '✨ Finish', 'display' => $fPrintFin];
    if ($fItemFeature !== '')
      $activeFilterBadges[] = ['label' => 'Item option', 'display' => ($itemFeatureOptions[$fItemFeature] ?? $fItemFeature)];

    // Pomocná funkcia — CSS trieda pre aktívne pole
    // Vracia 'filter-active' ak hodnota nie je prázdna, inak ''
    function fActive(string $val): string
    {
      return $val !== '' ? 'filter-active' : '';
    }
    function fActiveDept(int $val): string
    {
      return $val > 0 ? 'filter-active' : '';
    }
    ?>

    <style>
      /* Filter panel — AdminLTE dark mode */
      #ordersFilterForm .filter-panel {
        background: rgba(255, 255, 255, .04);
        border: 1px solid rgba(255, 255, 255, .09);
        border-radius: 6px;
        padding: 14px 16px 4px 16px;
        margin-bottom: 10px;
      }

      /* Rovnomerná mriežka — 8 stĺpcov */
      #ordersFilterForm .filter-grid {
        display: grid;
        grid-template-columns: repeat(8, minmax(0, 1fr));
        gap: 0 12px;
      }

      #ordersFilterForm .filter-grid-row2 {
        grid-template-columns:
          minmax(220px, 1.35fr) minmax(120px, .75fr) minmax(125px, .8fr) minmax(125px, .8fr) minmax(90px, .65fr) minmax(150px, 1fr) minmax(150px, 1fr);
      }

      /* Aktívny filter — žltý lem + žltý label */
      #ordersFilterForm .filter-active .form-control,
      #ordersFilterForm .filter-active input.form-control,
      #ordersFilterForm .filter-active .input-group-text {
        border-color: #ffc107 !important;
        box-shadow: 0 0 0 1px rgba(255, 193, 7, .35) !important;
      }

      #ordersFilterForm .filter-active label {
        color: #ffc107 !important;
        font-weight: 600;
      }

      #ordersFilterForm .custom-country-select-wrap {
        position: relative;
        width: 100%;
      }

      #ordersFilterForm .custom-country-select-wrap .custom-country-select {
        padding-left: 35px;
      }

      #ordersFilterForm .custom-country-select-wrap.no-flag .custom-country-select {
        padding-left: .5rem;
      }

      #ordersFilterForm .custom-country-flag {
        position: absolute;
        left: 10px;
        top: 50%;
        z-index: 3;
        width: 18px;
        height: 13px;
        transform: translateY(-50%);
        border-radius: 2px;
        background-position: 50%;
        background-repeat: no-repeat;
        background-size: cover;
        box-shadow: 0 0 0 1px rgba(255, 255, 255, .18);
        pointer-events: none;
      }

      #ordersFilterForm .custom-country-flag.is-empty {
        display: none;
      }

      #ordersFilterForm .bootstrap-datetimepicker-widget {
        z-index: 1080;
      }

      /* Oddeľovač riadkov */
      #ordersFilterForm .filter-row-divider {
        border: none;
        border-top: 1px solid rgba(255, 255, 255, .07);
        margin: 4px 0 10px 0;
      }

      /* Badge zoznam aktívnych filtrov */
      .active-filter-pill {
        display: inline-flex;
        align-items: center;
        background: rgba(255, 193, 7, .15);
        border: 1px solid rgba(255, 193, 7, .4);
        border-radius: 20px;
        padding: 2px 10px 2px 8px;
        font-size: .76rem;
        color: #ffc107;
        margin: 2px 4px 2px 0;
        white-space: nowrap;
      }

      .active-filter-pill .pill-label {
        opacity: .7;
        margin-right: 4px;
        font-weight: 400;
      }

      .active-filter-pill .pill-value {
        font-weight: 600;
      }

      .active-filter-pill.pill-results {
        background: rgba(23, 162, 184, .15);
        border-color: rgba(23, 162, 184, .5);
        color: #7ddff0;
      }

      .active-filter-pill.pill-action {
  background: rgba(40, 167, 69, .15);
  border: 1px solid rgba(40, 167, 69, .5);
  color: #28a745;
  cursor: pointer;
  text-decoration: none;
}

.active-filter-pill.pill-action:hover {
  background: rgba(40, 167, 69, .28);
  color: #34d058;
  text-decoration: none;
}

.active-filter-pill.pill-upload {
  background: rgba(23, 162, 184, .15);
  border: 1px solid rgba(23, 162, 184, .45);
  color: #4dc7dc;
}

.active-filter-pill.pill-upload:hover {
  background: rgba(23, 162, 184, .26);
  color: #7ddff0;
  text-decoration: none;
}

.active-filter-pill.pill-action:focus {
  outline: none;
  box-shadow: 0 0 0 0.15rem rgba(40, 167, 69, .25);
}

.active-filter-pill.pill-upload:focus {
  outline: none;
  box-shadow: 0 0 0 0.15rem rgba(23, 162, 184, .22);
}

.fedex-export-loader {
  min-height: 120px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.fedex-preview-table input.form-control {
  min-width: 100%;
}

#fedexExportModal .modal-dialog {
  width: min(95vw, 1400px);
  max-width: none;
}

#fedexExportModal .modal-content {
  position: relative;
  overflow: hidden;
}

#fedexExportModal .modal-body {
  max-height: calc(100vh - 180px);
  overflow: auto;
}

#fedexExportModal .modal-content.ui-resizable {
  width: min(95vw, 1400px);
}

#fedexExportModal .fedex-resize-handle {
  position: absolute;
  right: 4px;
  bottom: 4px;
  width: 18px;
  height: 18px;
  background:
    linear-gradient(135deg, transparent 0 45%, rgba(255,255,255,.28) 45% 55%, transparent 55% 100%),
    linear-gradient(135deg, transparent 0 62%, rgba(255,255,255,.45) 62% 72%, transparent 72% 100%);
  background-repeat: no-repeat;
  background-position: center;
  cursor: se-resize;
  opacity: .9;
  z-index: 20;
}

#fedexEodImportModal .modal-body {
  max-height: calc(100vh - 220px);
  overflow: auto;
}

.fedex-eod-dropzone {
  border: 1px dashed rgba(255, 255, 255, .25);
  border-radius: 8px;
  padding: 18px;
  background: rgba(255, 255, 255, .02);
}

.fedex-eod-result .badge {
  font-size: .72rem;
}
    </style>

    <?php
    $hasActiveFilters = !empty($activeFilterBadges);

    // Zisti či je aktívny filter nastavený TABom — v takom prípade collapse NEOTVÁRAŤ
    $tabStatuses = [];

    foreach (array_merge($quickTabs, $itemQuickTabs) as $qt) {
      if (!empty($qt['params']['status'])) {
        $tabStatuses[] = strtoupper($qt['params']['status']);
      }
    }

    $filterIsOnlyFromTab = (
      (
        count($activeFilterBadges) === ($fPendingContact !== 'all' ? 2 : 1)
        && in_array(strtoupper($fStatus), $tabStatuses, true)
      )
      || (
        $fItemStatus !== ''
        && $fItemDepartment !== ''
        && count($activeFilterBadges) === 1
      )
      || (
        $fTrafficDepartment !== ''
        && $fTrafficState !== ''
        && count($activeFilterBadges) === 1
      )
      || (
        in_array($fType, ['T', 'M', 'TM'], true)
        && count($activeFilterBadges) === 1
      )
      || (
        $fExcludeStatuses !== ''
        && empty($fStatus)
        && count($activeFilterBadges) === 0
      )
    );
    $filterIsOnlyQuickSearch = (
      $fQ !== ''
      && $fCustomerId <= 0
      && $fStatus === ''
      && $fDateMode === 'order'
      && $fSource === ''
      && $fPriority === ''
      && $fPriorityDue === ''
      && $fCat === ''
      && $fType === ''
      && $fTrafficDepartment === ''
      && $fTrafficState === ''
      && $fWorker <= 0
      && $fCountry === ''
      && $fPayment === ''
      && $fShipping === ''
      && $fDateFrom === ''
      && $fDateTo === ''
      && $fDept === -1
      && $fPrinter === ''
      && $fPrintMat === ''
      && $fPrintFin === ''
      && $fItemFeature === ''
    );

    $filterIsOnlyCustomer = (
      $fCustomerId > 0
      && count($activeFilterBadges) === 1
    );

    $collapseShow = ($hasActiveFilters && !$filterIsOnlyFromTab && !$filterIsOnlyQuickSearch && !$filterIsOnlyCustomer) ? 'show' : '';
    ?>

    <!-- ── Toolbar: active pills + Filters button ──────────────────────── -->
    <div class="orders-toolbar">
      <div class="active-pills">
        <?php if ($hasActiveFilters): ?>
          <span class="text-muted small mr-1" style="white-space:nowrap;">Filters:</span>
          <?php foreach ($activeFilterBadges as $af): ?>
            <span class="active-filter-pill">
              <span class="pill-label"><?= htmlspecialchars($af['label']) ?>:</span>
              <span class="pill-value"><?= htmlspecialchars((string) $af['display']) ?></span>
            </span>
          <?php endforeach; ?>
          <?php if ($fCustomerId > 0): ?>
            <?php
            $customerScopeToggle = $_GET;
            $customerScopeToggle['page'] = 'orders';
            $customerScopeToggle['customer_id'] = $fCustomerId;
            $customerScopeToggle['customer_scope'] = $fCustomerScope === 'all' ? 'open' : 'all';
            unset($customerScopeToggle['exclude_status']);
            ?>
            <a class="active-filter-pill pill-action"
              href="?<?= htmlspecialchars(http_build_query($customerScopeToggle), ENT_QUOTES, 'UTF-8') ?>">
              <i class="fas <?= $fCustomerScope === 'all' ? 'fa-folder-open' : 'fa-history' ?> mr-1"></i>
              <span class="pill-value"><?= $fCustomerScope === 'all' ? 'Show open only' : 'Include completed' ?></span>
            </a>
          <?php endif; ?>
          <?php if (strtoupper($fStatus) === 'READY_TO_SHIP'): ?>
            <button type="button" class="active-filter-pill pill-action border-0 js-open-fedex-export-modal"
              data-dept="<?= (int) $fDept ?>"
              data-shipping-scope="<?= htmlspecialchars($fDept === 6 ? 'plastics' : ($fDept > 0 ? 'production' : $defaultFedexShippingScope), ENT_QUOTES, 'UTF-8') ?>"
              title="Otvoriť FedEx export CSV pre Ready to Ship objednávky">
              <i class="fas fa-file-csv mr-1"></i>
              <span class="pill-value">Download CSV</span>
            </button>
            <button type="button" class="active-filter-pill pill-upload border-0 js-open-fedex-eod-import-modal"
              title="Import FedEx EOD">
              <i class="fas fa-file-upload mr-1"></i>
              <span class="pill-value">Import EOD</span>
            </button>
          <?php endif; ?>
          <span class="active-filter-pill pill-results" title="Total matching orders">
            <span class="pill-label">Results:</span>
            <span class="pill-value"><?= number_format((int) $ordersFilteredTotal, 0, '.', ' ') ?></span>
          </span>
        <?php else: ?>
          <span class="text-muted small">No filters active</span>
        <?php endif; ?>
      </div>
      <?php if ($hasActiveFilters): ?>
        <a class="btn btn-sm btn-outline-secondary ml-auto mr-2"
          href="?page=orders&amp;exclude_status=SHIPPED%2CCANCELLED%2CPENDING%2CDELIVERED"
          title="Reset all order filters">
          <i class="fas fa-times mr-1"></i>Reset filters
        </a>
      <?php endif; ?>
      <button class="btn btn-sm btn-outline-secondary <?= $hasActiveFilters ? '' : 'ml-auto' ?>" type="button" data-toggle="collapse"
        data-target="#ordersFilterCollapse" aria-expanded="<?= $collapseShow === 'show' ? 'true' : 'false' ?>">
        <i class="fas fa-filter mr-1"></i>+ Filters
      </button>
      <?php if ($isPendingContactView): ?>
        <nav class="pending-contact-filters" aria-label="Pending order contacts">
          <?php foreach (pendingContactFilters() as $contactFilter => $contactFilterLabel): ?>
            <?php
            if ($contactFilter === 'unknown' && !$pendingContactCounts['unknown'] && $fPendingContact !== 'unknown') continue;
            $contactUrl = $_GET;
            $contactUrl['page'] = $page;
            $contactUrl['status'] = 'PENDING';
            unset($contactUrl['exclude_status'], $contactUrl['pending_contact']);
            if ($contactFilter !== 'all') $contactUrl['pending_contact'] = $contactFilter;
            ?>
            <a class="btn btn-sm <?= $fPendingContact === $contactFilter ? 'btn-info' : 'btn-outline-info' ?>"
              href="?<?= pendingContactEscape(http_build_query($contactUrl)) ?>"
              <?= $fPendingContact === $contactFilter ? 'aria-current="page"' : '' ?>>
              <?= pendingContactEscape($contactFilterLabel) ?>
              <span class="badge badge-light ml-1"><?= (int) $pendingContactCounts[$contactFilter] ?></span>
            </a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>
    </div>

    <!-- ── Filter form (collapse) ──────────────────────────────────────── -->
    <div class="collapse <?= $collapseShow ?>" id="ordersFilterCollapse">
      <form method="get" id="ordersFilterForm" class="mb-2">
        <input type="hidden" name="page" value="<?= htmlspecialchars($page) ?>" />
        <?php if ($fPendingContact !== 'all'): ?>
          <input type="hidden" name="pending_contact" value="<?= pendingContactEscape($fPendingContact) ?>">
        <?php endif; ?>
        <?php if ($fCustomerId > 0): ?>
          <input type="hidden" name="customer_id" value="<?= (int) $fCustomerId ?>" />
          <input type="hidden" name="customer_scope" value="<?= htmlspecialchars($fCustomerScope) ?>" />
        <?php endif; ?>

        <div class="filter-panel">

          <!-- ── ROW 1: hlavné filtre ──────────────────────────────────────────
             Pridať pole: skopíruj <div class="form-group [fActive(...)]"> blok,
             vlož do filter-grid, pridaj $fXxx do PHP filtrov na začiatku súboru.
             ──────────────────────────────────────────────────────────────── -->
          <div class="filter-grid">

            <!-- 1. Department -->
            <div class="form-group <?= fActiveDept($fDept) ?>">
              <label class="small mb-1">Department</label>

              <select class="form-control form-control-sm" name="dept">
                <?php foreach ($deptOptions as $k => $dLabel): ?>
                  <option value="<?= (int) $k ?>" <?= ($fDept === (int) $k ? 'selected' : '') ?>>
                    <?= htmlspecialchars($dLabel) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 2. Worker -->
            <div class="form-group <?= fActiveDept($fWorker) ?>">
              <label class="small mb-1">Worker</label>
              <select class="form-control form-control-sm" name="worker">
                <option value="">&mdash; All &mdash;</option>
                <?php foreach ($workerOptions as $workerId => $workerName): ?>
                  <option value="<?= (int) $workerId ?>" <?= ($fWorker === (int) $workerId ? 'selected' : '') ?>>
                    <?= htmlspecialchars($workerName) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 3. Order Status -->
            <div class="form-group <?= fActive($fStatus) ?>">
              <label class="small mb-1">Order Status</label>
              <select class="form-control form-control-sm" name="status">
                <option value="">— All —</option>
                <?php foreach ($orderStatusLabels as $val => $lbl): ?>
                  <?= fOpt($val, $lbl, $fStatus) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 4. Item Status -->
            <div class="form-group <?= fActive($fItemStatusFilter) ?>">
              <label class="small mb-1" for="ordersItemStatusFilter">Item Status</label>
              <select class="form-control form-control-sm" name="item_status" id="ordersItemStatusFilter">
                <option value="">— All —</option>
                <?php foreach ($itemStatusFilterOptions as $itemDepartment => $itemStatusLabels): ?>
                  <optgroup label="<?= htmlspecialchars($itemDepartmentLabels[$itemDepartment], ENT_QUOTES, 'UTF-8') ?>">
                    <?php foreach ($itemStatusLabels as $itemStatusCode => $itemStatusLabel): ?>
                      <?= fOpt($itemDepartment . '|' . $itemStatusCode, $itemDepartment . ' - ' . $itemStatusLabel, $fItemStatusFilter) ?>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 5. Source -->
            <div class="form-group <?= fActive($fSource) ?>">
              <label class="small mb-1">Source</label>
              <select class="form-control form-control-sm" name="source">
                <option value="">— All —</option>
                <?php foreach ([
                  'EBAY' => 'eBay',
                  'SHOPTET' => 'Shoptet',
                  'MX_LOCKER' => 'MX Locker',
                  // ── sem pridaj ──
                ] as $val => $lbl): ?>
                  <?= fOpt($val, $lbl, $fSource) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 6. Priority -->
            <div class="form-group <?= fActive($fPriority) ?>">
              <label class="small mb-1">Priority</label>
              <select class="form-control form-control-sm" name="priority">
                <option value="">— All —</option>
                <?php foreach ([
                  '20' => '🔴 Priority',
                  '10' => '🟡 Deadline',
                   '0' => '⚫ Normal',
                  // ── sem pridaj ──
                ] as $val => $lbl): ?>
                  <?= fOpt((string) $val, $lbl, $fPriority) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 7. Category -->
            <div class="form-group <?= fActive($fCat) ?>">
              <label class="small mb-1">Category</label>
              <select class="form-control form-control-sm" name="cat">
                <option value="">— All —</option>
                <?php foreach ([
                  'GRAPHICS' => 'Graphics',
                  'PLASTICS' => 'Plastics',
                  'SEATCOVER' => 'Seat Cover',
                  'FITTING' => 'Fitting',
                  // ── sem pridaj ──
                ] as $val => $lbl): ?>
                  <?= fOpt($val, $lbl, $fCat) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 8. Item Type -->
            <div class="form-group <?= fActive($fType) ?>">
              <label class="small mb-1">Item Type</label>
              <select class="form-control form-control-sm" name="type">
                <option value="">— All —</option>
                <?php foreach ($itemTypeFilterLabels as $t => $typeLabel): ?>
                  <?= fOpt($t, $typeLabel, $fType) ?>
                <?php endforeach; ?>
              </select>
            </div>

          </div><!-- /filter-grid row 1 -->

          <hr class="filter-row-divider">

          <!-- ── ROW 2: vyhľadávanie a order-date filtre ────────────────────── -->
          <div class="filter-grid filter-grid-row2">

            <!-- 9. Search -->
            <div class="form-group col-span-2 <?= fActive($fQ) ?>">
              <label class="small mb-1">Search</label>
              <input class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($fQ) ?>"
                placeholder="Order #, ext. ID, customer, email, invoice, tracking…" />
            </div>

            <?php
            $dateModeOptions = ['order' => 'Created'];
            if ($dateModeStatusLabel !== '') {
              $dateModeOptions['status'] = $dateModeStatusLabel;
            }
            ?>
            <!-- 10. Date basis -->
            <div class="form-group <?= $fDateMode === 'status' ? 'filter-active' : '' ?>">
              <label class="small mb-1">Date by</label>
              <select class="form-control form-control-sm" name="date_mode">
                <?php foreach ($dateModeOptions as $dateModeValue => $dateModeLabel): ?>
                  <?= fOpt($dateModeValue, $dateModeLabel, $fDateMode) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 10. Date from -->
            <div class="form-group <?= fActive($fDateFrom) ?>">
              <label class="small mb-1">Date from</label>
              <input type="date" class="form-control form-control-sm" name="date_from"
                value="<?= htmlspecialchars($fDateFrom) ?>" />
            </div>

            <!-- 11. Date to — pridaj ďalší filter sem ako 7. stĺpec alebo rozšír span -->
            <div class="form-group <?= fActive($fDateTo) ?>">
              <label class="small mb-1">Date to</label>
              <input type="date" class="form-control form-control-sm" name="date_to"
                value="<?= htmlspecialchars($fDateTo) ?>" />
            </div>

            <!-- 12. Country -->
            <div class="form-group <?= fActive($fCountry) ?>">
              <label class="small mb-1">Country</label>
              <div class="custom-country-select-wrap no-flag">
                <span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span>
                <select name="country"
                  data-order-detail-country-select
                  data-country-placeholder="— All —"
                  class="form-control form-control-sm custom-country-select">
                  <option value="<?= htmlspecialchars($fCountry, ENT_QUOTES, 'UTF-8') ?>" selected>
                    <?= htmlspecialchars($fCountry !== '' ? $fCountry : '— All —', ENT_QUOTES, 'UTF-8') ?>
                  </option>
                </select>
              </div>
            </div>

            <!-- 13. Payment -->
            <div class="form-group <?= fActive($fPayment) ?>">
              <label class="small mb-1">Payment</label>
              <select class="form-control form-control-sm" name="payment">
                <option value="">— All —</option>
                <?php foreach ([
                  'PayPal' => 'PayPal',
                  'Bank transfer' => 'Bank Transfer',
                  'Google Pay' => 'Google Pay',
                  'Apple Pay' => 'Apple Pay',
                  'Online payment via credit card' => 'Credit Card',
                  // ── sem pridaj ──
                ] as $val => $lbl): ?>
                  <?= fOpt($val, $lbl, $fPayment) ?>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- 14. Shipping -->
            <div class="form-group <?= fActive($fShipping) ?>">
              <label class="small mb-1">Shipping</label>
              <select class="form-control form-control-sm" name="shipping">
                <option value="">— All —</option>
                <?php foreach ([
                  'FedEx Economy' => 'FedEx Economy',
                  'FedEx International Economy' => 'FedEx Intl Economy',
                  'FedEx Express' => 'FedEx Express',
                  'Drop Ship' => 'Drop Ship',
                  'DHL Express Worldwide' => 'DHL Express WW',
                  'DHL Paket International' => 'DHL Paket Intl',
                  'GLS Paket' => 'GLS Paket',
                  // ── sem pridaj ──
                ] as $val => $lbl): ?>
                  <?= fOpt($val, $lbl, $fShipping) ?>
                <?php endforeach; ?>
              </select>
            </div>
          </div><!-- /filter-grid row 2 -->

          <?php if (!empty($itemFeatureOptions) || !empty($printPrinterOptions) || !empty($printMaterialOptions) || !empty($printFinishOptions)): ?>
            <hr class="filter-row-divider">

            <!-- ── ROW 3: Item option + print settings filters ─────────────────── -->
            <div class="filter-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">

              <!-- Item option -->
              <div class="form-group <?= !empty($fItemFeature) ? 'filter-active' : '' ?>">
                <label class="small mb-1">Item option</label>
                <select class="form-control form-control-sm" name="item_feature">
                  <option value="">— All —</option>
                  <?php foreach ($itemFeatureOptions as $featureValue => $featureLabel): ?>
                    <option value="<?= htmlspecialchars($featureValue) ?>" <?= ($fItemFeature === $featureValue ? 'selected' : '') ?>>
                      <?= htmlspecialchars($featureLabel) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <!-- Printer -->
              <div class="form-group <?= !empty($fPrinter) ? 'filter-active' : '' ?>">
                <label class="small mb-1">🖨️ Printer</label>
                <select class="form-control form-control-sm" name="print_printer">
                  <option value="">— All —</option>
                  <?php foreach ($printPrinterOptions as $pv): ?>
                    <option value="<?= htmlspecialchars($pv) ?>" <?= ($fPrinter === $pv ? 'selected' : '') ?>>
                      <?= htmlspecialchars($pv) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <!-- Material -->
              <div class="form-group <?= !empty($fPrintMat) ? 'filter-active' : '' ?>">
                <label class="small mb-1">🧱 Material</label>
                <select class="form-control form-control-sm" name="print_material">
                  <option value="">— All —</option>
                  <?php foreach ($printMaterialOptions as $pv): ?>
                    <option value="<?= htmlspecialchars($pv) ?>" <?= ($fPrintMat === $pv ? 'selected' : '') ?>>
                      <?= htmlspecialchars($pv) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <!-- Finish -->
              <div class="form-group <?= !empty($fPrintFin) ? 'filter-active' : '' ?>">
                <label class="small mb-1">✨ Finish</label>
                <select class="form-control form-control-sm" name="print_finish">
                  <option value="">— All —</option>
                  <?php foreach ($printFinishOptions as $pv): ?>
                    <option value="<?= htmlspecialchars($pv) ?>" <?= ($fPrintFin === $pv ? 'selected' : '') ?>>
                      <?= htmlspecialchars($pv) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

            </div><!-- /filter-grid row 3 -->
          <?php endif; ?>

          <!-- ── Tlačidlá + active filter pills ─────────────────────────────── -->
          <div class="d-flex align-items-center justify-content-end flex-wrap mt-1" style="gap: 6px;">

            <button class="btn btn-primary btn-sm" type="submit">
              <i class="fas fa-search mr-1"></i>Search
            </button>

            <a class="btn btn-secondary btn-sm" href="?page=orders&exclude_status=SHIPPED%2CCANCELLED%2CPENDING%2CDELIVERED">
              <i class="fas fa-times mr-1"></i>Reset
            </a>

          </div>

        </div><!-- /filter-panel -->

      </form>
    </div><!-- /collapse -->

    <?php if ($fStatus === 'PENDING' && !$pendingContactsReady): ?>
      <div class="alert alert-warning">Contact tracking requires the latest database update. Run scripts/orders/install_pending_contacts_2026_11.php.</div>
    <?php endif; ?>
    <?php if ($isPendingContactView): ?>
      <?php if ($ordersFilteredTotal > count($orderRows)): ?>
        <div class="alert alert-info py-2">Showing the first <?= count($orderRows) ?> of <?= (int) $ordersFilteredTotal ?> orders. Counts include all results; use filters to narrow the list.</div>
      <?php endif; ?>
    <?php endif; ?>
    <div id="ordersTableWrap">
      <table id="ordersTable" class="table table-bordered table-sm<?= $isPendingContactView ? ' orders-pending-contacts' : '' ?>">
        <thead>
          <tr style="background:#343a40;color:#fff;">
            <th class="text-center" width="5%">Import</th>
            <th class="text-center" width="<?= $isPendingContactView ? '3%' : '4%' ?>" title="Custom order owner / manual workflow override">
              <i class="fas fa-user-circle" aria-hidden="true"></i><span class="sr-only">Owner / override</span>
            </th>
            <th class="text-center" width="5%">Source</th>
            <th class="text-center" width="<?= $isPendingContactView ? '8%' : '11%' ?>">Order #</th>
            <th>Customer</th>
            <th class="text-center" width="4%">Country</th>
            <?php if ($isSuperAdmin): ?>
              <th class="text-center">Types</th>
            <?php endif; ?>
            <th class="text-center">Semafor</th>
            <th class="text-center">Priority</th>
            <?php if ($quickItemStatusScope !== ''): ?>
              <th class="text-center text-nowrap">Item status</th>
            <?php endif; ?>
            <th class="text-center">Status</th>
            <?php if ($isPendingContactView): ?>
              <th class="pending-contact-last-column">Last contact</th>
              <th class="pending-contact-next-column">Next contact</th>
            <?php else: ?>
              <th class="text-center">Assigned</th>
            <?php endif; ?>
            <th><?= htmlspecialchars($detailColumnTitle) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $ordersPreviousImportDay = ''; ?>
          <?php foreach ($orderRows as $row): ?>
            <?php
            $orderId = (int) $row['id'];
            $hasTM = (int) ($row['has_tm'] ?? 0) === 1;
            $rowClasses = [];
            $rowCountryCode = ordersNormalizeCountryCode((string) ($row['country_code'] ?? ''));
            $customsIdentifier = trim((string) ($row['customs_identifier'] ?? ''));
            $customsIdentifierMissing = ordersIsCustomsIdentifierMissing($rowCountryCode, $customsIdentifier);

            if ($customsIdentifierMissing) {
              $rowClasses[] = 'order-customs-id-missing';
            }

            $statusUpper = strtoupper((string) ($row['status'] ?? ''));

            if ($statusUpper === 'PENDING') {
              $rowClasses[] = 'order-pending';
              if ($isPendingContactView && in_array($row['pending_contact_state'] ?? '', ['due', 'repeat', 'cancel_requested'], true)) {
                $rowClasses[] = 'pending-contact-' . $row['pending_contact_state'];
              }
            } elseif ($statusUpper === 'IN_PROGRESS') {
              $rowClasses[] = 'order-in-progress';
            } elseif ($dpt === 6 && $hasTM) {
              $rowClasses[] = 'tm-highlight';
            }

            $priorityValue = (int) ($row['priority'] ?? 0);
            if ($priorityValue >= 20) {
              $rowClasses[] = 'order-priority-urgent';
            } elseif ($priorityValue >= 10) {
              $rowClasses[] = 'order-priority-high';
            }

            $rowSourceMeta = json_decode((string) ($row['source_meta'] ?? ''), true);
            $rowFollowup = (is_array($rowSourceMeta) && !empty($rowSourceMeta['_followup']) && is_array($rowSourceMeta['_followup']))
              ? $rowSourceMeta['_followup']
              : null;
            $isFollowupRow = (bool) $rowFollowup;
            $isSplitChildRow = $rowFollowup && strtoupper((string) ($rowFollowup['type'] ?? '')) === 'SPLIT';
            if ($isSplitChildRow) {
              $rowClasses[] = 'order-split-child-row';
            }

            $rowClass = implode(' ', $rowClasses);
            $importedAtRaw = trim((string) ($row['imported_at'] ?? ''));
            $importSortRaw = $importedAtRaw !== '' ? $importedAtRaw : '9999-12-31 23:59:59';
            $importDayKey = $importedAtRaw !== '' ? ordersFormatDateValue($importedAtRaw, 'Y-m-d') : 'no-import-date';
            $importDayLabel = $importedAtRaw !== '' ? ordersFormatDateValue($importedAtRaw, 'd.m.Y') : 'No import date';
            $importDateShort = $importedAtRaw !== '' ? ordersFormatDateValue($importedAtRaw, 'd.m.y') : '';
            $importDateTitle = $importedAtRaw !== '' ? ordersFormatDateValue($importedAtRaw, 'd.m.Y H:i:s') : '';

            $typesStr = normalizeTypesOrder((string) ($row['manual_types_override'] ?: ($row['item_types'] ?? '')));
            $hasManualTypes = trim((string) ($row['manual_types_override'] ?? '')) !== '';
            $customer = trim((string) ($row['customer_name'] ?? ''));
            if ($customer === '')
              $customer = (string) ($row['customer_email'] ?? '-');

            $billingCompany = trim((string) ($row['billing_company'] ?? ''));
            $billingCompanyId = trim((string) ($row['billing_company_id'] ?? ''));
            $hasCompanyInfo = ($billingCompany !== '' || $billingCompanyId !== '');
            $detailStatusDateRaw = $detailStatusDateRule ? ($detailStatusDates[$orderId][$detailStatusCode] ?? '') : '';
            $detailStatusDateFmt = ordersFormatDetailStatusDate($detailStatusDateRaw);
            $productionQueueDate = !empty($row['production_started_at'])
              ? (string) $row['production_started_at']
              : (string) ($row['order_date'] ?? '');
            $priorityDateBucket = $priorityValue > 0
              ? (!empty($row['priority_date']) ? 0 : 1)
              : 2;
            $prioritySubSort = '';
            if ($priorityValue > 0) {
              $prioritySubSort = !empty($row['priority_date'])
                ? (string) $row['priority_date']
                : ($productionQueueDate !== '' ? $productionQueueDate : '9999-12-31');
            }
            $externalOrderDisplay = ordersExternalOrderDisplay(
              (string) ($row['external_order_id'] ?? ''),
              (string) ($row['source_meta'] ?? '')
            );
            $orderDisplayNumber = trim((string) ($row['order_number'] ?? ''));
            if ($orderDisplayNumber === '') {
              $orderDisplayNumber = trim((string) ($row['external_order_id'] ?? ''));
            }
            $showExternalOrderId = strtoupper(trim((string) ($row['source_code'] ?? ''))) !== 'CUSTOM'
              && !empty($row['external_order_id'])
              && $row['external_order_id'] !== $row['order_number']
              && !$isFollowupRow;
            ?>
            <?php if (!$isPendingContactView && $importDayKey !== $ordersPreviousImportDay): ?>
              <?php $ordersPreviousImportDay = $importDayKey; ?>
              <tr class="orders-import-day-separator-row">
                <td colspan="<?= (int) $ordersTableColumnCount ?>">
                  <div class="orders-import-day-separator"><span><?= htmlspecialchars($importDayLabel) ?></span></div>
                </td>
              </tr>
            <?php endif; ?>
            <tr class="<?= $rowClass ?> order-row" data-order-id="<?= $orderId ?>"
              data-split-parent-id="<?= $isSplitChildRow ? (int) ($rowFollowup['parent_order_id'] ?? 0) : 0 ?>"
              data-import-sort="<?= htmlspecialchars($importSortRaw, ENT_QUOTES, 'UTF-8') ?>"
              data-import-day="<?= htmlspecialchars($importDayKey, ENT_QUOTES, 'UTF-8') ?>"
              data-import-day-label="<?= htmlspecialchars($importDayLabel, ENT_QUOTES, 'UTF-8') ?>"
              data-priority-sort="<?= ($priorityValue >= 20 ? 0 : ($priorityValue >= 10 ? 1 : 2)) ?>"
              data-priority-date-bucket="<?= (int) $priorityDateBucket ?>"
              data-priority-date-sort="<?= htmlspecialchars($prioritySubSort, ENT_QUOTES, 'UTF-8') ?>"
              data-date-sort="<?= htmlspecialchars((string) (
                              ($priorityValue > 0 && !empty($row['priority_date']))
                              ? $row['priority_date']
                              : ($productionQueueDate !== '' ? $productionQueueDate : '9999-12-31')
                            )) ?>">
              <td class="text-center text-nowrap">
                <?php if ($importDateShort !== ''): ?>
                  <span title="<?= htmlspecialchars('Imported: ' . $importDateTitle, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($importDateShort) ?>
                  </span>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td class="text-center" data-workflow-people-cell="<?= $orderId ?>">
                <?= ordersRenderWorkflowPeople($row) ?>
              </td>
              <td class="text-center"><?= htmlspecialchars((string) $row['source_code']) ?></td>
              <td class="text-center">
                <div>
                  <?php if ($isSplitChildRow): ?><span class="order-split-arrow">↳</span><?php endif; ?>
                  <button type="button" class="btn btn-link p-0 border-0 align-baseline text-reset font-weight-bold btn-toggle-detail"
                    data-order-id="<?= $orderId ?>" aria-controls="detail-<?= $orderId ?>" aria-expanded="false"
                    aria-label="Order detail <?= htmlspecialchars($orderDisplayNumber !== '' ? $orderDisplayNumber : (string) $orderId) ?>">
                    <?= htmlspecialchars($orderDisplayNumber !== '' ? $orderDisplayNumber : '—') ?>
                  </button>
                </div>

                <?php if ($showExternalOrderId): ?>
                  <small class="text-muted"><?= htmlspecialchars($externalOrderDisplay) ?></small>

                <?php endif; ?>

              </td>
              <?php
              $rowCustomerId = (int) ($row['customer_id'] ?? 0);
              $customerDupCount = $rowCustomerId > 0 ? ($customerOpenOrderCounts[$rowCustomerId] ?? 0) : 0;
              $customerIsDup = $customerDupCount >= 2;
              $multishipping = $orderMultishippingMap[$orderId] ?? null;
              $multishippingIsMaster = $multishipping && (int) ($multishipping['position'] ?? -1) === 0;
              $multishippingMasterLabel = $multishipping
                ? trim((string) (($multishipping['master_order_number'] ?? '') ?: ($multishipping['master_external_order_id'] ?? '')))
                : '';
              ?>
              <td>
                <span
                  style="display:flex; justify-content:space-between; align-items:center; gap:6px; white-space:nowrap;">
                  <span style="padding-left:5px; display:inline-flex; align-items:center; gap:5px;">
                    <span data-order-customer-name<?= $isPendingContactView ? ' title="' . pendingContactEscape($customer) . '"' : '' ?>><?= htmlspecialchars($customer) ?></span>
                    <?php if ($multishipping): ?>
                      <button type="button"
                        class="order-multishipping-badge js-open-multishipping <?= $multishippingIsMaster ? '' : 'is-member' ?>"
                        data-order-id="<?= $orderId ?>"
                        title="<?= htmlspecialchars($multishippingIsMaster
                          ? ('Multishipping master · ' . (int) $multishipping['member_count'] . ' orders · ' . $multishipping['status'])
                          : ('Ships with ' . $multishippingMasterLabel . ' · ' . $multishipping['status'])) ?>">
                        <i class="fas fa-box"></i>
                        <?= $multishippingIsMaster
                          ? 'MULTI · ' . (int) $multishipping['member_count']
                          : 'MULTI → ' . htmlspecialchars($multishippingMasterLabel) ?>
                      </button>
                    <?php elseif ($customerIsDup && in_array(strtoupper((string) ($row['status'] ?? '')), ['READY_TO_SHIP', 'READY_TO_INVOICE'], true)): ?>
                      <button type="button" class="order-dup-customer-badge is-multishipping-trigger js-open-multishipping"
                        data-order-id="<?= $orderId ?>"
                        title="<?= htmlspecialchars($customerDupCount . ' open orders from this customer · Create multishipping') ?>">
                        <i class="fas fa-clone"></i><?= $customerDupCount ?>
                      </button>
                    <?php elseif ($customerIsDup): ?>
                      <a href="?page=orders&amp;customer_id=<?= $rowCustomerId ?>&amp;customer_scope=open" class="order-dup-customer-badge"
                        title="<?= htmlspecialchars($customerDupCount . ' open orders from this customer - Click to search') ?>"
                        onclick="event.stopPropagation();"><i class="fas fa-clone"></i><?= $customerDupCount ?></a>
                    <?php endif; ?>
                  </span>
                  <?php if ($hasCompanyInfo): ?>
                    <span
                      title="<?= htmlspecialchars('Company: ' . ($billingCompany ?: '-') . ' | ID: ' . ($billingCompanyId ?: '-')) ?>"
                      style="font-size:1.1em; flex-shrink:0;">🏢</span>
                  <?php else: ?>
                    <span title="Individual customer" style="font-size:1.1em; flex-shrink:0;">👤</span>
                  <?php endif; ?>
                </span>
              </td>
              <td class="text-center" data-order-country-cell>
                <?php
                $cc = $rowCountryCode;

                if ($cc === 'UM') {
                  $cc = 'US';
                }

                if ($cc !== '') {
                  $ccLower = strtolower($cc);

                  echo '<span style="white-space:nowrap;">';
                  echo '<img src="https://flagcdn.com/16x12/' . htmlspecialchars($ccLower) . '.png" ';
                  echo 'alt="' . htmlspecialchars($cc) . '" ';
                  echo 'style="margin-right:5px; vertical-align:-1px;">';
                  echo htmlspecialchars($cc);
                  echo '</span>';
                  if ($customsIdentifierMissing) {
                    echo '<div class="order-customs-id-warning" title="Customs identifier required before customs clearance">';
                    echo '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> Missing ';
                    echo htmlspecialchars(ordersCustomsIdentifierLabel($cc));
                    echo '</div>';
                  }
                } else {
                  echo '-';
                }
                ?>
              </td>
              <?php if ($isSuperAdmin): ?>
                <td class="text-center">
                  <?php
                  if ($hasManualTypes) {
                    $types = [normalizeTypesOrder($typesStr)];
                  } else {
                    if ((int) ($row['has_gfp'] ?? 0) === 1) {
                      $types = ['GFP'];
                    } else {
                      $types = array_filter(array_map('trim', explode(',', str_replace(' ', '', $typesStr))));
                    }
                  }

                  if (!$types)
                    $types = ['NULL'];
                  ?>

                  <?php foreach ($types as $t): ?>
                    <?php
                    $tClean = strtoupper(trim($t));
                    $badge = 'badge-secondary';

                    if (in_array($tClean, ['T', 'M'], true))
                      $badge = 'badge-warning';
                    elseif ($tClean === 'G')
                      $badge = 'badge-info';
                    elseif ($tClean === 'P')
                      $badge = 'badge-primary';
                    elseif ($tClean === 'S')
                      $badge = 'badge-success';
                    elseif ($tClean === 'F')
                      $badge = 'badge-danger';
                    elseif (strpos($tClean, 'F') !== false)
                      $badge = 'badge-danger';
                    elseif (strpos($tClean, 'S') !== false)
                      $badge = 'badge-success';
                    elseif (strpos($tClean, 'P') !== false)
                      $badge = 'badge-primary';
                    elseif (strpos($tClean, 'G') !== false)
                      $badge = 'badge-info';
                    ?>
                    <span class="badge <?= $badge ?> badge-type mr-1"><?= htmlspecialchars($tClean) ?></span>
                  <?php endforeach; ?>
                </td>
              <?php endif; ?>
              <td class="text-center traffic-cell">
                <?php
                $summaryRaw = (string) ($row['traffic_summary_json'] ?? '');
                $summary = json_decode($summaryRaw, true);
                $departmentStatuses = $orderDepartmentStatusMap[$orderId] ?? [];
                $liveTrafficTypes = [];
                $liveTrafficTypesRaw = str_replace([' ', ','], '', strtoupper((string) ($row['item_types'] ?? '')));
                foreach (str_split($liveTrafficTypesRaw) as $liveTrafficType) {
                  $liveTrafficDepartment = ordersNormalizeDepartmentCode($liveTrafficType);
                  if (in_array($liveTrafficDepartment, ['G', 'F', 'P', 'S'], true)) {
                    $liveTrafficTypes[$liveTrafficDepartment] = true;
                  }
                }

                if (!is_array($summary) || !$summary) {
                  $typesFallback = strtoupper((string) ($row['item_types'] ?? ''));
                  $typesFallback = str_replace([' ', ','], '', $typesFallback);

                  $summary = [];
                  foreach (str_split($typesFallback) as $t) {
                    if ($t !== '') {
                      $summary[$t] = strtoupper((string) ($row['traffic_light'] ?? 'RED'));
                    }
                  }
                } elseif ($liveTrafficTypes) {
                  $summary = array_intersect_key($summary, $liveTrafficTypes);
                } elseif ($liveTrafficTypesRaw === '') {
                  $summary = [];
                }

                $order = ['G', 'F', 'P', 'S'];

                foreach ($order as $type):
                  if (!isset($summary[$type]))
                    continue;

                  $state = strtoupper((string) $summary[$type]);
                  $departmentStatus = strtoupper((string)($departmentStatuses[$type] ?? ''));
                  $departmentLabel = $departmentStatus !== ''
                    ? ordersGetStatusLabel($conn, 'item', $departmentStatus, $type)
                    : $state;
                  $departmentColor = $departmentStatus !== ''
                    ? ordersGetStatusColor($conn, 'item', $departmentStatus, $type)
                    : null;
                  $badgeStyle = 'font-size:1rem; padding:.5em .7em;';
                  if ($departmentColor) {
                    $safeColor = htmlspecialchars($departmentColor, ENT_QUOTES, 'UTF-8');
                    $badgeStyle .= 'background-color:' . $safeColor . ';border-color:' . $safeColor . ';color:' . ordersContrastColor($departmentColor) . ';';
                  } elseif ($state === 'GREEN') {
                    $badgeStyle .= 'background-color:#28a745;border-color:#28a745;color:#fff;';
                  } elseif ($state === 'ORANGE') {
                    $badgeStyle .= 'background-color:#ffc107;border-color:#ffc107;color:#212529;';
                  } else {
                    $badgeStyle .= 'background-color:#dc3545;border-color:#dc3545;color:#fff;';
                  }
                  ?>
                  <span class="badge mr-1" style="<?= $badgeStyle ?>"
                    title="<?= htmlspecialchars($type . ' - ' . $departmentLabel) ?>">
                    <?= htmlspecialchars($type) ?>
                  </span>
                <?php endforeach; ?>
              </td>
              <td class="text-center" data-priority-cell="<?= $orderId ?>">
                <?php
                $priorityValue = (int) ($row['priority'] ?? 0);
                $priorityLabel = $priorityOptions[$priorityValue] ?? ('Priority ' . $priorityValue);
                $priorityDateRaw = !empty($row['priority_date'])
                  ? (new DateTime($row['priority_date']))->format('Y-m-d') : '';
                $priorityDateFmt = !empty($row['priority_date'])
                  ? (new DateTime($row['priority_date']))->format('d.m.Y') : null;

                if ($priorityValue >= 20) {
                  $priorityBadge = 'badge-danger';
                  $priorityEmoji = '🔴';
                } elseif ($priorityValue >= 10) {
                  $priorityBadge = 'badge-warning';
                  $priorityEmoji = '🟡';
                } else {
                  $priorityBadge = 'badge-success';
                  $priorityEmoji = '⚫';
                }

                $badgeStyle = 'display:inline-flex;align-items:center;gap:6px;padding:4px 10px;font-size:12px;font-weight:500;white-space:nowrap;';
                if ($priorityValue > 0)
                  $badgeStyle .= 'cursor:pointer;';
                ?>
                <?php if ($ordersCanManage): ?>
                  <button type="button" class="badge <?= $priorityBadge ?> orders-priority-chip priority-badge-clickable" style="<?= $badgeStyle ?>"
                    data-order-id="<?= $orderId ?>" data-priority="<?= $priorityValue ?>"
                    data-priority-date="<?= htmlspecialchars($priorityDateRaw) ?>">
                    <?= $priorityEmoji ?>     <?= htmlspecialchars($priorityLabel) ?>
                    <?php if ($priorityDateFmt): ?>
                      <span style="opacity:.75;font-weight:400;">· <?= htmlspecialchars($priorityDateFmt) ?></span>
                    <?php endif; ?>
                  </button>
                <?php else: ?>
                  <button type="button" class="badge <?= $priorityBadge ?> orders-priority-chip" style="<?= $badgeStyle ?> pointer-events:none;">
                    <?= $priorityEmoji ?>     <?= htmlspecialchars($priorityLabel) ?>
                    <?php if ($priorityDateFmt): ?>
                      <span style="opacity:.75;font-weight:400;">· <?= htmlspecialchars($priorityDateFmt) ?></span>
                    <?php endif; ?>
                  </button>
                <?php endif; ?>
              </td>
              <?php if ($quickItemStatusScope !== ''): ?>
                <?php
                $quickItemCount = $quickItemCountsByOrder[$orderId] ?? 0;
                $quickOrderNumber = (string) ($row['order_number'] ?? $row['external_order_id'] ?? $orderId);
                ?>
                <td class="text-center text-nowrap" data-quick-item-status-cell>
                  <button type="button" class="btn btn-xs btn-outline-info js-quick-item-status"
                    data-order-id="<?= $orderId ?>" data-order-number="<?= htmlspecialchars($quickOrderNumber, ENT_QUOTES, 'UTF-8') ?>"
                    aria-haspopup="dialog" aria-label="Edit item statuses for order <?= htmlspecialchars($quickOrderNumber, ENT_QUOTES, 'UTF-8') ?>"<?= $quickItemCount === 0 ? ' hidden' : '' ?>>
                    <i class="fas fa-tasks mr-1" aria-hidden="true"></i><span data-quick-item-count><?= $quickItemCount ?></span>
                  </button>
                  <span class="text-muted" data-quick-item-empty<?= $quickItemCount !== 0 ? ' hidden' : '' ?>>—</span>
                </td>
              <?php endif; ?>
              <?php
              $status = strtoupper((string) ($row['status'] ?? ''));
              $statusLabel = ordersGetStatusLabel($conn, 'order', $status);
              $statusColor = ordersGetStatusColor($conn, 'order', $status) ?: '#6c757d';
              $statusStyle = 'background-color:' . htmlspecialchars($statusColor, ENT_QUOTES, 'UTF-8') . ';'
                . 'border-color:' . htmlspecialchars($statusColor, ENT_QUOTES, 'UTF-8') . ';'
                . 'color:' . ordersContrastColor($statusColor) . ';';
              ?>
              <td class="text-center orders-status-cell" data-status-cell="<?= $orderId ?>"
                data-status-code="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"
                data-status-color="<?= htmlspecialchars($statusColor, ENT_QUOTES, 'UTF-8') ?>"
                data-status-label="<?= htmlspecialchars($statusLabel ?: '-', ENT_QUOTES, 'UTF-8') ?>">
                <div class="orders-status-layout">
                  <?= ordersPriorityAiIndicator(isset($ordersAiPriorityMap[$orderId])) ?>
                  <div class="orders-status-content">
                    <button type="button" class="btn btn-xs orders-status-chip" style="<?= $statusStyle ?> pointer-events:none;">
                      <?= htmlspecialchars($statusLabel ?: '-') ?>
                    </button>
                    <?php if ((int) ($row['status_override'] ?? 0) === 1): ?>
                      <span class="badge badge-warning ml-1" title="Item changes are saved, but the overall order status is locked">
                        <i class="fas fa-lock mr-1"></i>Workflow paused
                      </span>
                    <?php endif; ?>
                  </div>
                </div>
              </td>
              <?php
              $assignedUsersRaw = trim((string) ($row['assigned_users'] ?? ''));
              $itemAssignedUsersRaw = trim((string) ($row['item_assigned_users'] ?? ''));
              if ($itemAssignedUsersRaw !== '') {
                $assignedUsersRaw .= ($assignedUsersRaw !== '' ? ';;' : '') . $itemAssignedUsersRaw;
              }
              ?>
              <?php if ($isPendingContactView): ?>
                <td class="pending-contact-last-column"><?= pendingContactLastCell($row) ?></td>
                <td class="pending-contact-next-column"><?= pendingContactCell($row, auth_can('orders.work')) ?></td>
              <?php else: ?>
                <td data-assigned-cell="<?= $orderId ?>"><?= render_assigned_users_html($conn, $orderId, $assignedUsersRaw) ?></td>
              <?php endif; ?>


              <td class="text-nowrap">
                <?php if ($detailStatusDateRule): ?>
                  <?php if ($detailStatusDateFmt !== ''): ?>
                    <span class="badge badge-secondary ml-2 px-3 py-2"
                      title="<?= htmlspecialchars((string) ($detailStatusDateRule['label'] ?? $detailStatusCode)) ?>">
                      <?= htmlspecialchars($detailStatusDateFmt) ?>
                    </span>
                  <?php else: ?>
                    <span class="badge badge-warning ml-2 px-3 py-2"
                      title="<?= htmlspecialchars((string) ($detailStatusDateRule['empty'] ?? 'Status date not found')) ?>">
                      —
                    </span>
                  <?php endif; ?>
                <?php else: ?>
                <span data-take-assign-cell="<?= $orderId ?>" data-dept-code="<?= htmlspecialchars((string) $uiDeptCode) ?>">
                  <?= render_order_take_assign_html(
                    $conn,
                    $orderId,
                    (string) $uiDeptCode,
                    $perm,
                    $meUserId,
                    $assignedUsersRaw
                  ) ?>
                </span>
                <?php endif; ?>
              </td>
            </tr>

            <!-- Detail row (hidden, will be filled via AJAX) -->
            <tr class="order-detail-row">
              <td colspan="<?= (int) $ordersTableColumnCount ?>">

              <div id="detail-<?= $orderId ?>" class="detail-wrap"></div>
              </td>
            </tr>

          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

  </div>
</div>
<?php require __DIR__ . '/orders_pending_contact_modal.php'; ?>
<?php if ($showPrintFilterTab): ?>
  <?php
  $printFilterBaseQuery = array_filter($_GET, static fn($value): bool => is_scalar($value) && (string) $value !== '');
  $printFilterBaseQuery['page'] = $page;
  unset($printFilterBaseQuery['print_material'], $printFilterBaseQuery['print_finish']);
  if ($printedRibsFilterActive) {
    unset($printFilterBaseQuery['item_feature']);
  }
  $printFilterFields = [
    'print_material' => ['label' => 'Material', 'options' => $printMaterialOptions, 'selected' => $fPrintMat],
    'print_finish' => ['label' => 'Finish', 'options' => $printFinishOptions, 'selected' => $fPrintFin],
  ];
  ?>
  <div class="modal" id="ordersPrintFiltersModal" tabindex="-1" role="dialog" aria-hidden="true" aria-labelledby="ordersPrintFiltersTitle">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <form method="get" class="modal-content bg-dark text-light">
        <?php foreach ($printFilterBaseQuery as $name => $value): ?>
          <?php if ($name !== 'item_feature'): ?>
            <input type="hidden" name="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') ?>">
          <?php endif; ?>
        <?php endforeach; ?>
        <div class="modal-header">
          <h5 class="modal-title" id="ordersPrintFiltersTitle">Print filters</h5>
          <button type="button" class="close text-light" data-close-print-filters aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
          <div class="row">
            <?php foreach ($printFilterFields as $name => $field): ?>
              <div class="form-group col-sm-4 mb-sm-0">
                <label for="quick-<?= $name ?>"><?= htmlspecialchars($field['label']) ?></label>
                <select class="form-control" id="quick-<?= $name ?>" name="<?= $name ?>">
                  <?= fOpt('', '— All —', $field['selected']) ?>
                  <?php if ($field['selected'] !== '' && !in_array($field['selected'], $field['options'], true)): ?>
                    <?= fOpt($field['selected'], $field['selected'], $field['selected']) ?>
                  <?php endif; ?>
                  <?php foreach ($field['options'] as $option): ?>
                    <?= fOpt($option, $option, $field['selected']) ?>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endforeach; ?>
            <div class="form-group col-sm-4 mb-sm-0">
              <label for="quick-printed-ribs">Printed Ribs</label>
              <select class="form-control" id="quick-printed-ribs" name="item_feature">
                <?= fOpt($printedRibsFilterActive ? '' : $fItemFeature, '— All —', $fItemFeature) ?>
                <?= fOpt('printed_ribs', 'Yes', $fItemFeature) ?>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <?php if ($printFilterCount > 0): ?>
            <a class="btn btn-outline-secondary mr-auto" href="?<?= htmlspecialchars(http_build_query($printFilterBaseQuery), ENT_QUOTES, 'UTF-8') ?>">Clear print filters</a>
          <?php endif; ?>
          <button type="button" class="btn btn-secondary" data-close-print-filters>Cancel</button>
          <button type="submit" class="btn btn-primary">Apply filters</button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>
<?php if ($quickItemStatusScope !== ''): ?>
  <div class="modal" id="quickItemStatusModal" tabindex="-1" role="dialog" aria-hidden="true"
    aria-labelledby="quickItemStatusTitle" data-csrf-token="<?= htmlspecialchars($_SESSION['orders_quick_status_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
      <div class="modal-content bg-dark text-light">
        <div class="modal-header">
          <h5 class="modal-title" id="quickItemStatusTitle">Item status</h5>
          <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">&times;</button>
        </div>
        <div class="modal-body" data-quick-item-status-list></div>
      </div>
    </div>
  </div>
<?php endif; ?>
<div class="modal fade" id="inviteModal" tabindex="-1" role="dialog" aria-labelledby="inviteModalLabel"
  aria-hidden="true">
  <div class="modal-dialog modal-md" role="document">
    <div class="modal-content bg-dark text-light">

      <div class="modal-header">
        <h5 class="modal-title" id="inviteModalLabel">Assign / Invite</h5>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">
        <input type="hidden" id="inviteOrderId" value="">
        <input type="hidden" id="inviteMode" value="">
        <input type="hidden" id="inviteDeptCode" value="">

        <label class="text-muted">Search employee</label>
        <input type="text" id="empSearch" class="form-control form-control-sm bg-dark text-light"
          placeholder="Type name, e.g. Andrej">

        <div id="empResults" class="list-group mt-2"></div>

        <small class="text-muted d-block mt-2">
          Search shows employees enabled for personal orders.
        </small>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">
          Close
        </button>
      </div>

    </div>
  </div>
</div>
<script>
  function orderRowById(orderId) {
    return $('#ordersTable .order-row[data-order-id="' + orderId + '"]');
  }

  let orderDetailFocusToken = 0;

  function ordersDetailViewportTop() {
    const stickyTop = parseFloat(
      getComputedStyle(document.documentElement).getPropertyValue('--orders-table-head-top')
    );
    const tableHeadH = $('#ordersTable thead').outerHeight() || 36;

    return (isNaN(stickyTop) ? 0 : stickyTop) + tableHeadH + 10;
  }

  function getOrderRowPinnedTop(orderId) {
    const $row = orderRowById(orderId);
    if (!$row.length || !$row[0]) return null;

    const rect = $row[0].getBoundingClientRect();
    const viewportTop = ordersDetailViewportTop();
    const viewportBottom = Math.max(viewportTop + 60, window.innerHeight - 48);

    return Math.min(Math.max(rect.top, viewportTop), viewportBottom);
  }

  function stabilizeOrderDetailFocus(orderId, pinnedTop) {
    if (pinnedTop === null) return;

    const token = ++orderDetailFocusToken;

    function keepPinned() {
      if (token !== orderDetailFocusToken) return;

      const $row = orderRowById(orderId);
      if (!$row.length || !$row[0]) return;

      const rect = $row[0].getBoundingClientRect();
      const targetTop = Math.max(pinnedTop, ordersDetailViewportTop());
      const delta = rect.top - targetTop;

      if (Math.abs(delta) > 1) {
        window.scrollTo(
          window.pageXOffset || window.scrollX || 0,
          Math.max(0, (window.pageYOffset || window.scrollY || 0) + delta)
        );
      }
    }

    if (window.requestAnimationFrame) {
      window.requestAnimationFrame(keepPinned);
    } else {
      setTimeout(keepPinned, 0);
    }

    [40, 120, 180, 260].forEach(function (delay) {
      setTimeout(keepPinned, delay);
    });
  }

  function openOrderDetailState(orderId, options) {
    const $wrap = $('#detail-' + orderId);
    const opts = options || {};
    const pinnedTop = opts.stabilizeFocus === false ? null : getOrderRowPinnedTop(orderId);

    $('.detail-wrap').not($wrap).filter(':visible').stop(true, true).slideUp(120);
    $('#ordersTable .order-row-open').removeClass('order-row-open').find('.btn-toggle-detail').attr('aria-expanded', 'false');
    orderRowById(orderId).addClass('order-row-open').find('.btn-toggle-detail').attr('aria-expanded', 'true');
    $('#ordersTable').addClass('table-has-open');

    stabilizeOrderDetailFocus(orderId, pinnedTop);
  }

  function closeOrderDetailState(orderId) {
    const $wrap = $('#detail-' + orderId);
    const $row = orderRowById(orderId);

    orderDetailFocusToken++;

    $wrap.stop(true, true).slideUp(120, function () {
      $row.removeClass('order-row-open').find('.btn-toggle-detail').attr('aria-expanded', 'false');

      if (!$('#ordersTable .order-row-open').length) {
        $('#ordersTable').removeClass('table-has-open');
      }
    });
  }

  $(function () {

    function escapeHtml(s) {
      return ('' + s).replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m]));
    }

    $('.btn-toggle-detail').on('click', function (e) {
      e.preventDefault();
      e.stopPropagation();

      const orderId = $(this).data('order-id');
      const $wrap = $('#detail-' + orderId);
      const isOpen = $wrap.is(':visible') && orderRowById(orderId).hasClass('order-row-open');

      // toggle if already loaded
      if ($wrap.data('loaded')) {
        if (isOpen) {
          closeOrderDetailState(orderId);
        } else {
          openOrderDetailState(orderId);
          $wrap.stop(true, true).slideDown(120);
        }
        return;
      }

      $wrap.html('<div class="p-3 text-muted"><span class="spinner-border spinner-border-sm"></span> Načítavam detail…</div>');
      openOrderDetailState(orderId);
      $wrap.show();

      $.ajax({
        url: 'scripts/orders/get_order_detail.php',
        method: 'POST',
        dataType: 'json',
        data: { order_id: orderId },
        success: function (resp) {
          if (!resp || !resp.ok) {
            $wrap.html('<div class="p-3"><div class="alert alert-danger mb-0">Chyba: ' + escapeHtml(resp && resp.error ? resp.error : 'unknown') + '</div></div>');
            return;
          }
          $wrap.html(resp.html);
          $wrap.data('loaded', true);
        },
        error: function (xhr) {
          const msg = xhr && xhr.responseText
            ? xhr.responseText.substring(0, 600)
            : 'No response body';
          $wrap.html(
            '<div class="p-3"><div class="alert alert-danger mb-0">' +
            '<b>Chyba pri načítaní detailu</b><br>' +
            'HTTP ' + escapeHtml(xhr.status || 'error') + '<br>' +
            '<small style="white-space:pre-wrap;">' + escapeHtml(msg) + '</small>' +
            '</div></div>'
          );
        }
      });
    });
  });


  $(document).on('click', '.btn-close-order-detail', function (e) {
    e.preventDefault();
    e.stopPropagation();
    closeOrderDetailState($(this).data('order-id'));
  });


  // Open invite modal
  $(document).on('click', '.btn-invite-collab', function () {
    const orderId = $(this).data('order-id');
    $('#inviteOrderId').val(orderId);
    $('#inviteDeptCode').val($(this).data('dept-code') || '');
    $('#inviteMode').val($(this).data('mode') || 'invite');
    $('#empSearch').val('');
    $('#empResults').html('');
    $('#inviteModal').modal('show');
  });

  // Debounced employee search
  let empTimer = null;

  $(document).on('input', '#empSearch', function () {
    const q = $(this).val().trim();
    clearTimeout(empTimer);

    empTimer = setTimeout(function () {
      if (q.length < 2) {
        $('#empResults').html('');
        return;
      }

      $('#empResults').html('<div class="text-muted p-2"><span class="spinner-border spinner-border-sm"></span> Searching…</div>');

      $.ajax({
        url: 'scripts/employees/employees_search.php',
        method: 'GET',
        dataType: 'json',
        data: {
          q: q,
          dept_code: $('#inviteDeptCode').val()
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            $('#empResults').html('<div class="text-danger p-2">Search error</div>');
            return;
          }

          const items = resp.items || [];
          if (!items.length) {
            $('#empResults').html('<div class="text-muted p-2">No results</div>');
            return;
          }

          let html = '';
          items.forEach(function (it) {
            const mode = $('#inviteMode').val() || 'invite';
            const label = mode === 'assign' ? 'Assign To' : 'Invite';

            html += `
            <button type="button"
                    class="list-group-item list-group-item-action bg-dark text-light d-flex justify-content-between align-items-center btn-emp-pick"
                    data-emp-id="${it.id}">
              <span>${it.name}</span>
              <span class="btn btn-info btn-sm">${label}</span>
            </button>
          `;
          });
          $('#empResults').html(html);
        },
        error: function () {
          $('#empResults').html('<div class="text-danger p-2">Search request failed</div>');
        }
      });

    }, 220);
  });

  // Click on employee -> invite
  $(document).on('click', '.btn-emp-pick', function () {
    const empId = $(this).data('emp-id');
    const orderId = $('#inviteOrderId').val();

    $.ajax({
      url: 'scripts/orders/invite_collab.php',
      method: 'POST',
      dataType: 'json',
      data: {
        order_id: orderId,
        employee_id: empId,
        dept_code: $('#inviteDeptCode').val(),
        mode: $('#inviteMode').val()
      },
      success: function (resp) {
        if (!resp || !resp.ok) {
          if (typeof showOrderActionToast === 'function') {
            showOrderActionToast(resp && resp.conflict_code ? 'warning' : 'error', resp && resp.error ? resp.error : 'Invite error', resp && resp.conflict_code ? 'Obsadené' : 'Chyba');
            if (typeof updateOrderAssignmentCells === 'function') updateOrderAssignmentCells(resp);
          } else {
            alert('Invite error: ' + (resp && resp.error ? resp.error : 'unknown'));
          }
          return;
        }
        $('#inviteModal').modal('hide');

        if (resp.avatars_html !== undefined && resp.order_id) {
          $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);

          if (resp.take_assign_html !== undefined) {
            $('[data-take-assign-cell="' + resp.order_id + '"]').html(resp.take_assign_html);
          }

          const $wrap = $('#detail-' + resp.order_id);
          if ($wrap.length && $wrap.data('loaded')) {
            reloadOrderDetail(resp.order_id);
          }
          return;
        }

        location.reload();
      },
      error: function (xhr) {
        const resp = typeof parseOrderActionError === 'function' ? parseOrderActionError(xhr) : null;
        if (typeof showOrderActionToast === 'function') {
          showOrderActionToast(resp && resp.conflict_code ? 'warning' : 'error', resp && resp.error ? resp.error : 'Invite error (request failed)', resp && resp.conflict_code ? 'Obsadené' : 'Chyba');
          if (typeof updateOrderAssignmentCells === 'function') updateOrderAssignmentCells(resp);
        } else {
          alert(resp && resp.error ? resp.error : 'Invite error (request failed)');
        }
      }
    });
  });
  // klik na celý riadok otvorí detail
  $(document).on('click', '.order-row', function (e) {

    if ($(e.target).closest('button, a, .btn, input, select, textarea, label, .priority-badge-clickable, [data-quick-item-status-cell]').length) {
      return;
    }

    const $btn = $(this).find('.btn-toggle-detail');

    if ($btn.length) {
      $btn.trigger('click');
    }
  });
  function renderOptionsPretty(data) {
    if (!data || Object.keys(data).length === 0) {
      return '<div class="text-muted">No options</div>';
    }

    function esc(s) {
      return ('' + s).replace(/[&<>"']/g, m => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
      }[m]));
    }

    function section(title, obj) {
      if (!obj || Object.keys(obj).length === 0) return '';

      let rows = '';
      for (let k in obj) {
        rows += `
        <div class="mb-1">
          <span class="text-muted">${esc(k)}:</span>
          <b>${esc(obj[k])}</b>
        </div>
      `;
      }

      return `
      <div class="card bg-secondary mb-3">
        <div class="card-header py-2">
          <b>${esc(title)}</b>
        </div>
        <div class="card-body py-2">
          ${rows}
        </div>
      </div>
    `;
    }

    const bike = {};
    const personal = {};
    const graphics = {};
    const seat = {};
    const files = {};
    const other = {};

    for (let k in data) {
      let v = data[k];
      let displayKey = k;

      if (k === 'name-color') {
        displayKey = 'number plates color';
      }

      if (k === 'applyinggraphics') {
        displayKey = 'Fitting';
      }

      if (k === 'number-font' || k === 'name-font') {
        const match = ('' + v).match(/(\d+)$/);
        if (match) {
          v = match[1];
        }
      }

      if (v === null || v === '' || typeof v === 'object') continue;

      const key = k.toLowerCase();

      if (k === 'Category Info' || key.includes('category')) {
        bike[displayKey] = v;
      } else if (key.includes('name') || key.includes('number')) {
        personal[displayKey] = v;
      } else if (
        key.includes('material') ||
        key.includes('finish') ||
        key.includes('fork') ||
        key.includes('draft')
      ) {
        graphics[displayKey] = v;
      } else if (key.includes('seat')) {
        seat[displayKey] = v;
      } else if (key === 'file' || key.includes('image') || key.includes('upload')) {
        files[displayKey] = v;
      } else if (!k.startsWith('_')) {
        other[displayKey] = v;
      }
    }

    let warnings = [];

    const hasCategoryInfo = data['Category Info'] || data.category_info || data.category || (
      (data.category_brand || data.brand) &&
      (data.category_model || data.model) &&
      (data.category_year_range || data.year)
    );
    if (!hasCategoryInfo) warnings.push('Missing category / bike info');
    if (!data['name']) warnings.push('Missing rider name');
    if (!data['number']) warnings.push('Missing number');
    if (!data['file']) warnings.push('Missing uploaded file / logo');

    let html = '';

    if (warnings.length) {
      html += `
      <div class="alert alert-warning">
        <b>Check before production:</b><br>
        ${warnings.map(w => `<span class="badge badge-danger mr-1 mb-1">${esc(w)}</span>`).join('')}
      </div>
    `;
    } else {
      html += `
      <div class="alert alert-success py-2">
        <b>Production data looks complete.</b>
      </div>
    `;
    }

    if (data['file']) {
      const url = esc(data['file']);

      html += `
      <div class="card bg-dark border-info mb-3">
        <div class="card-header py-2">
          <b>Uploaded File / Logo Preview</b>
        </div>
        <div class="card-body">
          <a href="${url}" target="_blank" rel="noopener">
            <img src="${url}"
                 alt="Uploaded file preview"
                 style="max-width:220px; max-height:160px; border-radius:10px; border:1px solid rgba(255,255,255,.25); object-fit:contain; background:#fff; padding:6px;">
          </a>
          <div class="mt-2">
            <a href="${url}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info">
              Open original file
            </a>
          </div>
        </div>
      </div>
    `;
    }

    html += section('Bike / Category', bike);
    html += section('Personalization', personal);
    html += section('Graphics', graphics);
    html += section('Seat Cover', seat);
    html += section('Files', files);
    html += section('Other', other);

    return html;
  }

  // ===== FIX JSON + MODAL =====

  // helper – vždy bezpečne načíta JSON
  function getOptionsData($btn) {
    const raw = $btn.attr('data-options') || '';

    try {
      return JSON.parse(raw);
    } catch (e) {
      return {};
    }
  }

  $(document).on('click', '#btnEditInternalOptions', function () {
    renderInternalEditor(currentInternalOptions);

    $('#internalOptionsEditBox').show();
    $('#btnEditInternalOptions').hide();
  });
  $(document).on('click', '#btnAddInternalBlock', function () {
    $('#internalBlocksEditor').append(`
    <div class="card bg-secondary mb-2 internal-block">
      <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <input type="text"
               class="form-control form-control-sm internal-block-name"
               value=""
               placeholder="Block name"
               style="max-width:320px;">

        <div>
          <button type="button" class="btn btn-xs btn-outline-light btn-add-internal-field">
            <i class="fas fa-plus"></i> Field
          </button>
          <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-block">
            <i class="fas fa-trash"></i>
          </button>
        </div>
      </div>

      <div class="card-body py-2 internal-fields">
        <div class="form-row align-items-center mb-2 internal-field">
          <div class="col-md-4">
            <input type="text" class="form-control form-control-sm internal-field-key" placeholder="Field name">
          </div>
          <div class="col-md-7">
            <input type="text" class="form-control form-control-sm internal-field-value" placeholder="Value">
          </div>
          <div class="col-md-1 text-right">
            <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-field">×</button>
          </div>
        </div>
      </div>
    </div>
  `);
  });

  $(document).on('click', '.btn-add-internal-field', function () {
    $(this).closest('.internal-block').find('.internal-fields').append(`
    <div class="form-row align-items-center mb-2 internal-field">
      <div class="col-md-4">
        <input type="text" class="form-control form-control-sm internal-field-key" placeholder="Field name">
      </div>
      <div class="col-md-7">
        <input type="text" class="form-control form-control-sm internal-field-value" placeholder="Value">
      </div>
      <div class="col-md-1 text-right">
        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-field">×</button>
      </div>
    </div>
  `);
  });

  $(document).on('click', '.btn-remove-internal-field', function () {
    $(this).closest('.internal-field').remove();
  });

  $(document).on('click', '.btn-remove-internal-block', function () {
    if (confirm('Remove this block?')) {
      $(this).closest('.internal-block').remove();
    }
  });
  /*
    $(document).on('click', '#btnSaveInternalOptions', function () {
      const data = collectInternalEditorData();
      const raw = JSON.stringify(data);
  
      $.post('scripts/orders/update_item_internal_options.php', {
        item_id: currentOptionsItemId,
        internal_options_json: raw
      }, function (res) {
        if (!res || !res.ok) {
          alert(res && res.error ? res.error : 'Save failed');
          return;
        }
  
        $('#optionsModal').modal('hide');
        location.reload();
      }, 'json');
    });
  */
  $(document).on('click', '.btn-edit-country', function (e) {
    e.stopPropagation();

    const $btn = $(this);
    const orderId = $btn.data('order-id');
    const current = ($btn.attr('data-country') || '').toUpperCase();

    const next = prompt('New country code (2 letters, e.g. GB, US, DE):', current);
    if (next === null) return;

    const country = next.trim().toUpperCase();
    if (!/^[A-Z]{2}$/.test(country)) {
      alert('Country must be 2-letter code, e.g. GB, US, DE');
      return;
    }

    $.ajax({
      url: 'scripts/orders/update_order_country.php',
      method: 'POST',
      dataType: 'json',
      data: {
        order_id: orderId,
        country: country
      },
      success: function (resp) {
        if (!resp || !resp.ok) {
          alert('Country update error: ' + (resp && resp.error ? resp.error : 'unknown'));
          return;
        }

        const finalCountry = resp.country || country;

        $btn.attr('data-country', finalCountry);
        $btn.closest('div').find('.order-country-display').text(finalCountry);

        // grid country column sa najistejšie zosúladí refreshom
        setTimeout(function () {
          location.reload();
        }, 300);
      },
      error: function () {
        alert('Country update request failed');
      }
    });
  });
  $(document).on('click', '.btn-edit-order-header', function () {
    const $editBtn = $(this);
    const mode = $editBtn.data('mode') || 'edit';
    const $detail = $editBtn.closest('.detail-wrap');
    const $panel = $detail.find('.order-header-edit');

    if (mode === 'edit') {
      $detail.find('.order-header-summary').stop(true, true).hide();
      $panel.slideDown(150);
      $editBtn.data('mode', 'save')
        .removeClass('btn-light').addClass('btn-warning')
        .html('💾 Save changes');
    } else {
      // Deleguj na skrytý save button
      $panel.find('.btn-save-order-header').trigger('click');
    }
  });

  $(document).on('click', '.btn-cancel-order-header', function () {
    const $panel = $(this).closest('.order-header-edit');
    const $editBtn = $panel.closest('.detail-wrap').find('.btn-edit-order-header');
    $panel.slideUp(150);
    $panel.closest('.detail-wrap').find('.order-header-summary').stop(true, true).fadeIn(120);
    $editBtn.data('mode', 'edit')
      .removeClass('btn-warning').addClass('btn-light')
      .html('✏️ Edit header');
  });

  $(document).on('input', '.edit-customs-ddp-amount', function () {
    const amount = parseFloat(String($(this).val() || '').replace(',', '.'));
    if (amount > 0) {
      $(this).closest('.order-header-edit').find('.edit-customs-ddp-enabled').prop('checked', true);
    }
  });

  $(document).on('click', '.btn-save-order-header', function () {
    const $box = $(this).closest('.order-header-edit');
    const orderId = $box.find('.edit-order-id').val();
    const $btn = $(this);
    const $editBtn = $box.closest('.detail-wrap').find('.btn-edit-order-header');

    $btn.prop('disabled', true).text('Saving...');

    const payload = {
      order_id: orderId,
      customer_name: $box.find('.edit-customer-name').val(),
      delivery: $box.find('.edit-delivery').val(),
      payment: $box.find('.edit-payment').val(),
      customs_identifier: $box.find('.edit-customs-identifier').val(),
      customs_ddp_enabled: $box.find('.edit-customs-ddp-enabled').is(':checked') ? 1 : 0,
      customs_ddp_amount: $box.find('.edit-customs-ddp-amount').val(),
      customs_ddp_note: $box.find('.edit-customs-ddp-note').val(),

      'billing[name]': $box.find('.edit-billing-name').val(),
      'billing[company]': $box.find('.edit-billing-company').val(),
      'billing[company_id]': $box.find('.edit-billing-company-id').val(),
      'billing[street]': $box.find('.edit-billing-street').val(),
      'billing[city]': $box.find('.edit-billing-city').val(),
      'billing[zip]': $box.find('.edit-billing-zip').val(),
      'billing[country]': $box.find('.edit-billing-country').val(),
      'billing[email]': $box.find('.edit-billing-email').val(),
      'billing[phone]': $box.find('.edit-billing-phone').val(),

      'shipping[name]': $box.find('.edit-shipping-name').val(),
      'shipping[company]': $box.find('.edit-shipping-company').val(),
      'shipping[company_id]': $box.find('.edit-shipping-company-id').val(),
      'shipping[street]': $box.find('.edit-shipping-street').val(),
      'shipping[city]': $box.find('.edit-shipping-city').val(),
      'shipping[zip]': $box.find('.edit-shipping-zip').val(),
      'shipping[country]': $box.find('.edit-shipping-country').val(),
      'shipping[email]': $box.find('.edit-shipping-email').val(),
      'shipping[phone]': $box.find('.edit-shipping-phone').val()
    };
    ['billing', 'shipping'].forEach(function (type) {
      const $state = $box.find('.edit-' + type + '-state:enabled');
      if ($state.length) payload[type + '[state]'] = $state.val();
    });
    const $ownerSelect = $box.find('.edit-owner-employee-id');
    if ($ownerSelect.length && String($ownerSelect.val() || '') !== String($ownerSelect.data('currentOwnerEmployeeId') || '')) {
      payload.owner_employee_id = $ownerSelect.val();
    }

    $.ajax({
      url: 'scripts/orders/update_order_header.php',
      method: 'POST',
      dataType: 'json',
      data: payload,
      success: function (resp) {
        if (!resp || !resp.ok) {
          alert('Save error: ' + (resp && resp.error ? resp.error : 'unknown'));
          $btn.prop('disabled', false).text('Save changes');
          return;
        }

        // Reset Edit header buttonu pred refreshom detailu
        $editBtn.data('mode', 'edit')
          .removeClass('btn-warning').addClass('btn-light')
          .html('✏️ Edit header');

        const customsMissing = resp.customs_identifier_missing === true;
        const $orderRow = $('#ordersTable .order-row[data-order-id="' + orderId + '"]');
        if (resp.customer_name !== undefined) {
          $orderRow.find('[data-order-customer-name]').text(resp.customer_name || '-');
        }
        $orderRow.toggleClass('order-customs-id-missing', customsMissing);
        if (!customsMissing) {
          $orderRow.find('.order-customs-id-warning').remove();
        } else if (!$orderRow.find('.order-customs-id-warning').length) {
          const customsLabel = $box.find('[data-customs-identifier-label]').text() || 'Customs / Tax ID';
          $('<div>', {
            class: 'order-customs-id-warning',
            title: 'Customs identifier required before customs clearance'
          }).append($('<i>', {
            class: 'fas fa-exclamation-triangle',
            'aria-hidden': 'true'
          })).append(document.createTextNode(' Missing ' + customsLabel)).appendTo($orderRow.children('[data-order-country-cell]'));
        }

        reloadOrderDetail(orderId);
      },
      error: function () {
        alert('Save request failed');
        $btn.prop('disabled', false).text('Save changes');
      }
    });
  });

  $(document).on('keypress', '.tracking-number', function (e) {
    if (e.which === 13) {
      e.preventDefault();
      e.stopPropagation();
      $(this).closest('.tracking-add-row, .form-row').find('.btn-add-tracking').trigger('click');
    }
  });

  $(document)
    .off('keydown.orderDetailEnterInvoice')
    .on('keydown.orderDetailEnterInvoice', '.invoice-number', function (e) {
      if ((e.key && e.key !== 'Enter') || (!e.key && e.which !== 13)) return;

      e.preventDefault();
      e.stopImmediatePropagation();
      $(this).closest('.form-row').find('.btn-add-invoice').trigger('click');
    });

  $(document)
    .off('keydown.orderDetailEnterItemSave')
    .on('keydown.orderDetailEnterItemSave', '.item-title, .item-sku, .item-label, .item-qty', function (e) {
      if ((e.key && e.key !== 'Enter') || (!e.key && e.which !== 13)) return;

      e.preventDefault();
      e.stopImmediatePropagation();
      $(this).closest('tr').find('.btn-save-item').trigger('click');
    });

  $(document)
    .off('keydown.orderDetailEnterWaitingSave')
    .on('keydown.orderDetailEnterWaitingSave', '.item-waiting-note, .item-expected-date', function (e) {
      if ((e.key && e.key !== 'Enter') || (!e.key && e.which !== 13)) return;

      e.preventDefault();
      e.stopImmediatePropagation();

      const $row = $(this).closest('tr');
      const $status = $row.find('.item-status-select').first();
      if ($status.length) {
        $status.trigger('change');
      } else {
        $row.find('.btn-save-item').trigger('click');
      }
    });

  function orderDetailCopyText(text) {
    text = String(text || '');
    if (!text) {
      return $.Deferred().reject().promise();
    }

    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }

    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', 'readonly');
    textarea.style.position = 'fixed';
    textarea.style.top = '-1000px';
    textarea.style.left = '-1000px';
    document.body.appendChild(textarea);
    textarea.select();

    try {
      const ok = document.execCommand('copy');
      document.body.removeChild(textarea);
      return ok ? $.Deferred().resolve().promise() : $.Deferred().reject().promise();
    } catch (err) {
      document.body.removeChild(textarea);
      return $.Deferred().reject(err).promise();
    }
  }

  $(document)
    .off('click.orderDetailCopyInline')
    .on('click.orderDetailCopyInline', '.btn-copy-inline[data-copy]:not(.order-header-number)', function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const text = String($btn.attr('data-copy') || '');
      if (!text) return;

      Promise.resolve(orderDetailCopyText(text)).then(function () {
        if (navigator.vibrate) {
          navigator.vibrate(18);
        }
        $btn.addClass('copy-success');
        const oldTitle = $btn.attr('title') || '';
        $btn.attr('title', 'Copied');
        setTimeout(function () {
          $btn.removeClass('copy-success');
          if (oldTitle) {
            $btn.attr('title', oldTitle);
          } else {
            $btn.removeAttr('title');
          }
        }, 900);
      }).catch(function () {
        alert('Copy failed');
      });
    });


  $(document).on('click', '.btn-add-invoice', function () {
    const orderId = $(this).data('order-id');
    const $box = $(this).closest('.form-row');

    $.post('scripts/orders/add_invoice.php', {
      order_id: orderId,
      invoice_number: $box.find('.invoice-number').val()
    }, function (res) {
      if (!res.ok) {
        alert(res.error || 'Error');
        return;
      }

      // clear input
      $box.find('.invoice-number').val('');

      reloadOrderDetail(orderId);

    }, 'json');
  });
  function reloadOrderDetail(orderId) {
    const $wrap = $('#detail-' + orderId);
    if (!$wrap.length) return;

    const activityWasOpen = $wrap.find('.activity-log-panel:visible').length > 0;

    // Zapamätaj si presnú scroll pozíciu PRED akoukoľvek manipuláciou s DOM.
    const scrollX = window.scrollX;
    const scrollY = window.scrollY;

    // Ak je práve fokusovaný input/select vnútri detailu (napr. rozeditovaný
    // riadok položky), odfokusuj ho skôr než ho zmažeme z DOM. Inak prehliadač
    // stráca focus target a niektoré browsery na to reagujú skokom scrollu
    // na začiatok stránky / na <body>.
    const activeEl = document.activeElement;
    if (activeEl && $wrap.find(activeEl).length) {
      $(activeEl).trigger('blur');
    }

    $wrap.removeData('loaded');
    $wrap.html('<div class="p-3 text-muted"><span class="spinner-border spinner-border-sm"></span> Načítavam detail…</div>');

    // Vynútený "open" stav — nikdy netogglujeme cez .btn-toggle-detail click,
    // lebo ten je toggle (open/close) a pri pretrvávajúcom data('loaded')=true
    // by mohol detail namiesto refreshu rovno zavrieť.
    openOrderDetailState(orderId, { stabilizeFocus: false });
    $wrap.stop(true, true).show();
    window.scrollTo(scrollX, scrollY);

    $.ajax({
      url: 'scripts/orders/get_order_detail.php',
      method: 'POST',
      dataType: 'json',
      data: { order_id: orderId },
      success: function (resp) {
        if (!resp || !resp.ok) {
          $wrap.html('<div class="p-3"><div class="alert alert-danger mb-0">Chyba: ' +
            (resp && resp.error ? resp.error : 'unknown') + '</div></div>');
          return;
        }
        $wrap.html(resp.html);
        $wrap.data('loaded', true);
        if (activityWasOpen) {
          $wrap.find('.activity-log-panel').show();
        }

        // Výška detailu sa po naplnení obsahu zmenila — vráť scroll presne
        // tam, kde bol pred refreshom.
        window.scrollTo(scrollX, scrollY);
      },
      error: function () {
        $wrap.html('<div class="p-3"><div class="alert alert-danger mb-0">Chyba pri refreshi detailu</div></div>');
      }
    });
  }

  window.reloadOrderDetail = reloadOrderDetail;

  function followupSplitGuardMessage($panel) {
    return String($panel.attr('data-followup-split-message') || 'Order Split needs at least two total active units on the source order.');
  }

  function warnFollowupSplit($panel, message) {
    const warning = message || followupSplitGuardMessage($panel);
    if (typeof showOrderActionToast === 'function') {
      showOrderActionToast('warning', warning, 'Order Split blocked');
    } else {
      alert(warning);
    }
  }

  function followupSplitAllowed($panel) {
    return String($panel.attr('data-followup-split-allowed') || '0') === '1';
  }

  function followupItemSplitEligible($item) {
    return String($item.attr('data-split-eligible') || '0') === '1';
  }

  function followupSplitSourceTotalQty($panel) {
    let total = 0;
    $panel.find('.followup-item-check').each(function () {
      total += Math.max(0, parseInt($(this).attr('data-source-qty') || '0', 10) || 0);
    });
    return total;
  }

  function followupSplitSelectedQty($panel) {
    let total = 0;
    $panel.find('.followup-item-check:checked').each(function () {
      if (followupItemSplitEligible($(this))) total += 1;
    });
    return total;
  }

  function applyFollowupSplitItemState($panel, isSplit) {
    $panel.find('.followup-item-check').each(function () {
      const $check = $(this);
      const eligible = followupItemSplitEligible($check);
      const itemId = parseInt($check.data('item-id') || '0', 10);
      const $qty = $panel.find('.followup-item-qty[data-item-id="' + itemId + '"]');
      const $row = $check.closest('tr');

      if (isSplit) {
        $check.prop('disabled', !eligible);
        if (!eligible) $check.prop('checked', false);
        $qty.val(eligible ? 1 : '').prop('readonly', true).prop('disabled', !eligible);
        $row.toggleClass('text-muted', !eligible);
        return;
      }

      $check.prop('disabled', false);
      $qty.prop('disabled', false).prop('readonly', false);
      if (!String($qty.val() || '').trim()) {
        $qty.val(parseInt($qty.attr('max') || '1', 10) || 1);
      }
      $row.removeClass('text-muted');
    });
  }

  function applyFollowupTypeState($panel) {
    const type = String($panel.find('.followup-type-select').val() || 'REPEAT').toUpperCase();
    const $checkbox = $panel.find('.followup-do-not-invoice');
    const $checkboxWrap = $panel.find('.followup-do-not-invoice-wrap');
    const $ddpState = $panel.find('.followup-ddp-state');
    const $splitInvoiceState = $panel.find('.followup-split-invoice-state');
    const $state = $panel.find('.followup-invoice-state');
    const $hint = $panel.find('.followup-hint');
    const isEuShipping = String($panel.attr('data-followup-eu-shipping') || '0') === '1';
    const wasLocked = $checkbox.prop('disabled');
    const splitAllowed = followupSplitAllowed($panel);
    const $typeSelect = $panel.find('.followup-type-select');
    $typeSelect.find('option[value="SPLIT"]').prop('disabled', !splitAllowed);

    if (type === 'SPLIT' && !splitAllowed) {
      $typeSelect.val('REPEAT');
      warnFollowupSplit($panel);
      applyFollowupTypeState($panel);
      return;
    }

    if (type === 'WARRANTY') {
      applyFollowupSplitItemState($panel, false);
      $checkbox.prop('checked', isEuShipping).prop('disabled', true);
      $splitInvoiceState.hide();
      if (isEuShipping) {
        $checkboxWrap.show();
        $ddpState.hide();
        $state.text('Do not invoice').removeClass('bg-secondary bg-info').addClass('bg-danger');
        $hint.text('EU warranty claim creates a zero-value order without an invoice or Customs / DDP charge.');
      } else {
        $checkboxWrap.hide();
        $ddpState.show();
        $state.text('DDP 5.00 EUR').removeClass('bg-secondary bg-danger').addClass('bg-info');
        $hint.text('Non-EU warranty claim creates an invoiceable DDP order with default Customs / DDP value 5.00 EUR.');
      }
      return;
    }

    $checkboxWrap.show();
    $ddpState.hide();
    $splitInvoiceState.hide();

    if (type === 'SPLIT') {
      applyFollowupSplitItemState($panel, true);
      if (followupSplitSourceTotalQty($panel) - followupSplitSelectedQty($panel) <= 0) {
        $panel.find('.followup-item-check:checked[data-split-eligible="1"]').last().prop('checked', false);
      }
      if (isEuShipping) {
        $checkbox.prop('checked', true).prop('disabled', true);
        $state.text('Do not invoice').removeClass('bg-secondary bg-info').addClass('bg-danger');
        $hint.text('Order split moves exactly 1 unit from every selected item and automatically subtracts it from the original order (Q1, Q2, ...).');
      } else {
        $checkbox.prop('checked', false).prop('disabled', true);
        $checkboxWrap.hide();
        $splitInvoiceState.show();
        $state.text('Invoice 5.00 EUR').removeClass('bg-secondary bg-danger').addClass('bg-info');
        $hint.text('Non-EU split creates an invoiceable 5.00 EUR order and will go through Ready to Invoice before label.');
      }
      return;
    }

    applyFollowupSplitItemState($panel, false);
    $checkbox.prop('disabled', false);
    if (wasLocked) {
      $checkbox.prop('checked', false);
    }
    if ($checkbox.is(':checked')) {
      $state.text('Do not invoice').removeClass('bg-secondary bg-info').addClass('bg-danger');
    } else {
      $state.text('Standard invoicing').removeClass('bg-danger bg-info').addClass('bg-secondary');
    }

    if (type === 'CRASH') {
      $hint.text('Crash replacement lets you keep only the damaged parts and adjust quantities.');
    } else {
      $hint.text('Repeat order will copy selected items into a new production order.');
    }
  }

  $(document).on('click', '.btn-toggle-followup-panel', function () {
    const $panel = $(this).closest('.order-followup-panel');
    const $form = $panel.find('.order-followup-form');
    $form.slideToggle(150);
    $(this).text($form.is(':visible') ? 'Open' : 'Hide');
    setTimeout(function () {
      applyFollowupTypeState($panel);
    }, 0);
  });

  $(document).on('click', '.btn-followup-select-all', function () {
    const $panel = $(this).closest('.order-followup-panel');
    const isSplit = String($panel.find('.followup-type-select').val() || '').toUpperCase() === 'SPLIT';
    if (isSplit && !followupSplitAllowed($panel)) {
      warnFollowupSplit($panel);
      return;
    }

    const $checks = isSplit
      ? $panel.find('.followup-item-check[data-split-eligible="1"]')
      : $panel.find('.followup-item-check');
    if (!$checks.length) {
      warnFollowupSplit($panel);
      return;
    }

    if (isSplit) {
      const shouldCheck = $checks.filter(':checked').length === 0;
      $checks.prop('checked', false);

      if (shouldCheck) {
        const sourceTotalQty = followupSplitSourceTotalQty($panel);
        let selectedQty = 0;
        $checks.each(function () {
          if (selectedQty + 1 >= sourceTotalQty) return;
          const $check = $(this);
          const itemId = parseInt($check.data('item-id') || '0', 10);
          $check.prop('checked', true);
          $panel.find('.followup-item-qty[data-item-id="' + itemId + '"]').val(1);
          selectedQty++;
        });
      }

      $(this).text(shouldCheck ? 'Clear all' : 'Select all');
      return;
    }

    const shouldCheck = $checks.filter(':checked').length !== $checks.length;
    $checks.prop('checked', shouldCheck);
    $(this).text(shouldCheck ? 'Clear all' : 'Select all');
  });

  $(document).on('change', '.followup-item-check', function () {
    const $check = $(this);
    if (!$check.is(':checked')) return;
    const $panel = $check.closest('.order-followup-panel');
    if (String($panel.find('.followup-type-select').val() || '').toUpperCase() !== 'SPLIT') return;
    if (!followupItemSplitEligible($check)) {
      $check.prop('checked', false);
      warnFollowupSplit($panel, 'Order Split can only use active source items.');
      return;
    }

    const itemId = parseInt($check.data('item-id') || '0', 10);
    $panel.find('.followup-item-qty[data-item-id="' + itemId + '"]').val(1);
    if (followupSplitSourceTotalQty($panel) - followupSplitSelectedQty($panel) <= 0) {
      $check.prop('checked', false);
      warnFollowupSplit($panel, 'Order Split cannot move every remaining item. Leave at least one item or unit on the source order.');
    }
  });

  $(document).on('change', '.followup-type-select, .followup-do-not-invoice', function () {
    applyFollowupTypeState($(this).closest('.order-followup-panel'));
  });

  $(document).on('click', '.btn-create-followup-order', function () {
    const $panel = $(this).closest('.order-followup-panel');
    const orderId = parseInt($panel.find('.followup-order-id').val() || '0', 10);
    const type = String($panel.find('.followup-type-select').val() || 'REPEAT').toUpperCase();
    const reason = String($panel.find('.followup-reason').val() || '').trim();
    const doNotInvoice = $panel.find('.followup-do-not-invoice').is(':checked') ? 1 : 0;
    if (type === 'SPLIT' && !followupSplitAllowed($panel)) {
      warnFollowupSplit($panel);
      return;
    }

    const payload = {
      order_id: orderId,
      followup_type: type,
      do_not_invoice: doNotInvoice,
      reason: reason
    };

    let selectedCount = 0;
    $panel.find('.followup-item-check:checked').each(function () {
      const $check = $(this);
      if (type === 'SPLIT' && !followupItemSplitEligible($check)) return;
      const itemId = parseInt($check.data('item-id') || '0', 10);
      const qty = type === 'SPLIT'
        ? 1
        : parseInt($panel.find('.followup-item-qty[data-item-id="' + itemId + '"]').val() || '0', 10);
      if (!itemId || qty <= 0) return;
      payload['selected_items[' + itemId + ']'] = qty;
      selectedCount++;
    });

    if (!orderId || selectedCount === 0) {
      if (type === 'SPLIT') {
        warnFollowupSplit($panel, 'Select at least one item for Order Split.');
      } else {
        alert('Select at least one item for the follow-up order.');
      }
      return;
    }

    if (type === 'SPLIT' && followupSplitSourceTotalQty($panel) - selectedCount <= 0) {
      warnFollowupSplit($panel, 'Order Split cannot move every remaining item. Leave at least one item or unit on the source order.');
      return;
    }

    const $btn = $(this);
    $btn.prop('disabled', true).text('Creating...');

    $.ajax({
      url: 'scripts/orders/create_followup_order.php',
      method: 'POST',
      dataType: 'json',
      data: payload,
      success: function (res) {
        if (!res || !res.ok) {
          alert(res && res.error ? res.error : 'Follow-up creation failed');
          $btn.prop('disabled', false).text('Create Follow-up');
          return;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('page', 'orders');
        url.searchParams.set('q', String(res.order_number || ''));
        window.location.href = url.toString();
      },
      error: function () {
        alert('Follow-up creation request failed');
        $btn.prop('disabled', false).text('Create Follow-up');
      }
    });
  });
  $(document).on('click', '.btn-delete-invoice', function () {
    const id = $(this).data('id');
    const orderId = $(this).data('order-id');

    if (!confirm('Delete invoice?')) return;

    $.post('scripts/orders/delete_invoice.php', { id: id }, function (res) {
      if (!res || !res.ok) {
        alert(res && res.error ? res.error : 'Delete failed');
        return;
      }

      reloadOrderDetail(orderId);
    }, 'json');
  });

  $(document).on('click', '.btn-toggle-activity', function () {
    $(this).closest('.card-body').find('.activity-log-panel').slideToggle(150);
  });

  $(document).on('click', '.btn-load-older-activity', function () {
    const $btn = $(this);
    const orderId = $btn.data('order-id');
    const offset = parseInt($btn.data('offset') || 0, 10);
    const $panel = $btn.closest('.activity-log-panel');
    const $list = $panel.find('.activity-log-list');

    $btn.prop('disabled', true).text('Loading...');

    $.post('scripts/orders/load_activity_log.php', {
      order_id: orderId,
      offset: offset
    }, function (res) {
      if (!res || !res.ok) {
        alert(res && res.error ? res.error : 'Load failed');
        $btn.prop('disabled', false).text('Load older');
        return;
      }

      if (res.html) {
        $list.append(res.html);
        $btn.data('offset', offset + 30);
        $btn.prop('disabled', false).text('Load older');
      } else {
        $btn.text('No older records').prop('disabled', true);
      }
    }, 'json');
  });

  $(document).on('change', '.order-types-select', function () {
    const $select = $(this);
    const orderId = $select.data('order-id');
    const types = $select.val();

    $select.prop('disabled', true);

    $.post('scripts/orders/update_order_types.php', {
      order_id: orderId,
      types: types
    }, function (res) {
      if (!res || !res.ok) {
        alert(res && res.error ? res.error : 'Types update failed');
        $select.prop('disabled', false);
        return;
      }

      location.reload();
    }, 'json').fail(function () {
      alert('Types update request failed');
      $select.prop('disabled', false);
    });
  });

  function manualCategoryPickerLoad(level, brand, model) {
    let url = 'scripts/custom_orders/category_info_options.php?level=' + encodeURIComponent(level);
    if (brand) url += '&brand=' + encodeURIComponent(brand);
    if (model) url += '&model=' + encodeURIComponent(model);

    return $.ajax({
      url: url,
      method: 'GET',
      dataType: 'json',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (payload) {
      if (!payload || !payload.ok) {
        throw new Error(payload && payload.error ? payload.error : 'Category options could not be loaded.');
      }
      return payload.values || [];
    });
  }

  function manualCategoryPickerSetWaiting($select, text) {
    $select.empty().append($('<option>').val('').text(text)).prop('disabled', true);
  }

  function manualCategoryPickerSetOptions($select, values, placeholder, selectedValue, selectedModelCode) {
    $select.empty().append($('<option>').val('').text(placeholder));
    let selectedFound = false;

    (values || []).forEach(function (entry) {
      const isStructured = entry && typeof entry === 'object';
      const value = isStructured ? String(entry.value || '') : String(entry || '');
      const modelCode = isStructured ? String(entry.modelcode || '').trim() : '';
      const $option = $('<option>')
        .val(value)
        .text(modelCode ? (value + ' | ' + modelCode) : value)
        .attr('data-modelcode', modelCode);

      const valueMatches = selectedValue && value === String(selectedValue);
      const codeMatches = !selectedModelCode || modelCode === String(selectedModelCode);
      if (!selectedFound && valueMatches && codeMatches) {
        $option.prop('selected', true);
        selectedFound = true;
      }
      $select.append($option);
    });

    $select.prop('disabled', false);
    if (!selectedFound) $select.val('');
    return selectedFound;
  }

  function manualCategoryPickerSelectedModelCode($modal) {
    const $year = $modal.find('[data-category-year]').first();
    const option = $year.find('option:selected').get(0);
    return option ? String($(option).attr('data-modelcode') || '').trim() : '';
  }

  function manualCategoryPickerUpdatePreview($modal) {
    const brand = String($modal.find('[data-category-brand]').val() || '');
    const model = String($modal.find('[data-category-model]').val() || '');
    const year = String($modal.find('[data-category-year]').val() || '');
    const modelCode = manualCategoryPickerSelectedModelCode($modal);
    const complete = !!(brand && model && year && modelCode);

    $modal.find('[data-category-preview]').text(
      complete ? [brand, model, year, modelCode].join(' | ') : 'Select Brand, Model and Year range to load Model Code.'
    );
    $modal.find('[data-category-apply]').prop('disabled', !complete);
  }

  function manualCategoryPickerShowError($modal, error) {
    $modal.find('[data-category-error]')
      .text(error && error.message ? error.message : String(error || 'Category picker error.'))
      .prop('hidden', false);
  }

  function manualCategoryPickerClearError($modal) {
    $modal.find('[data-category-error]').text('').prop('hidden', true);
  }

  function manualCategoryPickerValue($form, name) {
    return $.trim($form.find('input[name="' + name + '"]').val() || '');
  }

  function manualCategoryPickerSelectedState($form) {
    const state = {
      brand: manualCategoryPickerValue($form, 'category_brand'),
      model: manualCategoryPickerValue($form, 'category_model'),
      year: manualCategoryPickerValue($form, 'category_year_range'),
      modelcode: manualCategoryPickerValue($form, 'category_modelcode')
    };

    const legacyParts = manualCategoryPickerValue($form, 'category_info').split(/\s*\|\s*/).filter(function (value) { return value !== ''; });
    if (legacyParts.length >= 3) {
      if (!state.brand) state.brand = legacyParts[0];
      if (!state.model) state.model = legacyParts[1];
      if (!state.year) state.year = legacyParts[2];
      if (!state.modelcode && legacyParts.length >= 4) state.modelcode = legacyParts[3];
    }
    return state;
  }

  function manualCategoryPickerHide($modal) {
    if ($.fn && $.fn.modal) {
      $modal.modal('hide');
      return;
    }
    $modal.removeClass('show').hide().attr('aria-hidden', 'true');
  }

  function saveOrderItemCategoryInfo($form) {
    const itemId = parseInt($form.find('input[name="item_id"]').val() || $form.data('item-id') || '0', 10);
    const orderId = parseInt($form.find('input[name="order_id"]').val() || $form.data('order-id') || '0', 10);
    const $trigger = $form.find('.custom-category-info-trigger').first();
    const $state = $form.find('.order-item-category-save-state').first();

    if (!itemId) {
      alert('Item ID missing');
      return;
    }

    $trigger.prop('disabled', true);
    if ($state.length) {
      $state.prop('hidden', false).removeClass('text-danger text-success').addClass('text-muted').text('Saving...');
    }

    $.post('scripts/orders/update_item_category_info.php', {
      item_id: itemId,
      category_info: manualCategoryPickerValue($form, 'category_info'),
      category_brand: manualCategoryPickerValue($form, 'category_brand'),
      category_model: manualCategoryPickerValue($form, 'category_model'),
      category_year_range: manualCategoryPickerValue($form, 'category_year_range'),
      category_modelcode: manualCategoryPickerValue($form, 'category_modelcode')
    }, function (res) {
      if (!res || !res.ok) {
        $trigger.prop('disabled', false);
        if ($state.length) {
          $state.removeClass('text-muted text-success').addClass('text-danger').text(res && res.error ? res.error : 'Save failed');
        } else {
          alert(res && res.error ? res.error : 'Save failed');
        }
        return;
      }

      if (orderId) {
        reloadOrderDetail(orderId);
      } else {
        location.reload();
      }
    }, 'json').fail(function () {
      $trigger.prop('disabled', false);
      if ($state.length) {
        $state.removeClass('text-muted text-success').addClass('text-danger').text('Save request failed');
      } else {
        alert('Save request failed');
      }
    });
  }

  function manualCategoryPickerOpen($form) {
    const $card = $form.closest('.order-detail-card');
    const $modal = $card.find('[data-category-picker-modal]').first();
    if (!$modal.length) return;

    const $brand = $modal.find('[data-category-brand]').first();
    const $model = $modal.find('[data-category-model]').first();
    const $year = $modal.find('[data-category-year]').first();
    const $apply = $modal.find('[data-category-apply]').first();
    const state = manualCategoryPickerSelectedState($form);
    const serial = Number($modal.data('requestSerial') || 0) + 1;

    $modal.data('targetForm', $form);
    $modal.data('requestSerial', serial);
    manualCategoryPickerClearError($modal);
    $apply.prop('disabled', true);
    manualCategoryPickerSetWaiting($brand, 'Loading brands...');
    manualCategoryPickerSetWaiting($model, 'Select brand first');
    manualCategoryPickerSetWaiting($year, 'Select model first');
    manualCategoryPickerUpdatePreview($modal);

    if ($.fn && $.fn.modal) {
      $modal.modal('show');
    } else {
      $modal.addClass('show').show().attr('aria-hidden', 'false');
    }

    manualCategoryPickerLoad('brands').then(function (brands) {
      if (serial !== Number($modal.data('requestSerial') || 0)) return;
      const hasBrand = manualCategoryPickerSetOptions($brand, brands, 'Select brand...', state.brand);
      if (!hasBrand) {
        manualCategoryPickerUpdatePreview($modal);
        return;
      }
      manualCategoryPickerSetWaiting($model, 'Loading models...');
      return manualCategoryPickerLoad('models', state.brand).then(function (models) {
        if (serial !== Number($modal.data('requestSerial') || 0)) return;
        const hasModel = manualCategoryPickerSetOptions($model, models, 'Select model...', state.model);
        if (!hasModel) {
          manualCategoryPickerUpdatePreview($modal);
          return;
        }
        manualCategoryPickerSetWaiting($year, 'Loading year ranges...');
        return manualCategoryPickerLoad('years', state.brand, state.model).then(function (years) {
          if (serial !== Number($modal.data('requestSerial') || 0)) return;
          manualCategoryPickerSetOptions($year, years, 'Select year range...', state.year, state.modelcode);
          manualCategoryPickerUpdatePreview($modal);
        });
      });
    }).catch(function (error) {
      manualCategoryPickerShowError($modal, error);
    });
  }

  $(document).on('click', '.manual-add-item-form .custom-category-info-trigger', function (e) {
    e.preventDefault();
    manualCategoryPickerOpen($(this).closest('.manual-add-item-form'));
  });

  $(document).on('click', '.order-item-category-info-form .custom-category-info-trigger', function (e) {
    e.preventDefault();
    manualCategoryPickerOpen($(this).closest('.order-item-category-info-form'));
  });

  $(document).on('click', '[data-category-picker-modal] [data-dismiss="modal"]', function (e) {
    e.preventDefault();
    manualCategoryPickerHide($(this).closest('[data-category-picker-modal]'));
  });

  $(document).on('change', '[data-category-picker-modal] [data-category-brand]', function () {
    const $modal = $(this).closest('[data-category-picker-modal]');
    const $brand = $modal.find('[data-category-brand]').first();
    const $model = $modal.find('[data-category-model]').first();
    const $year = $modal.find('[data-category-year]').first();
    const serial = Number($modal.data('requestSerial') || 0) + 1;

    $modal.data('requestSerial', serial);
    manualCategoryPickerClearError($modal);
    manualCategoryPickerSetWaiting($model, $brand.val() ? 'Loading models...' : 'Select brand first');
    manualCategoryPickerSetWaiting($year, 'Select model first');
    manualCategoryPickerUpdatePreview($modal);
    if (!$brand.val()) return;

    manualCategoryPickerLoad('models', $brand.val()).then(function (models) {
      if (serial !== Number($modal.data('requestSerial') || 0)) return;
      manualCategoryPickerSetOptions($model, models, 'Select model...', '');
      manualCategoryPickerUpdatePreview($modal);
    }).catch(function (error) {
      manualCategoryPickerShowError($modal, error);
    });
  });

  $(document).on('change', '[data-category-picker-modal] [data-category-model]', function () {
    const $modal = $(this).closest('[data-category-picker-modal]');
    const $brand = $modal.find('[data-category-brand]').first();
    const $model = $modal.find('[data-category-model]').first();
    const $year = $modal.find('[data-category-year]').first();
    const serial = Number($modal.data('requestSerial') || 0) + 1;

    $modal.data('requestSerial', serial);
    manualCategoryPickerClearError($modal);
    manualCategoryPickerSetWaiting($year, $model.val() ? 'Loading year ranges...' : 'Select model first');
    manualCategoryPickerUpdatePreview($modal);
    if (!$brand.val() || !$model.val()) return;

    manualCategoryPickerLoad('years', $brand.val(), $model.val()).then(function (years) {
      if (serial !== Number($modal.data('requestSerial') || 0)) return;
      manualCategoryPickerSetOptions($year, years, 'Select year range...', '');
      manualCategoryPickerUpdatePreview($modal);
    }).catch(function (error) {
      manualCategoryPickerShowError($modal, error);
    });
  });

  $(document).on('change', '[data-category-picker-modal] [data-category-year]', function () {
    manualCategoryPickerUpdatePreview($(this).closest('[data-category-picker-modal]'));
  });

  $(document).on('click', '[data-category-picker-modal] [data-category-apply]', function () {
    const $modal = $(this).closest('[data-category-picker-modal]');
    const $form = $modal.data('targetForm');
    if (!$form || !$form.length || $(this).prop('disabled')) return;

    const selection = [
      String($modal.find('[data-category-brand]').val() || ''),
      String($modal.find('[data-category-model]').val() || ''),
      String($modal.find('[data-category-year]').val() || ''),
      manualCategoryPickerSelectedModelCode($modal)
    ];
    const values = {
      category_info: selection.join(' | '),
      category_brand: selection[0],
      category_model: selection[1],
      category_year_range: selection[2],
      category_modelcode: selection[3]
    };

    Object.keys(values).forEach(function (name) {
      $form.find('input[name="' + name + '"]').val(values[name]);
    });
    const $trigger = $form.find('.custom-category-info-trigger').first();
    $trigger.removeClass('is-empty').find('.custom-category-info-text').text(values.category_info);
    manualCategoryPickerHide($modal);
    if ($form.hasClass('order-item-category-info-form')) {
      saveOrderItemCategoryInfo($form);
    }
  });

  $(document).on('click', '[data-category-picker-modal] [data-category-clear]', function () {
    const $modal = $(this).closest('[data-category-picker-modal]');
    const $form = $modal.data('targetForm');
    if (!$form || !$form.length) return;

    ['category_info', 'category_brand', 'category_model', 'category_year_range', 'category_modelcode'].forEach(function (name) {
      $form.find('input[name="' + name + '"]').val('');
    });
    $form.find('.custom-category-info-trigger')
      .addClass('is-empty')
      .find('.custom-category-info-text')
      .text('Select Brand / Model / Year / Model Code');
    manualCategoryPickerHide($modal);
    if ($form.hasClass('order-item-category-info-form')) {
      saveOrderItemCategoryInfo($form);
    }
  });
  function applyManualItemTypeTheme($box, type) {
    const themeClasses = 'manual-item-type-neutral manual-item-type-G manual-item-type-P manual-item-type-T manual-item-type-M manual-item-type-S manual-item-type-F';
    $box.removeClass(themeClasses);

    const normalizedType = String(type || '').trim().toUpperCase();
    if (!normalizedType) {
      $box.addClass('manual-item-type-neutral');
      return;
    }

    $box.addClass('manual-item-type-' + normalizedType);
  }

  function mapManualItemTypeToDepartment(typeCode) {
    const code = String(typeCode || '').trim().toUpperCase();
    if (code === 'S') return 'S';
    if (code === 'F') return 'F';
    if (code === 'P' || code === 'T' || code === 'M') return 'P';
    if (code === 'G') return 'G';
    return '';
  }

  function getManualBuilderStatusMap($form) {
    const cached = $form.data('manualStatusMap');
    if (cached) return cached;

    let parsed = {};
    const raw = $.trim($form.find('.manual-builder-status-map').first().text() || '');
    if (raw) {
      try {
        parsed = JSON.parse(raw) || {};
      } catch (err) {
        parsed = {};
      }
    }
    $form.data('manualStatusMap', parsed);
    return parsed;
  }

  function syncManualItemStatusOptions($form, typeCode, subcategory) {
    const $select = $form.find('.manual-item-status-select').first();
    if (!$select.length) return;

    const map = getManualBuilderStatusMap($form);
    const type = String(typeCode || '').trim().toUpperCase();
    const subcat = type === 'G' ? String(subcategory || '').trim().toUpperCase() : '';
    const options = map[type + '|' + subcat] || map[type + '|'] || {};
    const previous = String($select.val() || '');

    $select.empty();
    Object.keys(options).forEach(function (statusCode) {
      const item = options[statusCode] || {};
      $('<option>')
        .val(statusCode)
        .text(item.label || statusCode)
        .attr('data-color', item.color || '')
        .appendTo($select);
    });

    if (previous && options[previous]) {
      $select.val(previous);
    }
    if (!$select.children().length) {
      $('<option>').val('').text('No status').appendTo($select);
    }
  }

  function applyManualFittingDefaults($form, typeCode) {
    if (String(typeCode || '').trim().toUpperCase() !== 'F') return;

    const $title = $form.find('.manual-item-title').first();
    const $price = $form.find('.manual-item-unit-price').first();
    if ($title.length && !$.trim($title.val() || '')) {
      $title.val('Fitting');
    }
    if ($price.length) {
      const numericPrice = parseFloat(String($price.val() || '').replace(',', '.'));
      if (!isFinite(numericPrice) || numericPrice <= 0) {
        $price.val('39.90');
      }
    }
  }

  function syncManualItemBuilder($form) {
    const $box = $form.find('.manual-item-box').first();
    const type = String($form.find('.manual-item-type').val() || '').trim().toUpperCase();
    const department = mapManualItemTypeToDepartment(type);
    const $body = $form.find('[data-builder-body]').first();
    const $subcategoryWrap = $form.find('[data-graphics-subcategory-wrap]').first();
    const $subcategorySelect = $form.find('.manual-graphics-subcategory-select').first();
    let subcategory = '';

    applyManualItemTypeTheme($box, type);
    $form.find('[data-builder-row]').removeClass('item-type-G item-type-P item-type-S item-type-F item-type-T item-type-M');

    if (!type || !department) {
      $body.prop('hidden', true);
      $subcategoryWrap.prop('hidden', true);
      $form.find('.manual-item-spec-group').prop('hidden', true);
      $form.find('[data-builder-type-badge]').text('?');
      syncManualItemStatusOptions($form, '', '');
      return;
    }

    if (type === 'G') {
      $subcategoryWrap.prop('hidden', false);
      subcategory = String($subcategorySelect.val() || '').trim();
    } else {
      $subcategoryWrap.prop('hidden', true);
      if ($subcategorySelect.length) $subcategorySelect.val('');
    }

    $body.prop('hidden', false);
    $form.find('[data-bike-category-picker]').prop('hidden', $subcategorySelect.find('option:selected').is('[data-description-job]'));
    $form.find('[data-builder-type-badge]').text(type);
    $form.find('[data-builder-row]').addClass('item-type-' + type);

    $form.find('.manual-item-spec-group').each(function () {
      const $row = $(this);
      const rowDepartment = String($row.data('department') || '');
      const rowSubcategory = String($row.data('subcategory') || '');
      const visible = rowDepartment === department && (department !== 'G' || rowSubcategory === subcategory);
      $row.prop('hidden', !visible);
    });

    applyManualFittingDefaults($form, type);
    syncManualItemStatusOptions($form, type, subcategory);
  }

  $(document).on('change', '.manual-add-item-form .manual-item-type, .manual-add-item-form .manual-graphics-subcategory-select', function () {
    syncManualItemBuilder($(this).closest('.manual-add-item-form'));
  });

  $(document).on('input', '.manual-add-item-form .manual-item-sku, .manual-add-item-form .manual-item-custom-label', function () {
    syncManualItemBuilder($(this).closest('.manual-add-item-form'));
  });

  $(document).on('submit', '.manual-add-item-form', function (e) {
    e.preventDefault();
    $(this).find('.btn-add-manual-item').first().trigger('click');
  });

  $(document).on('click', '.btn-add-manual-item', function (e) {
    e.preventDefault();

    const $btn = $(this);
    const $form = $btn.closest('.manual-add-item-form');
    const orderId = $btn.data('order-id') || $form.data('order-id') || $form.find('input[name="order_id"]').val();
    const title = $.trim($form.find('.manual-item-title').val() || '');
    const type = $.trim($form.find('.manual-item-type').val() || '');

    if (!type) {
      alert('Please select item type');
      return;
    }
    if (!title) {
      alert('Item title is required');
      return;
    }

    const payload = { order_id: orderId };
    $form.find('input[name], select[name], textarea[name]').each(function () {
      const $input = $(this);
      const name = $input.attr('name');
      if (!name) return;

      const isSpecField = $input.closest('.manual-item-spec-group').length > 0;
      if (isSpecField && $input.closest('.manual-item-spec-group').prop('hidden')) return;

      const inputType = String($input.attr('type') || '').toLowerCase();
      if (inputType === 'checkbox') {
        payload[name] = $input.prop('checked') ? ($input.val() || '1') : '';
      } else {
        payload[name] = $input.val();
      }
    });

    $btn.prop('disabled', true).text('Saving...');

    $.post('scripts/orders/add_order_item.php', payload, function (res) {
      if (!res || !res.ok) {
        alert(res && res.error ? res.error : 'Add item failed');
        $btn.prop('disabled', false).text('Save');
        return;
      }

      window.location.hash = 'order-' + orderId;
      reloadOrderDetail(orderId);

    }, 'json').fail(function () {
      alert('Add item request failed');
      $btn.prop('disabled', false).text('Save');
    });
  });

  $(document).on('click', '.btn-delete-order-item', function () {
    const itemId = $(this).data('item-id');
    const orderId = $(this).data('order-id');

    if (!confirm('Delete this item?')) return;

    $.post('scripts/orders/delete_order_item.php', {
      item_id: itemId
    }, function (res) {
      if (!res || !res.ok) {
        alert(res && res.error ? res.error : 'Delete item failed');
        return;
      }

      reloadOrderDetail(orderId);

    }, 'json').fail(function () {
      alert('Delete item request failed');
    });
  });
  $(document).on('click', '.btn-save-item', function () {
    const $tr = $(this).closest('tr');

    const itemId = $(this).data('id');
    const orderId = $(this).data('order-id');

    const title = $tr.find('.item-title').val();
    const type = $tr.find('.item-type').val() || $tr.data('item-type') || '';
    const qty = $tr.find('.item-qty').val();
    const sku = $tr.find('.item-sku').val();
    const label = $tr.find('.item-label').val();
    const unitPrice = $tr.find('.item-unit-price').val();

    $.post('scripts/orders/update_order_item.php', {
      item_id: itemId,
      title: title,
      type: type,
      qty: qty,
      sku: sku,
      custom_label: label,
      unit_price: unitPrice
    }, function (res) {
      if (!res.ok) {
        alert(res.error || 'Update failed');
        return;
      }

      reloadOrderDetail(orderId);

    }, 'json').fail(() => {
      alert('Update request failed');
    });
  });
  $(document)
    .off('click.orderProductUrl', '.btn-set-product-url, .btn-edit-product-url')
    .on('click.orderProductUrl', '.btn-set-product-url, .btn-edit-product-url', function (e) {
      e.preventDefault();
      e.stopPropagation();

      const $btn = $(this);
      const itemId = $btn.data('item-id');
      const orderId = parseInt($btn.data('order-id'), 10) || 0;
      const currentUrl = String($btn.data('current-url') || '');
      const url = prompt('Paste product URL. Leave empty to use the auto-generated SKU link.', currentUrl);

      if (url === null) return;

      $.ajax({
        url: 'scripts/orders/update_item_product_url.php',
        method: 'POST',
        dataType: 'json',
        data: {
          item_id: itemId,
          product_url: url
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : 'Product URL save failed');
            return;
          }

          const resolvedOrderId = orderId || parseInt(resp.order_id, 10) || 0;
          if (resolvedOrderId && typeof reloadOrderDetail === 'function') {
            reloadOrderDetail(resolvedOrderId);
            return;
          }

          location.reload();
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          const message =
            (xhr.responseJSON && xhr.responseJSON.error) ||
            (xhr.responseJSON && xhr.responseJSON.message) ||
            'Product URL request failed';
          alert(message);
        }
      });
    });
  $(document).on('click', '.btn-edit-production-note', function () {
    const $box = $(this).closest('.production-note-box');

    $box.find('.production-note-display').hide();
    $box.find('.btn-edit-production-note').hide();
    $box.find('.production-note-editor').show();
    $box.find('.production-note-input').focus();
  });

  $(document).on('click', '.btn-cancel-production-note', function () {
    const $box = $(this).closest('.production-note-box');

    $box.find('.production-note-editor').hide();
    $box.find('.production-note-display').show();
    $box.find('.btn-edit-production-note').show();
  });

  $(document).on('click', '.btn-open-invite-modal', function (e) {
    e.preventDefault();
    e.stopPropagation();

    const orderId = $(this).data('order-id');
    const mode = $(this).data('mode');
    const deptCode = $(this).data('dept-code') || '';

    $('#inviteOrderId').val(orderId);
    $('#inviteMode').val(mode);
    $('#inviteDeptCode').val(deptCode);
    $('#inviteEmployeeSearch').val('');
    $('#inviteEmployeeResults').html('');

    $('#inviteModalTitle').text(
      (mode === 'assign' ? 'Assign To' : 'Invite') + (deptCode ? ' - ' + deptCode : '')
    );

    $('#inviteModal').modal('show');
  });

  let inviteSearchTimer = null;

  $(document).on('input', '#inviteEmployeeSearch', function () {
    const q = $(this).val().trim();
    const deptCode = $('#inviteDeptCode').val();

    clearTimeout(inviteSearchTimer);

    if (q.length < 2) {
      $('#inviteEmployeeResults').html('');
      return;
    }

    inviteSearchTimer = setTimeout(function () {
      $.ajax({
        url: 'scripts/employees/employees_search.php',
        method: 'GET',
        dataType: 'json',
        data: {
          q: q,
          dept_code: deptCode
        },
        success: function (resp) {
          if (!resp || !resp.ok) {
            $('#inviteEmployeeResults').html(
              '<div class="text-danger">' + (resp && resp.error ? resp.error : 'Search failed') + '</div>'
            );
            return;
          }

          let html = '';

          if (!resp.items || resp.items.length === 0) {
            html = '<div class="text-muted">No active employee found.</div>';
          } else {
            resp.items.forEach(function (emp) {
              html += `
              <button type="button"
                      class="btn btn-sm btn-outline-light btn-block text-left btn-select-invite-employee"
                      data-employee-id="${emp.id}">
                ${emp.name}
              </button>
            `;
            });
          }

          $('#inviteEmployeeResults').html(html);
        },
        error: function (xhr) {
          console.log(xhr.responseText);
          $('#inviteEmployeeResults').html('<div class="text-danger">Search request failed</div>');
        }
      });
    }, 250);
  });

  $(document).on('click', '.btn-select-invite-employee', function (e) {
    e.preventDefault();
    e.stopPropagation();

    const employeeId = $(this).data('employee-id');

    $.ajax({
      url: 'scripts/orders/invite_collab.php',
      method: 'POST',
      dataType: 'json',
      data: {
        order_id: $('#inviteOrderId').val(),
        employee_id: employeeId,
        mode: $('#inviteMode').val(),
        dept_code: $('#inviteDeptCode').val()
      },
      success: function (resp) {
        if (!resp || !resp.ok) {
          if (typeof showOrderActionToast === 'function') {
            showOrderActionToast(resp && resp.conflict_code ? 'warning' : 'error', resp && resp.error ? resp.error : 'Assign / Invite failed', resp && resp.conflict_code ? 'Obsadené' : 'Chyba');
            if (typeof updateOrderAssignmentCells === 'function') updateOrderAssignmentCells(resp);
          } else {
            alert(resp && resp.error ? resp.error : 'Assign / Invite failed');
          }
          return;
        }

        $('#inviteModal').modal('hide');

        if (resp.avatars_html !== undefined && resp.order_id) {
          $('[data-assigned-cell="' + resp.order_id + '"]').html(resp.avatars_html);

          if (resp.take_assign_html !== undefined) {
            $('[data-take-assign-cell="' + resp.order_id + '"]').html(resp.take_assign_html);
          }

          const $wrap = $('#detail-' + resp.order_id);
          if ($wrap.length && $wrap.data('loaded')) {
            reloadOrderDetail(resp.order_id);
          }
          return;
        }

        location.reload();
      },
      error: function (xhr) {
        console.log(xhr.responseText);
        const resp = typeof parseOrderActionError === 'function' ? parseOrderActionError(xhr) : null;
        if (typeof showOrderActionToast === 'function') {
          showOrderActionToast(resp && resp.conflict_code ? 'warning' : 'error', resp && resp.error ? resp.error : 'Assign / Invite request failed', resp && resp.conflict_code ? 'Obsadené' : 'Chyba');
          if (typeof updateOrderAssignmentCells === 'function') updateOrderAssignmentCells(resp);
        } else {
          alert(resp && resp.error ? resp.error : 'Assign / Invite request failed');
        }
      }
    });
  });

  $(document).on('change', 'select[name="dept"], select[name="cat"], select[name="type"], select[name="worker"]', function () {
    $(this).closest('form').submit();
  });
  $(document).ready(function () {
    if (window.location.hash && window.location.hash.indexOf('#order-') === 0) {
      const orderId = window.location.hash.replace('#order-', '');

      setTimeout(function () {
        $('.btn-toggle-detail[data-order-id="' + orderId + '"]').click();
      }, 300);
    }
  });
  let currentOptionsItemId = 0;
  let currentInternalOptions = {};

  function renderInternalOptions(data) {
    if (!data || Object.keys(data).length === 0) {
      return '<div class="text-muted">No internal production blocks yet.</div>';
    }

    let html = '';

    Object.keys(data).forEach(function (blockName) {
      html += `
      <div class="card bg-secondary mb-2">
        <div class="card-header py-2">
          <b>${blockName}</b>
        </div>
        <div class="card-body py-2">
    `;

      const fields = data[blockName] || {};

      Object.keys(fields).forEach(function (key) {
        html += `
        <div class="mb-1">
          <span class="text-muted">${key}:</span>
          <b>${fields[key]}</b>
        </div>
      `;
      });

      html += `
        </div>
      </div>
    `;
    });

    return html;
  }
  function escapeHtml(str) {
    return String(str ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function renderInternalEditor(data) {
    let html = '';

    if (!data || Object.keys(data).length === 0) {
      data = {
        'Production Info': {
          'Note': ''
        }
      };
    }

    Object.keys(data).forEach(function (blockName) {
      const fields = data[blockName] || {};

      html += `
      <div class="card bg-secondary mb-2 internal-block">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
          <input type="text"
                 class="form-control form-control-sm internal-block-name"
                 value="${escapeHtml(blockName)}"
                 placeholder="Block name"
                 style="max-width:320px;">

          <div class="d-flex flex-column align-items-end" style="gap:4px; min-width:70px;">
            <button type="button" class="btn btn-xs btn-outline-light btn-add-internal-field" style="width:70px;">
              <i class="fas fa-plus"></i> Field
                </button>

                <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-block" style="width:70px;">
                  <i class="fas fa-trash"></i>
                </button>
            </div>
        </div>
        <div class="card-body py-2 internal-fields">
    `;

      Object.keys(fields).forEach(function (key) {
        html += `
        <div class="form-row align-items-center mb-2 internal-field">
          <div class="col-md-4">
            <input type="text"
                   class="form-control form-control-sm internal-field-key"
                   value="${escapeHtml(key)}"
                   placeholder="Field name">
          </div>

          <div class="col-md-7">
            <input type="text"
                   class="form-control form-control-sm internal-field-value"
                   value="${escapeHtml(fields[key])}"
                   placeholder="Value">
          </div>

          <div class="col-md-1 text-right">
            <button type="button" class="btn btn-xs btn-outline-danger btn-remove-internal-field">
              ×
            </button>
          </div>
        </div>
      `;
      });

      html += `
        </div>
      </div>
    `;
    });

    $('#internalBlocksEditor').html(html);
  }

  function collectInternalEditorData() {
    const data = {};

    $('#internalBlocksEditor .internal-block').each(function () {
      const blockName = $(this).find('.internal-block-name').val().trim();

      if (!blockName) return;

      data[blockName] = {};

      $(this).find('.internal-field').each(function () {
        const key = $(this).find('.internal-field-key').val().trim();
        const value = $(this).find('.internal-field-value').val().trim();

        if (key) {
          data[blockName][key] = value;
        }
      });

      if (Object.keys(data[blockName]).length === 0) {
        delete data[blockName];
      }
    });

    return data;
  }
  $(document).on('change', '#ordersFilterForm select', function () {
    $('#ordersFilterForm').trigger('submit');
  });

  $(document).on('click.ordersPrintFilters', '#ordersPrintFilterTab', function () {
    const $tab = $(this);
    const $modal = $('#ordersPrintFiltersModal');
    $modal.find('form')[0].reset();
    $modal.one('shown.bs.modal', function () { $('#quick-print_material').trigger('focus'); });
    $modal.one('hidden.bs.modal', function () { $tab.trigger('focus'); });
    $modal.modal('show', this);
  });

  $(document).on('click.ordersPrintFilters', '#ordersPrintFiltersModal [data-close-print-filters]', function () {
    $('#ordersPrintFiltersModal').modal('hide');
  });

  $(function () {
    if (!$.fn.datetimepicker) return;

    $('.orders-status-date-picker').datetimepicker({
      format: 'YYYY-MM-DD',
      useCurrent: false,
      buttons: {
        showToday: true,
        showClear: true,
        showClose: true
      },
      icons: {
        time: 'far fa-clock',
        date: 'far fa-calendar-alt',
        up: 'fas fa-arrow-up',
        down: 'fas fa-arrow-down',
        previous: 'fas fa-chevron-left',
        next: 'fas fa-chevron-right',
        today: 'far fa-calendar-check',
        clear: 'far fa-trash-alt',
        close: 'fas fa-times'
      }
    });
  });

  function updateOrdersStickyOffsets() {
    const baseTop = 50;

    const headerH = $('.orders-search-header').outerHeight() || 58;
    const tabsH = $('.orders-tab-stack').outerHeight() || 42;
    const toolbarH = $('.orders-toolbar').outerHeight() || 38;

    document.documentElement.style.setProperty('--orders-header-h', headerH + 'px');
    document.documentElement.style.setProperty('--orders-tabs-h', tabsH + 'px');
    document.documentElement.style.setProperty('--orders-toolbar-h', toolbarH + 'px');
    document.documentElement.style.setProperty(
      '--orders-table-head-top',
      (baseTop + headerH + tabsH + toolbarH) + 'px'
    );
  }

  // Prehliadace prepocitavaju "prilepenu" poziciu position:sticky prvkov
  // hlavne pri scroll evente. Ked sa filter panel otvori/zatvori a stranka
  // je pritom prilis kratka na scrollovanie (malo vysledkov), ziadny scroll
  // event nenastane a hlavicka tabulky ostane vizualne "zamrznuta" na starom
  // offsete, aj ked CSS premenna --orders-table-head-top je uz spravna.
  // Kratke prepnutie position: static -> sticky vynuti reflow a donuti
  // prehliadac si stickiness prepocitat aj bez scrollu.
  function forceOrdersTheadReflow() {
    const $ths = $('#ordersTableWrap > table#ordersTable > thead > tr > th');
    if (!$ths.length) return;
    $ths.css('position', 'static');
    void document.body.offsetHeight; // vynuti reflow
    $ths.css('position', 'sticky');
  }

  function refreshOrdersStickySoon() {
    updateOrdersStickyOffsets();
    forceOrdersTheadReflow();
    // Zalozne aj na nizsom ResizeObserveri, ale tento fallback nechavame
    // pre pripad, ze by observer nestihol prvy frame (napr. tesne po load).
    [50, 180, 360].forEach(function (delay) {
      setTimeout(function () {
        updateOrdersStickyOffsets();
        forceOrdersTheadReflow();
      }, delay);
    });
  }

  // ResizeObserver sleduje realnu vysku tabs/toolbar/filter panelu a prepocita
  // offset presne v momente, ked sa (aj priebezne pocas bootstrap collapse
  // animacie) skutocne zmeni - namiesto hadania cez pevne casove oneskorenia.
  if (typeof ResizeObserver !== 'undefined') {
    const ordersStickyResizeObserver = new ResizeObserver(function () {
      updateOrdersStickyOffsets();
      forceOrdersTheadReflow();
    });
    ['.orders-search-header', '.orders-tab-stack', '.orders-toolbar'].forEach(function (sel) {
      const el = document.querySelector(sel);
      if (el) ordersStickyResizeObserver.observe(el);
    });
  }

  $(document).ready(refreshOrdersStickySoon);
  $(window).on('resize scroll', updateOrdersStickyOffsets);

  $(window).on('resize', updateOrdersStickyOffsets);
  const ordersTableColumnCount = <?= (int) $ordersTableColumnCount ?>;

  function sortOrdersByImportDate() {
    // Pending SQL already orders by contact deadline; production grouping must not undo it.
    if (<?= $isPendingContactView ? 'true' : 'false' ?>) return;
    const $tbody = $('#ordersTable tbody');

    $tbody.find('tr.orders-import-day-separator-row').remove();

    const pairs = [];

    $tbody.find('tr.order-row').each(function () {
      const $orderRow = $(this);
      const $detailRow = $orderRow.next('.order-detail-row');
      const priorityDateBucket = parseInt($orderRow.data('priority-date-bucket'), 10);

      pairs.push({
        importDate: String($orderRow.data('import-sort') || '9999-12-31 23:59:59'),
        importDay: String($orderRow.data('import-day') || 'no-import-date'),
        importDayLabel: String($orderRow.data('import-day-label') || 'No import date'),
        priority: parseInt($orderRow.data('priority-sort'), 10),
        priorityDateBucket: isNaN(priorityDateBucket) ? 2 : priorityDateBucket,
        priorityDate: String($orderRow.data('priority-date-sort') || ''),
        date: String($orderRow.data('date-sort') || '9999-12-31'),
        id: parseInt($orderRow.data('order-id'), 10),
        splitParentId: parseInt($orderRow.data('split-parent-id'), 10) || 0,
        orderRow: $orderRow,
        detailRow: $detailRow
      });
    });

    pairs.sort(function (a, b) {
      if (a.priority !== b.priority) return a.priority - b.priority;
      if (a.priorityDateBucket !== b.priorityDateBucket) return a.priorityDateBucket - b.priorityDateBucket;
      if (a.priorityDateBucket < 2) {
        if (a.priorityDate !== b.priorityDate) return a.priorityDate.localeCompare(b.priorityDate);
      }
      if (a.importDate !== b.importDate) return a.importDate.localeCompare(b.importDate);
      if (a.date !== b.date) return a.date.localeCompare(b.date);
      return a.id - b.id;
    });

    // Order Split grouping: pull SPLIT rows (Q1, Q2, ...) out of the sorted list
    // and reinsert each directly after its parent order, so an unrelated order
    // sorting in between (same date/priority) can never split them apart.
    const byId = new Map();
    pairs.forEach(function (p) { byId.set(p.id, p); });

    const splitChildrenByParent = new Map();
    const topLevel = [];
    pairs.forEach(function (p) {
      if (p.splitParentId && byId.has(p.splitParentId)) {
        if (!splitChildrenByParent.has(p.splitParentId)) {
          splitChildrenByParent.set(p.splitParentId, []);
        }
        splitChildrenByParent.get(p.splitParentId).push(p);
      } else {
        topLevel.push(p);
      }
    });

    const grouped = [];
    topLevel.forEach(function (p) {
      grouped.push(p);
      if (splitChildrenByParent.has(p.id)) {
        splitChildrenByParent.get(p.id).forEach(function (child) {
          grouped.push(child);
        });
      }
    });

    let previousImportDay = '';
    grouped.forEach(function (p) {
      if (p.importDay !== previousImportDay) {
        previousImportDay = p.importDay;
        const $separator = $('<tr/>', { class: 'orders-import-day-separator-row' }).append(
          $('<td/>', { colspan: ordersTableColumnCount }).append(
            $('<div/>', { class: 'orders-import-day-separator' }).append(
              $('<span/>').text(p.importDayLabel || 'No import date')
            )
          )
        );
        $tbody.append($separator);
      }
      $tbody.append(p.orderRow);
      $tbody.append(p.detailRow);
    });
  }

  $(document).ready(function () {
    sortOrdersByImportDate();
  });
</script>
<?php $orderDetailActionsVersion = @filemtime(__DIR__ . '/../scripts/orders/order_detail_actions.js') ?: time(); ?>
<script src="scripts/orders/order_detail_actions.js?v=<?= (int) $orderDetailActionsVersion ?>"></script>
<div class="modal fade" id="optionsModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content bg-dark text-light">

      <div class="modal-header border-secondary">
        <h5 class="modal-title">
          <i class="fas fa-list-alt mr-1"></i> Product Options
        </h5>

        <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">

        <div class="mb-3">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="text-muted mb-0">
              <i class="fas fa-download mr-1"></i> Imported Product Options
            </h6>
          </div>

          <div id="optionsModalBody"></div>
        </div>

        <hr class="border-secondary my-3">

        <div class="mb-2">
          <div class="d-flex justify-content-between align-items-center mb-2">

            <h6 class="text-muted mb-0">
              <i class="fas fa-tools mr-1"></i> Internal Production Blocks
            </h6>
            <?php if ($ordersCanManage): ?>
              <button type="button" class="btn btn-sm btn-outline-warning" id="btnEditInternalOptions">
                <i class="fas fa-edit mr-1"></i> Edit internal
              </button>
            <?php endif; ?>
          </div>

          <div id="internalOptionsView" class="mb-2"></div>

          <div id="internalOptionsEditBox" style="display:none;">

            <div class="d-flex justify-content-between align-items-center mb-2">
              <small class="text-muted">Add production information as blocks and fields.</small>

              <button type="button" class="btn btn-sm btn-outline-info" id="btnAddInternalBlock">
                <i class="fas fa-plus mr-1"></i> Add block
              </button>
            </div>

            <div id="internalBlocksEditor"></div>

            <textarea id="internalOptionsJson"
              class="form-control form-control-sm bg-dark text-light border-warning mt-2" rows="6" spellcheck="false"
              style="display:none;"></textarea>

            <div class="d-flex justify-content-end mt-2">
              <button type="button" class="btn btn-sm btn-success" id="btnSaveInternalOptions">
                <i class="fas fa-save mr-1"></i> Save internal blocks
              </button>
            </div>

          </div>
        </div>

      </div>

      <div class="modal-footer border-secondary">
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">
          Close
        </button>
      </div>

    </div>
  </div>
</div>

<!-- ── Priority Date Modal ────────────────────────────────────────── -->
<div class="modal fade" id="priorityDateModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-sm" role="document">
    <div class="modal-content bg-dark text-white">
      <div class="modal-header border-secondary">
        <h5 class="modal-title"><i class="fas fa-flag mr-2"></i>Set Priority</h5>
        <button type="button" class="close text-white" onclick="$('#priorityDateModal').modal('hide')"
          aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="priorityModalOrderId">
        <div class="form-group mb-3">
          <label class="text-muted small mb-1">Priority level</label>
          <select id="priorityModalLevel" class="form-control form-control-sm bg-dark text-white border-secondary">
            <option value="0">⚫ Normal</option>
            <option value="10">🟡 Deadline</option>
            <option value="20">🔴 Priority</option>
          </select>
        </div>
        <div class="form-group mb-0" id="priorityModalDateWrap">
          <label class="text-muted small mb-1">Date</label>
          <input type="date" id="priorityModalDate"
            class="form-control form-control-sm bg-dark text-white border-secondary">
          <small class="text-muted">Required for Deadline and Priority</small>
        </div>
      </div>
      <div class="modal-footer border-secondary">
        <button type="button" class="btn btn-secondary btn-sm"
          onclick="$('#priorityDateModal').modal('hide')">Cancel</button>
        <button type="button" class="btn btn-primary btn-sm" id="priorityModalSave">
          <i class="fas fa-save mr-1"></i>Save
        </button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="multishippingModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content bg-dark text-light">
      <div class="modal-header border-secondary">
        <h5 class="modal-title"><i class="fas fa-box mr-2"></i>Multishipping</h5>
        <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <div id="multishippingMessage"></div>
        <div class="text-muted small mb-3">
          Select all orders packed into one box and choose the master order used in the FedEx CSV.
        </div>
        <div id="multishippingCandidates">
          <span class="spinner-border spinner-border-sm mr-2"></span>Loading orders…
        </div>
      </div>
      <div class="modal-footer border-secondary">
        <button type="button" class="btn btn-outline-danger btn-sm mr-auto d-none" id="multishippingCancelBtn">
          Remove group
        </button>
        <button type="button" class="btn btn-outline-danger btn-sm d-none" id="multishippingReleaseBtn" disabled>
          Release selected orders
        </button>
        <button type="button" class="btn btn-outline-warning btn-sm d-none" id="multishippingUnlockBtn">
          Unlock exported group
        </button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-info btn-sm" id="multishippingSaveBtn">
          <i class="fas fa-save mr-1"></i>Save multishipping
        </button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="fedexExportModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-xl" role="document">
    <div class="modal-content bg-dark text-light">
      <form method="post" action="export_fedex_ready_to_ship.php" target="_blank">
        <input type="hidden" name="dept" id="fedexExportDeptInput" value="<?= (int) $fDept ?>">
        <input type="hidden" name="shipping_scope" id="fedexExportScopeInput" value="<?= htmlspecialchars($defaultFedexShippingScope, ENT_QUOTES, 'UTF-8') ?>">
        <div class="modal-header border-secondary">
          <h5 class="modal-title">
            <i class="fas fa-file-csv mr-2"></i>FedEx CSV Preview
          </h5>
          <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
        <div class="modal-body">
          <div class="form-row align-items-end mb-3">
            <div class="form-group col-md-4 mb-md-0 mb-2">
              <label class="small mb-1" for="fedexExportScopeSelect">Shipping department</label>
              <select class="form-control form-control-sm bg-dark text-light border-secondary" id="fedexExportScopeSelect" <?= $canChooseFedexShippingScope ? '' : 'disabled' ?>>
                <option value="production" <?= $defaultFedexShippingScope === 'production' ? 'selected' : '' ?>>Production</option>
                <option value="plastics" <?= $defaultFedexShippingScope === 'plastics' ? 'selected' : '' ?>>Plastics</option>
              </select>
            </div>
            <div class="col-md-8 small text-muted">
              <?php if ($canChooseFedexShippingScope): ?>
                Vyberte, za ktoré shipping pracovisko sa budú generovať štítky.
              <?php else: ?>
                Export je viazaný na vaše aktuálne shipping pracovisko.
              <?php endif; ?>
            </div>
          </div>
          <div id="fedexExportModalBody" class="fedex-export-loader text-muted">
            <div><span class="spinner-border spinner-border-sm mr-2"></span>Loading export preview...</div>
          </div>
        </div>
        <div class="modal-footer border-secondary">
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">
            Cancel
          </button>
          <button type="submit" class="btn btn-success btn-sm" id="fedexExportSubmitBtn" disabled>
            <i class="fas fa-download mr-1"></i>Generate CSV
          </button>
        </div>
      </form>
      <div class="fedex-resize-handle" aria-hidden="true"></div>
    </div>
  </div>
</div>

<div class="modal fade" id="fedexEodImportModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content bg-dark text-light">
      <div class="modal-header border-secondary">
        <h5 class="modal-title">
          <i class="fas fa-file-upload mr-2"></i>FedEx EOD Import
        </h5>
        <button type="button" class="close text-light" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <form id="fedexEodImportForm" enctype="multipart/form-data">
          <div class="fedex-eod-dropzone mb-3">
            <div class="font-weight-bold mb-2">Upload EOD report (.xlsx)</div>
            <div class="text-muted small mb-3">
              Použijú sa stĺpce <code>Reference Notes</code>, <code>Shipping Date</code>,
              <code>Master Tracking Number</code> a <code>Service Type</code>.
            </div>
            <div class="custom-file">
              <input type="file" class="custom-file-input" id="fedexEodFile" name="file" accept=".xlsx,.xls">
              <label class="custom-file-label" for="fedexEodFile">Choose EOD file</label>
            </div>
          </div>
        </form>
        <div id="fedexEodImportResult" class="fedex-eod-result"></div>
      </div>
      <div class="modal-footer border-secondary">
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal" data-bs-dismiss="modal">
          Close
        </button>
        <button type="button" class="btn btn-info btn-sm" id="fedexEodImportSubmitBtn">
          <i class="fas fa-upload mr-1"></i>Import Tracking
        </button>
      </div>
    </div>
  </div>
</div>

<script>
  $(function () {
    const $fedexExportModal = $('#fedexExportModal');
    const $fedexExportDialog = $fedexExportModal.find('.modal-dialog');
    const $fedexExportContent = $fedexExportModal.find('.modal-content');
    const $fedexExportModalBody = $('#fedexExportModalBody');
    const $fedexExportSubmitBtn = $('#fedexExportSubmitBtn');
    const $fedexExportDeptInput = $('#fedexExportDeptInput');
    const $fedexExportScopeInput = $('#fedexExportScopeInput');
    const $fedexExportScopeSelect = $('#fedexExportScopeSelect');
    const $fedexEodImportModal = $('#fedexEodImportModal');
    const $fedexEodFile = $('#fedexEodFile');
    const $fedexEodImportResult = $('#fedexEodImportResult');
    const $fedexEodImportSubmitBtn = $('#fedexEodImportSubmitBtn');
    const $multishippingModal = $('#multishippingModal');
    const $multishippingCandidates = $('#multishippingCandidates');
    const $multishippingMessage = $('#multishippingMessage');
    const $multishippingSaveBtn = $('#multishippingSaveBtn');
    const $multishippingCancelBtn = $('#multishippingCancelBtn');
    const $multishippingUnlockBtn = $('#multishippingUnlockBtn');
    const $multishippingReleaseBtn = $('#multishippingReleaseBtn');
    let multishippingOrderId = 0;
    let fedexEodImportShouldReload = false;
    let fedexExportResizableInit = false;

    function initFedexExportResizable() {
      if (fedexExportResizableInit || typeof $fedexExportContent.resizable !== 'function') {
        return;
      }

      $fedexExportContent.resizable({
        handles: {
          se: '.fedex-resize-handle'
        },
        minWidth: 900,
        minHeight: 500,
        maxWidth: Math.floor(window.innerWidth * 0.97),
        maxHeight: Math.floor(window.innerHeight * 0.92),
        resize: function (event, ui) {
          ui.element.css({ width: ui.size.width + 'px', height: ui.size.height + 'px' });
        }
      });

      fedexExportResizableInit = true;
    }

    function normalizeFedexExportScope(scope) {
      scope = String(scope || '').toLowerCase();
      return scope === 'plastics' ? 'plastics' : 'production';
    }

    function setFedexExportScope(scope) {
      const normalized = normalizeFedexExportScope(scope);
      $fedexExportScopeInput.val(normalized);
      $fedexExportScopeSelect.val(normalized);
    }

    function loadFedexExportPreview() {
      $fedexExportSubmitBtn.prop('disabled', true);
      $fedexExportModalBody
        .removeClass('alert alert-danger')
        .addClass('fedex-export-loader text-muted')
        .html('<div><span class="spinner-border spinner-border-sm mr-2"></span>Loading export preview...</div>');

      $.ajax({
        url: 'export_fedex_ready_to_ship.php',
        method: 'GET',
        data: { preview: 1, dept: $fedexExportDeptInput.val(), shipping_scope: $fedexExportScopeInput.val() },
        cache: false,
        success: function (html) {
          $fedexExportModalBody
            .removeClass('fedex-export-loader text-muted')
            .html(html);
          $fedexExportSubmitBtn.prop('disabled', false);
        },
        error: function (xhr) {
          const msg = xhr && xhr.responseText
            ? xhr.responseText.substring(0, 400)
            : 'Failed to load export preview.';
          $fedexExportModalBody
            .removeClass('fedex-export-loader text-muted')
            .addClass('alert alert-danger mb-0')
            .text(msg);
        }
      });
    }

    function resetFedexEodImportModal() {
      $('#fedexEodImportForm')[0].reset();
      $fedexEodImportResult.html('');
      $fedexEodImportSubmitBtn.prop('disabled', false).html('<i class="fas fa-upload mr-1"></i>Import Tracking');
      $fedexEodImportModal.find('.custom-file-label').text('Choose EOD file');
    }

    function escapeMultishippingHtml(value) {
      return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function loadMultishipping(orderId) {
      multishippingOrderId = parseInt(orderId, 10) || 0;
      $multishippingMessage.empty();
      $multishippingCandidates.html('<span class="spinner-border spinner-border-sm mr-2"></span>Loading orders…');
      $multishippingSaveBtn.prop('disabled', true).removeClass('d-none');
      $multishippingCancelBtn.addClass('d-none');
      $multishippingUnlockBtn.addClass('d-none');
      $multishippingReleaseBtn.addClass('d-none').prop('disabled', true).data('group-id', 0);

      $.getJSON('scripts/orders/multishipping.php', { action: 'fetch', order_id: multishippingOrderId })
        .done(function (resp) {
          if (!resp || !resp.ok) {
            $multishippingCandidates.html('<div class="alert alert-danger mb-0">' + escapeMultishippingHtml(resp && resp.error ? resp.error : 'Unable to load multishipping.') + '</div>');
            return;
          }
          const groupStatus = resp.group ? String(resp.group.status || '') : '';
          const editable = !!resp.editable && (!resp.group || groupStatus === 'DRAFT');
          const canRelease = !!resp.editable && !!resp.group && (resp.candidates || []).some(row => row.selected && row.can_release);
          let html = '';
          (resp.candidates || []).forEach(function (row) {
            const eligibleStatus = ['READY_TO_SHIP', 'READY_TO_INVOICE'].includes(row.status);
            const blocked = !!row.blocked_group || !!row.export_locked || !eligibleStatus;
            const disabled = !editable || blocked;
            const checked = !!row.selected;
            const selectedMaster = !!row.master || (!resp.group && parseInt(row.id, 10) === parseInt(resp.requested_order_id, 10));
            const categoryBadges = (row.category_codes && row.category_codes.length ? row.category_codes : ['-']).map(function (code) {
              code = String(code);
              let badge = 'badge-secondary';
              if (code === 'T' || code === 'M' || code.indexOf('TF') === 0) badge = 'badge-warning';
              else if (code.indexOf('F') !== -1) badge = 'badge-danger';
              else if (code.indexOf('S') !== -1) badge = 'badge-success';
              else if (code.indexOf('P') !== -1) badge = 'badge-primary';
              else if (code.indexOf('G') !== -1) badge = 'badge-info';
              return '<span class="badge badge-type mr-1 ' + badge + '" title="Category">' + escapeMultishippingHtml(code) + '</span>';
            }).join('');
            let warning = '';
            if (row.blocked_group) warning = 'Already in multishipping with ' + row.blocked_group_master;
            else if (row.export_locked) warning = 'Already included in a FedEx CSV at ' + row.exported_at;
            else if (!eligibleStatus) warning = 'Status: ' + row.status;
            else if (row.address_mismatch) warning = 'Shipping address differs from the opened order. Verify before grouping.';
            html += '<div class="multishipping-candidate' + (blocked && !(canRelease && row.can_release) ? ' is-blocked' : '') + '">' +
              '<div class="d-flex align-items-start">' +
                '<div class="custom-control custom-checkbox mr-3">' +
                  '<input type="checkbox" class="custom-control-input ms-order-check" id="ms-order-' + row.id + '" value="' + row.id + '" ' + ((checked || (!resp.group && row.id === resp.requested_order_id)) ? 'checked ' : '') + (disabled ? 'disabled' : '') + '>' +
                  '<label class="custom-control-label" for="ms-order-' + row.id + '"></label>' +
                '</div>' +
                '<div class="flex-grow-1"><strong>' + escapeMultishippingHtml(row.label) + '</strong><span class="ml-2">' + categoryBadges + '</span>' +
                  '<div class="small text-muted">' + escapeMultishippingHtml(row.address || 'Shipping address not available') + '</div>' +
                  (warning ? '<div class="small text-warning mt-1">' + escapeMultishippingHtml(warning) +
                    (row.export_locked && editable ? ' <button type="button" class="btn btn-link btn-sm p-0 ml-1 js-ms-unlock-order" data-order-id="' + row.id + '">Release lock</button>' : '') + '</div>' : '') +
                '</div>' +
                '<div class="custom-control custom-radio ml-3">' +
                  '<input type="radio" class="custom-control-input ms-master-radio" name="ms-master" id="ms-master-' + row.id + '" value="' + row.id + '" ' + (selectedMaster ? 'checked ' : '') + (disabled ? 'disabled' : '') + '>' +
                  '<label class="custom-control-label text-nowrap" for="ms-master-' + row.id + '">Master</label>' +
                '</div>' +
              '</div>' +
              (canRelease && row.selected && row.can_release
                ? '<div class="custom-control custom-checkbox mt-2"><input type="checkbox" class="custom-control-input ms-release-check" id="ms-release-' + row.id + '" value="' + row.id + '">' +
                  '<label class="custom-control-label text-danger" for="ms-release-' + row.id + '">Release this order for reshipment</label></div>' : '') +
              '</div>';
          });
          if (!html) html = '<div class="alert alert-warning mb-0">No orders in Ready for Label or Ready for Invoice were found for this customer.</div>';
          $multishippingCandidates.html(html);
          $multishippingSaveBtn.prop('disabled', !editable || (resp.candidates || []).length < 2).toggleClass('d-none', !editable);
          $multishippingReleaseBtn.toggleClass('d-none', !canRelease).data('group-id', resp.group ? resp.group.id : 0);
          const canUnlock = !!resp.editable && !!resp.group && !!resp.group.can_unlock;
          $multishippingCancelBtn.toggleClass('d-none', !resp.editable || !resp.group || groupStatus !== 'DRAFT');
          $multishippingUnlockBtn.toggleClass('d-none', !canUnlock)
            .text(groupStatus === 'SHIPPED' ? 'Unlock group' : 'Unlock exported group')
            .data('group-status', groupStatus);
          if (resp.group && !editable) {
            let message = !resp.editable ? 'You do not have permission to change this group.'
              : canUnlock ? (groupStatus === 'SHIPPED'
                ? 'All member orders are back in Ready for Label. Unlock the group to edit or remove it.'
                : 'Unlock the group before changing it.')
              : (resp.group.unlock_error || 'This group cannot be changed.');
            if (canRelease) message += ' If an order was not actually sent, select Release this order for reshipment below. Its tracking numbers will be removed and it will return to Ready for Label.';
            $multishippingMessage.html('<div class="alert alert-warning py-2">Group status: <strong>' + escapeMultishippingHtml(groupStatus) + '</strong>. ' + escapeMultishippingHtml(message) + '</div>');
          }
        })
        .fail(function (xhr) {
          const message = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unable to load multishipping.';
          $multishippingCandidates.html('<div class="alert alert-danger mb-0">' + escapeMultishippingHtml(message) + '</div>');
        });
    }

    $(document).on('click', '.js-open-multishipping', function (e) {
      e.preventDefault();
      e.stopPropagation();
      $multishippingModal.modal('show');
      loadMultishipping($(this).data('order-id'));
    });

    $(document).on('change', '.ms-master-radio', function () {
      $('#ms-order-' + $(this).val()).prop('checked', true);
    });

    $multishippingSaveBtn.on('click', function () {
      const ids = $('.ms-order-check:checked').map(function () { return parseInt(this.value, 10); }).get();
      const masterId = parseInt($('.ms-master-radio:checked').val(), 10) || 0;
      if (ids.length < 2 || !masterId || ids.indexOf(masterId) === -1) {
        alert('Choose one master and at least one additional order.');
        return;
      }
      const $button = $(this).prop('disabled', true).text('Saving…');
      $.post('scripts/orders/multishipping.php', {
        action: 'save', master_order_id: masterId, order_ids: JSON.stringify(ids)
      }, null, 'json').done(function (resp) {
        if (!resp || !resp.ok) { alert(resp && resp.error ? resp.error : 'Save failed.'); $button.prop('disabled', false).html('<i class="fas fa-save mr-1"></i>Save multishipping'); return; }
        location.reload();
      }).fail(function (xhr) {
        alert(xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Save failed.');
        $button.prop('disabled', false).html('<i class="fas fa-save mr-1"></i>Save multishipping');
      });
    });

    $multishippingCancelBtn.on('click', function () {
      if (!confirm('Remove this multishipping group?')) return;
      $.post('scripts/orders/multishipping.php', { action: 'cancel', order_id: multishippingOrderId }, null, 'json')
        .done(function (resp) { if (resp && resp.ok) location.reload(); else alert((resp && resp.error) || 'Remove failed.'); })
        .fail(function (xhr) { alert(xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Remove failed.'); });
    });

    $multishippingUnlockBtn.on('click', function () {
      const message = $(this).data('group-status') === 'SHIPPED'
        ? 'Reopen this group for editing or removal? Existing tracking history is kept. This does not cancel any FedEx label; cancel an unused label separately.'
        : 'Release the FedEx export lock? Do this only if the generated CSV will not be used.';
      if (!confirm(message)) return;
      $.post('scripts/orders/multishipping.php', { action: 'unlock_group', order_id: multishippingOrderId }, null, 'json')
        .done(function (resp) { if (resp && resp.ok) loadMultishipping(multishippingOrderId); else alert((resp && resp.error) || 'Unlock failed.'); })
        .fail(function (xhr) { alert(xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unlock failed.'); });
    });

    $(document).on('change', '.ms-release-check', function () {
      $multishippingReleaseBtn.prop('disabled', !$('.ms-release-check:checked').length);
    });

    $multishippingReleaseBtn.on('click', function () {
      const ids = $('.ms-release-check:checked').map(function () { return parseInt(this.value, 10); }).get();
      const groupId = parseInt($multishippingReleaseBtn.data('group-id'), 10) || 0;
      if (!ids.length || !groupId) return;
      const message = 'Release ' + ids.length + ' selected order(s) from this shipment? Their tracking numbers will be removed, export locks released, and status set to Ready for Label so they can be sent again. Only use this for orders that were not actually sent. This does not cancel the label with the carrier.';
      if (!confirm(message)) return;
      $multishippingReleaseBtn.prop('disabled', true);
      $.post('scripts/orders/multishipping.php', {
        action: 'release_orders', order_id: multishippingOrderId, group_id: groupId, order_ids: JSON.stringify(ids)
      }, null, 'json')
        .done(function (resp) {
          if (resp && resp.ok) { location.reload(); return; }
          alert((resp && resp.error) || 'Release failed.');
          $multishippingReleaseBtn.prop('disabled', false);
        })
        .fail(function (xhr) {
          alert(xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Release failed.');
          $multishippingReleaseBtn.prop('disabled', false);
        });
    });

    $(document).on('click', '.js-ms-unlock-order', function () {
      const orderId = parseInt($(this).data('order-id'), 10) || 0;
      if (!confirm('Release this order\'s FedEx export lock? Only continue if its previous CSV will not be used.')) return;
      $.post('scripts/orders/multishipping.php', { action: 'unlock_order', order_id: orderId }, null, 'json')
        .done(function (resp) { if (resp && resp.ok) loadMultishipping(multishippingOrderId); else alert(resp.error || 'Unlock failed.'); });
    });

    $(document).on('click', '.priority-badge-clickable', function (e) {
      e.preventDefault();
      e.stopPropagation();

      var orderId = $(this).data('order-id');
      var priority = parseInt($(this).data('priority'), 10) || 0;
      var date = $(this).data('priority-date') || '';

      $('#priorityModalOrderId').val(orderId);
      $('#priorityModalLevel').val(priority);
      $('#priorityModalDate').val(date);
      $('#priorityModalDateWrap').toggle(priority > 0);
      $('#priorityDateModal').modal('show');
    });

    $('#priorityModalLevel').on('change', function () {
      var val = parseInt($(this).val(), 10);
      $('#priorityModalDateWrap').toggle(val > 0);
      if (val === 0) $('#priorityModalDate').val('');
    });

    $('#priorityModalSave').on('click', function () {
      var orderId = $('#priorityModalOrderId').val();
      var priority = $('#priorityModalLevel').val();
      var date = $('#priorityModalDate').val();

      if (parseInt(priority) > 0 && !date) {
        alert('Please select a date for Deadline or Priority.');
        return;
      }

      var $btn = $(this).prop('disabled', true).html('Saving…');

      $.ajax({
        url: 'scripts/orders/update_order_priority.php',
        method: 'POST',
        dataType: 'json',
        data: { order_id: orderId, priority: priority, priority_date: date },
        success: function (resp) {
          if (!resp || !resp.ok) {
            alert(resp && resp.error ? resp.error : 'Failed to save priority');
            $btn.prop('disabled', false).html('<i class="fas fa-save mr-1"></i>Save');
            return;
          }
          $('#priorityDateModal').modal('hide');
          location.reload();
        },
        error: function () {
          alert('Request failed');
          $btn.prop('disabled', false).html('<i class="fas fa-save mr-1"></i>Save');
        }
      });
    });

    $(document).on('click', '.js-open-fedex-export-modal', function (e) {
      e.preventDefault();
      e.stopPropagation();
      const dept = parseInt($(this).data('dept'), 10);
      $fedexExportDeptInput.val(isNaN(dept) ? -1 : dept);
      setFedexExportScope($fedexExportScopeSelect.prop('disabled')
        ? $fedexExportScopeInput.val()
        : ($(this).data('shipping-scope') || $fedexExportScopeInput.val()));
      $fedexExportModal.modal('show');
      loadFedexExportPreview();
    });

    $fedexExportScopeSelect.on('change', function () {
      setFedexExportScope($(this).val());
      if ($fedexExportModal.hasClass('show')) {
        loadFedexExportPreview();
      }
    });

    $(document).on('click', '.js-open-fedex-eod-import-modal', function (e) {
      e.preventDefault();
      e.stopPropagation();
      resetFedexEodImportModal();
      $fedexEodImportModal.modal('show');
    });

    $fedexEodFile.on('change', function () {
      const fileName = this.files && this.files.length ? this.files[0].name : 'Choose EOD file';
      $fedexEodImportModal.find('.custom-file-label').text(fileName);
    });

    $fedexEodImportSubmitBtn.on('click', function () {
      if (!$fedexEodFile[0].files || !$fedexEodFile[0].files.length) {
        alert('Please choose an EOD XLSX file first.');
        return;
      }

      const formData = new FormData();
      formData.append('file', $fedexEodFile[0].files[0]);

      $fedexEodImportSubmitBtn.prop('disabled', true).html('Importing...');
      fedexEodImportShouldReload = false;
      $fedexEodImportResult.html(
        '<div class="alert alert-secondary mb-0"><span class="spinner-border spinner-border-sm mr-2"></span>Processing uploaded EOD report...</div>'
      );

      $.ajax({
        url: 'scripts/orders/import_fedex_eod.php',
        method: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        cache: false,
        success: function (html) {
          $fedexEodImportResult.html(html);
          $fedexEodImportSubmitBtn.prop('disabled', false).html('<i class="fas fa-upload mr-1"></i>Import Tracking');
          fedexEodImportShouldReload = $fedexEodImportResult.find('.alert-info').length > 0;
        },
        error: function (xhr) {
          const html = xhr && xhr.responseText
            ? xhr.responseText
            : '<div class="alert alert-danger mb-0">Import failed.</div>';
          $fedexEodImportResult.html(html);
          $fedexEodImportSubmitBtn.prop('disabled', false).html('<i class="fas fa-upload mr-1"></i>Import Tracking');
        }
      });
    });

    $fedexEodImportModal.on('hidden.bs.modal', function () {
      if (fedexEodImportShouldReload) {
        window.location.reload();
      }
    });

    $fedexExportModal.on('shown.bs.modal', function () {
      initFedexExportResizable();
      if (fedexExportResizableInit) {
        $fedexExportContent.resizable('option', {
          maxWidth: Math.floor(window.innerWidth * 0.97),
          maxHeight: Math.floor(window.innerHeight * 0.92)
        });
      }
    });

  });
</script>
