<?php
declare(strict_types=1);

require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/scripts/custom_orders/i18n.php';
$customOrderHelpOverride = co_locale_override($_GET['help_lang'] ?? null);
$customOrdersLocale = employeePageLocale($appUserLanguage ?? currentEmployeeLanguage($conn), $customOrderHelpOverride);
if (!auth_can('custom_orders.view')) {
  echo '<div class="alert alert-danger">' . co_e('No permission to view Custom Orders.') . '</div>';
  return;
}
require_once dirname(__DIR__) . '/scripts/custom_orders/helpers.php';
require_once __DIR__ . '/orders_workflow_helpers.php';

$customOrdersCanManage = auth_can('custom_orders.manage');
$customOrdersCanContribute = auth_can('custom_orders.work');
$customOrdersCanUpdateStatus = auth_can('custom_orders.work');
$customOrdersCanDeleteItems = auth_can('custom_orders.items.delete') || auth_can('custom_orders.delete');
$customOrderCustomerServiceOnlyStatusCodes = array_fill_keys(customOrdersCustomerServiceOnlyStatusCodes(), true);
$customOrdersCurrentUserId = (int) ($_SESSION['user_id'] ?? 0);
// CUSTOM ORDERS NOTE AUDIT: Sem dopln employee ID konatela alebo dalsich ludi,
// ktori smu vidiet vymazane poznamky a kompletne pred-editacne verzie.
// Permission 900 ma pristup automaticky.
$customOrderNoteAuditViewerEmployeeIds = [
  3,5
];
$customOrdersCanViewNoteAudit = auth_can('custom_orders.audit');
if (!$customOrdersCanContribute) {
  http_response_code(403);
  echo '<div class="alert alert-danger">' . co_e('No permission to view Custom Orders.') . '</div>';
  return;
}

customOrdersEnsureSchema($conn);

$flash = customOrdersTakeFlash();
$statuses = array_map('co_t', customOrdersOrderStatuses());
$allowedTypes = array_map('co_t', customOrdersAllowedItemTypes());
$paymentKinds = array_map('co_t', customOrdersPaymentKinds());
// CUSTOM ORDERS: Ak treba pridaj novy sposob platby, napr. Card, Bank Transfer, Cash, PayPal, Stripe.
$customOrderPaymentMethods = ['PayPal', 'Bank Transfer', 'Cash'];
// CUSTOM ORDERS: Ak treba pridaj novy sposob dopravy, napr. DHL, GLS, FedEx Economy, FedEx Express, Post, Pick Up.
$customOrderShippingMethods = ['FedEx Economy', 'FedEx International Economy', 'FedEx Express', 'GLS', 'Post', 'Pick Up', 'Drop Ship'];
// CUSTOM ORDERS: Konzistentne zdroje leadu pre hlavicky custom objednavky.
$customOrderSourceChannels = ['Email', 'WhatsApp', 'Instagram', 'Messenger', 'Phone call'];
$customOrderStatusChoiceCodes = [
  'LEAD',
  'DEPOSIT_PAID',
  'DRAFT_X',
  'DRAFT_AD_CHANGES',
  'DRAFT_READY',
  'DRAFT_READY_NOTES',
  'DRAFT_SENT',
  'CONTACT_CUSTOMER',
  'CUSTOMER_CONTACTED',
  'DEAD',
];
$customOrderStatusChoices = [];
foreach ($customOrderStatusChoiceCodes as $customOrderStatusChoiceCode) {
  if (isset($statuses[$customOrderStatusChoiceCode])) {
    $customOrderStatusChoices[$customOrderStatusChoiceCode] = $statuses[$customOrderStatusChoiceCode];
  }
}
$customOrderTabs = [
  'all' => ['label' => 'All Open', 'color' => '#6c757d'],
  'lead' => ['label' => 'Lead', 'status' => 'LEAD', 'color' => '#6c757d'],
  'open_so' => ['label' => 'Open SO', 'color' => '#3c8dbc'],
  'deposit_paid' => ['label' => 'Deposit Paid', 'status' => 'DEPOSIT_PAID', 'color' => '#6c757d'],
  'dead_order' => ['label' => 'Dead Order', 'status' => 'DEAD', 'color' => '#6c757d'],
  'draft_x' => ['label' => 'Draft ✗', 'status' => 'DRAFT_X', 'color' => '#ff1f1f'],
  'draft_ad_changes' => ['label' => 'Draft Ad.changes', 'status' => 'DRAFT_AD_CHANGES', 'color' => '#d7df00'],
  'draft_ready' => ['label' => 'Draft Ready', 'statuses' => ['DRAFT_READY', 'DRAFT_READY_NOTES'], 'color' => '#d42aff'],
  'draft_sent' => ['label' => 'Draft Sent', 'status' => 'DRAFT_SENT', 'color' => '#24a44f'],
  'contact_customer' => ['label' => 'Contact Customer', 'status' => 'CONTACT_CUSTOMER', 'color' => '#6c757d'],
  'customer_contacted' => ['label' => 'Customer Contacted', 'status' => 'CUSTOMER_CONTACTED', 'color' => '#6c757d'],
];
$customOrderTabSets = [
  ['all', 'lead', 'open_so', 'deposit_paid', 'dead_order'],
  ['draft_x', 'draft_ad_changes', 'draft_ready', 'draft_sent'],
  ['contact_customer', 'customer_contacted'],
];
$customOrderNumberAssignedDateTabs = array_fill_keys(['open_so', 'draft_x', 'draft_ad_changes', 'draft_ready', 'draft_sent'], true);
$customOrderDraftTabCodes = ['DRAFT_X', 'DRAFT_AD_CHANGES', 'DRAFT_READY', 'DRAFT_SENT'];
$customOrderComplexityOptions = array_map('co_t', customOrdersComplexityOptions());

// CUSTOM ORDERS: Predvoleny stav zbalovacich sekcii.
// true = po nacitani rozbalena, false = po nacitani zbalena.
$customOrderSectionDefaults = [
  'payments' => false,
  'notes' => true,
  'followups' => false,
];

$assignableEmployees = customOrdersAssignableEmployees($conn);
$customOrderOwnerOptions = [];
foreach ($assignableEmployees as $employee) {
  $employeeId = (int) ($employee['id'] ?? 0);
  if ($employeeId <= 0) {
    continue;
  }
  $employeeName = trim(((string) ($employee['firstname'] ?? '')) . ' ' . ((string) ($employee['lastname'] ?? '')));
  $customOrderOwnerOptions[$employeeId] = $employeeName !== '' ? $employeeName : co_t('Employee #{id}', ['id' => $employeeId]);
}
$invalidFields = [];
if (is_array($flash['meta']['invalid_fields'] ?? null)) {
  $invalidFields = array_fill_keys($flash['meta']['invalid_fields'], true);
}

$statusFilter = '';
$legacyStatusFilter = strtoupper(trim((string) ($_GET['status'] ?? '')));
$tabFilter = strtolower(trim((string) ($_GET['tab'] ?? '')));
if ($tabFilter === '' && $legacyStatusFilter === 'DEPOSIT_PAID') {
  $tabFilter = 'deposit_paid';
}
if (!isset($customOrderTabs[$tabFilter])) {
  $tabFilter = 'all';
}
$draftStatusFilter = strtoupper(trim((string) ($_GET['draft_status'] ?? '')));
$customOrderLegacyDraftTabMap = [
  'DRAFT' => 'draft_x',
  'DRAFT_✗' => 'draft_x',
  'DRAFT_X' => 'draft_x',
  'DRAFT_AD_CHANGES' => 'draft_ad_changes',
  'DRAFT_READY' => 'draft_ready',
  'DRAFT_READY_NOTES' => 'draft_ready',
  'DRAFT_SENT' => 'draft_sent',
];
if ($draftStatusFilter !== '' && isset($customOrderLegacyDraftTabMap[$draftStatusFilter])) {
  $tabFilter = $customOrderLegacyDraftTabMap[$draftStatusFilter];
  $draftStatusFilter = '';
}
$query = trim((string) ($_GET['q'] ?? ''));
$customOrdersSearchActive = $query !== '';
$difficultyFilter = (int) ($_GET['difficulty'] ?? 0);
if (!isset($customOrderComplexityOptions[$difficultyFilter])) {
  $difficultyFilter = 0;
}
$ownerFilter = (int) ($_GET['owner'] ?? 0);
if ($ownerFilter > 0 && !isset($customOrderOwnerOptions[$ownerFilter])) {
  $ownerFilter = 0;
}
$countryFilter = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($countryFilter !== '' && !preg_match('/^[A-Z]{2}$/', $countryFilter)) {
  $countryFilter = '';
}
$sourceFilter = trim((string) ($_GET['source'] ?? ''));
$paymentFilter = trim((string) ($_GET['payment'] ?? ''));
$shippingFilter = trim((string) ($_GET['shipping'] ?? ''));
$itemTypeFilter = strtoupper(trim((string) ($_GET['item_type'] ?? '')));
if ($itemTypeFilter !== '' && !isset($allowedTypes[$itemTypeFilter])) {
  $itemTypeFilter = '';
}
$dateFromFilter = trim((string) ($_GET['date_from'] ?? ''));
if ($dateFromFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromFilter)) {
  $dateFromFilter = '';
}
$dateToFilter = trim((string) ($_GET['date_to'] ?? ''));
if ($dateToFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToFilter)) {
  $dateToFilter = '';
}
$selectedOrderId = (int) ($_GET['custom_order_id'] ?? 0);
$customOrdersDirectOpen = in_array(strtolower(trim((string) ($_GET['direct_open'] ?? ''))), ['1', 'true', 'yes'], true);
$editItemId = (int) ($_GET['edit_item_id'] ?? 0);
$focusNoteId = max(0, (int) ($_GET['focus_note_id'] ?? 0));
$customOrdersFullDetailRequested = in_array(
  strtolower(trim((string) ($_GET['detail'] ?? ''))),
  ['1', 'true', 'yes', 'full'],
  true
);
$builderType = strtoupper(trim((string) ($_GET['builder_type'] ?? '')));

$listRows = [];
$selectedOrder = null;
$editItem = null;
$relatedOrders = [];
$moduleLoadError = null;
$customOrdersProductionDepartmentStatusMap = [];
$customOrdersUseOfficialNumberAssignedOrder = false;

$where = [];
$sequences = ['SO' => 0, 'GO' => 0, 'SC' => 0];
$suggestions = [];
$tabCounts = array_fill_keys(array_keys($customOrderTabs), 0);
$draftStatusDefinitions = [];
$draftStatusCounts = [];
$draftLegacyItemTypes = [];

try {
  $draftStatusDefinitions = customOrdersDraftStatusDefinitions($conn);
  $draftStatusCounts = array_fill_keys(array_keys($draftStatusDefinitions), ['qty' => 0, 'orders' => 0]);
  foreach (array_keys($allowedTypes) as $legacyTypeCode) {
    $legacyStatusItem = [
      'item_type_code' => $legacyTypeCode,
      'sku' => 'MANUAL',
      'custom_label' => '',
      'internal_options_json' => '{}',
    ];
    if (isset(customOrdersItemStatusDefinitions($conn, $legacyStatusItem, true)['DRAFT_✗'])) {
      $draftLegacyItemTypes[] = $legacyTypeCode;
    }
  }
  if ($draftStatusFilter !== '' && !isset($draftStatusDefinitions[$draftStatusFilter])) {
    $draftStatusFilter = '';
  }

  $filterWhere = [];
  // Status tabs are queue navigation. A one-off text search must not shrink their
  // badges or follow the user into a different queue; structured filters still do.
  $statusCountWhere = [];
  if ($query !== '') {
    $safe = '%' . $conn->real_escape_string($query) . '%';
    $filterWhere[] = "(co.internal_code LIKE '$safe' OR co.official_order_number LIKE '$safe' OR co.customer_name LIKE '$safe' OR co.social_handle LIKE '$safe' OR co.customer_email LIKE '$safe' OR co.customer_phone LIKE '$safe' OR co.billing_name LIKE '$safe' OR co.shipping_name LIKE '$safe' OR co.billing_email LIKE '$safe' OR co.shipping_email LIKE '$safe' OR co.billing_phone LIKE '$safe' OR co.shipping_phone LIKE '$safe' OR co.billing_company LIKE '$safe' OR co.shipping_company LIKE '$safe' OR co.billing_company_id LIKE '$safe' OR co.shipping_company_id LIKE '$safe')";
  }
  if ($difficultyFilter > 0) {
    $statusCountWhere[] = $filterWhere[] = 'co.complexity_level = ' . (int) $difficultyFilter;
  }
  if ($ownerFilter > 0) {
    $statusCountWhere[] = $filterWhere[] = 'co.owner_employee_id = ' . (int) $ownerFilter;
  }
  if ($countryFilter !== '') {
    $safeCountry = $conn->real_escape_string($countryFilter);
    $statusCountWhere[] = $filterWhere[] = "UPPER(COALESCE(NULLIF(co.shipping_country, ''), NULLIF(co.customer_country, ''), NULLIF(co.billing_country, ''), '')) = '{$safeCountry}'";
  }
  if ($sourceFilter !== '') {
    $safeSource = $conn->real_escape_string($sourceFilter);
    $statusCountWhere[] = $filterWhere[] = "LOWER(TRIM(co.source_channel)) = LOWER('{$safeSource}')";
  }
  if ($paymentFilter !== '') {
    $safePayment = $conn->real_escape_string($paymentFilter);
    $statusCountWhere[] = $filterWhere[] = "LOWER(TRIM(co.payment_method)) = LOWER('{$safePayment}')";
  }
  if ($shippingFilter !== '') {
    $safeShipping = $conn->real_escape_string($shippingFilter);
    $statusCountWhere[] = $filterWhere[] = "LOWER(TRIM(co.shipping_method)) = LOWER('{$safeShipping}')";
  }
  if ($itemTypeFilter !== '') {
    $safeItemType = $conn->real_escape_string($itemTypeFilter);
    $statusCountWhere[] = $filterWhere[] = "EXISTS (SELECT 1 FROM custom_order_items filter_item WHERE filter_item.custom_order_id = co.id AND UPPER(filter_item.item_type_code) = '{$safeItemType}')";
  }
  if ($dateFromFilter !== '') {
    $safeDateFrom = $conn->real_escape_string($dateFromFilter);
    $statusCountWhere[] = $filterWhere[] = "DATE(co.updated_at) >= '{$safeDateFrom}'";
  }
  if ($dateToFilter !== '') {
    $safeDateTo = $conn->real_escape_string($dateToFilter);
    $statusCountWhere[] = $filterWhere[] = "DATE(co.updated_at) <= '{$safeDateTo}'";
  }

  $customOrdersAllOpenWhere = "UPPER(TRIM(COALESCE(co.status, ''))) NOT IN ('EXPORTED', 'DEAD')";
  $customOrdersOpenSoWhere = "TRIM(COALESCE(co.official_order_number, '')) <> ''
    AND UPPER(TRIM(COALESCE(co.status, ''))) NOT IN ('LEAD', 'EXPORTED', 'DEAD')
    AND (co.production_order_id IS NULL OR co.production_order_id <= 0)";

  if ($selectedOrderId > 0 && $customOrdersDirectOpen) {
    $where = ['co.id = ' . (int) $selectedOrderId];
  } else {
    $where = $filterWhere;
  }
  if (!$customOrdersDirectOpen && $draftStatusFilter !== '') {
    $tabFilter = 'all';
    $where[] = $customOrdersAllOpenWhere;
    $safeDraftStatus = $conn->real_escape_string($draftStatusFilter);
    $legacyDraftTypesSql = implode(',', array_map(static function (string $typeCode) use ($conn): string {
      return "'" . $conn->real_escape_string($typeCode) . "'";
    }, $draftLegacyItemTypes));
    $legacyDraftClause = $draftStatusFilter === 'DRAFT_✗' && $legacyDraftTypesSql !== ''
      ? " OR (draft_item.status = 'DRAFT' AND UPPER(draft_item.item_type_code) IN ({$legacyDraftTypesSql}))"
      : '';
    $where[] = "EXISTS (
      SELECT 1 FROM custom_order_items draft_item
      WHERE draft_item.custom_order_id = co.id
        AND (draft_item.status = '{$safeDraftStatus}'{$legacyDraftClause})
    ) AND co.production_order_id IS NULL";
  } elseif (!$customOrdersDirectOpen && $tabFilter === 'open_so') {
    $where[] = $customOrdersOpenSoWhere;
  } elseif (!$customOrdersDirectOpen && $tabFilter === 'all' && !$customOrdersSearchActive) {
    $where[] = $customOrdersAllOpenWhere;
  } elseif (!$customOrdersDirectOpen) {
    $activeTabMeta = $customOrderTabs[$tabFilter] ?? [];
    $tabStatuses = [];
    if (!empty($activeTabMeta['statuses']) && is_array($activeTabMeta['statuses'])) {
      $tabStatuses = array_values(array_filter(array_map(static function ($status): string {
        return strtoupper(trim((string) $status));
      }, $activeTabMeta['statuses'])));
    } else {
      $tabStatus = strtoupper(trim((string) ($activeTabMeta['status'] ?? '')));
      if ($tabStatus !== '') {
        $tabStatuses[] = $tabStatus;
      }
    }
    if (count($tabStatuses) === 1) {
      $where[] = "co.status = '" . $conn->real_escape_string($tabStatuses[0]) . "'";
    } elseif (count($tabStatuses) > 1) {
      $safeTabStatuses = array_map(static function (string $status) use ($conn): string {
        return "'" . $conn->real_escape_string($status) . "'";
      }, $tabStatuses);
      $where[] = 'co.status IN (' . implode(',', $safeTabStatuses) . ')';
    }
  }  $sql = "
    SELECT
      co.*,
      TRIM(CONCAT_WS(' ', eo.firstname, eo.lastname)) AS owner_name,
      eo.photo AS owner_photo,
      COALESCE(item_stats.item_count, 0) AS item_count,
      COALESCE(item_stats.item_total, 0) AS item_total,
      COALESCE(item_stats.upsell_total, 0) AS upsell_total,
      COALESCE(item_stats.item_types, '') AS item_types,
      COALESCE(payment_stats.deposit_total, 0) AS deposit_total,
      COALESCE(payment_stats.paid_total, 0) AS paid_total,
      po.traffic_light AS production_traffic_light,
      po.traffic_blocker AS production_traffic_blocker,
      po.traffic_summary_json AS production_traffic_summary_json,
      number_activity.official_number_assigned_at,
      coa.id AS custom_order_assignment_id,
      coa.employee_id AS assigned_employee_id,
      TRIM(CONCAT_WS(' ', eca.firstname, eca.lastname)) AS assigned_employee_name,
      eca.photo AS assigned_employee_photo
    FROM custom_orders co
    LEFT JOIN employees eo ON eo.id = co.owner_employee_id
    LEFT JOIN orders po ON po.id = co.production_order_id
    LEFT JOIN custom_order_assignments coa ON coa.custom_order_id = co.id
    LEFT JOIN employees eca ON eca.id = coa.employee_id
    LEFT JOIN (
      SELECT
        custom_order_id,
        MIN(created_at) AS official_number_assigned_at
      FROM custom_order_activity
      WHERE action = 'official_number_assigned'
      GROUP BY custom_order_id
    ) number_activity ON number_activity.custom_order_id = co.id
    LEFT JOIN (
      SELECT
        custom_order_id,
        COUNT(*) AS item_count,
        SUM(qty * unit_price) AS item_total,
        SUM(CASE WHEN is_upsell = 1 THEN qty * unit_price ELSE 0 END) AS upsell_total,
        GROUP_CONCAT(DISTINCT UPPER(item_type_code) ORDER BY item_type_code SEPARATOR '') AS item_types
      FROM custom_order_items
      GROUP BY custom_order_id
    ) item_stats ON item_stats.custom_order_id = co.id
    LEFT JOIN (
      SELECT
        custom_order_id,
        SUM(CASE WHEN UPPER(TRIM(payment_kind)) IN ('DEPOSIT', 'EXTRA_DEPOSIT') THEN amount ELSE 0 END) AS deposit_total,
        SUM(CASE
          WHEN UPPER(TRIM(payment_kind)) = 'ADVANCE_INVOICE' THEN 0
          WHEN UPPER(TRIM(payment_kind)) = 'REFUND' THEN -amount
          ELSE amount
        END) AS paid_total
      FROM custom_order_payments
      GROUP BY custom_order_id
    ) payment_stats ON payment_stats.custom_order_id = co.id
  ";
  if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
  }
  // Open SO and draft workflow tabs follow the moment the official number was assigned.
  // Other tabs keep their stable creation order, so later edits never move their rows.
  $customOrdersUseOfficialNumberAssignedOrder = isset($customOrderNumberAssignedDateTabs[$tabFilter]);
  $listOrderDateSql = $customOrdersUseOfficialNumberAssignedOrder
    ? 'COALESCE(number_activity.official_number_assigned_at, co.created_at)'
    : 'co.created_at';
  $sql .= ' ORDER BY ' . $listOrderDateSql . ' DESC, co.id DESC LIMIT 300';
  $res = $conn->query($sql);
  if (!$res) {
    throw new RuntimeException('Custom orders list query failed: ' . $conn->error);
  }
  while ($row = $res->fetch_assoc()) {
    $listRows[] = $row;
  }
  $listRows = array_reverse($listRows);

  $customOrdersProductionOrderIds = [];
  foreach ($listRows as $customOrdersListRow) {
    $customOrdersProductionOrderId = (int) ($customOrdersListRow['production_order_id'] ?? 0);
    if ($customOrdersProductionOrderId > 0) {
      $customOrdersProductionOrderIds[$customOrdersProductionOrderId] = $customOrdersProductionOrderId;
    }
  }

  if ($customOrdersProductionOrderIds) {
    $customOrdersProductionOrderIds = array_values($customOrdersProductionOrderIds);
    $customOrdersProductionPlaceholders = implode(',', array_fill(0, count($customOrdersProductionOrderIds), '?'));
    $customOrdersProductionTypes = str_repeat('i', count($customOrdersProductionOrderIds));
    $stmtCustomOrdersDeptStatuses = $conn->prepare("
      SELECT order_id, item_type_code, status, sku, custom_label, options_json, internal_options_json
      FROM order_items
      WHERE deleted_at IS NULL
        AND order_id IN ($customOrdersProductionPlaceholders)
        AND item_type_code IS NOT NULL
        AND item_type_code <> ''
      ORDER BY order_id ASC, id ASC
    ");

    if ($stmtCustomOrdersDeptStatuses) {
      $stmtCustomOrdersDeptStatuses->bind_param($customOrdersProductionTypes, ...$customOrdersProductionOrderIds);
      $stmtCustomOrdersDeptStatuses->execute();
      $resCustomOrdersDeptStatuses = $stmtCustomOrdersDeptStatuses->get_result();

      $customOrdersGroupsByProductionOrder = [];
      while ($customOrdersDeptRow = $resCustomOrdersDeptStatuses->fetch_assoc()) {
        $customOrdersProductionOrderId = (int) ($customOrdersDeptRow['order_id'] ?? 0);
        $customOrdersItemType = ordersNormalizeDepartmentCode((string) ($customOrdersDeptRow['item_type_code'] ?? ''));

        if ($customOrdersProductionOrderId <= 0 || $customOrdersItemType === '') {
          continue;
        }

        if (!isset($customOrdersGroupsByProductionOrder[$customOrdersProductionOrderId])) {
          $customOrdersGroupsByProductionOrder[$customOrdersProductionOrderId] = [];
        }
        if (!isset($customOrdersGroupsByProductionOrder[$customOrdersProductionOrderId][$customOrdersItemType])) {
          $customOrdersGroupsByProductionOrder[$customOrdersProductionOrderId][$customOrdersItemType] = [];
        }

        $customOrdersGroupsByProductionOrder[$customOrdersProductionOrderId][$customOrdersItemType][] = [
          'status' => strtoupper((string) ($customOrdersDeptRow['status'] ?? 'NEW')),
          'sku' => $customOrdersDeptRow['sku'] ?? null,
          'custom_label' => $customOrdersDeptRow['custom_label'] ?? null,
          'options_json' => $customOrdersDeptRow['options_json'] ?? null,
          'internal_options_json' => $customOrdersDeptRow['internal_options_json'] ?? null,
        ];
      }

      $stmtCustomOrdersDeptStatuses->close();

      foreach ($customOrdersGroupsByProductionOrder as $customOrdersProductionOrderId => $customOrdersDepartmentGroups) {
        $customOrdersProductionDepartmentStatusMap[$customOrdersProductionOrderId] = ordersResolveDepartmentStatusesFromGroups($conn, $customOrdersDepartmentGroups);
      }
    }
  }

  $selectedOrder = $selectedOrderId > 0 ? customOrdersGetOrder($conn, $selectedOrderId) : null;
  if ($selectedOrder && $editItemId > 0) {
    foreach ($selectedOrder['items'] as $item) {
      if ((int) $item['id'] === $editItemId) {
        $editItem = $item;
        break;
      }
    }
  }

  $res = $conn->query('SELECT prefix_code, current_value FROM custom_order_number_sequences');
  if (!$res) {
    throw new RuntimeException('Custom order sequences query failed: ' . $conn->error);
  }
  while ($row = $res->fetch_assoc()) {
    $sequences[(string) $row['prefix_code']] = (int) $row['current_value'];
  }

  $res = $conn->query("
    SELECT display_name AS name, social_handle, email, phone, country
    FROM custom_order_contacts
    ORDER BY last_used_at DESC, updated_at DESC
    LIMIT 250
  ");
  if (!$res) {
    throw new RuntimeException('Custom order contacts query failed: ' . $conn->error);
  }
  while ($row = $res->fetch_assoc()) {
    $suggestions[] = $row;
  }

  $res = $conn->query("
    SELECT name, '' AS social_handle, email, phone, '' AS country
    FROM customers
    ORDER BY created_at DESC
    LIMIT 150
  ");
  if (!$res) {
    throw new RuntimeException('Customers suggestion query failed: ' . $conn->error);
  }
  while ($row = $res->fetch_assoc()) {
    $suggestions[] = $row;
  }

  $countWhereSql = $statusCountWhere ? ' WHERE ' . implode(' AND ', $statusCountWhere) : '';
  $res = $conn->query("
    SELECT
      COALESCE(SUM(CASE WHEN {$customOrdersAllOpenWhere} THEN 1 ELSE 0 END), 0) AS all_open_count,
      COALESCE(SUM(CASE WHEN co.status = 'LEAD' THEN 1 ELSE 0 END), 0) AS lead_count,
      COALESCE(SUM(CASE WHEN {$customOrdersOpenSoWhere} THEN 1 ELSE 0 END), 0) AS open_so_count,
      COALESCE(SUM(CASE WHEN co.status = 'DEPOSIT_PAID' THEN 1 ELSE 0 END), 0) AS deposit_paid_count,
      COALESCE(SUM(CASE WHEN co.status = 'DEAD' THEN 1 ELSE 0 END), 0) AS dead_order_count,
      COALESCE(SUM(CASE WHEN co.status = 'DRAFT_X' THEN 1 ELSE 0 END), 0) AS draft_x_count,
      COALESCE(SUM(CASE WHEN co.status = 'DRAFT_AD_CHANGES' THEN 1 ELSE 0 END), 0) AS draft_ad_changes_count,
      COALESCE(SUM(CASE WHEN co.status IN ('DRAFT_READY', 'DRAFT_READY_NOTES') THEN 1 ELSE 0 END), 0) AS draft_ready_count,
      COALESCE(SUM(CASE WHEN co.status = 'DRAFT_SENT' THEN 1 ELSE 0 END), 0) AS draft_sent_count,
      COALESCE(SUM(CASE WHEN co.status = 'CONTACT_CUSTOMER' THEN 1 ELSE 0 END), 0) AS contact_customer_count,
      COALESCE(SUM(CASE WHEN co.status = 'CUSTOMER_CONTACTED' THEN 1 ELSE 0 END), 0) AS customer_contacted_count
    FROM custom_orders co
    {$countWhereSql}
  ");
  if ($res && ($row = $res->fetch_assoc())) {
    $tabCounts['all'] = (int) ($row['all_open_count'] ?? 0);
    $tabCounts['lead'] = (int) ($row['lead_count'] ?? 0);
    $tabCounts['open_so'] = (int) ($row['open_so_count'] ?? 0);
    $tabCounts['deposit_paid'] = (int) ($row['deposit_paid_count'] ?? 0);
    $tabCounts['dead_order'] = (int) ($row['dead_order_count'] ?? 0);
    $tabCounts['draft_x'] = (int) ($row['draft_x_count'] ?? 0);
    $tabCounts['draft_ad_changes'] = (int) ($row['draft_ad_changes_count'] ?? 0);
    $tabCounts['draft_ready'] = (int) ($row['draft_ready_count'] ?? 0);
    $tabCounts['draft_sent'] = (int) ($row['draft_sent_count'] ?? 0);
    $tabCounts['contact_customer'] = (int) ($row['contact_customer_count'] ?? 0);
    $tabCounts['customer_contacted'] = (int) ($row['customer_contacted_count'] ?? 0);
  }
  if ($draftStatusDefinitions) {
    $draftCodes = array_map(static function (string $code) use ($conn): string {
      return "'" . $conn->real_escape_string($code) . "'";
    }, array_keys($draftStatusDefinitions));
    $legacyDraftTypesSql = implode(',', array_map(static function (string $typeCode) use ($conn): string {
      return "'" . $conn->real_escape_string($typeCode) . "'";
    }, $draftLegacyItemTypes));
    $legacyDraftCountClause = $legacyDraftTypesSql !== ''
      ? " OR (coi.status = 'DRAFT' AND UPPER(coi.item_type_code) IN ({$legacyDraftTypesSql}))"
      : '';
    $draftCountWhere = $statusCountWhere;
    $draftCountWhere[] = $customOrdersAllOpenWhere;
    $draftCountWhere[] = "(coi.status IN (" . implode(',', $draftCodes) . "){$legacyDraftCountClause})";
    $draftCountWhere[] = 'co.production_order_id IS NULL';
    $res = $conn->query("
      SELECT coi.status, SUM(coi.qty) AS qty_count, COUNT(DISTINCT coi.custom_order_id) AS order_count
      FROM custom_order_items coi
      INNER JOIN custom_orders co ON co.id = coi.custom_order_id
      WHERE " . implode(' AND ', $draftCountWhere) . "
      GROUP BY coi.status
    ");
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $code = strtoupper(trim((string) ($row['status'] ?? '')));
        if ($code === 'DRAFT' && isset($draftStatusDefinitions['DRAFT_✗'])) {
          $code = 'DRAFT_✗';
        }
        if (!isset($draftStatusCounts[$code])) {
          continue;
        }
        $draftStatusCounts[$code]['qty'] += (int) ($row['qty_count'] ?? 0);
        $draftStatusCounts[$code]['orders'] += (int) ($row['order_count'] ?? 0);
      }
      $res->free();
    }
  }

  if ($selectedOrder) {
    $relatedWhere = [];
    if ((int) ($selectedOrder['contact_directory_id'] ?? 0) > 0) {
      $relatedWhere[] = 'co.contact_directory_id = ' . (int) $selectedOrder['contact_directory_id'];
    }

    $relatedEmail = trim((string) ($selectedOrder['customer_email'] ?? ''));
    if ($relatedEmail !== '') {
      $relatedWhere[] = "LOWER(TRIM(co.customer_email)) = '" . $conn->real_escape_string(strtolower($relatedEmail)) . "'";
    }

    $relatedHandle = trim((string) ($selectedOrder['social_handle'] ?? ''));
    if ($relatedHandle !== '') {
      $relatedWhere[] = "LOWER(TRIM(co.social_handle)) = '" . $conn->real_escape_string(strtolower($relatedHandle)) . "'";
    }

    $relatedName = trim((string) ($selectedOrder['customer_name'] ?? ''));
    if ($relatedName !== '') {
      $relatedWhere[] = "LOWER(TRIM(co.customer_name)) = '" . $conn->real_escape_string(strtolower($relatedName)) . "'";
    }

    if ($relatedWhere) {
      $relatedSql = "
        SELECT
          co.id,
          co.internal_code,
          co.official_order_number,
          co.status,
          co.customer_name,
          co.social_handle,
          co.customer_email,
          co.customer_country,
          co.currency,
          co.shipping_price,
          COALESCE(co.customs_ddp_amount, 0) AS customs_ddp_amount,
          co.updated_at,
          co.production_order_id,
          TRIM(CONCAT_WS(' ', eo.firstname, eo.lastname)) AS owner_name,
          COALESCE(item_stats.item_count, 0) AS item_count,
          COALESCE(item_stats.item_total, 0) AS item_total,
          COALESCE(payment_stats.paid_total, 0) AS paid_total
        FROM custom_orders co
        LEFT JOIN employees eo ON eo.id = co.owner_employee_id
        LEFT JOIN (
          SELECT
            custom_order_id,
            COUNT(*) AS item_count,
            SUM(qty * unit_price) AS item_total
          FROM custom_order_items
          GROUP BY custom_order_id
        ) item_stats ON item_stats.custom_order_id = co.id
        LEFT JOIN (
          SELECT
            custom_order_id,
            SUM(CASE
              WHEN UPPER(TRIM(payment_kind)) = 'ADVANCE_INVOICE' THEN 0
              WHEN UPPER(TRIM(payment_kind)) = 'REFUND' THEN -amount
              ELSE amount
            END) AS paid_total
          FROM custom_order_payments
          GROUP BY custom_order_id
        ) payment_stats ON payment_stats.custom_order_id = co.id
        WHERE (" . implode(' OR ', $relatedWhere) . ")
        ORDER BY co.updated_at DESC, co.id DESC
        LIMIT 25
      ";
      $res = $conn->query($relatedSql);
      if ($res) {
        while ($row = $res->fetch_assoc()) {
          $relatedOrders[] = $row;
        }
      }
    }
  }
} catch (Throwable $e) {
  $moduleLoadError = $e->getMessage();
}

function h($value): string
{
  return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function customOrderFormatMultiline(string $value): string
{
  $normalized = str_replace(["\r\n", "\r"], "\n", $value);
  $lines = array_map('trim', explode("\n", $normalized));
  return h(trim(implode("\n", $lines)));
}

function selectedText(array $map, string $key): string
{
  return $map[$key] ?? $key;
}

function customOrderComplexityLabel(int $level, array $options): string
{
  if ($level <= 0) {
    return co_t('Not selected');
  }
  return $options[$level] ?? co_t('Level {level}', ['level' => $level]);
}

function customOrderFilterActive($value): string
{
  if (is_int($value) || is_float($value)) {
    return (int) $value !== 0 ? 'filter-active' : '';
  }
  return trim((string) $value) !== '' ? 'filter-active' : '';
}

function customOrderOptionsWithCurrent(array $options, ?string $currentValue): array
{
  $currentValue = trim((string) $currentValue);
  if ($currentValue !== '' && !in_array($currentValue, $options, true)) {
    $options[] = $currentValue;
  }
  return $options;
}

function customOrderBuildUrl(?int $orderId = null, array $extraParams = [], bool $includeOrder = true): string
{
  global $tabFilter, $draftStatusFilter, $query, $customOrderHelpOverride, $editItemId, $difficultyFilter, $ownerFilter, $countryFilter, $sourceFilter, $paymentFilter, $shippingFilter, $itemTypeFilter, $dateFromFilter, $dateToFilter, $customOrdersFullDetailRequested;

  $params = ['page' => 'custom_orders'];
  if ($tabFilter !== 'all') {
    $params['tab'] = $tabFilter;
  }
  if ($draftStatusFilter !== '') {
    $params['draft_status'] = $draftStatusFilter;
  }
  if ($query !== '') {
    $params['q'] = $query;
  }
  if ($difficultyFilter > 0) {
    $params['difficulty'] = (string) $difficultyFilter;
  }
  if ($ownerFilter > 0) {
    $params['owner'] = (string) $ownerFilter;
  }
  if ($countryFilter !== '') {
    $params['country'] = $countryFilter;
  }
  if ($sourceFilter !== '') {
    $params['source'] = $sourceFilter;
  }
  if ($paymentFilter !== '') {
    $params['payment'] = $paymentFilter;
  }
  if ($shippingFilter !== '') {
    $params['shipping'] = $shippingFilter;
  }
  if ($itemTypeFilter !== '') {
    $params['item_type'] = $itemTypeFilter;
  }
  if ($dateFromFilter !== '') {
    $params['date_from'] = $dateFromFilter;
  }
  if ($dateToFilter !== '') {
    $params['date_to'] = $dateToFilter;
  }
  if ($customOrderHelpOverride !== '') {
    $params['help_lang'] = $customOrderHelpOverride;
  }
  if (!empty($customOrdersFullDetailRequested)) {
    $params['detail'] = '1';
  }
  if ($includeOrder && $orderId !== null && $orderId > 0) {
    $params['custom_order_id'] = $orderId;
  }
  if ($includeOrder && $editItemId > 0 && !array_key_exists('edit_item_id', $extraParams) && $orderId !== null && $orderId > 0) {
    $params['edit_item_id'] = $editItemId;
  }
  foreach ($extraParams as $key => $value) {
    if ($value === null || $value === '') {
      unset($params[$key]);
      continue;
    }
    $params[$key] = (string) $value;
  }

  return 'index.php?' . http_build_query($params);
}

function customOrderHelpMap(string $lang = 'sk'): array
{
  $mapSk = [
    'search' => 'Hladaj podla lead cisla, official order number, mena, emailu, telefonu, nicku, firmy alebo company ID.',
    'status_filter' => 'Filtrovanie leadov podla pipeline stavu.',
    'seq_so' => 'Nastav posledne pouzite SO cislo. Dalsia SO objednavka dostane nasledujuce cislo.',
    'seq_go' => 'Nastav posledne pouzite GO cislo pre GrenzGaenger objednavky.',
    'seq_sc' => 'Nastav posledne pouzite SC cislo pre seat cover objednavky.',
    'owner' => 'Customer service clovek, ktory lead aktivne riesi a komunikuje so zakaznikom.',
    'official_prefix' => 'SO pre Scrub custom, GO pre GrenzGaenger, SC pre seat cover custom.',
    'status' => 'Lead = novy kontakt, Deposit Paid = deposit prijaty, Draft ✗ = poziadavka pre grafikov a automaticke SO cislo, dalsie Draft statusy sleduju pripravu navrhu, Contact Customer/Customer Contacted riesia komunikaciu, Dead Order uzatvara nerealny alebo strateni lead.',
    'complexity_level' => 'Interna narocnost objednavky: Standard, Simple, SO-Custom varianty, Advanced alebo Complex.',
    'source_channel' => 'Odkial prisiel kontakt. Vyber konzistentny kanal zo zoznamu.',
    'social_platform' => 'Platforma, cez ktoru prebieha komunikacia.',
    'social_handle' => 'Nick alebo identifikator zakaznika na socialnej platforme. Po 2 znakoch mozes vybrat ulozeny kontakt a doplnit cely formular.',
    'customer_name' => 'Realne meno zakaznika, ak je zname. Pri zalozeni leadu moze ostat prazdne.',
    'customer_email' => 'Email zakaznika. Pred exportom musi byt vyplneny email alebo telefon.',
    'customer_phone' => 'Telefon zakaznika. Pred exportom musi byt vyplneny email alebo telefon.',
    'customer_country' => 'Pouzivaj 2-letter kod krajiny, napr. DE, FR, US, CA, GB.',
    'bike_brand' => 'Znacka motorky, napr. KTM, Husqvarna, Yamaha.',
    'bike_model' => 'Model motorky, napr. SX 250, TE 300, CRF 450R.',
    'bike_year' => 'Rocnik motorky. Ak treba, dopln presnejsi popis do Bike details.',
    'bike_details' => 'Dolezite doplnky k motorke: restyle plasty, specialna generacia, netypicky fitment, cierny ram a podobne.',
    'rider_name' => 'Meno na grafike, ak sa pouziva.',
    'rider_number' => 'Race number / startovne cislo na grafike.',
    'payment_method' => 'Sposob platby pre finalnu objednavku, napriklad PayPal, Card, Bank Transfer.',
    'billing_name' => 'Fakturacne meno alebo meno zakaznika na fakture.',
    'billing_company' => 'Fakturacna firma, ak sa pouziva.',
    'billing_company_id' => 'ICO / VAT / Company ID pre fakturacnu adresu, ak je potrebne.',
    'billing_street' => 'Ulica a cislo pre fakturacnu adresu.',
    'billing_city' => 'Mesto pre fakturacnu adresu.',
    'billing_zip' => 'PSC / ZIP pre fakturacnu adresu.',
    'billing_country' => '2-letter kod krajiny fakturacnej adresy.',
    'billing_email' => 'Fakturacny email, ak sa ma lisit od shipping alebo customer emailu.',
    'billing_phone' => 'Fakturacny telefon, ak sa ma lisit.',
    'currency' => 'Odporucane 3-letter kody meny: EUR, USD, GBP.',
    'shipping_name' => 'Meno prijemcu. Povinne pre export do production orders.',
    'shipping_company' => 'Volitelna firma prijemcu.',
    'shipping_company_id' => 'ICO / VAT / Company ID pre shipping adresu, ak je potrebne.',
    'shipping_street' => 'Ulica a cislo. Povinne pre export.',
    'shipping_city' => 'Mesto prijemcu. Povinne pre export.',
    'shipping_zip' => 'PSC / ZIP. Povinne pre export.',
    'shipping_country' => '2-letter kod krajiny prijemcu. Povinne pre export.',
    'shipping_email' => 'Volitelny email pre dorucenie, odporucany.',
    'shipping_phone' => 'Volitelny telefon pre dorucenie, odporucany.',
    'shipping_method' => 'Sposob dopravy, napr. FedEx Economy, FedEx Express, DHL.',
    'shipping_price' => 'Cena dopravy bez meny, napr. 14.90.',
    'customs_ddp_amount' => 'Priplatok za colne jednanie / DDP. Ak je 0, nikde sa nezobrazuje.',
    'customs_ddp_note' => 'Kratka poznamka k colnemu jednaniu, napr. UK DDP, Israel customs handling.',
    'deposit_revision_limit' => 'Kolko uprav dizajnu je zahrnutych v aktualnom deposite. Standardne 3.',
    'deposit_revision_used' => 'Kolko uprav uz zakaznik minul. Pri prekroceni treba dalsi extra deposit.',
    'last_contact_at' => 'Kedy prebehla posledna komunikacia so zakaznikom.',
    'next_followup_at' => 'Kedy sa ma support k leadu znovu vratit.',
    'dead_order_flag' => 'Oznac lead ako mrtvy, ak neodpoveda alebo z neho realne nebude objednavka.',
    'graphics_brief' => 'Ludsky citatelny brief pre grafika. Co chce zakaznik, styl, farby, smer dizajnu.',
    'bike_photo_urls' => 'Linky na fotky motorky. Idealne jeden link na riadok.',
    'reference_urls' => 'Inspiracie, screenshoty, cloud folder, predosle designy. Jeden zaznam na riadok.',
    'customer_notes' => 'Dolezite dohodnute body, ktore maju zmysel aj po exporte.',
    'internal_notes' => 'Interne poznamky teamu, co nemusite tahat do production poznamky.',
    'payment_kind' => 'DEPOSIT = prvy deposit, EXTRA_DEPOSIT = dalsi deposit, BALANCE = doplatok, ADVANCE_INVOICE = preddavkova faktura bez vplyvu na Balance, REFUND = vratka.',
    'paypal_transaction_id' => 'Presne PayPal transaction ID pre spatne dohladanie platby.',
    'payment_amount' => 'Suma bez meny. Pri preddavkovej fakture je to suma faktury, nie prijata platba.',
    'payment_currency' => 'Mena danej platby, najcastejsie EUR.',
    'payment_received_at' => 'Datum a cas prijatia platby.',
    'payment_invoice' => 'Cislo faktury, ak uz bola k tejto platbe vystavena.',
    'payment_note' => 'Krátka poznamka, napr. first design deposit alebo extra deposit after 3 revisions.',
    'followup_contacted_at' => 'Datum a cas kontaktovania zakaznika.',
    'followup_channel' => 'Kanal komunikacie, napr. Instagram, WhatsApp, Messenger, Email.',
    'followup_note' => 'Co ste od zakaznika pytali alebo co ste vyriesili.',
    'item_type_code' => 'G = graphics, P = plastics, S = seat cover, F = fitting, T = accessories, M = misc.',
    'item_sku' => 'Produktove oznacenie, ak je zname. Inak moze ostat MANUAL.',
    'item_qty' => 'Pocet kusov. Minimum je 1.',
    'item_unit_price' => 'Cena za 1 kus bez meny.',
    'item_title' => 'Najdolezitejsi nazov polozky. Musi byt jasne, co sa realne predava.',
    'item_custom_label' => 'Volitelny doplnkovy interny alebo customer-facing nazov.',
    'item_category_info' => 'Kompatibilita / orientacia, napr. KTM | SX 125 | 2023 | Restyle plastics.',
    'item_option_name' => 'Rider name pre konkretny graphics item.',
    'item_option_number' => 'Rider number pre konkretny graphics item.',
    'item_option_material' => 'Material graphics, napr. Standard, Chrome, More Layers.',
    'item_option_finish' => 'Finish graphics, napr. Gloss, Matte, Frozen.',
    'item_option_grip' => 'Grip parameter, ak dany item dava zmysel.',
    'item_option_tr_swingarms' => 'Doplnkovy transfer / swingarm detail pre item.',
    'item_option_patch_style' => 'Patch style pri seat cover itemoch, napr. No Patch.',
    'item_option_waterproof_seams' => 'Pouzi hlavne pri seat cover itemoch. Typicky Yes alebo No.',
    'item_option_enduro_pocket' => 'Pouzi hlavne pri seat cover itemoch. Typicky Yes alebo No.',
    'item_option_side_brand_patches' => 'Pouzi hlavne pri seat cover itemoch. Typicky Yes/No alebo styl patchov.',
    'item_upsell_source' => 'Preco je tato polozka upsell. Napr. converted from graphics-only.',
    'item_is_upsell' => 'Oznac, ak support dopredal dalsi produkt navyse oproti povodnemu zaujmu.',
    'item_option_note' => 'Volna poznamka ku konkretnemu itemu.',
    'contact_autocomplete' => 'Zadaj aspon 2 znaky z nicku, mena, firmy, emailu, telefonu alebo adresy. Vyber ulozeny kontakt a cely formular sa doplni automaticky.',
    'billing_address' => 'Fakturacne udaje. Pri znamom dealerovi staci zacat pisat do lubovolneho pola a vybrat ho z ponuky.',
    'shipping_address' => 'Adresa realneho dorucenia. Moze byt ina ako fakturacna; tato adresa sa pouzije pri exporte a doprave.',
    'draft_queues' => 'Pocet objednavok v jednotlivych draft stavoch podla overall statusu objednavky.',
    'list_order_number' => 'Oficialne cislo objednavky a pod nim interny kod leadu.',
    'list_customer' => 'Meno zakaznika alebo firmy z hlavicky custom objednavky.',
    'list_nick' => 'Nick zakaznika na komunikacnej platforme.',
    'list_country' => 'Krajina dorucenia. Vlajka sa nacitava zo shipping country.',
    'list_traffic' => 'Production semafor po exporte. Farba ukazuje, ci workflow napreduje alebo je blokovany.',
    'list_owner' => 'Pracovnik Customer Service, ktory ma lead prideleny.',
    'list_items' => 'Pocet riadkovych poloziek v objednavke.',
    'list_total' => 'Sucet itemov a dopravy v EUR.',
    'list_updated' => 'Cas poslednej ulozenej zmeny custom objednavky.',
    'payments_block' => 'Evidencia prijatych depositov, doplatkov, vratiek a preddavkovych faktur. Preddavkove faktury neovplyvnuju Paid net ani Balance due.',
    'production_snapshot' => 'Strucny prehlad produkcnej objednavky po exporte: production ID, faktury a tracking.',
    'order_photos' => 'Fotky priradene k objednavke. Mozes ich vlozit kliknutim alebo pretiahnutim; po exporte zostanu dostupne aj v production objednavke.',
    'followups_block' => 'Naplanovanie dalsieho kontaktu a historia komunikacie so zakaznikom.',
    'products_block' => 'Pridavanie a uprava produktov, ich cien, kompatibility, specifikacii a workflow statusov.',
    'item_assigned' => 'Celú objednávku prevezmete tlačidlom Take v jej hlavičke.',
    'item_category' => 'Vyber Brand, Model a Year range. Kliknutim mozes kompatibilitu kedykolvek opravit.',
    'item_link' => 'Odkaz na produkt alebo externy podklad, ak je pre tento item dostupny.',
    'item_detail' => 'Rozsireny detail itemu a vsetky ulozene hodnoty.',
    'item_action' => 'Item workflow status je v Custom Orders vypnuty. Produkcny workflow sa riesi az v Production Orders.',
    'item_waiting' => 'Co momentalne chyba alebo na co sa caka, spolu s ocakavanym datumom.',
    'item_save' => 'Ulozi vsetky zmeny v tomto iteme bez prepinania do osobitneho edit rezimu.',
    'item_delete' => 'Natrvalo odstrani tento item z custom objednavky.',
    'graphics_subcategory' => 'Spresni druh graphics produktu. Vyber meni dostupne specifikacie aj workflow statusy.',
    'category_brand' => 'Znacka motorky, pre ktoru je item urceny.',
    'category_model' => 'Model motorky v ramci vybranej znacky.',
    'category_year_range' => 'Generacia alebo rozsah rokov kompatibility. Po vybere sa zo scrubdata automaticky doplni aj Model Code.',
    'notes_block' => 'Diskusia k objednavke. Upravy a vymazania sa bezpecne ukladaju do obmedzeneho audit trailu a povodny text sa nikdy fyzicky nestrati.',
    'note_type' => 'Customer = poziadavka zakaznika, Internal = interna informacia, Revision = poziadavka na upravu.',
    'note_body' => 'Nova samostatna poznamka, ktora sa po ulozeni prida do historie objednavky.',
    'item_specification' => 'Vyrobna alebo personalizacna specifikacia konkretneho itemu. Dostupne polia zavisia od departmentu a graphics subcategory.',
    'activity_history' => 'Auditna historia ulozenych zmien. Ukazuje kedy, kto a aku operaciu vykonal.',
    'activity_when' => 'Datum a cas zaznamenanej operacie.',
    'activity_who' => 'Pouzivatel alebo system, ktory zmenu vykonal.',
    'activity_action' => 'Typ vykonanej operacie, napriklad uprava hlavicky, itemu alebo platby.',
    'activity_detail' => 'Strucny popis zmeny a upravenych hodnot.',
  ];

  $mapEn = [
    'search' => 'Search by lead number, official order number, name, email, phone, nick, company, or company ID.',
    'status_filter' => 'Filter leads by pipeline status.',
    'seq_so' => 'Set the last used SO number. The next SO order will use the following number.',
    'seq_go' => 'Set the last used GO number for GrenzGaenger orders.',
    'seq_sc' => 'Set the last used SC number for seat cover orders.',
    'owner' => 'Customer service person currently handling this lead and communicating with the customer.',
    'official_prefix' => 'SO for Scrub custom, GO for GrenzGaenger, SC for seat cover custom.',
    'status' => 'Lead = new contact, Deposit Paid = deposit received, Draft ✗ = graphics request and automatic SO number, later Draft statuses track proofing, Contact Customer/Customer Contacted track communication, Dead Order closes an inactive or unrealistic lead.',
    'complexity_level' => 'Internal order complexity: Standard, Simple, SO-Custom variants, Advanced, or Complex.',
    'source_channel' => 'Where the contact came from. Select a consistent channel from the list.',
    'social_platform' => 'Platform used for communication.',
    'social_handle' => 'Customer nickname or identifier on the social platform. After 2 characters you can select a saved contact and fill the whole form.',
    'customer_name' => 'Customer real name if known. It can stay empty when the lead is first created.',
    'customer_email' => 'Customer email. Email or phone must be filled before export.',
    'customer_phone' => 'Customer phone number. Email or phone must be filled before export.',
    'customer_country' => 'Use a 2-letter country code, for example DE, FR, US, CA, GB.',
    'bike_brand' => 'Bike brand, for example KTM, Husqvarna, Yamaha.',
    'bike_model' => 'Bike model, for example SX 250, TE 300, CRF 450R.',
    'bike_year' => 'Bike year. Add a more precise explanation in Bike details if needed.',
    'bike_details' => 'Important extra bike information such as restyle plastics, special generation, unusual fitment, black frame, and similar notes.',
    'rider_name' => 'Name to appear on the graphics if used.',
    'rider_number' => 'Race number to appear on the graphics.',
    'payment_method' => 'Final payment method for the order, for example PayPal, Card, Bank Transfer.',
    'billing_name' => 'Billing name or customer name to appear on the invoice.',
    'billing_company' => 'Billing company if used.',
    'billing_company_id' => 'VAT / Company ID for the billing address if needed.',
    'billing_street' => 'Street and house number for the billing address.',
    'billing_city' => 'City for the billing address.',
    'billing_zip' => 'Postal code / ZIP for the billing address.',
    'billing_country' => '2-letter country code for the billing address.',
    'billing_email' => 'Billing email if it should differ from customer or shipping email.',
    'billing_phone' => 'Billing phone if it should differ.',
    'currency' => 'Recommended 3-letter currency codes: EUR, USD, GBP.',
    'shipping_name' => 'Recipient name. Required for export to production orders.',
    'shipping_company' => 'Optional recipient company.',
    'shipping_company_id' => 'VAT / Company ID for the shipping address if needed.',
    'shipping_street' => 'Street and house number. Required for export.',
    'shipping_city' => 'Recipient city. Required for export.',
    'shipping_zip' => 'Postal code / ZIP. Required for export.',
    'shipping_country' => '2-letter recipient country code. Required for export.',
    'shipping_email' => 'Optional delivery email, recommended.',
    'shipping_phone' => 'Optional delivery phone number, recommended.',
    'shipping_method' => 'Shipping method, for example FedEx Economy, FedEx Express, DHL.',
    'shipping_price' => 'Shipping price without currency, for example 14.90.',
    'customs_ddp_amount' => 'Customs / DDP handling charge. If it is 0, it stays hidden.',
    'customs_ddp_note' => 'Short customs note, for example UK DDP or Israel customs handling.',
    'deposit_revision_limit' => 'How many design revisions are included in the current deposit. Standard is 3.',
    'deposit_revision_used' => 'How many revisions the customer has already used. If exceeded, an extra deposit is required.',
    'last_contact_at' => 'When the last communication with the customer happened.',
    'next_followup_at' => 'When support should come back to this lead again.',
    'dead_order_flag' => 'Mark the lead as dead if the customer is unresponsive or the order is no longer realistic.',
    'graphics_brief' => 'Human-readable brief for the designer: what the customer wants, style, colors, and design direction.',
    'bike_photo_urls' => 'Links to bike photos. Ideally one link per line.',
    'reference_urls' => 'Inspiration, screenshots, cloud folder, previous designs. One entry per line.',
    'customer_notes' => 'Important agreed points that should still matter after export.',
    'internal_notes' => 'Internal team notes that do not need to be pushed into production notes.',
    'payment_kind' => 'DEPOSIT = first deposit, EXTRA_DEPOSIT = another deposit, BALANCE = final payment, ADVANCE_INVOICE = advance invoice without Balance impact, REFUND = refund.',
    'paypal_transaction_id' => 'Exact PayPal transaction ID for payment lookup.',
    'payment_amount' => 'Amount without currency. For an advance invoice this is the invoice amount, not a received payment.',
    'payment_currency' => 'Currency of this payment, most often EUR.',
    'payment_received_at' => 'Date and time when the payment was received.',
    'payment_invoice' => 'Invoice number if one has already been generated for this payment.',
    'payment_note' => 'Short note, for example first design deposit or extra deposit after 3 revisions.',
    'followup_contacted_at' => 'Date and time when the customer was contacted.',
    'followup_channel' => 'Communication channel, for example Instagram, WhatsApp, Messenger, Email.',
    'followup_note' => 'What you asked the customer for or what was clarified.',
    'item_type_code' => 'G = graphics, P = plastics, S = seat cover, F = fitting, T = accessories, M = misc.',
    'item_sku' => 'Product SKU if known. Otherwise it can stay MANUAL.',
    'item_qty' => 'Quantity. Minimum is 1.',
    'item_unit_price' => 'Price for one piece without currency.',
    'item_title' => 'Most important item name. It must be clear what is actually being sold.',
    'item_custom_label' => 'Optional additional internal or customer-facing label.',
    'item_category_info' => 'Compatibility / orientation, for example KTM | SX 125 | 2023 | Restyle plastics.',
    'item_option_name' => 'Rider name for this specific graphics item.',
    'item_option_number' => 'Rider number for this specific graphics item.',
    'item_option_material' => 'Graphics material, for example Standard, Chrome, More Layers.',
    'item_option_finish' => 'Graphics finish, for example Gloss, Matte, Frozen.',
    'item_option_grip' => 'Grip parameter if relevant for the item.',
    'item_option_tr_swingarms' => 'Additional transfer / swingarm detail for the item.',
    'item_option_patch_style' => 'Patch style for seat cover items, for example No Patch.',
    'item_option_waterproof_seams' => 'Mainly for seat cover items. Typically Yes or No.',
    'item_option_enduro_pocket' => 'Mainly for seat cover items. Typically Yes or No.',
    'item_option_side_brand_patches' => 'Mainly for seat cover items. Typically Yes/No or patch style.',
    'item_upsell_source' => 'Why this item is considered an upsell. For example converted from graphics-only.',
    'item_is_upsell' => 'Mark this if support sold an additional product beyond the customer original interest.',
    'item_option_note' => 'Free-form note for this specific item.',
    'contact_autocomplete' => 'Type at least 2 characters from a nickname, name, company, email, phone, or address. Select a saved contact to fill the whole form.',
    'billing_address' => 'Billing details. For a known dealer, start typing in any field and select the saved profile.',
    'shipping_address' => 'Actual delivery address. It may differ from billing and is used for export and shipping.',
    'draft_queues' => 'Number of orders in each draft state by the overall order status.',
    'list_order_number' => 'Official order number with the internal lead code below it.',
    'list_customer' => 'Customer or company name stored in the custom-order header.',
    'list_nick' => 'Customer nickname on the communication platform.',
    'list_country' => 'Delivery country. The flag is taken from shipping country.',
    'list_traffic' => 'Production traffic light after export. The color shows progress or a workflow blocker.',
    'list_owner' => 'Customer Service employee responsible for this lead.',
    'list_items' => 'Number of line items in the order.',
    'list_total' => 'Items plus shipping total in EUR.',
    'list_updated' => 'Time of the last saved custom-order change.',
    'payments_block' => 'Received deposits, balances, refunds, and advance invoices. Advance invoices do not affect Paid net or Balance due.',
    'production_snapshot' => 'Compact production overview after export: production ID, invoices, and tracking.',
    'order_photos' => 'Order photos. Click or drag files here; after export they remain available in the production order.',
    'followups_block' => 'Schedule the next contact and review the customer communication history.',
    'products_block' => 'Add and edit products, pricing, compatibility, specifications, and workflow statuses.',
    'item_assigned' => 'Use Take in the order header to take the whole order.',
    'item_category' => 'Select Brand, Model, and Year range. Click again whenever compatibility needs correction.',
    'item_link' => 'Product or external reference link when available for this item.',
    'item_detail' => 'Expanded item detail and all stored values.',
    'item_action' => 'Item workflow status is disabled in Custom Orders. Production workflow is handled in Production Orders.',
    'item_waiting' => 'What is missing or being waited for, together with the expected date.',
    'item_save' => 'Saves every change in this item without opening a separate edit mode.',
    'item_delete' => 'Permanently removes this item from the custom order.',
    'graphics_subcategory' => 'Specifies the graphics product type and changes available specifications and workflow statuses.',
    'category_brand' => 'Bike brand for which the item is intended.',
    'category_model' => 'Bike model within the selected brand.',
    'category_year_range' => 'Compatible generation or year range. Selecting it also loads the Model Code from scrubdata.',
    'notes_block' => 'Order discussion. Edits and deletions are retained in a restricted audit trail, so original text is never physically lost.',
    'note_type' => 'Customer = customer request, Internal = internal information, Revision = requested change.',
    'note_body' => 'A new standalone note that is appended to the order history when saved.',
    'item_specification' => 'Production or personalization specification for this item. Available fields depend on its department and graphics subcategory.',
    'activity_history' => 'Audit history of saved changes, showing when, who, and what operation was performed.',
    'activity_when' => 'Date and time of the recorded operation.',
    'activity_who' => 'User or system process that made the change.',
    'activity_action' => 'Operation type, such as a header, item, or payment update.',
    'activity_detail' => 'Short explanation of the change and modified values.',
  ];

  return $lang === 'en' ? $mapEn : $mapSk;
}

function customOrderHelp(string $key): string
{
  global $customOrdersLocale;
  $map = customOrderHelpMap($customOrdersLocale);
  if (empty($map[$key])) {
    return '';
  }

  $text = htmlspecialchars($map[$key], ENT_QUOTES, 'UTF-8');
  return ' <span class="custom-help-icon" lang="' . $customOrdersLocale . '" data-help="' . $text . '" title="' . $text . '" aria-label="' . co_e('Help') . '" tabindex="0">i</span>';
}

function customOrderInvalid(array $invalidFields, string $key): string
{
  return isset($invalidFields[$key]) ? ' custom-field-invalid' : '';
}

function customOrderLoadSpecDropdownOptions(mysqli $conn, string $specKey): array
{
  $options = [];
  $stmt = $conn->prepare("
    SELECT label, value
    FROM product_spec_options
    WHERE spec_key = ? AND active = 1
    ORDER BY sort_order ASC, id ASC
  ");
  if (!$stmt) {
    return $options;
  }

  $stmt->bind_param('s', $specKey);
  if ($stmt->execute()) {
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
      $value = trim((string) ($row['value'] ?? ''));
      $label = trim((string) ($row['label'] ?? ''));
      if ($value === '' || $label === '') {
        continue;
      }
      $options[] = ['value' => $value, 'label' => $label];
    }
  }
  $stmt->close();

  return $options;
}

function customOrderFlagIcon(string $countryCode, string $label): string
{
  $countryCode = strtolower(trim($countryCode));
  if (!preg_match('/^[a-z]{2}$/', $countryCode)) {
    return '';
  }

  return '<img src="plugins/flag-icon-css/flags/4x3/' . htmlspecialchars($countryCode, ENT_QUOTES, 'UTF-8') . '.svg" '
    . 'alt="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '" '
    . 'title="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '" '
    . 'style="width:18px;height:13px;object-fit:cover;border-radius:2px;vertical-align:-2px;box-shadow:0 0 0 1px rgba(255,255,255,.18);">';
}

function customOrderCustomerDisplay(array $row): string
{
  foreach (['customer_name', 'social_handle', 'shipping_name', 'billing_name', 'customer_email', 'shipping_email', 'billing_email', 'customer_phone', 'shipping_phone'] as $field) {
    $value = trim((string) ($row[$field] ?? ''));
    if ($value !== '') {
      return $value;
    }
  }
  return 'Unnamed lead';
}
function customOrderTruncate(string $value, int $limit = 36): string
{
  $value = trim($value);
  if ($value === '') {
    return '<span class="text-muted">-</span>';
  }

  if (function_exists('mb_strlen') && function_exists('mb_substr')) {
    if (mb_strlen($value, 'UTF-8') <= $limit) {
      return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
    $short = rtrim(mb_substr($value, 0, max(1, $limit - 3), 'UTF-8')) . '...';
  } else {
    if (strlen($value) <= $limit) {
      return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
    $short = rtrim(substr($value, 0, max(1, $limit - 3))) . '...';
  }

  return '<span title="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($short, ENT_QUOTES, 'UTF-8') . '</span>';
}

function customOrderCopyButton(string $value): string
{
  $value = trim($value);
  if ($value === '') {
    return '';
  }

  return ' <button type="button" class="btn btn-xs btn-copy-inline" data-copy="' . h($value) . '" title="' . co_e('Copy') . '">📋</button>';
}

function customOrderNoteAuthorAvatar(array $note): string
{
  $authorName = trim((string) ($note['author_name'] ?? ''));
  if ($authorName === '') {
    $authorName = (int) ($note['created_by'] ?? 0) > 0 ? co_t('Employee #{id}', ['id' => (int) $note['created_by']]) : co_t('System');
  }

  $photo = trim((string) ($note['author_photo'] ?? ''));
  if ($photo !== '') {
    return '<img src="images/' . htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') . '" class="custom-note-author-avatar" alt="' . htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8') . '">';
  }

  $initials = '';
  foreach (preg_split('/\s+/', $authorName) as $namePart) {
    if ($namePart !== '') {
      $initials .= mb_strtoupper(mb_substr($namePart, 0, 1));
    }
  }
  $initials = mb_substr($initials, 0, 2);

  return '<span class="custom-note-author-avatar custom-note-author-fallback" title="' . htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($initials !== '' ? $initials : '?', ENT_QUOTES, 'UTF-8') . '</span>';
}

function customOrderNoteAuditHistoryHtml(array $revisions): string
{
  if (!$revisions) {
    return '';
  }

  $html = '<details class="custom-note-audit-history"><summary>' . co_e('Restricted audit history ({count})', ['count' => count($revisions)]) . '</summary>';
  foreach ($revisions as $revision) {
    $action = strtoupper(trim((string) ($revision['revision_action'] ?? 'CHANGE')));
    $actor = trim((string) ($revision['actor_name'] ?? ''));
    if ($actor === '') {
      $actor = (int) ($revision['actor_employee_id'] ?? 0) > 0
        ? co_t('Employee #{id}', ['id' => (int) $revision['actor_employee_id']])
        : co_t('System');
    }
    $when = trim((string) ($revision['created_at'] ?? ''));
    $oldBody = (string) ($revision['old_body'] ?? '');
    $newBody = (string) ($revision['new_body'] ?? '');

    $html .= '<div class="custom-note-audit-revision">';
    $html .= '<strong>' . co_e(ucfirst(strtolower($action))) . '</strong> · ' . h($actor) . ' · ' . h($when);
    $html .= '<div class="custom-note-audit-version"><strong>' . co_e('Before:') . '</strong> '
      . htmlspecialchars($oldBody, ENT_QUOTES, 'UTF-8') . '</div>';
    if ($action !== 'DELETE') {
      $html .= '<div class="custom-note-audit-version"><strong>' . co_e('After:') . '</strong> '
        . htmlspecialchars($newBody, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $html .= '</div>';
  }
  return $html . '</details>';
}

function customOrderItemSpecificationRows(
  mysqli $conn,
  string $itemTypeCode,
  array $options,
  string $graphicsSubcategory = ''
): array
{
  $department = customOrdersItemTypeToDepartment($itemTypeCode);
  $sortMap = [];

  foreach (productSpecFieldDefinitions($conn, $department) as $definition) {
    $sourceKey = productSpecNormalizeSourceKey((string) ($definition['source_key'] ?? ''));
    if ($sourceKey === '') {
      continue;
    }

    $sortMap[$sourceKey] = (int) ($definition['field_sort_order'] ?? 999);
  }

  $descriptionJob = $department === 'G' && isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$graphicsSubcategory]);
  $rows = [];

  foreach ($options as $rawKey => $rawValue) {
    if (!is_scalar($rawValue) && $rawValue !== null) {
      continue;
    }

    $value = trim((string) $rawValue);
    if ($value === '') {
      continue;
    }

    $normalizedKey = productSpecNormalizeSourceKey((string) $rawKey);
    if ($normalizedKey === '' || strpos($normalizedKey, '_') === 0) {
      continue;
    }
    if (in_array($normalizedKey, ['category-info', 'name', 'number'], true) || productSpecItemNoteKind($normalizedKey) !== '') {
      continue;
    }
    if ($descriptionJob && !in_array($normalizedKey, ['base-material', 'graphics-material', 'material', 'graphics-finish', 'graphics-finish-type', 'finish'], true)) {
      continue;
    }

    $rows[] = [
      'label' => productSpecDisplayLabelForOptionKey(
        $conn,
        (string) $rawKey,
        $department,
        $graphicsSubcategory
      ),
      'value' => $value,
      'sort_order' => $sortMap[$normalizedKey] ?? 999,
    ];
  }

  usort($rows, static function (array $a, array $b): int {
    $sortCompare = ((int) ($a['sort_order'] ?? 999)) <=> ((int) ($b['sort_order'] ?? 999));
    return $sortCompare ?: strnatcasecmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
  });
  return $rows;
}

function customOrderRenderSpecFieldInput(mysqli $conn, array $definition, array $editOptions, array $selectedOrder): string
{
  $specKey = trim((string) ($definition['spec_key'] ?? ''));
  $sourceKey = trim((string) ($definition['source_key'] ?? ''));
  $fieldName = 'spec_' . $specKey;
  $currentValue = trim((string) ($editOptions[$sourceKey] ?? ''));

  if ($currentValue === '' && $sourceKey === 'name') {
    $currentValue = trim((string) ($selectedOrder['rider_name'] ?? ''));
  }
  if ($currentValue === '' && $sourceKey === 'number') {
    $currentValue = trim((string) ($selectedOrder['rider_number'] ?? ''));
  }

  $extraAttr = customOrdersIsExported($selectedOrder) ? ' disabled data-custom-export-locked="1"' : '';

  return renderProductSpecField(
    $conn,
    $specKey,
    $currentValue,
    [],
    '',
    trim('name="' . htmlspecialchars($fieldName, ENT_QUOTES, 'UTF-8') . '" ' . $extraAttr),
    co_t('Select...'),
    'co_t'
  );
}

$customOrderExportMissingFields = [];
if ($selectedOrder) {
  // Export uses saved values, so warnings must not hide missing data after unsaved edits.
  $customOrderExportInvalidFields = array_fill_keys(customOrdersExportValidation($selectedOrder)['fields'], true);
  $customOrderExportFieldLabels = [
    'official_prefix' => 'Official order number',
    'customer_name' => 'Customer name or nickname',
    'shipping_name' => 'Recipient name',
    'shipping_street' => 'Shipping street and house number',
    'shipping_city' => 'Shipping city',
    'shipping_zip' => 'Shipping postal code / ZIP',
    'shipping_country' => 'Shipping country',
    'shipping_state' => 'Shipping state / province',
  ];
  foreach ($customOrderExportFieldLabels as $field => $label) {
    if (isset($customOrderExportInvalidFields[$field])) {
      $customOrderExportMissingFields[] = co_t($label);
    }
  }
  if (empty($selectedOrder['items'])) {
    $customOrderExportMissingFields[] = co_t('At least one order item');
  }
  if (customOrdersContactValue($selectedOrder, 'email') === '') {
    $customOrderExportMissingFields[] = co_t('Contact email');
  }
  if (customOrdersContactValue($selectedOrder, 'phone') === '') {
    $customOrderExportMissingFields[] = co_t('Contact phone number');
  }
}
$customOrderExportMissingFieldsJson = json_encode($customOrderExportMissingFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
$customOrderActiveFilterBadges = [];
if ($difficultyFilter > 0) {
  $customOrderActiveFilterBadges[] = ['label' => 'Difficulty', 'display' => customOrderComplexityLabel($difficultyFilter, $customOrderComplexityOptions)];
}
if ($ownerFilter > 0) {
  $customOrderActiveFilterBadges[] = ['label' => 'Owner', 'display' => $customOrderOwnerOptions[$ownerFilter] ?? co_t('Employee #{id}', ['id' => $ownerFilter])];
}
if ($countryFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Country', 'display' => $countryFilter];
}
if ($sourceFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Source', 'display' => co_t($sourceFilter)];
}
if ($paymentFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Payment', 'display' => co_t($paymentFilter)];
}
if ($shippingFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Shipping', 'display' => co_t($shippingFilter)];
}
if ($itemTypeFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Product Type', 'display' => selectedText($allowedTypes, $itemTypeFilter)];
}
if ($query !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'Search', 'display' => '"' . $query . '"'];
}
if ($selectedOrderId > 0 && $customOrdersDirectOpen) {
  $customOrderActiveFilterBadges[] = ['label' => 'Order ID', 'display' => '#' . $selectedOrderId];
}
if ($dateFromFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'From', 'display' => $dateFromFilter];
}
if ($dateToFilter !== '') {
  $customOrderActiveFilterBadges[] = ['label' => 'To', 'display' => $dateToFilter];
}
$customOrdersHasActiveFilters = !empty($customOrderActiveFilterBadges);
$customOrdersFilterCollapseShow = $customOrdersHasActiveFilters ? 'show' : '';
$graphicsMaterialOptions = customOrderLoadSpecDropdownOptions($conn, 'graphics_material');
$graphicsFinishOptions = customOrderLoadSpecDropdownOptions($conn, 'graphics_finish');
$graphicsSubcategoryLabels = array_map('co_t', customOrdersGraphicsSubcategoryLabels());
$productSpecDefinitions = [
  'G' => productSpecFieldDefinitions($conn, 'G'),
  'P' => productSpecFieldDefinitions($conn, 'P'),
  'S' => productSpecFieldDefinitions($conn, 'S'),
  'F' => productSpecFieldDefinitions($conn, 'F'),
];
$customBuilderStatusMap = [];
foreach (array_keys($allowedTypes) as $statusTypeCode) {
  $statusScopes = $statusTypeCode === 'G' ? array_merge([''], array_keys($graphicsSubcategoryLabels)) : [''];
  foreach ($statusScopes as $statusSubcategory) {
    $statusDummyItem = [
      'item_type_code' => $statusTypeCode,
      'sku' => 'MANUAL',
      'custom_label' => '',
      'internal_options_json' => json_encode(['_subcat' => (string) $statusSubcategory]),
    ];
    $statusMapKey = $statusTypeCode . '|' . strtoupper((string) $statusSubcategory);
    foreach (customOrdersItemStatusDefinitions($conn, $statusDummyItem, true) as $statusCode => $statusMeta) {
      $customBuilderStatusMap[$statusMapKey][$statusCode] = [
        'label' => co_t((string) ($statusMeta['label'] ?? $statusCode)),
        'color' => (string) ($statusMeta['color'] ?? ''),
      ];
    }
  }
}
if (!isset(customOrdersAllowedItemTypes()[$builderType])) {
  $builderType = $editItem ? strtoupper((string) ($editItem['item_type_code'] ?? '')) : '';
}

// Regular browsing stays in list mode. A selected id is opened below its table
// row unless detail=1 explicitly asks for the full-page editor.
$customOrdersDetailRequest = defined('CUSTOM_ORDERS_DETAIL_REQUEST') && CUSTOM_ORDERS_DETAIL_REQUEST;
$customOrdersFullPageDetail = !$customOrdersDetailRequest && $customOrdersFullDetailRequested && $selectedOrder !== null;
$customOrdersAutoOpenId = (!$customOrdersDetailRequest && !$customOrdersFullPageDetail && $selectedOrder)
  ? (int) ($selectedOrder['id'] ?? 0)
  : 0;
$customOrdersAutoEditItemId = !$customOrdersDetailRequest ? $editItemId : 0;
$customOrdersAutoFocusNoteId = !$customOrdersDetailRequest ? $focusNoteId : 0;
if (!$customOrdersDetailRequest && !$customOrdersFullPageDetail) {
  $selectedOrder = null;
  $editItem = null;
}
?>
<style>
  .custom-orders-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 16px;
  }

  .custom-orders-grid > .custom-orders-panel:first-child {
    display: none;
  }

  /*pozadie fieldsetov */
  .custom-orders-panel {
    border: 1px solid #495057;
    border-radius: 8px;
    background: #20252b;
  }

  .custom-orders-panel .panel-body {
    padding: 14px;
  }

  .custom-orders-list-table-wrap {
    overflow-x: visible;
    overflow-y: visible;
    max-height: none;
  }

  .custom-order-list-row {
    border-bottom: 1px solid #343a40;
    padding: 10px 12px;
    display: block;
    color: #f8f9fa;
  }

  /*bočné karty*/
  .custom-order-list-row:hover,
  .custom-order-list-row.active {
    background: #2d343c;
    color: #fff;
    text-decoration: none;
  }

  .custom-order-meta {
    font-size: 12px;
    color: #adb5bd;
  }

  .custom-help-icon {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    height: 16px;
    margin-left: 5px;
    border-radius: 50%;
    border: 1px solid rgba(255, 255, 255, .35);
    color: #9ed6ff;
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    cursor: help;
    vertical-align: middle;
    background: rgba(60, 141, 188, .16);
  }

  .custom-help-icon::before {
    content: "";
    position: absolute;
    left: 50%;
    bottom: calc(100% + 3px);
    transform: translateX(-50%);
    border: 6px solid transparent;
    border-top-color: rgba(17, 24, 39, .96);
    opacity: 0;
    visibility: hidden;
    transition: opacity .12s ease, visibility .12s ease;
    pointer-events: none;
    z-index: 1080;
  }

  .custom-help-icon::after {
    content: attr(data-help);
    position: absolute;
    left: 50%;
    bottom: calc(100% + 14px);
    transform: translateX(-50%);
    min-width: 220px;
    max-width: 320px;
    padding: 8px 10px;
    border-radius: 8px;
    background: rgba(17, 24, 39, .96);
    color: #f8f9fa;
    font-size: 12px;
    font-weight: 500;
    line-height: 1.35;
    text-align: left;
    white-space: normal;
    box-shadow: 0 8px 24px rgba(0, 0, 0, .35);
    opacity: 0;
    visibility: hidden;
    transition: opacity .12s ease, visibility .12s ease;
    pointer-events: none;
    z-index: 1080;
  }

  .custom-help-icon.help-align-left::after,
  .custom-help-icon.help-align-left::before {
    left: 0;
    transform: none;
  }

  .custom-help-icon.help-align-right::after,
  .custom-help-icon.help-align-right::before {
    left: auto;
    right: 0;
    transform: none;
  }

  .custom-help-icon.help-align-bottom::before {
    top: calc(100% + 3px);
    bottom: auto;
    border-top-color: transparent;
    border-bottom-color: rgba(17, 24, 39, .96);
  }

  .custom-help-icon.help-align-bottom::after {
    top: calc(100% + 14px);
    bottom: auto;
  }

  .custom-help-icon:hover,
  .custom-help-icon:focus {
    color: #fff;
    border-color: rgba(255, 255, 255, .55);
    background: rgba(60, 141, 188, .42);
    outline: none;
  }

  .custom-help-icon:hover::before,
  .custom-help-icon:hover::after,
  .custom-help-icon:focus::before,
  .custom-help-icon:focus::after {
    opacity: 1;
    visibility: visible;
  }

  .custom-help-lang-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }

  :root {
    --custom-orders-sticky-top: 50px;
    --custom-orders-header-h: 58px;
    --custom-orders-tabs-h: 42px;
    --custom-orders-filter-toolbar-h: 42px;
    --custom-orders-table-head-top: calc(var(--custom-orders-sticky-top) + var(--custom-orders-header-h) + var(--custom-orders-tabs-h) + var(--custom-orders-filter-toolbar-h));
  }

  .custom-orders-page-header,
  .custom-status-tabs,
  .custom-orders-filter-toolbar,
  #customOrdersFilterCollapse,
  .custom-orders-list-table-wrap {
    overflow-anchor: none;
  }

  .custom-orders-page-header {
    position: sticky;
    top: var(--custom-orders-sticky-top);
    z-index: 1001;
    padding-top: 8px;
    padding-bottom: 8px;
    background: #343a40;
    box-shadow: 0 1px 0 rgba(255, 255, 255, .07);
  }

  .custom-status-tabs {
    position: sticky;
    top: calc(var(--custom-orders-sticky-top) + var(--custom-orders-header-h));
    z-index: 1000;
    padding: 8px 0;
    margin-bottom: 0;
    background: #343a40;
    box-shadow: 0 1px 0 rgba(255, 255, 255, .07);
  }

  .custom-orders-filter-toolbar {
    position: sticky;
    top: calc(var(--custom-orders-sticky-top) + var(--custom-orders-header-h) + var(--custom-orders-tabs-h));
    z-index: 999;
  }

  #customOrdersTable > thead > tr > th {
    position: sticky;
    top: var(--custom-orders-table-head-top);
    z-index: 897;
    background: #343a40;
    color: #fff;
    box-shadow: 0 1px 0 rgba(255, 255, 255, .12);
  }

  .custom-order-table-row {
    cursor: pointer;
    transition: opacity .2s ease;
  }

  #customOrdersTable > tbody > .custom-order-table-row > td {
    transition: background-color 140ms ease;
  }

  @media (hover: hover) {
    #customOrdersTable > tbody > .custom-order-table-row:hover > td {
      background-color: rgba(255, 255, 255, 0.075);
    }
  }

  /* Pri otvorenom detaile stlm ostatne objednavky rovnako ako v Orders. */
  #customOrdersTable.table-has-open .custom-order-table-row:not(.order-row-open) {
    opacity: .35;
  }

  #customOrdersTable.table-has-open .custom-order-detail-row {
    opacity: 1 !important;
  }

  #customOrdersTable > tbody > .custom-order-table-row.order-row-open > td {
    background-image: linear-gradient(rgba(60, 141, 188, .18), rgba(60, 141, 188, .18));
    border-bottom-color: transparent;
  }

  .custom-orders-status-cell {
    min-width: 118px;
  }

  .custom-inline-status {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: flex-start;
    width: 100%;
    max-width: 100%;
    min-height: 28px;
    padding: 4px 28px 4px 10px;
    border: 1px solid rgba(158, 214, 255, .38);
    border-radius: 999px;
    background: rgba(23, 162, 184, .13);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .035);
    color: #f8f9fa;
    transition: border-color .16s ease, background-color .16s ease, box-shadow .16s ease;
  }

  .custom-inline-status.is-editable {
    cursor: pointer;
  }

  .custom-inline-status.is-editable:hover,
  .custom-inline-status.is-editable:focus-within {
    border-color: rgba(158, 214, 255, .85);
    background: rgba(23, 162, 184, .22);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .08), 0 0 0 2px rgba(23, 162, 184, .12);
  }

  .custom-inline-status-label {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 700;
    line-height: 1.15;
  }

  .custom-inline-status-picker {
    position: absolute;
    inset: 0;
    width: auto;
    height: auto;
    flex: 0 0 auto;
    margin-left: 0;
    border-radius: inherit;
  }

  .custom-inline-status-picker::after {
    content: "";
    position: absolute;
    right: 10px;
    top: 50%;
    width: 0;
    height: 0;
    border-left: 4px solid transparent;
    border-right: 4px solid transparent;
    border-top: 5px solid #d7e7ef;
    pointer-events: none;
    transform: translateY(-35%);
  }

  .custom-inline-status.is-editable:hover .custom-inline-status-picker::after,
  .custom-inline-status.is-editable:focus-within .custom-inline-status-picker::after {
    border-top-color: #fff;
  }

  .custom-inline-status-select {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    opacity: 0;
    cursor: inherit;
  }

  .custom-inline-status-select:disabled {
    cursor: not-allowed;
  }

  .custom-inline-status.is-saving .custom-inline-status-picker::after {
    border-top-color: #ffc107;
  }

  .custom-inline-status.is-saving {
    border-color: rgba(255, 193, 7, .85);
    background: rgba(255, 193, 7, .14);
  }

  .custom-inline-status.is-error .custom-inline-status-label {
    color: #ff8080;
  }

  .custom-inline-status.is-error {
    border-color: rgba(255, 128, 128, .85);
    background: rgba(220, 53, 69, .16);
  }

  .custom-order-day-separator-row > td {
    padding: 7px 0 6px !important;
    border-top: 0 !important;
    border-bottom: 0 !important;
    background: #171b20 !important;
  }

  .custom-order-day-separator {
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

  .custom-order-day-separator::before,
  .custom-order-day-separator::after {
    content: "";
    flex: 1 1 auto;
    height: 1px;
    background: linear-gradient(90deg, rgba(63, 158, 255, .12), rgba(63, 158, 255, .72));
  }

  .custom-order-day-separator::after {
    background: linear-gradient(90deg, rgba(63, 158, 255, .72), rgba(63, 158, 255, .12));
  }

  .custom-order-owner-avatar {
    width: 28px;
    height: 28px;
    max-width: 28px;
    max-height: 28px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    object-fit: cover;
    border: 1px solid rgba(23, 162, 184, .65);
    background: rgba(23, 162, 184, .20);
    color: #e7fbff;
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    vertical-align: middle;
  }

  .custom-order-assigned-cell,
  .custom-order-header-assigned {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 38px;
  }

  .custom-order-header-assigned {
    min-width: 44px;
  }

  .custom-order-assigned-avatar-wrap {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    position: relative;
  }

  .custom-order-assigned-avatar {
    width: 30px;
    height: 30px;
    max-width: 30px;
    max-height: 30px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    object-fit: cover;
    border: 2px solid rgba(255, 193, 7, .72);
    background: rgba(255, 193, 7, .16);
    color: #fff3cd;
    font-size: 11px;
    font-weight: 800;
    line-height: 1;
    vertical-align: middle;
  }

  .custom-order-assigned-avatar.is-mine,
  .custom-order-assigned-avatar-wrap.is-mine .custom-order-assigned-avatar {
    border-color: #35d07f;
    box-shadow: 0 0 0 2px rgba(53, 208, 127, .18);
  }

  .custom-order-remove-assignment-btn {
    position: absolute;
    right: -5px;
    top: -6px;
    width: 16px;
    height: 16px;
    padding: 0;
    border: 1px solid rgba(255, 255, 255, .72);
    border-radius: 50%;
    background: #dc3545;
    color: #fff;
    cursor: pointer;
    display: none;
    font-size: 12px;
    font-weight: 800;
    line-height: 13px;
    text-align: center;
    z-index: 2;
  }

  .custom-order-assigned-avatar-wrap:hover .custom-order-remove-assignment-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }

  .custom-order-take-btn {
    white-space: nowrap;
  }

  .custom-order-traffic-placeholder {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 30px;
    padding: 2px 7px;
    border: 1px solid #6c757d;
    border-radius: 4px;
    color: #cbd3da;
    background: transparent;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.2;
  }
  .custom-order-detail-row > td {
    padding: 0 !important;
    border-top: 0 !important;
    background: #171b20;
  }

  .custom-order-detail-wrap {
    display: none;
    padding: 14px;
    border: 1px solid rgba(60, 141, 188, .35);
    border-top: 0;
  }

  .custom-orders-toolbar {
    border: 1px solid #495057;
    border-radius: 8px;
    padding: 12px;
    margin-bottom: 14px;
    background: #20252b;
  }



  .custom-orders-page-header {
    gap: 10px;
  }

  .custom-orders-header-title {
    flex: 0 0 auto;
    min-width: 0;
  }

  .custom-orders-header-search {
    flex: 1 1 420px;
    min-width: 280px;
    max-width: 560px;
  }

  .custom-orders-header-search .input-group {
    width: 100%;
  }

  .custom-orders-header-search .form-control {
    min-width: 0;
  }

  .custom-order-header-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
  }

  .custom-order-email-import-form label {
    cursor: pointer;
  }

  .custom-order-email-import-input {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    opacity: 0;
  }
  .custom-orders-filter-toolbar {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 9px 12px;
    margin-bottom: 0;
    border: 1px solid #495057;
    border-radius: 8px 8px 0 0;
    background: #2f363d;
  }

  .custom-orders-filter-toolbar .custom-active-pills {
    display: flex;
    align-items: center;
    flex: 1 1 auto;
    flex-wrap: wrap;
    gap: 6px;
    min-width: 0;
  }

  .custom-orders-filter-actions {
    display: inline-flex;
    align-items: center;
    flex: 0 0 auto;
    gap: 6px;
  }

  .custom-active-filter-pill {
    display: inline-flex;
    align-items: center;
    max-width: 260px;
    padding: 2px 9px;
    border: 1px solid rgba(255, 193, 7, .42);
    border-radius: 999px;
    background: rgba(255, 193, 7, .13);
    color: #ffc107;
    font-size: 12px;
    line-height: 1.45;
    white-space: nowrap;
  }

  .custom-active-filter-pill .pill-label {
    margin-right: 4px;
    opacity: .72;
    font-weight: 400;
  }

  .custom-active-filter-pill .pill-value {
    overflow: hidden;
    text-overflow: ellipsis;
    font-weight: 700;
  }

  #customOrdersFilterCollapse {
    margin-bottom: 14px;
    border: 1px solid #495057;
    border-top: 0;
    border-radius: 0 0 8px 8px;
    background: #2f363d;
  }

  #customOrdersFilterForm .filter-panel {
    padding: 12px 14px 8px;
  }

  #customOrdersFilterForm .filter-grid {
    display: grid;
    grid-template-columns: repeat(6, minmax(135px, 1fr));
    gap: 8px 12px;
    align-items: end;
  }

  #customOrdersFilterForm .filter-search {
    grid-column: span 2;
  }

  #customOrdersFilterForm .filter-active .form-control {
    border-color: #ffc107 !important;
    box-shadow: 0 0 0 1px rgba(255, 193, 7, .32) !important;
  }

  #customOrdersFilterForm .filter-active label {
    color: #ffc107 !important;
    font-weight: 700;
  }

  .custom-orders-filter-submit-row {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 10px;
  }

  .custom-complexity-pill {
    display: inline-flex;
    align-items: center;
    max-width: 190px;
    padding: 2px 8px;
    border: 1px solid rgba(23, 162, 184, .42);
    border-radius: 999px;
    background: rgba(23, 162, 184, .12);
    color: #d8f6fb;
    font-size: 12px;
    line-height: 1.35;
  }

  @media (max-width: 1199.98px) {
    #customOrdersFilterForm .filter-grid {
      grid-template-columns: repeat(3, minmax(140px, 1fr));
    }
  }

  @media (max-width: 767.98px) {
    .custom-orders-list-table-wrap {
      overflow-x: auto;
      overflow-y: visible;
    }

    .custom-orders-filter-toolbar {
      align-items: stretch;
      flex-direction: column;
    }
    .custom-orders-filter-actions {
      justify-content: flex-end;
      width: 100%;
    }
    #customOrdersFilterForm .filter-grid {
      grid-template-columns: 1fr;
    }
    #customOrdersFilterForm .filter-search {
      grid-column: auto;
    }
  }

  /* Custom detail intentionally mirrors scripts/orders/get_order_detail.php. */
  .custom-twin-order-card {
    --order-detail-accent: #f0ad00;
    border: 1px solid rgba(255, 255, 255, .12);
    border-left: 4px solid var(--order-detail-accent);
    border-radius: 14px;
    overflow: hidden;
    background: #3d454d;
    box-shadow: 0 8px 24px rgba(0, 0, 0, .20);
    margin-bottom: 14px;
  }

  .custom-twin-order-header {
    padding: 12px 14px;
    background: rgba(255, 255, 255, .025);
    border-bottom: 1px solid rgba(255, 255, 255, .10);
  }

  .custom-twin-header-controls {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    flex: 1 1 620px;
    flex-wrap: nowrap;
    gap: 6px;
    min-width: 0;
    max-width: 100%;
  }

  .custom-official-number-editor {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px;
    min-width: 0;
  }

  .custom-official-number-input {
    width: 132px;
    min-width: 132px;
    font-weight: 700;
  }

  .custom-official-number-edit-btn {
    width: 28px;
    height: 28px;
    padding: 0 !important;
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
  }

  .custom-official-number-choice {
    display: grid;
    grid-template-columns: 110px minmax(0, 1fr);
    gap: 10px;
    align-items: end;
  }

  .custom-official-number-preview {
    min-height: 24px;
    color: #adb5bd;
  }

  @media (max-width: 575.98px) {
    .custom-official-number-choice {
      grid-template-columns: 1fr;
    }
  }

  .btn-copy-inline {
    transition: color .18s ease, text-shadow .18s ease, transform .18s ease;
  }

  .custom-header-label-row {
    display: flex;
    align-items: center;
    gap: 4px;
    min-height: 19px;
    margin-bottom: .5rem;
  }

  .custom-header-label-row label {
    margin-bottom: 0;
  }

  .custom-header-copy-actions {
    display: inline-flex;
    align-items: center;
    gap: 3px;
  }

  .custom-header-copy-btn {
    width: 22px;
    height: 20px;
    padding: 0 !important;
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    line-height: 1;
  }

  .btn-copy-inline.is-copied {
    color: #35d07f !important;
    text-shadow: 0 0 10px rgba(53, 208, 127, .45);
    transform: translateY(-1px);
  }

  .custom-copy-feedback {
    display: inline-flex;
    align-items: center;
    margin-left: 2px;
    color: #35d07f;
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    pointer-events: none;
    animation: customCopyFeedback 1.1s ease forwards;
  }

  @keyframes customCopyFeedback {
    0% { opacity: 0; transform: translateY(3px); }
    18% { opacity: 1; transform: translateY(0); }
    72% { opacity: 1; transform: translateY(0); }
    100% { opacity: 0; transform: translateY(-3px); }
  }

  .custom-activity-header-btn {
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    flex-direction: row;
    flex: 0 0 auto;
    gap: 4px;
    min-width: max-content;
    white-space: nowrap !important;
  }

  .custom-activity-header-btn .badge {
    min-width: 20px;
    margin: 0 !important;
    padding: 2px 5px;
    border-radius: 999px;
    font-size: 10px;
    line-height: 1.15;
  }

  .custom-owner-header-form {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    flex: 0 1 230px;
    min-width: 165px;
  }

  .custom-owner-header-control {
    flex: 1 1 auto;
    min-width: 120px !important;
  }

  .custom-owner-header-save {
    width: 31px;
    height: 31px;
    padding: 0 !important;
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    flex: 0 0 31px;
  }

  .custom-owner-header-badge {
    display: inline-flex;
    align-items: center;
    max-width: 230px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .custom-twin-header-controls > .badge {
    flex: 0 0 auto;
    white-space: nowrap;
  }

  .custom-twin-header-controls > select {
    flex: 0 1 170px;
    width: 170px;
    min-width: 125px !important;
  }
  .custom-twin-header-controls > .custom-complexity-control {
    flex: 0 1 185px;
    width: 185px;
    min-width: 145px !important;
  }

  .custom-twin-header-controls > .custom-status-control {
    flex: 0 1 175px;
    width: 175px;
    min-width: 135px !important;
  }


  @media (max-width: 1199.98px) {
    .custom-twin-header-controls {
      flex-basis: 100%;
      justify-content: flex-start;
      flex-wrap: wrap;
    }
  }

  .custom-twin-order-body {
    padding: 14px;
  }

  .custom-twin-summary {
    margin-bottom: 12px;
    line-height: 1.45;
  }

  .custom-twin-edit-card {
    border: 1px solid rgba(255, 193, 7, .55);
    border-radius: 5px;
    overflow: hidden;
    background: #30363c;
  }

  .custom-twin-edit-title {
    padding: 9px 12px;
    background: rgba(0, 0, 0, .12);
    border-bottom: 1px solid rgba(255, 255, 255, .08);
    font-weight: 700;
  }

  .custom-twin-edit-body {
    padding: 12px;
  }

  .custom-twin-edit-body label,
  .custom-twin-order-card label {
    margin-bottom: 3px;
    font-size: 12px;
    font-weight: 600;
  }

  .custom-twin-edit-body .form-control {
    border-color: #68727c;
    background: #30363c;
    color: #f8f9fa;
  }

  .custom-twin-edit-body .form-control::placeholder {
    color: #929ca6;
  }

  .custom-billing-sync-row {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 4px;
    margin-bottom: 6px;
  }

  .custom-billing-sync-row h6,
  .custom-billing-sync-row .form-check {
    margin: 0;
  }

  .custom-billing-sync-row .form-check {
    display: inline-flex;
    align-items: center;
    width: auto;
    min-height: 0;
    padding-left: 1.2rem;
    white-space: nowrap;
  }

  .custom-billing-fields.is-synced .form-control:disabled {
    opacity: 1;
    background: #2b3137;
    color: #d9e2ec;
    border-color: #58636e;
  }

  .custom-country-state-row {
    display: flex;
    flex-wrap: nowrap;
    gap: 6px;
    width: 100%;
    margin-left: 0;
    margin-right: 0;
  }

  .custom-country-state-row .custom-country-col,
  .custom-country-state-row .custom-state-col {
    min-width: 0;
    padding-left: 0;
    padding-right: 0;
  }

  .custom-country-state-row .custom-country-col {
    flex: 1 1 100%;
    max-width: 100%;
  }

  .custom-country-state-row.has-state .custom-country-col {
    flex: 0 0 calc(58.333333% - 3px);
    max-width: calc(58.333333% - 3px);
  }

  .custom-country-state-row.has-state .custom-state-col {
    flex: 0 0 calc(41.666667% - 3px);
    max-width: calc(41.666667% - 3px);
  }

  .custom-country-select-wrap {
    position: relative;
    width: 100%;
  }

  .custom-country-select-wrap .custom-country-select {
    padding-left: 35px;
  }

  .custom-country-select-wrap.no-flag .custom-country-select {
    padding-left: .5rem;
  }

  .custom-country-flag {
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

  .custom-country-flag.is-empty {
    display: none;
  }

  .custom-contact-suggestion-menu {
    position: absolute;
    z-index: 21000;
    display: none;
    max-height: 300px;
    overflow-y: auto;
    border: 1px solid #66717c;
    border-radius: 6px;
    background: #252c33;
    box-shadow: 0 12px 28px rgba(0, 0, 0, .45);
  }

  .custom-contact-suggestion-menu.is-open {
    display: block;
  }

  .custom-contact-suggestion-item {
    display: block;
    width: 100%;
    padding: 8px 10px;
    border: 0;
    border-bottom: 1px solid rgba(255, 255, 255, .07);
    background: transparent;
    color: #f3f6f8;
    text-align: left;
  }

  .custom-contact-suggestion-item:hover,
  .custom-contact-suggestion-item:focus {
    outline: none;
    background: rgba(60, 141, 188, .24);
  }

  .custom-contact-suggestion-label {
    display: block;
    font-weight: 700;
  }

  .custom-contact-suggestion-detail {
    display: block;
    margin-top: 2px;
    color: #aab4bd;
    font-size: 11px;
  }

  .custom-twin-header-column-lead {
    padding-bottom: 10px;
    margin-bottom: 10px;
    border-bottom: 1px solid rgba(255, 255, 255, .09);
  }

  .custom-order-value-breakdown-card {
    width: 100%;
    min-height: 0;
    border: 1px solid rgba(23, 162, 184, .45);
    border-radius: 10px;
    background: rgba(23, 162, 184, .06);
    padding: 14px;
  }

  .custom-twin-column-stack {
    gap: 14px;
  }

  .custom-twin-column-stack>.custom-twin-edit-card,
  .custom-twin-column-stack>.custom-order-value-breakdown-card,
  .custom-twin-column-stack>.custom-twin-secondary-card {
    width: 100%;
  }

  .custom-twin-secondary-card {
    margin: 0;
  }

  .custom-order-value-breakdown-row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 4px 0;
  }

  .custom-order-value-breakdown-total {
    margin-bottom: 6px;
    padding-bottom: 9px;
    border-bottom: 1px solid rgba(255, 255, 255, .14);
    font-weight: 700;
  }

  .custom-status-tabs {
    display: flex;
    align-items: flex-end;
    flex-wrap: nowrap;
    gap: 3px;
    overflow-x: auto;
    overflow-y: hidden;
    padding: 8px 12px 0;
    margin-bottom: 0;
    border-bottom: 2px solid rgba(255, 255, 255, .12);
  }

  .custom-status-tab-set {
    display: inline-flex;
    align-items: flex-end;
    flex: 0 0 auto;
    flex-wrap: nowrap;
    gap: 3px;
  }

  .custom-status-tab {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 16px;
    border: 1px solid rgba(255, 255, 255, .10);
    border-bottom: none;
    border-radius: 5px 5px 0 0;
    background: rgba(255, 255, 255, .05);
    color: rgba(255, 255, 255, .45);
    font-size: 12.5px;
    font-weight: 400;
    text-decoration: none;
    white-space: nowrap;
    margin-bottom: -2px;
    transition: background .15s, color .15s, border-color .15s;
  }

  .custom-status-tab:hover {
    color: rgba(255, 255, 255, .75);
    text-decoration: none;
    border-color: rgba(255, 255, 255, .18);
    background: rgba(255, 255, 255, .10);
  }

  .custom-status-tab.active {
    padding-bottom: 9px;
    border-color: rgba(255, 255, 255, .20);
    border-bottom: 2px solid var(--status-color, #3f9eff);
    background: rgba(255, 255, 255, .10);
    color: #fff;
    font-weight: 600;
  }

  .custom-status-tab-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 9px;
    background: var(--status-color, #6c757d);
    color: var(--status-text-color, #fff);
    font-size: 10px;
    font-weight: 700;
  }

  .custom-status-tab.is-empty {
    opacity: .38;
    filter: saturate(.35);
  }

  .custom-status-tab.is-empty:hover,
  .custom-status-tab.is-empty:focus {
    opacity: .7;
    filter: saturate(.7);
  }

  .custom-status-tab.is-empty.active {
    opacity: .82;
    filter: saturate(.8);
  }

  .custom-status-tab.has-orders {
    color: rgba(255, 255, 255, .88);
    background: rgba(255, 255, 255, .085);
    border-color: rgba(255, 255, 255, .17);
    box-shadow: inset 0 2px 0 color-mix(in srgb, var(--status-color, #6c757d) 60%, transparent);
  }

  .custom-status-tab.has-orders .custom-status-tab-count {
    box-shadow: 0 0 0 2px rgba(255, 255, 255, .10),
                0 0 8px color-mix(in srgb, var(--status-color, #6c757d) 55%, transparent);
  }

  .custom-order-section-title {
    font-size: 13px;
    letter-spacing: .05em;
    color: #adb5bd;
    text-transform: uppercase;
    margin-bottom: 10px;
  }

  .custom-order-block {
    margin-bottom: 16px;
  }

  .custom-order-subgrid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
  }

.custom-field-cluster {
  position: relative;
  border: 1px solid rgba(255,255,255,.08);
  border-radius: 10px;
  background: rgba(255,255,255,.025);
  padding: 34px 12px 12px;
}

.custom-field-cluster-title {
  position: absolute;
  top: 12px;
  left: 12px;

  display: block;
  width: auto;
  margin: 0;
  padding: 0;

  float: none;
  border: 0;

  font-size: 12px;
  font-weight: 700;
  color: #cfd6dc;
  letter-spacing: .05em;
  text-transform: uppercase;
  line-height: 1;
}

.custom-inline-list {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

  .custom-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 10px;
    border-radius: 999px;
    background: rgba(17, 24, 39, .28);
    border: 1px solid rgba(255, 255, 255, .08);
    font-size: 12px;
  }

  .custom-summary-list {
    display: grid;
    gap: 8px;
  }

  .custom-summary-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 9px 10px;
    border-radius: 8px;
    background: rgba(17, 24, 39, .24);
    border: 1px solid rgba(255, 255, 255, .06);
  }

  .custom-summary-row strong {
    color: #adb5bd;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .04em;
  }

  .custom-status-tabs-divider {
    width: 1px;
    height: 26px;
    align-self: center;
    flex: 0 0 1px;
    margin: 0 7px;
    background: rgba(255, 255, 255, .16);
  }

  .custom-draft-status-tab {
    --status-color: var(--draft-color, #17a2b8);
  }

  .custom-draft-status-tab.active {
    border-color: rgba(255, 255, 255, .20);
    border-bottom-color: var(--draft-color, #17a2b8);
  }

  .custom-draft-tab-prefix {
    align-self: stretch;
    display: inline-flex;
    align-items: center;
    padding: 0 10px;
    border-right: 1px solid rgba(255, 255, 255, .12);
    background: #343a40;
    color: rgba(255, 255, 255, .58);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .08em;
    text-transform: uppercase;
    white-space: nowrap;
    margin: 0 2px 0 5px;
  }

  .custom-item-status-select {
    border-left: 4px solid var(--item-status-color, #17a2b8) !important;
  }

  .custom-item-status-select.is-workflow-disabled,
  .custom-item-status-select:disabled {
    opacity: .48;
    cursor: not-allowed;
  }

  .custom-item-status-select.is-workflow-disabled {
    border-left-color: #6c757d !important;
  }

  .custom-payment-add-box {
    padding: 9px 10px 10px;
    border: 1px solid rgba(23, 162, 184, .36);
    border-radius: 8px;
    background: rgba(23, 162, 184, .075);
    box-shadow: inset 3px 0 0 rgba(23, 162, 184, .55);
  }

  .custom-payment-entry-grid {
    display: grid;
    grid-template-columns: 1.05fr 1.05fr .85fr .7fr 1.05fr .9fr;
    gap: 4px;
    align-items: end;
  }

  #custom-order-payments-block .custom-payment-entry-grid > div,
  #custom-order-payments-block .custom-payment-note-row > div {
    min-width: 0;
  }

  .custom-payment-note-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 4px;
    align-items: end;
    margin-top: 5px;
  }

  #custom-order-payments-block .custom-payment-add-box .form-control-sm,
  #custom-order-payments-block .custom-payment-history-box .form-control-sm {
    margin: 0;
  }

  .custom-payment-history-box {
    margin-top: 11px;
    padding: 7px;
    overflow: visible;
    border: 1px solid rgba(255, 193, 7, .24);
    border-radius: 8px;
    background: rgba(0, 0, 0, .18);
    box-shadow: inset 3px 0 0 rgba(255, 193, 7, .36);
  }

  #custom-order-payments-block .custom-payment-datetime-input::-webkit-calendar-picker-indicator {
    width: 17px;
    height: 17px;
    padding: 3px;
    margin-right: 1px;
    cursor: pointer;
    border: 1px solid rgba(248, 249, 250, .55);
    border-radius: 4px;
    background-color: rgba(248, 249, 250, .08);
    filter: invert(1) brightness(1.55);
    opacity: .88;
  }

  #custom-order-payments-block .custom-payment-datetime-input::-webkit-calendar-picker-indicator:hover {
    border-color: rgba(248, 249, 250, .85);
    background-color: rgba(248, 249, 250, .16);
    opacity: 1;
  }
  .custom-payment-history td,
  .custom-payment-history th {
    vertical-align: middle !important;
  }

  .custom-payment-history .form-control-sm {
    width: 100%;
    min-height: 28px;
    padding-top: 3px;
    padding-bottom: 3px;
  }

  #custom-order-payments-block .custom-payment-history .custom-help-icon::before {
    top: calc(100% + 3px);
    bottom: auto;
    border-top-color: transparent;
    border-bottom-color: rgba(17, 24, 39, .96);
  }

  #custom-order-payments-block .custom-payment-history .custom-help-icon::after {
    top: calc(100% + 14px);
    bottom: auto;
  }

  .custom-payment-kind-select,
  .custom-payment-amount-input,
  .custom-payment-currency-input,
  .custom-payment-invoice-input,
  .custom-payment-date-input {
    width: 100%;
    min-width: 0;
  }

  .custom-payment-actions {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 5px;
    white-space: nowrap;
  }
  .custom-payment-history {
    margin-top: 0 !important;
    margin-bottom: 0 !important;
  }

  .custom-payment-history td,
  .custom-payment-history th {
    padding: 4px !important;
  }

  .custom-production-overview {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 6px;
    margin-bottom: 8px;
  }

  .custom-production-stat,
  .custom-production-record-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    min-width: 0;
    padding: 6px 8px;
    border: 1px solid rgba(255, 255, 255, .06);
    border-radius: 7px;
    background: rgba(17, 24, 39, .24);
  }

  .custom-production-stat strong,
  .custom-production-list-title,
  .custom-production-record-label {
    color: #adb5bd;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
  }

  .custom-production-lists {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }

  .custom-production-list-title {
    margin-bottom: 4px;
  }

  .custom-production-records {
    display: grid;
    gap: 4px;
  }

  .custom-order-photos-card {
    min-width: 0;
  }

  .custom-order-photo-dropzone {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 74px;
    padding: 9px;
    border: 2px dashed rgba(23, 162, 184, .48);
    border-radius: 8px;
    background: rgba(23, 162, 184, .06);
    text-align: center;
    cursor: pointer;
    transition: border-color .15s ease, background .15s ease;
  }

  .custom-order-photo-dropzone.is-dragover {
    border-color: #17a2b8;
    background: rgba(23, 162, 184, .18);
  }

  .custom-order-photo-progress {
    display: none;
    height: 4px;
    margin-top: 7px;
    overflow: hidden;
    border-radius: 999px;
    background: rgba(255, 255, 255, .12);
  }

  .custom-order-photo-progress > span {
    display: block;
    width: 0;
    height: 100%;
    background: #17a2b8;
  }

  .custom-order-photo-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: 8px;
  }

  .custom-order-photo-wrap {
    position: relative;
    width: 66px;
    height: 66px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 7px;
    background: rgba(0, 0, 0, .25);
  }

  .custom-order-photo-thumb {
    width: 100%;
    height: 100%;
    object-fit: cover;
    cursor: zoom-in;
  }

  .custom-order-photo-delete {
    position: absolute;
    top: 3px;
    right: 3px;
    width: 20px;
    height: 20px;
    padding: 0;
    border-radius: 50%;
    line-height: 18px;
    font-size: 13px;
    font-weight: 700;
  }

  .custom-order-photo-lightbox {
    position: fixed;
    inset: 0;
    z-index: 20000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 44px;
    background: rgba(0, 0, 0, .9);
  }

  .custom-order-photo-lightbox.is-open {
    display: flex;
  }

  .custom-order-photo-lightbox img {
    max-width: 92vw;
    max-height: 88vh;
    object-fit: contain;
  }

  .custom-order-photo-lightbox-close {
    position: absolute;
    top: 14px;
    right: 18px;
  }

  @media (max-width: 1600px) {
    .custom-payment-entry-grid {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }

  .custom-followup-layout {
    display: grid;
    grid-template-columns: minmax(270px, .75fr) minmax(420px, 1.15fr) minmax(520px, 1.55fr);
    gap: 10px;
    align-items: start;
  }

  .custom-collapsible-panel {
    overflow: hidden;
  }

  .custom-collapsible-toggle {
    display: flex;
    width: 100%;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 12px 14px;
    border: 0;
    background: rgba(60, 141, 188, .08);
    color: #f1f4f7;
    text-align: left;
    cursor: pointer;
  }

  .custom-collapsible-toggle:hover,
  .custom-collapsible-toggle:focus {
    outline: none;
    background: rgba(60, 141, 188, .16);
  }

  .custom-collapsible-toggle-title,
  .custom-collapsible-toggle-meta {
    display: inline-flex;
    align-items: center;
    gap: 8px;
  }

  .custom-collapsible-toggle-title {
    font-size: 13px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
  }

  .custom-collapsible-toggle-meta {
    margin-left: auto;
    color: #aeb8c2;
    font-size: 12px;
  }

  .custom-collapsible-toggle-chevron {
    transition: transform .18s ease;
  }

  .custom-collapsible-toggle[aria-expanded="true"] .custom-collapsible-toggle-chevron {
    transform: rotate(180deg);
  }

  .custom-collapsible-panel.is-expanded .custom-collapsible-toggle {
    border-bottom: 1px solid rgba(255, 255, 255, .10);
  }

  .custom-collapsible-body[hidden] {
    display: none !important;
  }

  .custom-followup-card {
    min-width: 0;
    padding: 8px;
    border: 1px solid rgba(255, 255, 255, .07);
    border-radius: 8px;
    background: rgba(17, 24, 39, .18);
  }

  .custom-followup-card-title {
    margin-bottom: 6px;
    color: #adb5bd;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
  }

  .custom-followup-status-controls {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 8px;
    align-items: end;
  }

  .custom-followup-add-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
  }

  .custom-followup-add-note {
    grid-column: 1 / -1;
  }

  .custom-followup-history-scroll {
    max-height: 142px;
    overflow: auto;
  }

  .custom-followup-history {
    margin: 0 !important;
  }

  .custom-followup-history td,
  .custom-followup-history th {
    padding-top: 4px !important;
    padding-bottom: 4px !important;
  }

  @media (max-width: 1600px) {
    .custom-followup-layout {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .custom-followup-history-card {
      grid-column: 1 / -1;
    }
  }

  @media (max-width: 900px) {
    .custom-followup-layout {
      grid-template-columns: 1fr;
    }

    .custom-followup-history-card {
      grid-column: auto;
    }
  }

  .custom-notes-timeline {
    display: grid;
    gap: 16px;
  }

  .custom-note-thread {
    display: grid;
    gap: 8px;
  }

  .custom-note-entry {
    display: grid;
    grid-template-columns: 38px minmax(0, 1fr);
    gap: 10px;
    width: calc(100% - 70px);
    border-left: 3px solid rgba(60, 141, 188, .65);
    border-radius: 8px;
    background: rgba(255, 255, 255, .03);
    padding: 10px 12px;
  }

  .custom-note-author-avatar {
    width: 34px;
    height: 34px;
    border: 2px solid rgba(60, 141, 188, .72);
    border-radius: 50%;
    object-fit: cover;
    background: #20262c;
  }

  .custom-note-author-fallback {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: #e8edf2;
    font-size: 11px;
    font-weight: 700;
  }

  .custom-note-entry-content {
    min-width: 0;
  }

  .custom-note-entry-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 6px;
    color: #adb5bd;
    font-size: 12px;
  }

  .custom-note-entry-actions {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px;
  }

  .custom-note-entry-actions form {
    display: inline;
    margin: 0;
  }

  .custom-note-entry.is-deleted {
    border-left-color: rgba(220, 53, 69, .82);
    background: rgba(220, 53, 69, .06);
  }

  .custom-note-audit-badge {
    padding: 2px 6px;
    border: 1px solid rgba(255, 193, 7, .45);
    border-radius: 10px;
    color: #ffd75e;
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
  }

  .custom-note-audit-badge.is-deleted {
    border-color: rgba(220, 53, 69, .62);
    color: #ff8e99;
  }

  .custom-note-reply-button {
    padding: 1px 7px;
    border: 0;
    background: transparent;
    color: #5bc0de;
    font-size: 12px;
  }

  .custom-note-reply-button:hover,
  .custom-note-reply-button:focus {
    outline: none;
    color: #9be5f7;
    text-decoration: underline;
  }

  .custom-note-entry-body {
    color: #f8f9fa;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    line-height: 1.45;
  }

  .custom-note-replies {
    display: grid;
    gap: 8px;
    margin-left: 64px;
  }

  .custom-note-reply-wrap {
    position: relative;
    padding-left: 34px;
  }

  .custom-note-reply-wrap::before {
    content: "";
    position: absolute;
    left: 0;
    top: -9px;
    width: 28px;
    height: 32px;
    border-left: 2px solid rgba(93, 173, 226, .52);
    border-bottom: 2px solid rgba(93, 173, 226, .52);
    border-radius: 0 0 0 5px;
  }

  .custom-note-entry.is-reply {
    width: 100%;
    border-left-color: rgba(255, 193, 7, .78);
    background: rgba(255, 193, 7, .045);
  }

  .custom-note-reply-form {
    margin: 2px 0 0 98px;
    padding: 10px;
    border: 1px solid rgba(60, 141, 188, .28);
    border-radius: 8px;
    background: rgba(17, 24, 39, .22);
  }

  .custom-note-reply-form[hidden] {
    display: none !important;
  }

  .custom-note-reply-actions,
  .custom-note-compose-actions {
    display: flex;
    justify-content: flex-end;
    gap: 7px;
    margin-top: 7px;
  }

  .custom-note-compose {
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid rgba(255, 255, 255, .10);
  }

  @media (max-width: 900px) {
    .custom-note-entry {
      width: 100%;
    }

    .custom-note-replies {
      margin-left: 24px;
    }

    .custom-note-reply-form {
      margin-left: 58px;
    }
  }

  .custom-item-spec-groups {
    display: grid;
    gap: 12px;
  }

  .custom-item-spec-group {
    border: 1px solid rgba(255, 255, 255, .08);
    border-radius: 10px;
    background: rgba(255, 255, 255, .03);
    padding: 12px;
  }

  .custom-item-spec-group[hidden] {
    display: none !important;
  }

  .custom-item-spec-group-title {
    font-size: 12px;
    font-weight: 700;
    color: #cfd6dc;
    letter-spacing: .05em;
    text-transform: uppercase;
    margin-bottom: 10px;
  }

  .custom-optical-divider {
    height: 1px;
    margin: 18px 0;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .16), transparent);
  }

  .custom-item-builder-shell {
    border: 1px solid rgba(60, 141, 188, .28);
    border-radius: 12px;
    background: rgba(60, 141, 188, .06);
    padding: 12px;
  }

  .custom-item-builder-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
  }

  .custom-item-builder-title {
    font-size: 12px;
    font-weight: 700;
    color: #cfd6dc;
    letter-spacing: .05em;
    text-transform: uppercase;
  }

  .custom-builder-picker {
    display: flex;
    justify-content: flex-start;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 12px;
  }

  .custom-builder-picker-label {
    flex: 0 0 220px;
    max-width: 220px;
  }

  .custom-builder-placeholder {
    margin-top: 8px;
    color: #8f9ba7;
    font-size: 13px;
  }

  .custom-builder-order-shell {
    border: 1px solid rgba(255, 255, 255, .1);
    border-radius: 10px;
    background: rgba(255, 255, 255, .015);
    overflow: hidden;
  }

  .custom-builder-order-shell>.table-responsive {
    overflow-y: hidden;
  }

  @media (min-width: 1500px) {
    .custom-builder-order-shell>.table-responsive {
      overflow-x: hidden;
      overflow-y: hidden;
    }
  }

  .custom-builder-order-shell[hidden] {
    display: none !important;
  }

  .custom-builder-subtitle {
    padding: 12px 14px 8px;
    color: #f4f6f8;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
  }

  .custom-builder-order-table {
    margin-bottom: 0;
  }

  .custom-builder-order-table td,
  .custom-builder-order-table th {
    outline: none !important;
    vertical-align: middle;
  }

  .custom-builder-order-table tr.item-repeat-header-row>th {
    background-color: #343a40 !important;
    font-weight: 600;
    font-size: .78rem;
    color: #f0f3f6;
    padding: .35rem .6rem !important;
    border-top: 2px solid rgba(255, 255, 255, .15) !important;
    border-bottom: 1px solid rgba(255, 255, 255, .1) !important;
    border-left: 1px solid rgba(255, 255, 255, .14) !important;
    border-right: 1px solid rgba(255, 255, 255, .14) !important;
    white-space: nowrap;
  }

  .custom-builder-order-table tbody tr.item-info-row>td,
  .custom-builder-order-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .24) !important;
    border-bottom: 1px solid rgba(255, 255, 255, .24) !important;
    background-clip: padding-box;
  }

  .custom-builder-order-table tbody tr.item-info-row>td:first-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td:first-child {
    border-left: 3px solid var(--item-accent, #8a8f98) !important;
  }

  .custom-builder-order-table tbody tr.item-info-row>td:last-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td:last-child {
    border-right: 1px solid rgba(255, 255, 255, .24) !important;
  }

  .custom-builder-order-table tbody tr.g-item-options-row>td[colspan] {
    border-left: 3px solid var(--item-accent, #17a2b8) !important;
    border-right: 1px solid rgba(255, 255, 255, .24) !important;
  }

  .custom-builder-order-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .32) !important;
    background: rgba(23, 162, 184, .045) !important;
    padding: 5px 8px 7px !important;
  }

  .custom-builder-order-table tbody tr.item-spacer-row>td {
    height: 8px !important;
    padding: 0 !important;
    border: none !important;
    background: transparent !important;
    box-shadow: none !important;
  }

  .custom-builder-order-table tr.item-type-G {
    --item-accent: #28a745;
    --item-bg: rgba(40, 167, 69, .16);
  }

  .custom-builder-order-table tr.item-type-P {
    --item-accent: #17a2b8;
    --item-bg: rgba(23, 162, 184, .14);
  }

  .custom-builder-order-table tr.item-type-S {
    --item-accent: #ebd618;
    --item-bg: rgba(235, 214, 24, .12);
  }

  .custom-builder-order-table tr.item-type-F {
    --item-accent: #fd7e14;
    --item-bg: rgba(253, 126, 20, .13);
  }

  .custom-builder-order-table tr.item-type-T,
  .custom-builder-order-table tr.item-type-M {
    --item-accent: #ffc107;
    --item-bg: rgba(255, 193, 7, .13);
  }

  .custom-builder-order-table tbody tr.item-info-row>td,
  .custom-builder-order-table tbody tr.g-item-options-row>td {
    box-shadow: none !important;
    border-top: 1px solid rgba(255, 255, 255, .18) !important;
    border-bottom: 1px solid rgba(255, 255, 255, .18) !important;
    border-left: 1px solid rgba(255, 255, 255, .18) !important;
    border-right: 0 !important;
    background: var(--item-bg, rgba(255, 255, 255, .035)) !important;
    background-clip: padding-box !important;
  }

  .custom-builder-order-table tbody tr.item-info-row>td:last-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td:last-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td[colspan] {
    border-right: 1px solid rgba(255, 255, 255, .18) !important;
  }

  .custom-builder-order-table tbody tr.item-info-row>td:first-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td:first-child,
  .custom-builder-order-table tbody tr.g-item-options-row>td[colspan] {
    border-left: 10px solid var(--item-accent, #8a8f98) !important;
  }

  .custom-builder-order-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .26) !important;
  }

  .custom-builder-type-badge {
    min-width: 28px;
    height: 28px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background-color: #6c757d;
    color: #fff;
    font-weight: 700;
    text-align: center;
  }

  .custom-builder-assigned-placeholder {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px solid rgba(255, 255, 255, .18);
    background: rgba(255, 255, 255, .04);
    color: #cdd6df;
    font-size: 11px;
    font-weight: 700;
  }

  .custom-builder-order-table .g-options-bar {
    display: flex;
    flex-wrap: nowrap;
    align-items: stretch;
    gap: 6px;
    width: 100%;
  }

  .custom-builder-order-table .g-options-bar .product-spec-label {
    display: flex;
    flex: 1 1 0 !important;
    min-width: 0 !important;
    margin: 0 !important;
    flex-direction: column;
    gap: 4px;
    padding: 6px;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 6px;
    background: rgba(255, 255, 255, .025);
    height: 100%;
  }

  .custom-builder-order-table [data-graphics-subcategories][hidden] {
    display: none !important;
  }

  .custom-builder-order-table .g-options-bar .product-spec-label select,
  .custom-builder-order-table .g-options-bar .product-spec-label input,
  .custom-builder-order-table .g-options-bar .product-spec-label textarea {
    flex: 1;
    width: 100%;
    min-width: 0;
  }

  .custom-builder-order-table .product-spec-label-title {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    color: #d7dee7;
    line-height: 1.1;
    white-space: nowrap;
  }

  .custom-builder-order-table .g-opt-note-display {
    flex: 1;
    min-height: 31px;
    padding: .25rem .5rem;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: .2rem;
    background-color: transparent;
    color: inherit;
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }

  .custom-builder-order-table .custom-builder-mini-btn {
    min-width: 44px;
  }

  .custom-builder-order-table .custom-builder-link-btn {
    padding: .2rem .5rem;
  }

  .custom-existing-items .custom-inline-item-edit-form {
    margin-bottom: 28px !important;
  }

  .custom-existing-items .custom-inline-item-edit-form:last-child {
    margin-bottom: 0 !important;
  }

  .custom-existing-item-meta-edit {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 4px;
  }

  .custom-existing-item-upsell-edit {
    margin-top: 5px;
    display: flex;
    align-items: center;
    gap: 6px;
    min-height: 20px;
  }

  .custom-category-info-trigger {
    width: 100%;
    display: inline-flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    min-height: 31px;
    text-align: left;
  }

  .custom-category-info-trigger.is-empty {
    color: #b9c3cd;
    border-style: dashed;
  }

  .custom-category-info-text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .custom-category-picker-modal .modal-content {
    background: #2b3239;
    color: #f8f9fa;
    border: 1px solid rgba(255, 255, 255, .18);
  }

  .custom-category-picker-steps {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    align-items: stretch;
  }

  .custom-category-picker-step {
    min-width: 0;
    padding: 10px;
    border: 1px solid rgba(255, 255, 255, .16);
    border-radius: 8px;
    background: rgba(255, 255, 255, .035);
  }

  .custom-category-picker-step label {
    display: flex;
    align-items: center;
    gap: 7px;
    margin-bottom: 7px;
    font-size: 12px;
    font-weight: 700;
    color: #d7dee7;
  }

  .custom-category-picker-step-number {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 20px;
    background: rgba(23, 162, 184, .25);
    border: 1px solid rgba(23, 162, 184, .65);
    color: #e7fbff;
    font-size: 11px;
    font-weight: 800;
  }

  .custom-category-picker-preview {
    margin-top: 12px;
    padding: 9px 10px;
    border-radius: 8px;
    border: 1px solid rgba(23, 162, 184, .28);
    background: rgba(23, 162, 184, .08);
    color: #d7eef5;
    font-size: 12px;
    line-height: 1.35;
  }

  .custom-item-modal {
    --custom-item-accent: #17a2b8;
    --custom-item-accent-rgb: 23, 162, 184;
  }

  .custom-item-modal.item-type-G {
    --custom-item-accent: #28a745;
    --custom-item-accent-rgb: 40, 167, 69;
  }

  .custom-item-modal.item-type-P {
    --custom-item-accent: #17a2b8;
    --custom-item-accent-rgb: 23, 162, 184;
  }

  .custom-item-modal.item-type-S {
    --custom-item-accent: #ebd618;
    --custom-item-accent-rgb: 235, 214, 24;
  }

  .custom-item-modal.item-type-F {
    --custom-item-accent: #fd7e14;
    --custom-item-accent-rgb: 253, 126, 20;
  }

  .custom-item-modal.item-type-T,
  .custom-item-modal.item-type-M {
    --custom-item-accent: #ffc107;
    --custom-item-accent-rgb: 255, 193, 7;
  }

  .custom-item-modal .modal-dialog {
    max-width: 920px;
  }

  .custom-item-modal .modal-content {
    overflow: hidden;
    border: 1px solid rgba(var(--custom-item-accent-rgb), .42);
    border-radius: 10px;
    background: #30373e;
    color: #f4f7fa;
    box-shadow: 0 18px 52px rgba(0, 0, 0, .58);
  }

  .custom-item-modal .modal-header {
    align-items: flex-start;
    border-bottom: 1px solid rgba(255, 255, 255, .12);
    background:
      linear-gradient(90deg, rgba(var(--custom-item-accent-rgb), .17), rgba(48, 55, 62, 0) 68%),
      #2f363d;
    padding: 14px 16px;
  }

  .custom-item-modal .modal-title {
    display: flex;
    align-items: center;
    gap: 9px;
    margin: 0;
    color: #fff;
    font-size: 16px;
    font-weight: 800;
    line-height: 1.25;
  }

  .custom-item-modal-icon {
    width: 25px;
    height: 25px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 25px;
    border: 1px solid rgba(var(--custom-item-accent-rgb), .62);
    border-radius: 7px;
    background: rgba(var(--custom-item-accent-rgb), .16);
    color: var(--custom-item-accent);
    font-size: 12px;
  }

  .custom-item-modal .modal-subtitle {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: 5px;
    color: #b8c3ce;
    font-size: 12px;
    font-weight: 600;
  }

  .custom-item-type-chip {
    display: inline-flex;
    align-items: center;
    min-height: 20px;
    padding: 2px 7px;
    border: 1px solid rgba(var(--custom-item-accent-rgb), .56);
    border-radius: 999px;
    background: rgba(var(--custom-item-accent-rgb), .15);
    color: #f8fbfd;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: .04em;
  }

  .custom-item-modal .modal-body {
    max-height: calc(100vh - 180px);
    overflow: auto;
    padding: 16px;
    background:
      linear-gradient(180deg, rgba(255, 255, 255, .025), rgba(0, 0, 0, .06)),
      #30373e;
  }

  .custom-item-modal .modal-footer {
    border-top: 1px solid rgba(255, 255, 255, .12);
    background: #2f363d;
    padding: 10px 14px;
  }

  .custom-item-summary {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 14px;
  }

  .custom-item-summary-card {
    position: relative;
    min-width: 0;
    overflow: hidden;
    padding: 9px 11px;
    border: 1px solid rgba(255, 255, 255, .12);
    border-radius: 8px;
    background: rgba(255, 255, 255, .045);
  }

  .custom-item-summary-card::before {
    content: "";
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: 3px;
    background: var(--summary-accent, var(--custom-item-accent));
  }

  .custom-item-summary-card:nth-child(1) {
    --summary-accent: var(--custom-item-accent);
    background: rgba(var(--custom-item-accent-rgb), .10);
  }

  .custom-item-summary-card:nth-child(2) {
    --summary-accent: #17a2b8;
    background: rgba(23, 162, 184, .08);
  }

  .custom-item-summary-card:nth-child(3) {
    --summary-accent: #ffc107;
    background: rgba(255, 193, 7, .08);
  }

  .custom-item-summary-card:nth-child(4) {
    --summary-accent: #6ea8fe;
    background: rgba(110, 168, 254, .08);
  }

  .custom-item-summary-card-label {
    margin-bottom: 3px;
    color: #aeb8c2;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .06em;
    text-transform: uppercase;
  }

  .custom-item-summary-card-value {
    min-width: 0;
    color: #fff;
    font-size: 14px;
    font-weight: 800;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .custom-item-sections {
    display: grid;
    grid-template-columns: minmax(0, 1.28fr) minmax(240px, .72fr);
    gap: 12px;
    align-items: stretch;
  }

  .custom-item-section {
    position: relative;
    min-width: 0;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, .13);
    border-radius: 8px;
    background: rgba(255, 255, 255, .048);
  }

  .custom-item-section::before {
    content: "";
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: 3px;
    background: var(--custom-section-accent, var(--custom-item-accent));
  }

  .custom-item-section:nth-child(1) {
    --custom-section-accent: var(--custom-item-accent);
  }

  .custom-item-section:nth-child(2) {
    --custom-section-accent: #f0ad00;
  }

  .custom-item-section-title {
    display: flex;
    align-items: center;
    gap: 7px;
    margin: 0;
    padding: 10px 12px 9px 15px;
    border-bottom: 1px solid rgba(255, 255, 255, .10);
    color: #f8fafc;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: .025em;
  }

  .custom-item-section-title i {
    color: var(--custom-section-accent, var(--custom-item-accent));
  }

  .custom-item-detail-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
    padding: 12px;
  }

  .custom-item-detail-row {
    min-width: 0;
    min-height: 54px;
    padding: 8px 9px;
    border: 1px solid rgba(255, 255, 255, .09);
    border-radius: 7px;
    background: rgba(0, 0, 0, .10);
  }

  .custom-item-detail-row.is-full {
    grid-column: 1 / -1;
  }

  .custom-item-detail-label {
    margin-bottom: 3px;
    color: #aeb8c2;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .045em;
    text-transform: uppercase;
  }

  .custom-item-detail-value {
    color: #f7f9fb;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.35;
    overflow-wrap: anywhere;
  }

  .custom-item-meta-list {
    display: grid;
    gap: 8px;
    padding: 12px;
  }

  .custom-item-meta-pill {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    min-width: 0;
    padding: 8px 9px;
    border: 1px solid rgba(240, 173, 0, .28);
    border-radius: 7px;
    background: rgba(240, 173, 0, .08);
  }

  .custom-item-meta-pill strong {
    color: #f4d27a;
    font-size: 10px;
    letter-spacing: .045em;
    text-transform: uppercase;
  }

  .custom-item-meta-pill span {
    min-width: 0;
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    overflow-wrap: anywhere;
  }

  .custom-item-note-box {
    margin: 12px;
    padding: 10px 11px;
    border: 1px solid rgba(23, 162, 184, .24);
    border-radius: 8px;
    background: rgba(23, 162, 184, .07);
    color: #e9f3f7;
    font-size: 12px;
    line-height: 1.45;
    overflow-wrap: anywhere;
  }

  .custom-item-note-box + .custom-item-note-box {
    margin-top: -4px;
  }

  .custom-item-note-box strong {
    color: #8fd7e6;
  }

  @media (max-width: 900px) {
    .custom-category-picker-steps {
      grid-template-columns: 1fr;
    }

    .custom-item-modal .modal-dialog {
      max-width: calc(100vw - 20px);
    }

    .custom-item-summary {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .custom-item-sections {
      grid-template-columns: 1fr;
    }

    .custom-builder-order-table .g-options-bar {
      flex-wrap: wrap;
    }

    .custom-builder-order-table .g-options-bar .product-spec-label {
      flex-basis: calc(50% - 6px) !important;
    }
  }

  @media (max-width: 575.98px) {
    .custom-item-summary,
    .custom-item-detail-grid {
      grid-template-columns: 1fr;
    }
  }
  .custom-item-assignment-cell {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-width: 52px;
  }

  .custom-order-item-assignee-avatar,
  .custom-order-item-assignee-fallback {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px solid rgba(23, 162, 184, .72);
    background: rgba(23, 162, 184, .22);
    color: #e7fbff;
    font-size: 11px;
    font-weight: 700;
  }

  .custom-order-item-assignee-avatar {
    object-fit: cover;
    background: rgba(255, 255, 255, .08);
  }

</style>

<div class="container-fluid" lang="<?= $customOrdersLocale ?>" data-custom-orders-app>
  <?php if ($flash): ?>
    <div class="alert alert-<?= h($flash['type']) ?>"><?= h(co_message((string) $flash['message'])) ?></div>
  <?php endif; ?>
  <?php if ($moduleLoadError !== null): ?>
    <div class="alert alert-danger">
      <?= co_e('Custom Orders module could not load database data.') ?><br>
      <strong><?= co_e('Database error:') ?></strong> <?= h($moduleLoadError) ?><br>
      <?= co_e('Please run the latest custom orders SQL migration on this environment.') ?>
    </div>
  <?php endif; ?>

  <div class="custom-orders-page-header d-flex align-items-center justify-content-between flex-wrap mb-3">
    <div class="custom-orders-header-title d-flex align-items-center">
      <h3 class="mb-0 mr-3"><?= co_e('Custom Orders') ?></h3>
      <div class="btn-group btn-group-sm" role="group" aria-label="<?= co_e('Language') ?>">
        <a href="<?= h(customOrderBuildUrl($selectedOrderId > 0 ? $selectedOrderId : null, ['help_lang' => 'sk'])) ?>"
          class="btn <?= $customOrdersLocale === 'sk' ? 'btn-info' : 'btn-outline-light' ?>" lang="sk" hreflang="sk" aria-label="Slovenčina" title="Slovenčina" aria-current="<?= $customOrdersLocale === 'sk' ? 'true' : 'false' ?>">
          <span class="custom-help-lang-btn"><?= customOrderFlagIcon('sk', 'Slovensko') ?><span>SK</span></span>
        </a>
        <a href="<?= h(customOrderBuildUrl($selectedOrderId > 0 ? $selectedOrderId : null, ['help_lang' => 'en'])) ?>"
          class="btn <?= $customOrdersLocale === 'en' ? 'btn-info' : 'btn-outline-light' ?>" lang="en" hreflang="en" aria-label="English" title="English" aria-current="<?= $customOrdersLocale === 'en' ? 'true' : 'false' ?>">
          <span class="custom-help-lang-btn"><?= customOrderFlagIcon('gb', 'United Kingdom') ?><span>EN</span></span>
        </a>
      </div>
    </div>
    <form method="get" class="custom-orders-header-search mb-0">
      <input type="hidden" name="page" value="custom_orders">
      <?php if ($customOrderHelpOverride !== ''): ?><input type="hidden" name="help_lang" value="<?= h($customOrderHelpOverride) ?>"><?php endif; ?>
      <input type="hidden" name="tab" value="all">
      <div class="input-group input-group-sm">
        <input type="text" name="q" class="form-control" value="<?= h($query) ?>" placeholder="<?= co_e('Lead no., order no., email, name, company, company ID, phone, nick') ?>" aria-label="<?= co_e('Search custom orders') ?>">
        <div class="input-group-append">
          <button class="btn btn-outline-info" type="submit"><i class="fas fa-search"></i></button>
        </div>
      </div>
    </form>

    <?php if ($customOrdersCanManage): ?>
      <div class="custom-order-header-actions">
        <form method="post" action="scripts/custom_orders/import_email_lead.php" enctype="multipart/form-data" class="mb-0 custom-order-email-import-form">
          <label class="btn btn-info mb-0">
            <i class="fas fa-envelope-open-text mr-1"></i><?= co_e('Import Email Lead') ?>
            <input type="file" name="email_file" accept=".eml,message/rfc822,text/plain" class="custom-order-email-import-input" onchange="if (this.files && this.files.length) this.form.submit();">
          </label>
        </form>
        <form method="post" action="scripts/custom_orders/create_order.php" class="mb-0" data-new-custom-lead-form>
          <button type="submit" class="btn btn-success" data-new-custom-lead-button><?= co_e('New Custom Lead') ?></button>
        </form>
      </div>
    <?php else: ?>
      <span class="badge badge-secondary"><i class="fas fa-user-check mr-1"></i><?= co_e('Limited access') ?></span>
    <?php endif; ?>
  </div>
  <?php if ($customOrdersCanManage): ?>
  <div class="modal fade" id="custom-order-seeds-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content bg-dark">
        <div class="modal-header">
          <h5 class="modal-title"><?= co_e('Custom Order Number Seeds') ?></h5>
          <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
        </div>
        <form method="post" action="scripts/custom_orders/update_sequences.php">
          <div class="modal-body">
            <input type="hidden" name="custom_order_id" value="0">
            <div class="form-group"><label><?= co_e('SO next seed') ?><?= customOrderHelp('seq_so') ?></label><input type="number" name="seq_so" class="form-control" value="<?= (int) $sequences['SO'] ?>"></div>
            <div class="form-group"><label><?= co_e('GO next seed') ?><?= customOrderHelp('seq_go') ?></label><input type="number" name="seq_go" class="form-control" value="<?= (int) $sequences['GO'] ?>"></div>
            <div class="form-group mb-0"><label><?= co_e('SC next seed') ?><?= customOrderHelp('seq_sc') ?></label><input type="number" name="seq_sc" class="form-control" value="<?= (int) $sequences['SC'] ?>"></div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal"><?= co_e('Cancel') ?></button>
            <button type="submit" class="btn btn-primary"><?= co_e('Save Seeds') ?></button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <div class="modal fade" id="custom-order-number-modal" tabindex="-1" role="dialog" aria-labelledby="custom-order-number-modal-title" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content bg-dark text-light">
        <div class="modal-header">
          <h5 class="modal-title" id="custom-order-number-modal-title"><?= co_e('Assign Official Order Number') ?></h5>
          <button type="button" class="close text-white custom-official-number-modal-close" data-dismiss="modal" aria-label="<?= co_e('Close') ?>"><span aria-hidden="true">&times;</span></button>
        </div>
        <form method="post" action="scripts/custom_orders/assign_official_number.php" id="custom-order-number-form" novalidate>
          <div class="modal-body">
            <input type="hidden" name="custom_order_id" value="0">
            <div class="custom-official-number-choice">
              <div class="form-group mb-0">
                <label for="custom-official-prefix"><?= co_e('Number branch') ?></label>
                <select id="custom-official-prefix" name="official_prefix" class="form-control" required>
                  <option value="SO" selected>SO</option>
                  <option value="GO">GO</option>
                  <option value="SC">SC</option>
                </select>
              </div>
              <div class="form-group mb-0">
                <label for="custom-official-sequence-value"><?= co_e('Number') ?></label>
                <input id="custom-official-sequence-value" type="text" name="official_sequence_value" class="form-control" maxlength="32" placeholder="<?= co_e('21603 or SO20930-3') ?>" autocapitalize="characters" spellcheck="false" required>
              </div>
            </div>
            <div class="form-group mt-3 mb-0" data-official-number-complexity hidden>
              <label for="custom-official-complexity"><?= co_e('Complexity') ?></label>
              <select id="custom-official-complexity" name="number_complexity_level" class="form-control" disabled>
                <option value="" selected disabled><?= co_e('— Select complexity —') ?></option>
                <?php foreach ($customOrderComplexityOptions as $level => $label): ?>
                  <option value="<?= (int) $level ?>"><?= co_e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="custom-official-number-preview small mt-2" data-official-number-preview aria-live="polite"></div>
            <div class="alert alert-danger mt-2 mb-0" data-official-number-warning role="alert" hidden></div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary custom-official-number-modal-close" data-dismiss="modal"><?= co_e('Cancel') ?></button>
            <button type="submit" class="btn btn-warning" data-official-number-confirm disabled><?= co_e('Assign Number') ?></button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($customOrdersCanUpdateStatus): ?>
    <div class="modal" id="custom-order-complexity-modal" tabindex="-1" role="dialog" aria-labelledby="custom-order-complexity-title" aria-hidden="true">
      <div class="modal-dialog" role="document">
        <form class="modal-content bg-dark text-light">
          <div class="modal-header">
            <h5 class="modal-title" id="custom-order-complexity-title"><?= co_e('Select Complexity') ?></h5>
            <button type="button" class="close text-white" data-close-complexity-modal aria-label="<?= co_e('Close') ?>"><span aria-hidden="true">&times;</span></button>
          </div>
          <div class="modal-body">
            <label for="custom-number-complexity"><?= co_e('Complexity') ?></label>
            <select id="custom-number-complexity" class="form-control" required>
              <option value="" selected disabled><?= co_e('— Select complexity —') ?></option>
              <?php foreach ($customOrderComplexityOptions as $level => $label): ?>
                <option value="<?= (int) $level ?>"><?= co_e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-complexity-modal><?= co_e('Cancel') ?></button>
            <button type="submit" class="btn btn-warning"><?= co_e('Continue') ?></button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>

  <div class="custom-status-tabs">
    <div class="custom-status-tab-set">
      <?php foreach ($customOrderTabSets[0] as $tabKey): ?>
        <?php $tabMeta = $customOrderTabs[$tabKey] ?? ['label' => $tabKey]; ?>
        <?php $tabLabel = (string) ($tabMeta['label'] ?? $tabKey); ?>
        <?php $tabColor = (string) ($tabMeta['color'] ?? '#6c757d'); ?>
        <?php $tabCount = (int) ($tabCounts[$tabKey] ?? 0); ?>
        <a href="<?= h(customOrderBuildUrl(null, ['tab' => $tabKey === 'all' ? null : $tabKey, 'draft_status' => null, 'q' => null, 'custom_order_id' => null, 'edit_item_id' => null], false)) ?>"
          class="custom-status-tab <?= $draftStatusFilter === '' && $tabFilter === $tabKey ? 'active' : '' ?> <?= $tabCount === 0 ? 'is-empty' : 'has-orders' ?>"
          style="--status-color:<?= h($tabColor) ?>;--status-text-color:#fff">
          <span><?= co_e($tabLabel) ?></span><span class="custom-status-tab-count"><?= $tabCount ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <span class="custom-status-tabs-divider" aria-hidden="true"></span>
    <div class="custom-status-tab-set">
      <span class="custom-draft-tab-prefix"><?= co_e('Draft status') ?><?= customOrderHelp('draft_queues') ?></span>
      <?php foreach ($customOrderTabSets[1] as $tabKey): ?>
        <?php $tabMeta = $customOrderTabs[$tabKey] ?? ['label' => $tabKey]; ?>
        <?php $tabLabel = (string) ($tabMeta['label'] ?? $tabKey); ?>
        <?php $tabColor = (string) ($tabMeta['color'] ?? '#17a2b8'); ?>
        <?php $tabCount = (int) ($tabCounts[$tabKey] ?? 0); ?>
        <?php $tabStatuses = !empty($tabMeta['statuses']) && is_array($tabMeta['statuses']) ? $tabMeta['statuses'] : [($tabMeta['status'] ?? '')]; ?>
        <?php $tabStatusTitle = co_t('Overall status: {statuses}', ['statuses' => implode(', ', array_map(static fn(string $status): string => $statuses[$status] ?? $status, $tabStatuses))]); ?>
        <a href="<?= h(customOrderBuildUrl(null, ['tab' => $tabKey, 'draft_status' => null, 'q' => null, 'custom_order_id' => null, 'edit_item_id' => null], false)) ?>"
          class="custom-status-tab custom-draft-status-tab <?= $draftStatusFilter === '' && $tabFilter === $tabKey ? 'active' : '' ?> <?= $tabCount === 0 ? 'is-empty' : 'has-orders' ?>"
          style="--draft-color:<?= h($tabColor) ?>;--status-color:<?= h($tabColor) ?>;--status-text-color:#fff"
          title="<?= h($tabStatusTitle) ?>">
          <span><?= co_e($tabLabel) ?></span><span class="custom-status-tab-count"><?= $tabCount ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <span class="custom-status-tabs-divider" aria-hidden="true"></span>
    <div class="custom-status-tab-set">
      <?php foreach ($customOrderTabSets[2] as $tabKey): ?>
        <?php $tabMeta = $customOrderTabs[$tabKey] ?? ['label' => $tabKey]; ?>
        <?php $tabLabel = (string) ($tabMeta['label'] ?? $tabKey); ?>
        <?php $tabColor = (string) ($tabMeta['color'] ?? '#6c757d'); ?>
        <?php $tabCount = (int) ($tabCounts[$tabKey] ?? 0); ?>
        <a href="<?= h(customOrderBuildUrl(null, ['tab' => $tabKey, 'draft_status' => null, 'q' => null, 'custom_order_id' => null, 'edit_item_id' => null], false)) ?>"
          class="custom-status-tab <?= $draftStatusFilter === '' && $tabFilter === $tabKey ? 'active' : '' ?> <?= $tabCount === 0 ? 'is-empty' : 'has-orders' ?>"
          style="--status-color:<?= h($tabColor) ?>;--status-text-color:#fff">
          <span><?= co_e($tabLabel) ?></span><span class="custom-status-tab-count"><?= $tabCount ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="custom-orders-filter-toolbar">
    <div class="custom-active-pills">
      <?php if ($customOrdersHasActiveFilters): ?>
        <span class="text-muted small mr-1" style="white-space:nowrap;"><?= co_e('Filters:') ?></span>
        <?php foreach ($customOrderActiveFilterBadges as $activeFilter): ?>
          <span class="custom-active-filter-pill" title="<?= h((string) $activeFilter['display']) ?>">
            <span class="pill-label"><?= co_e((string) $activeFilter['label']) ?>:</span>
            <span class="pill-value"><?= h((string) $activeFilter['display']) ?></span>
          </span>
        <?php endforeach; ?>
      <?php else: ?>
        <span class="text-muted small"><?= co_e('No filters active') ?></span>
      <?php endif; ?>
    </div>
    <div class="custom-orders-filter-actions">
      <?php if ($customOrdersCanManage): ?>
        <button type="button" class="btn btn-outline-light btn-sm" data-toggle="modal" data-target="#custom-order-seeds-modal">
          <i class="fas fa-sort-numeric-up mr-1"></i><?= co_e('Order Seeds') ?>
        </button>
      <?php endif; ?>
      <button class="btn btn-sm btn-outline-secondary" type="button" data-toggle="collapse"
        data-target="#customOrdersFilterCollapse" aria-expanded="<?= $customOrdersFilterCollapseShow === 'show' ? 'true' : 'false' ?>">
        <i class="fas fa-filter mr-1"></i><?= co_e('+ Filters') ?>
      </button>
    </div>
  </div>

  <div class="collapse <?= $customOrdersFilterCollapseShow ?>" id="customOrdersFilterCollapse">
    <script>
      (function () {
        var panel = document.getElementById('customOrdersFilterCollapse');
        var toggle = document.querySelector('[data-target="#customOrdersFilterCollapse"]');
        var storageKey = 'custom-orders-filter-expanded:<?= (int) $customOrdersCurrentUserId ?>';
        if (!panel || !toggle) return;

        try {
          var storedState = window.localStorage.getItem(storageKey);
          if (storedState === '1' || storedState === '0') {
            var expanded = storedState === '1';
            panel.classList.toggle('show', expanded);
            toggle.classList.toggle('collapsed', !expanded);
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          }
        } catch (storageError) {
        }

        toggle.addEventListener('click', function () {
          // Store the intended state immediately. Waiting for Bootstrap's animated
          // hidden/shown event can lose the preference when a tab is opened next.
          try {
            window.localStorage.setItem(storageKey, panel.classList.contains('show') ? '0' : '1');
          } catch (storageError) {
          }
        }, true);
      })();
    </script>
    <form method="get" id="customOrdersFilterForm" class="mb-0">
      <input type="hidden" name="page" value="custom_orders">
      <?php if ($tabFilter !== 'all'): ?><input type="hidden" name="tab" value="<?= h($tabFilter) ?>"><?php endif; ?>
      <?php if ($draftStatusFilter !== ''): ?><input type="hidden" name="draft_status" value="<?= h($draftStatusFilter) ?>"><?php endif; ?>
      <?php if ($customOrderHelpOverride !== ''): ?><input type="hidden" name="help_lang" value="<?= h($customOrderHelpOverride) ?>"><?php endif; ?>
      <div class="filter-panel">
        <div class="filter-grid">
          <div class="form-group mb-1 <?= customOrderFilterActive($difficultyFilter) ?>">
            <label class="small mb-1"><?= co_e('Difficulty') ?></label>
            <select class="form-control form-control-sm" name="difficulty">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($customOrderComplexityOptions as $level => $label): ?>
                <option value="<?= (int) $level ?>" <?= $difficultyFilter === (int) $level ? 'selected' : '' ?>><?= co_e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($ownerFilter) ?>">
            <label class="small mb-1"><?= co_e('Owner') ?></label>
            <select class="form-control form-control-sm" name="owner">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($customOrderOwnerOptions as $ownerId => $ownerName): ?>
                <option value="<?= (int) $ownerId ?>" <?= $ownerFilter === (int) $ownerId ? 'selected' : '' ?>><?= h($ownerName) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($countryFilter) ?>">
            <label class="small mb-1"><?= co_e('Country') ?></label>
            <div class="custom-country-select-wrap no-flag">
              <span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span>
              <select name="country" data-country-select data-country-placeholder="<?= co_e('-- All --') ?>" class="form-control form-control-sm custom-country-select">
                <option value="<?= h($countryFilter) ?>" selected><?= h($countryFilter !== '' ? $countryFilter : co_t('-- All --')) ?></option>
              </select>
            </div>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($sourceFilter) ?>">
            <label class="small mb-1"><?= co_e('Source') ?></label>
            <select class="form-control form-control-sm" name="source">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($customOrderSourceChannels as $sourceChannel): ?>
                <option value="<?= h($sourceChannel) ?>" <?= $sourceFilter === $sourceChannel ? 'selected' : '' ?>><?= co_e($sourceChannel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($paymentFilter) ?>">
            <label class="small mb-1"><?= co_e('Payment') ?></label>
            <select class="form-control form-control-sm" name="payment">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($customOrderPaymentMethods as $paymentMethod): ?>
                <option value="<?= h($paymentMethod) ?>" <?= $paymentFilter === $paymentMethod ? 'selected' : '' ?>><?= co_e($paymentMethod) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($shippingFilter) ?>">
            <label class="small mb-1"><?= co_e('Shipping') ?></label>
            <select class="form-control form-control-sm" name="shipping">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($customOrderShippingMethods as $shippingMethod): ?>
                <option value="<?= h($shippingMethod) ?>" <?= $shippingFilter === $shippingMethod ? 'selected' : '' ?>><?= co_e($shippingMethod) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($itemTypeFilter) ?>">
            <label class="small mb-1"><?= co_e('Product Type') ?></label>
            <select class="form-control form-control-sm" name="item_type">
              <option value=""><?= co_e('-- All --') ?></option>
              <?php foreach ($allowedTypes as $code => $label): ?>
                <option value="<?= h($code) ?>" <?= $itemTypeFilter === $code ? 'selected' : '' ?>><?= co_e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-1 filter-search <?= customOrderFilterActive($query) ?>">
            <label class="small mb-1"><?= co_e('Search') ?><?= customOrderHelp('search') ?></label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= h($query) ?>" placeholder="<?= co_e('Lead no., order no., email, name, company, company ID, phone, nick') ?>">
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($dateFromFilter) ?>">
            <label class="small mb-1"><?= co_e('Updated From') ?></label>
            <input type="date" class="form-control form-control-sm" name="date_from" value="<?= h($dateFromFilter) ?>">
          </div>
          <div class="form-group mb-1 <?= customOrderFilterActive($dateToFilter) ?>">
            <label class="small mb-1"><?= co_e('Updated To') ?></label>
            <input type="date" class="form-control form-control-sm" name="date_to" value="<?= h($dateToFilter) ?>">
          </div>
        </div>
        <?php
        $customOrdersFilterResetUrl = customOrderBuildUrl(null, [
          'difficulty' => null,
          'owner' => null,
          'country' => null,
          'source' => null,
          'payment' => null,
          'shipping' => null,
          'item_type' => null,
          'q' => null,
          'date_from' => null,
          'date_to' => null,
          'custom_order_id' => null,
          'edit_item_id' => null,
        ], false);
        ?>
        <div class="custom-orders-filter-submit-row">
          <a class="btn btn-secondary btn-sm" href="<?= h($customOrdersFilterResetUrl) ?>"><i class="fas fa-times mr-1"></i><?= co_e('Reset filters') ?></a>
          <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter mr-1"></i><?= co_e('Apply filters') ?></button>
        </div>
      </div>
    </form>
  </div>

  <div class="custom-orders-grid">
    <div class="custom-orders-panel">
      <div class="panel-body">
        <form method="get" class="mb-3">
          <input type="hidden" name="page" value="custom_orders">
          <?php if ($tabFilter !== 'all'): ?><input type="hidden" name="tab" value="<?= h($tabFilter) ?>"><?php endif; ?>
          <?php if ($draftStatusFilter !== ''): ?><input type="hidden" name="draft_status" value="<?= h($draftStatusFilter) ?>"><?php endif; ?>
          <?php if ($customOrderHelpOverride !== ''): ?><input type="hidden" name="help_lang" value="<?= h($customOrderHelpOverride) ?>"><?php endif; ?>
          <div class="form-group">
            <label><?= co_e('Search') ?><?= customOrderHelp('search') ?></label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= h($query) ?>"
              placeholder="<?= co_e('Lead no., order no., email, name, company, company ID, phone, nick') ?>">
          </div>
          <button type="submit" class="btn btn-primary btn-sm"><?= co_e('Filter') ?></button>
        </form>

        <div class="custom-order-section-title"><?= co_e('Order Seeds') ?></div>
        <form method="post" action="scripts/custom_orders/update_sequences.php" class="mb-3">
          <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrderId ?>">
          <div class="custom-form-grid-4">
            <div><label><?= co_e('SO next seed') ?><?= customOrderHelp('seq_so') ?></label><input type="number" name="seq_so"
                class="form-control form-control-sm" value="<?= (int) $sequences['SO'] ?>"></div>
            <div><label><?= co_e('GO next seed') ?><?= customOrderHelp('seq_go') ?></label><input type="number" name="seq_go"
                class="form-control form-control-sm" value="<?= (int) $sequences['GO'] ?>"></div>
            <div><label><?= co_e('SC next seed') ?><?= customOrderHelp('seq_sc') ?></label><input type="number" name="seq_sc"
                class="form-control form-control-sm" value="<?= (int) $sequences['SC'] ?>"></div>
            <div class="d-flex align-items-end"><button type="submit" class="btn btn-outline-light btn-sm w-100"><?= co_e('Save Seeds') ?></button></div>
          </div>
        </form>

        <?php if ($selectedOrder): ?>
          <a href="<?= h(customOrderBuildUrl(null, ['custom_order_id' => null, 'edit_item_id' => null], false)) ?>"
            class="btn btn-outline-light btn-sm btn-block mb-3"><?= co_e('Back To Orders List') ?></a>
          <div class="custom-order-section-title"><?= co_e('Customer Context') ?></div>
          <div class="custom-field-cluster mb-3">
            <div class="custom-summary-list">
              <div class="custom-summary-row"><strong><?= co_e('Customer') ?></strong><span><?= h(customOrderCustomerDisplay($selectedOrder)) ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Handle') ?></strong><span><?= h($selectedOrder['social_handle'] ?: '-') ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Email') ?></strong><span><?= h(customOrdersContactValue($selectedOrder, 'email') ?: '-') ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Phone') ?></strong><span><?= h(customOrdersContactValue($selectedOrder, 'phone') ?: '-') ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Country') ?></strong><span><?= h($selectedOrder['shipping_country'] ?: $selectedOrder['customer_country'] ?: $selectedOrder['billing_country'] ?: '-') ?></span></div>
            </div>
          </div>

          <div class="custom-order-section-title"><?= co_e('Lead Actions') ?></div>
          <div class="custom-field-cluster mb-3">
            <div class="custom-summary-list mb-3">
              <div class="custom-summary-row"><strong><?= co_e('Internal') ?></strong><span><?= h($selectedOrder['internal_code']) ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Official') ?></strong><span><?= h($selectedOrder['official_order_number'] ?: co_t('Not assigned')) ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Owner') ?></strong><span><?= h($selectedOrder['owner_name'] ?: co_t('Unassigned')) ?></span></div>
            </div>
            <form method="post" action="scripts/custom_orders/assign_owner.php" class="mb-2">
              <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
              <div class="input-group input-group-sm">
                <select name="owner_employee_id" class="form-control<?= customOrderInvalid($invalidFields, 'owner') ?>">
                  <?php foreach ($assignableEmployees as $employee): ?>
                    <?php $employeeName = trim(((string) ($employee['firstname'] ?? '')) . ' ' . ((string) ($employee['lastname'] ?? ''))); ?>
                    <option value="<?= (int) $employee['id'] ?>" <?= (int) ($selectedOrder['owner_employee_id'] ?? 0) === (int) $employee['id'] ? 'selected' : '' ?>><?= h($employeeName) ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="input-group-append"><button type="submit" class="btn btn-info"><?= co_e('Assign') ?></button></div>
              </div>
            </form>
            <?php if (trim((string) ($selectedOrder['official_order_number'] ?? '')) === '' && (int) ($selectedOrder['production_order_id'] ?? 0) <= 0): ?>
              <button type="button" class="btn btn-warning btn-sm btn-block mb-2 custom-assign-official-number-btn" data-custom-order-id="<?= (int) $selectedOrder['id'] ?>" data-complexity-level="<?= customOrdersComplexityLevel($selectedOrder['complexity_level'] ?? null) ?>">
                <?= co_e('Official No.') ?>
              </button>
            <?php endif; ?>
            <form method="post" action="scripts/custom_orders/export_order.php" class="mb-2 custom-export-production-form" data-export-missing-fields="<?= h($customOrderExportMissingFieldsJson) ?>" data-export-order-number="<?= h((string) ($selectedOrder['official_order_number'] ?: $selectedOrder['internal_code'])) ?>" data-export-total="<?= h(number_format((float) ($selectedOrder['summary']['gross_total'] ?? 0), 2, '.', '')) ?>" data-export-currency="<?= h((string) ($selectedOrder['currency'] ?: 'EUR')) ?>">
              <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
              <button type="submit" class="btn btn-primary btn-sm btn-block" <?= (int) ($selectedOrder['production_order_id'] ?? 0) > 0 ? 'disabled' : '' ?>><?= co_e('Export To Production') ?></button>
            </form>
            <?php if ((int) ($selectedOrder['production_order_id'] ?? 0) > 0): ?>
              <a class="btn btn-outline-success btn-sm btn-block" href="index.php?page=orders&q=<?= urlencode((string) $selectedOrder['official_order_number']) ?>"><?= co_e('Open Production Order') ?></a>
            <?php endif; ?>
          </div>
          <div class="custom-order-section-title"><?= co_e('Related Orders') ?></div>
          <div style="max-height: 46vh; overflow:auto;">
            <?php foreach ($relatedOrders as $row): ?>
              <?php $isActive = (int) $row['id'] === $selectedOrderId; ?>
              <a class="custom-order-list-row <?= $isActive ? 'active' : '' ?>"
                href="<?= h(customOrderBuildUrl((int) $row['id'], ['edit_item_id' => null])) ?>">
                <div class="d-flex justify-content-between">
                  <strong><?= h($row['official_order_number'] ?: $row['internal_code']) ?></strong>
                  <span
                    class="badge badge-<?= $row['status'] === 'EXPORTED' ? 'success' : ($row['status'] === 'DEAD' ? 'danger' : 'warning') ?>"><?= h(selectedText($statuses, (string) $row['status'])) ?></span>
                </div>
                <div><?= h(customOrderCustomerDisplay($row)) ?></div>
                <div class="custom-order-meta">
                  <?= co_e('Owner') ?> <?= h($row['owner_name'] ?: '-') ?> <?= co_e('| Updated') ?> <?= h(date('d.m.Y H:i', strtotime((string) $row['updated_at']))) ?>
                </div>
                <div class="custom-order-meta">
                  <?= co_e('Items') ?> <?= (int) $row['item_count'] ?> <?= co_e('| Total') ?>
                  <?= number_format((float) (($row['item_total'] ?? 0) + ($row['shipping_price'] ?? 0) + ($row['customs_ddp_amount'] ?? 0)), 2) ?>
                  <?= h($row['currency'] ?: '') ?>
                </div>
              </a>
            <?php endforeach; ?>
            <?php if (!$relatedOrders): ?>
              <div class="text-muted"><?= co_e('No related orders found for this customer yet.') ?></div>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="custom-order-section-title"><?= co_e('Workspace Mode') ?></div>
          <div class="custom-field-cluster">
            <div class="text-muted small mb-2"><?= co_e('List view is now the default landing mode for browsing all leads.') ?></div>
            <div class="custom-summary-list">
              <div class="custom-summary-row"><strong><?= co_e('Filtered rows') ?></strong><span><?= count($listRows) ?></span></div>
              <?php
              $activeCustomOrderScope = co_t((string) ($customOrderTabs[$tabFilter]['label'] ?? 'All'));
              if ($draftStatusFilter !== '') {
                $activeCustomOrderScope = co_t('Draft items: {status}', ['status' => co_t((string) ($draftStatusDefinitions[$draftStatusFilter]['label'] ?? $draftStatusFilter))]);
              }
              ?>
              <div class="custom-summary-row"><strong><?= co_e('Status scope') ?></strong><span><?= h($activeCustomOrderScope) ?></span></div>
              <div class="custom-summary-row"><strong><?= co_e('Search') ?></strong><span><?= h($query !== '' ? $query : co_t('None')) ?></span></div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- CUSTOM_ORDER_DETAIL_START -->
    <div lang="<?= $customOrdersLocale ?>">
      <?php if (!$selectedOrder): ?>
        <div class="custom-orders-panel">
          <div class="panel-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <div class="custom-order-section-title mb-0"><?= co_e('Orders List') ?></div>
              <div class="text-muted small"><?= co_e('Showing up to 300 latest matching rows,') ?> <?= co_e($customOrdersUseOfficialNumberAssignedOrder ? 'oldest number assignments first' : 'oldest creations first') ?></div>
            </div>
            <div class="table-responsive custom-orders-list-table-wrap">
              <table id="customOrdersTable" class="table table-sm table-dark table-striped custom-mini-table mb-0">
                <thead>
                  <tr>
                    <th><?= co_e('Official / Internal') ?><?= customOrderHelp('list_order_number') ?></th>
                    <th><?= co_e('Customer') ?><?= customOrderHelp('list_customer') ?></th>
                    <th><?= co_e('Nick') ?><?= customOrderHelp('list_nick') ?></th>
                    <th><?= co_e('Country') ?><?= customOrderHelp('list_country') ?></th>
                    <th class="text-center"><?= co_e('Status') ?><?= customOrderHelp('status') ?></th>
                    <th class="text-center"><?= co_e('Complexity') ?><?= customOrderHelp('complexity_level') ?></th>
                    <th class="text-center"><?= co_e('Traffic') ?><?= customOrderHelp('list_traffic') ?></th>
                    <th class="text-center"><?= co_e('Assigned') ?></th>
                    <th><?= co_e('Owner') ?><?= customOrderHelp('list_owner') ?></th>
                    <th><?= co_e('Items') ?><?= customOrderHelp('list_items') ?></th>
                    <th><?= co_e('Total') ?><?= customOrderHelp('list_total') ?></th>
                    <th><?= co_e('Updated') ?><?= customOrderHelp('list_updated') ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php $customOrdersPreviousListDay = ''; ?>
                  <?php foreach ($listRows as $row): ?>
                    <?php
                    $rowUrl = customOrderBuildUrl((int) $row['id'], ['edit_item_id' => null]);
                    $rowListDate = $customOrdersUseOfficialNumberAssignedOrder
                      ? (string) (($row['official_number_assigned_at'] ?? '') ?: ($row['created_at'] ?? ''))
                      : (string) ($row['created_at'] ?? '');
                    $rowDayTime = $rowListDate !== '' ? strtotime($rowListDate) : false;
                    $rowDayKey = $rowDayTime !== false ? date('Y-m-d', $rowDayTime) : 'unknown';
                    $rowDayLabel = $rowDayTime !== false ? date('d.m.Y', $rowDayTime) : co_t('Unknown date');
                    ?>
                    <?php if ($rowDayKey !== $customOrdersPreviousListDay): ?>
                      <?php $customOrdersPreviousListDay = $rowDayKey; ?>
                      <tr class="custom-order-day-separator-row">
                        <td colspan="12"><div class="custom-order-day-separator"><span><?= h($rowDayLabel) ?></span></div></td>
                      </tr>
                    <?php endif; ?>
                    <tr class="custom-order-table-row" data-order-id="<?= (int) $row['id'] ?>" data-href="<?= h($rowUrl) ?>">
                      <td>
                        <div><strong data-custom-order-number-label><?= h($row['official_order_number'] ?: $row['internal_code']) ?></strong></div>
                        <div class="custom-order-meta" data-custom-order-number-meta><?= h($row['official_order_number'] ? $row['internal_code'] : co_t('No official number yet')) ?></div>
                      </td>
                      <td><?= h(customOrderCustomerDisplay($row)) ?></td>
                      <td><?= h($row['social_handle'] ?: '-') ?></td>
                      <td>
                        <?php
                        $rowCountryCode = strtoupper(trim((string) ($row['shipping_country'] ?: $row['customer_country'] ?: $row['billing_country'] ?: '')));
                        if ($rowCountryCode === 'UM') {
                          $rowCountryCode = 'US';
                        }
                        ?>
                        <?php if ($rowCountryCode !== ''): ?>
                          <span style="white-space:nowrap;"><?= customOrderFlagIcon($rowCountryCode, $rowCountryCode) ?> <span><?= h($rowCountryCode) ?></span></span>
                        <?php else: ?>
                          -
                        <?php endif; ?>
                      </td>
                      <td class="custom-orders-status-cell text-center">
                        <?php
                        $rowStatus = (string) ($row['status'] ?? 'LEAD');
                        $rowStatusLabel = selectedText($statuses, $rowStatus);
                        $rowStatusCanEdit = $customOrdersCanUpdateStatus && !customOrdersIsExported($row);
                        ?>
                        <span class="custom-inline-status<?= $rowStatusCanEdit ? ' is-editable' : '' ?>" data-custom-inline-status-cell data-order-id="<?= (int) $row['id'] ?>">
                          <span class="custom-inline-status-label" data-custom-inline-status-label><?= h($rowStatusLabel) ?></span>
                          <?php if ($rowStatusCanEdit): ?>
                            <span class="custom-inline-status-picker" title="<?= co_e('Change status') ?>">
                              <select class="custom-inline-status-select" data-custom-inline-status-select data-order-id="<?= (int) $row['id'] ?>" data-current-status="<?= h($rowStatus) ?>" data-needs-official-number="<?= trim((string) ($row['official_order_number'] ?? '')) === '' ? '1' : '0' ?>" data-complexity-level="<?= customOrdersComplexityLevel($row['complexity_level'] ?? null) ?>" aria-label="<?= co_e('Change status for {order}', ['order' => $row['official_order_number'] ?: $row['internal_code']]) ?>">
                                <?php foreach ($customOrderStatusChoices as $code => $label): ?>
                                  <?php $statusOptionDisabled = !$customOrdersCanManage && isset($customOrderCustomerServiceOnlyStatusCodes[$code]); ?>
                                  <option value="<?= h($code) ?>" <?= $rowStatus === $code ? 'selected' : '' ?> <?= $statusOptionDisabled ? 'disabled' : '' ?>><?= co_e($label) ?></option>
                                <?php endforeach; ?>
                                <?php if ($rowStatus !== '' && !isset($customOrderStatusChoices[$rowStatus])): ?>
                                  <option value="<?= h($rowStatus) ?>" selected disabled><?= h($rowStatusLabel) ?></option>
                                <?php endif; ?>
                              </select>
                            </span>
                          <?php endif; ?>
                        </span>
                      </td>
                      <?php $rowComplexityLevel = (int) ($row['complexity_level'] ?? 0); ?>
                      <td class="text-center"><span class="custom-complexity-pill" data-custom-complexity-label title="<?= h(customOrderComplexityLabel($rowComplexityLevel, $customOrderComplexityOptions)) ?>"><?= h(customOrderComplexityLabel($rowComplexityLevel, $customOrderComplexityOptions)) ?></span></td>
                      <td class="text-center">
                        <?php
                        $rowProductionOrderId = (int) ($row['production_order_id'] ?? 0);
                        $rowTrafficDepartmentStatuses = $customOrdersProductionDepartmentStatusMap[$rowProductionOrderId] ?? [];
                        $rowTrafficSummary = json_decode((string) ($row['production_traffic_summary_json'] ?? ''), true);
                        if (!is_array($rowTrafficSummary)) {
                          $rowTrafficSummary = [];
                        }
                        $rowTrafficMissingTypes = [];
                        if ($rowProductionOrderId > 0) {
                          $rowTrafficTypes = str_split(str_replace([',', ' '], '', strtoupper((string) ($row['item_types'] ?? ''))));
                          foreach ($rowTrafficTypes as $rowTrafficType) {
                            if (in_array($rowTrafficType, ['G', 'F', 'P', 'S'], true) && !array_key_exists($rowTrafficType, $rowTrafficSummary)) {
                              $rowTrafficSummary[$rowTrafficType] = 'RED';
                              $rowTrafficMissingTypes[$rowTrafficType] = true;
                            }
                          }
                          foreach (array_keys($rowTrafficDepartmentStatuses) as $rowTrafficType) {
                            if (in_array($rowTrafficType, ['G', 'F', 'P', 'S'], true) && !array_key_exists($rowTrafficType, $rowTrafficSummary)) {
                              $rowTrafficSummary[$rowTrafficType] = strtoupper(trim((string) ($row['production_traffic_light'] ?? 'RED'))) ?: 'RED';
                            }
                          }
                        }
                        ?>
                        <?php if ($rowTrafficSummary): ?>
                          <span class="custom-order-traffic-badges d-inline-flex justify-content-center flex-wrap" style="gap:4px;">
                            <?php foreach (['G', 'F', 'P', 'S'] as $rowTrafficType): ?>
                              <?php if (!array_key_exists($rowTrafficType, $rowTrafficSummary)) continue; ?>
                              <?php
                              $rowTrafficRawState = $rowTrafficSummary[$rowTrafficType];
                              if (is_array($rowTrafficRawState)) {
                                $rowTrafficState = strtoupper(trim((string) (
                                  $rowTrafficRawState['traffic_light']
                                  ?? $rowTrafficRawState['light']
                                  ?? $rowTrafficRawState['state']
                                  ?? $rowTrafficRawState['color']
                                  ?? ''
                                )));
                              } else {
                                $rowTrafficState = strtoupper(trim((string) $rowTrafficRawState));
                              }
                              if (!in_array($rowTrafficState, ['GREEN', 'ORANGE', 'RED'], true)) {
                                $rowTrafficState = strtoupper(trim((string) ($row['production_traffic_light'] ?? 'RED')));
                              }
                              if (!in_array($rowTrafficState, ['GREEN', 'ORANGE', 'RED'], true)) {
                                $rowTrafficState = 'RED';
                              }

                              $rowTrafficDepartmentStatus = strtoupper(trim((string) ($rowTrafficDepartmentStatuses[$rowTrafficType] ?? '')));
                              $rowTrafficLabel = $rowTrafficDepartmentStatus !== ''
                                ? ordersGetStatusLabel($conn, 'item', $rowTrafficDepartmentStatus, $rowTrafficType)
                                : ucfirst(strtolower($rowTrafficState));
                              $rowTrafficColor = $rowTrafficDepartmentStatus !== ''
                                ? ordersGetStatusColor($conn, 'item', $rowTrafficDepartmentStatus, $rowTrafficType)
                                : null;

                              $rowTrafficBadgeStyle = 'font-size:1rem;padding:.5em .7em;min-width:2rem;cursor:help;';
                              if ($rowTrafficColor) {
                                $rowTrafficSafeColor = h($rowTrafficColor);
                                $rowTrafficBadgeStyle .= 'background-color:' . $rowTrafficSafeColor . ';border-color:' . $rowTrafficSafeColor . ';color:' . ordersContrastColor($rowTrafficColor) . ';';
                              } elseif ($rowTrafficState === 'GREEN') {
                                $rowTrafficBadgeStyle .= 'background-color:#28a745;border-color:#28a745;color:#fff;';
                              } elseif ($rowTrafficState === 'ORANGE') {
                                $rowTrafficBadgeStyle .= 'background-color:#ffc107;border-color:#ffc107;color:#212529;';
                              } else {
                                $rowTrafficBadgeStyle .= 'background-color:#dc3545;border-color:#dc3545;color:#fff;';
                              }

                              $rowTrafficTitle = $rowTrafficType . ' - ' . co_t($rowTrafficLabel);
                              if ($rowTrafficDepartmentStatus !== '' && $rowTrafficState !== '') {
                                $rowTrafficTitle .= ' (' . co_t(ucfirst(strtolower($rowTrafficState))) . ')';
                              }
                              if (isset($rowTrafficMissingTypes[$rowTrafficType])) {
                                $rowTrafficTitle .= ' | ' . co_t('Item exists in Custom Order but is not synchronized to Production Order');
                              }
                              ?>
                              <span class="badge mr-1 custom-order-traffic-badge" style="<?= $rowTrafficBadgeStyle ?>" title="<?= h($rowTrafficTitle) ?>" aria-label="<?= h($rowTrafficTitle) ?>"><?= h($rowTrafficType) ?></span>
                            <?php endforeach; ?>
                          </span>
                        <?php else: ?>
                          <?php
                          $rowUnexportedTrafficTypes = [];
                          if ($rowProductionOrderId <= 0) {
                            foreach (str_split(str_replace([',', ' '], '', strtoupper((string) ($row['item_types'] ?? '')))) as $rowTrafficType) {
                              if (in_array($rowTrafficType, ['G', 'F', 'P', 'S'], true)) {
                                $rowUnexportedTrafficTypes[$rowTrafficType] = true;
                              }
                            }
                          }
                          ?>
                          <?php if ($rowUnexportedTrafficTypes): ?>
                            <span class="custom-order-traffic-badges d-inline-flex justify-content-center flex-wrap" style="gap:4px;">
                              <?php foreach (['G', 'F', 'P', 'S'] as $rowTrafficType): ?>
                                <?php if (!isset($rowUnexportedTrafficTypes[$rowTrafficType])) continue; ?>
                                <span class="custom-order-traffic-placeholder" title="<?= co_e('{type} - not exported yet', ['type' => $rowTrafficType]) ?>" aria-label="<?= co_e('{type} - not exported yet', ['type' => $rowTrafficType]) ?>"><?= h($rowTrafficType) ?></span>
                              <?php endforeach; ?>
                            </span>
                          <?php else: ?>
                            <span class="text-muted">-</span>
                          <?php endif; ?>
                        <?php endif; ?>
                      </td>
                      <td class="text-center">
                        <span class="custom-order-assigned-cell" data-custom-assigned-cell="<?= (int) $row['id'] ?>">
                          <?= customOrdersRenderOrderAssignmentHtml($row, (int) $row['id'], false, $customOrdersCurrentUserId) ?>
                        </span>
                      </td>
                      <td class="text-center">
                        <?php
                        $rowOwnerName = trim((string) ($row['owner_name'] ?? ''));
                        $rowOwnerPhoto = trim((string) ($row['owner_photo'] ?? ''));
                        $rowOwnerInitials = '';
                        foreach (preg_split('/\s+/', $rowOwnerName) as $ownerNamePart) {
                          if ($ownerNamePart !== '') {
                            $rowOwnerInitials .= mb_strtoupper(mb_substr($ownerNamePart, 0, 1));
                          }
                        }
                        $rowOwnerInitials = mb_substr($rowOwnerInitials, 0, 2);
                        ?>
                        <?php if ($rowOwnerPhoto !== ''): ?>
                          <img src="images/<?= h($rowOwnerPhoto) ?>" class="custom-order-owner-avatar" alt="<?= h($rowOwnerName ?: co_t('Owner')) ?>" title="<?= h($rowOwnerName ?: co_t('Owner')) ?>">
                        <?php else: ?>
                          <span class="custom-order-owner-avatar" title="<?= h($rowOwnerName !== '' ? $rowOwnerName : co_t('Unassigned')) ?>"><?= h($rowOwnerInitials !== '' ? $rowOwnerInitials : '-') ?></span>
                        <?php endif; ?>
                      </td>
                      <td><?= (int) $row['item_count'] ?></td>
                      <td><?= number_format((float) (($row['item_total'] ?? 0) + ($row['shipping_price'] ?? 0) + ($row['customs_ddp_amount'] ?? 0)), 2) ?> <?= h($row['currency'] ?: '') ?></td>
                      <td><?= h(date('d.m.Y H:i', strtotime((string) $row['updated_at']))) ?></td>
                    </tr>
                    <tr class="custom-order-detail-row" data-detail-order-id="<?= (int) $row['id'] ?>">
                      <td colspan="12"><div class="custom-order-detail-wrap" id="custom-detail-<?= (int) $row['id'] ?>"></div></td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$listRows): ?>
                    <tr>
                      <td colspan="12" class="text-muted"><?= co_e('No custom orders found for the current filter.') ?></td>
                    </tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      <?php else: ?>
        <?php $summary = $selectedOrder['summary']; ?>
        <datalist id="custom-contact-suggestions">
          <?php foreach ($suggestions as $sg): ?>
            <?php $label = trim(implode(' | ', array_filter([(string) ($sg['name'] ?? ''), (string) ($sg['social_handle'] ?? ''), (string) ($sg['email'] ?? ''), (string) ($sg['phone'] ?? '')]))); ?>
            <?php if ($label !== ''): ?>
              <option value="<?= h($label) ?>"></option><?php endif; ?>
          <?php endforeach; ?>
        </datalist>

        <?php
        $customTypeTotals = ['G' => 0.0, 'P' => 0.0, 'S' => 0.0, 'F' => 0.0, 'T' => 0.0, 'M' => 0.0];
        foreach ((array) ($selectedOrder['items'] ?? []) as $breakdownItem) {
          $breakdownType = strtoupper((string) ($breakdownItem['item_type_code'] ?? 'M'));
          if (!array_key_exists($breakdownType, $customTypeTotals)) {
            $breakdownType = 'M';
          }
          $customTypeTotals[$breakdownType] += (float) ($breakdownItem['qty'] ?? 0) * (float) ($breakdownItem['unit_price'] ?? 0);
        }
        $customOfficialNumber = trim((string) ($selectedOrder['official_order_number'] ?? ''));
        $customDisplayNumber = (string) ($customOfficialNumber !== '' ? $customOfficialNumber : $selectedOrder['internal_code']);
        $customCustomerNameCopy = trim((string) ($selectedOrder['customer_name'] ?? ''));
        $customSocialHandleCopy = trim((string) ($selectedOrder['social_handle'] ?? ''));
        $customOrderAndCustomerNameCopy = trim($customDisplayNumber . ($customCustomerNameCopy !== '' ? ' ' . $customCustomerNameCopy : ''));
        $customOrderAndNickCopy = trim($customDisplayNumber . ($customSocialHandleCopy !== '' ? ' ' . $customSocialHandleCopy : ''));
        $customOfficialNumberLocked = customOrdersIsExported($selectedOrder);
        $currentComplexityLevel = customOrdersComplexityLevel($selectedOrder['complexity_level'] ?? null);
        $customGraphicsCanEdit = !$customOfficialNumberLocked && customOrdersCanEditAssignedGraphics((int) ($selectedOrder['assigned_employee_id'] ?? 0));
        $customGraphicsComplexityForm = !$customOrdersCanManage && $customGraphicsCanEdit;
        $complexityFormId = ($customGraphicsComplexityForm ? 'custom-graphics-complexity-form-' : 'custom-twin-header-form-') . (int) $selectedOrder['id'];
        $customExportDisabled = $customOfficialNumberLocked ? 'disabled data-custom-export-locked="1"' : '';
        $customExportFormAttr = $customOfficialNumberLocked ? 'data-custom-export-locked-form="1"' : '';
        $customOfficialNumberEditable = $customOrdersCanManage && $customOfficialNumber !== '' && !$customOfficialNumberLocked;
        $customHeaderHasInvalid = (bool) array_intersect_key($invalidFields, array_flip([
          'customer_name', 'social_handle', 'shipping_name', 'shipping_street', 'shipping_city',
          'shipping_zip', 'shipping_country', 'shipping_state', 'customer_email', 'shipping_email', 'shipping_phone',
          'shipping_price',
        ]));
        $customBillingAddressFields = ['name', 'company', 'company_id', 'street', 'city', 'zip', 'country', 'state', 'email', 'phone'];
        $customBillingHasDifferentValue = false;
        foreach ($customBillingAddressFields as $customBillingField) {
          $billingValue = trim((string) ($selectedOrder['billing_' . $customBillingField] ?? ''));
          $shippingValue = trim((string) ($selectedOrder['shipping_' . $customBillingField] ?? ''));
          if ($billingValue !== '' && $billingValue !== $shippingValue) {
            $customBillingHasDifferentValue = true;
            break;
          }
        }
        $customBillingStoredSameAsShipping = $selectedOrder['billing_same_as_shipping'] ?? null;
        $customBillingSameAsShipping = $customBillingStoredSameAsShipping === null
          ? !$customBillingHasDifferentValue
          : (int) $customBillingStoredSameAsShipping === 1;
        $customBillingDisplay = [];
        foreach ($customBillingAddressFields as $customBillingField) {
          $customBillingDisplay[$customBillingField] = $customBillingSameAsShipping
            ? (string) ($selectedOrder['shipping_' . $customBillingField] ?? '')
            : (string) ($selectedOrder['billing_' . $customBillingField] ?? '');
        }
        ?>

        <div id="custom-order-accounting-panel" data-scroll-block class="custom-twin-order-card<?= $customHeaderHasInvalid ? ' custom-panel-invalid' : '' ?>">
          <div class="custom-twin-order-header d-flex justify-content-between align-items-center flex-wrap">
            <div class="d-flex align-items-center flex-wrap" style="gap:6px;">
              <span class="custom-official-number-editor" data-official-number-editor>
                <b class="btn-copy-inline custom-official-number-display" data-copy="<?= h($customDisplayNumber) ?>" style="cursor:pointer;">#<?= h($customDisplayNumber) ?></b>
                <?php if ($customOfficialNumberEditable): ?>
                  <button type="button" class="btn btn-outline-light btn-sm custom-official-number-edit-btn" data-official-number-toggle title="<?= co_e('Edit official number') ?>" aria-label="<?= co_e('Edit official number') ?>">
                    <i class="fas fa-pencil-alt" aria-hidden="true"></i>
                  </button>
                  <input type="text" name="official_order_number" form="custom-twin-header-form-<?= (int) $selectedOrder['id'] ?>" class="form-control form-control-sm custom-official-number-input" value="<?= h($customOfficialNumber) ?>" placeholder="SO00000" maxlength="40" required hidden>
                <?php endif; ?>
              </span>
              <?php if ($customOrdersCanManage): ?>
                <button type="submit" form="custom-twin-header-form-<?= (int) $selectedOrder['id'] ?>" class="btn btn-warning btn-sm">
                  <i class="fas fa-save mr-1"></i><?= co_e('Save changes') ?>
                </button>
              <?php endif; ?>
              <?php if ($customOrdersCanManage && trim((string) ($selectedOrder['official_order_number'] ?? '')) === '' && !$customOfficialNumberLocked): ?>
                <button type="button" class="btn btn-outline-warning btn-sm custom-assign-official-number-btn" data-custom-order-id="<?= (int) $selectedOrder['id'] ?>" data-complexity-level="<?= $currentComplexityLevel ?>" title="<?= co_e('Choose an official number') ?>">
                  <i class="fas fa-hashtag mr-1"></i><?= co_e('Assign Number') ?>
                </button>
              <?php elseif ($customOrdersCanManage && (int) ($selectedOrder['production_order_id'] ?? 0) <= 0): ?>
                <form method="post" action="scripts/custom_orders/export_order.php" class="mb-0 custom-export-production-form" data-export-missing-fields="<?= h($customOrderExportMissingFieldsJson) ?>" data-export-order-number="<?= h((string) ($selectedOrder['official_order_number'] ?: $selectedOrder['internal_code'])) ?>" data-export-total="<?= h(number_format((float) ($summary['gross_total'] ?? 0), 2, '.', '')) ?>" data-export-currency="<?= h((string) ($selectedOrder['currency'] ?: 'EUR')) ?>">
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fas fa-industry mr-1"></i><?= co_e('Export To Production') ?>
                  </button>
                </form>
              <?php elseif ((int) ($selectedOrder['production_order_id'] ?? 0) > 0): ?>
                <a class="btn btn-outline-success btn-sm" href="index.php?page=orders&amp;q=<?= urlencode((string) $selectedOrder['official_order_number']) ?>#order-<?= (int) $selectedOrder['production_order_id'] ?>">
                  <i class="fas fa-external-link-alt mr-1"></i><?= co_e('Open Production #') ?><?= (int) $selectedOrder['production_order_id'] ?>
                </a>
              <?php endif; ?>
              <?php if ($customOrdersCanManage): ?>
                <form method="post" action="scripts/custom_orders/duplicate_order.php" class="d-inline-flex align-items-center mb-0" <?= $currentComplexityLevel === 0 ? 'data-number-complexity-required="1"' : '' ?> onsubmit="return confirm(<?= h(json_encode(co_t('This will create a duplicate custom order with the next SO number. Continue?'), JSON_UNESCAPED_UNICODE)) ?>);">
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <button type="submit" class="btn btn-outline-light btn-sm" title="<?= co_e('Duplicate custom order') ?>">
                    <i class="fas fa-copy mr-1"></i><?= co_e('Duplicate Order') ?>
                  </button>
                </form>
              <?php endif; ?>
              <?php if ($customOrdersCanManage && !$customOfficialNumberLocked): ?>
                <form method="post" action="scripts/custom_orders/delete_order.php" class="d-inline-flex align-items-center mb-0" onsubmit="return confirm(<?= h(json_encode(co_t('Delete this custom order? This cannot be undone.'), JSON_UNESCAPED_UNICODE)) ?>);">
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <button type="submit" class="btn btn-outline-danger btn-sm" title="<?= co_e('Delete custom order') ?>">
                    <i class="fas fa-trash-alt mr-1"></i><?= co_e('Delete') ?>
                  </button>
                </form>
              <?php endif; ?>
            </div>
            <div class="custom-twin-header-controls">
              <span class="custom-order-header-assigned" data-custom-assigned-cell="<?= (int) $selectedOrder['id'] ?>">
                <?= customOrdersRenderOrderAssignmentHtml($selectedOrder, (int) $selectedOrder['id'], $customOrdersCanContribute, $customOrdersCurrentUserId) ?>
              </span>
              <?php
              $customOwnerEmployeeId = (int) ($selectedOrder['owner_employee_id'] ?? 0);
              $customOwnerName = trim((string) ($selectedOrder['owner_name'] ?? ''));
              ?>
              <?php if ($customOrdersCanManage): ?>
                <form method="post" action="scripts/custom_orders/assign_owner.php" class="custom-owner-header-form mb-0" title="<?= co_e('Lead owner') ?>">
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <label class="sr-only" for="custom-owner-header-<?= (int) $selectedOrder['id'] ?>"><?= co_e('Owner') ?></label>
                  <select id="custom-owner-header-<?= (int) $selectedOrder['id'] ?>" name="owner_employee_id" class="form-control form-control-sm custom-owner-header-control<?= customOrderInvalid($invalidFields, 'owner') ?>" aria-label="<?= co_e('Lead owner') ?>">
                    <?php if ($customOwnerEmployeeId > 0 && !isset($customOrderOwnerOptions[$customOwnerEmployeeId])): ?>
                      <option value="<?= $customOwnerEmployeeId ?>" selected><?= h(co_t('{name} (inactive)', ['name' => $customOwnerName !== '' ? $customOwnerName : co_t('Employee #{id}', ['id' => $customOwnerEmployeeId])])) ?></option>
                    <?php endif; ?>
                    <?php foreach ($assignableEmployees as $employee): ?>
                      <?php
                      $ownerOptionId = (int) ($employee['id'] ?? 0);
                      $ownerOptionName = trim(((string) ($employee['firstname'] ?? '')) . ' ' . ((string) ($employee['lastname'] ?? '')));
                      if ($ownerOptionName === '') {
                        $ownerOptionName = 'Employee #' . $ownerOptionId;
                      }
                      ?>
                      <option value="<?= $ownerOptionId ?>" <?= $customOwnerEmployeeId === $ownerOptionId ? 'selected' : '' ?>><?= h($ownerOptionName) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" class="btn btn-outline-info btn-sm custom-owner-header-save" title="<?= co_e('Change owner') ?>" aria-label="<?= co_e('Change owner') ?>">
                    <i class="fas fa-user-tag" aria-hidden="true"></i>
                  </button>
                </form>
              <?php else: ?>
                <span class="badge badge-secondary custom-owner-header-badge" title="<?= co_e('Lead owner') ?>">
                  <i class="fas fa-user-tag mr-1" aria-hidden="true"></i><?= h($customOwnerName !== '' ? $customOwnerName : co_t('Unassigned')) ?>
                </span>
              <?php endif; ?>
              <select name="complexity_level" form="<?= h($complexityFormId) ?>" class="form-control form-control-sm custom-complexity-control" title="<?= co_e('Complexity Level') ?>" aria-label="<?= co_e('Complexity Level') ?>" <?= $customExportDisabled ?> <?= $customOrdersCanManage || $customGraphicsComplexityForm ? '' : 'disabled' ?> <?= $customGraphicsComplexityForm ? 'required' : '' ?>>
                <option value="" <?= $currentComplexityLevel === 0 ? 'selected' : '' ?> disabled><?= co_e('— Select complexity —') ?></option>
                <?php foreach ($customOrderComplexityOptions as $level => $label): ?>
                  <option value="<?= (int) $level ?>" <?= $currentComplexityLevel === (int) $level ? 'selected' : '' ?>><?= co_e($label) ?></option>
                <?php endforeach; ?>
              </select>
              <?php if ($customGraphicsComplexityForm): ?>
                <form method="post" action="scripts/custom_orders/save_order.php" id="<?= h($complexityFormId) ?>" class="mb-0" data-custom-graphics-complexity-form>
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <input type="hidden" name="complexity_only" value="1">
                  <button type="submit" class="btn btn-outline-info btn-sm"><?= co_e('Save Complexity') ?></button>
                </form>
              <?php endif; ?>
              <button type="button" class="btn btn-outline-info btn-sm custom-activity-header-btn" data-toggle="modal" data-target="#custom-order-activity-modal-<?= (int) $selectedOrder['id'] ?>">
                <i class="fas fa-history mr-1"></i><?= co_e('Activity') ?>
                <span class="badge badge-info"><?= count((array) ($selectedOrder['activity'] ?? [])) ?></span>
              </button>
              <select name="status" form="custom-twin-header-form-<?= (int) $selectedOrder['id'] ?>" class="form-control form-control-sm custom-status-control" <?= $customExportDisabled ?> <?= $customOrdersCanUpdateStatus ? '' : 'disabled' ?>>
                <?php $currentOrderStatus = (string) ($selectedOrder['status'] ?? 'LEAD'); ?>
                <?php foreach ($customOrderStatusChoices as $code => $label): ?>
                  <?php $statusOptionDisabled = !$customOrdersCanManage && isset($customOrderCustomerServiceOnlyStatusCodes[$code]); ?>
                  <option value="<?= h($code) ?>" <?= $currentOrderStatus === $code ? 'selected' : '' ?> <?= $statusOptionDisabled ? 'disabled' : '' ?>><?= co_e($label) ?></option>
                <?php endforeach; ?>
                <?php if ($currentOrderStatus !== '' && !isset($customOrderStatusChoices[$currentOrderStatus])): ?>
                  <option value="<?= h($currentOrderStatus) ?>" selected><?= h(selectedText($statuses, $currentOrderStatus)) ?></option>
                <?php endif; ?>
              </select>
              <?php if (!$customOrdersCanManage && $customOrdersCanUpdateStatus): ?>
                <button type="submit" form="custom-twin-header-form-<?= (int) $selectedOrder['id'] ?>" class="btn btn-outline-warning btn-sm custom-status-save-btn" title="<?= co_e('Save status') ?>" <?= $customExportDisabled ?>>
                  <i class="fas fa-save mr-1"></i><?= co_e('Status') ?>
                </button>
              <?php endif; ?>
              <?php if ($customOrdersDetailRequest): ?>
                <button type="button" class="btn btn-outline-light btn-sm btn-close-custom-order-detail" data-order-id="<?= (int) $selectedOrder['id'] ?>">
                  <i class="fas fa-times"></i>
                </button>
              <?php else: ?>
                <a href="<?= h(customOrderBuildUrl(null, ['custom_order_id' => null, 'edit_item_id' => null, 'focus_note_id' => null, 'detail' => null], false)) ?>" class="btn btn-outline-light btn-sm" title="<?= co_e('Back to list') ?>">
                  <i class="fas fa-times"></i>
                </a>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($customOfficialNumberLocked): ?>
            <div class="alert alert-warning m-3" role="status">
              <i class="fas fa-lock mr-1" aria-hidden="true"></i>
              <?= co_e('This order was exported to Production. Products, specifications, quantities, prices and custom workflow fields are locked because they are not synchronized. Make these changes in Production. Contacts, addresses, shipping, payments, owner, shared notes and photos remain linked.') ?>
              <a class="alert-link" href="index.php?page=orders&amp;q=<?= urlencode((string) $selectedOrder['official_order_number']) ?>#order-<?= (int) $selectedOrder['production_order_id'] ?>"><?= co_e('Open Production') ?></a>
            </div>
          <?php endif; ?>
          <div class="custom-twin-order-body">
            <div class="row align-items-stretch">
              <div class="col-lg-8 d-flex flex-column custom-twin-column-stack">
                <div class="custom-twin-edit-card">
                  <div class="custom-twin-edit-title"><?= co_e('Edit order header') ?></div>
                  <div class="custom-twin-edit-body">
                    <form method="post" action="scripts/custom_orders/save_order.php" id="custom-twin-header-form-<?= (int) $selectedOrder['id'] ?>" data-scroll-target="#custom-order-accounting-panel" data-needs-official-number="<?= $customOfficialNumber === '' ? '1' : '0' ?>" data-complexity-level="<?= $currentComplexityLevel ?>">
                      <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                      <input type="hidden" name="dead_order_flag" value="<?= (int) $selectedOrder['dead_order_flag'] ?>">

                      <div class="row">
                        <div class="col-md-4">
                          <div class="form-group custom-twin-header-column-lead"><label for="custom-order-customer-name-<?= (int) $selectedOrder['id'] ?>"><?= co_e('Customer name') ?><?= customOrderHelp('customer_name') ?></label><input id="custom-order-customer-name-<?= (int) $selectedOrder['id'] ?>" name="customer_name" class="form-control form-control-sm" value="<?= h($selectedOrder['customer_name']) ?>" placeholder="<?= co_e('Customer name') ?>"></div>
                        </div>
                        <div class="col-md-4">
                          <div class="form-group custom-twin-header-column-lead">
                            <div class="custom-header-label-row">
                              <label for="custom-order-social-handle-<?= (int) $selectedOrder['id'] ?>"><?= co_e('Nick') ?><?= customOrderHelp('social_handle') ?></label>
                              <span class="custom-header-copy-actions">
                                <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline custom-header-copy-btn" data-copy="<?= h($customSocialHandleCopy) ?>" data-copy-input="#custom-order-social-handle-<?= (int) $selectedOrder['id'] ?>" title="<?= co_e('Copy nick') ?>" aria-label="<?= co_e('Copy nick') ?>">
                                  <i class="fas fa-copy" aria-hidden="true"></i>
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline custom-header-copy-btn" data-copy="<?= h($customOrderAndNickCopy) ?>" data-copy-input="#custom-order-social-handle-<?= (int) $selectedOrder['id'] ?>" data-copy-prefix="<?= h($customDisplayNumber) ?>" title="<?= co_e('Copy order number and nick') ?>" aria-label="<?= co_e('Copy order number and nick') ?>">
                                  <i class="fas fa-copy" aria-hidden="true"></i>
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline custom-header-copy-btn" data-copy="<?= h($customOrderAndCustomerNameCopy) ?>" data-copy-input="#custom-order-customer-name-<?= (int) $selectedOrder['id'] ?>" data-copy-prefix="<?= h($customDisplayNumber) ?>" title="<?= co_e('Copy order number and customer name') ?>" aria-label="<?= co_e('Copy order number and customer name') ?>">
                                  <i class="fas fa-copy" aria-hidden="true"></i>
                                </button>
                              </span>
                            </div>
                            <input id="custom-order-social-handle-<?= (int) $selectedOrder['id'] ?>" name="social_handle" class="form-control form-control-sm" value="<?= h($selectedOrder['social_handle']) ?>" placeholder="<?= co_e('Nick') ?>">
                          </div>
                        </div>
                        <div class="col-md-4">
                          <div class="form-group custom-twin-header-column-lead"><label><?= co_e('Source channel') ?><?= customOrderHelp('source_channel') ?></label><select name="source_channel" class="form-control form-control-sm"><option value=""><?= co_e('Select source...') ?></option><?php foreach (customOrderOptionsWithCurrent($customOrderSourceChannels, (string) $selectedOrder['source_channel']) as $sourceChannel): ?><option value="<?= h($sourceChannel) ?>" <?= (string) $selectedOrder['source_channel'] === $sourceChannel ? 'selected' : '' ?>><?= co_e($sourceChannel) ?></option><?php endforeach; ?></select></div>
                        </div>
                      </div>

                      <div class="row">
                        <div class="col-md-6">
                          <h6 class="mt-1"><?= co_e('Shipping') ?><?= customOrderHelp('shipping_address') ?></h6>
                          <input name="shipping_name" data-shipping-field="name" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Name') ?>" value="<?= h($selectedOrder['shipping_name']) ?>">
                          <div class="form-row mb-1"><div class="col-md-8"><input name="shipping_company" data-shipping-field="company" class="form-control form-control-sm" placeholder="<?= co_e('Company') ?>" value="<?= h($selectedOrder['shipping_company']) ?>"></div><div class="col-md-4"><input name="shipping_company_id" data-shipping-field="company_id" class="form-control form-control-sm" placeholder="<?= co_e('Company ID') ?>" value="<?= h($selectedOrder['shipping_company_id']) ?>"></div></div>
                          <input name="shipping_street" data-shipping-field="street" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Street') ?>" value="<?= h($selectedOrder['shipping_street']) ?>">
                          <input name="shipping_city" data-shipping-field="city" class="form-control form-control-sm mb-1" placeholder="<?= co_e('City') ?>" value="<?= h($selectedOrder['shipping_city']) ?>">
                          <input name="shipping_zip" data-shipping-field="zip" class="form-control form-control-sm mb-1" placeholder="<?= co_e('ZIP') ?>" value="<?= h($selectedOrder['shipping_zip']) ?>">
                          <div class="mb-1 custom-country-state-row">
                            <div class="custom-country-col"><div class="custom-country-select-wrap no-flag"><span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span><select name="shipping_country" data-shipping-field="country" data-country-select class="form-control form-control-sm custom-country-select"><option value="<?= h((string) ($selectedOrder['shipping_country'] ?? '')) ?>" selected><?= h((string) ($selectedOrder['shipping_country'] ?? '')) ?></option></select></div></div>
                            <div class="custom-state-col" data-state-wrap hidden><select name="shipping_state" data-shipping-field="state" data-state-select data-current-state="<?= h((string) ($selectedOrder['shipping_state'] ?? '')) ?>" class="form-control form-control-sm"><option value=""><?= co_e('State') ?></option></select></div>
                          </div>
                          <input name="shipping_email" data-shipping-field="email" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Email') ?>" value="<?= h($selectedOrder['shipping_email']) ?>">
                          <input name="shipping_phone" data-shipping-field="phone" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Phone') ?>" value="<?= h($selectedOrder['shipping_phone']) ?>">
                          <div class="form-row mt-1">
                            <div class="form-group col-md-8 mb-1"><label><?= co_e('Shipping Price') ?><?= customOrderHelp('shipping_price') ?></label><input type="number" step="0.01" name="shipping_price" class="form-control form-control-sm" value="<?= h($selectedOrder['shipping_price']) ?>"></div>
                            <div class="form-group col-md-4 mb-1"><label><?= co_e('Shipping Method') ?><?= customOrderHelp('shipping_method') ?></label><select name="shipping_method" class="form-control form-control-sm"><?php foreach (customOrderOptionsWithCurrent($customOrderShippingMethods, (string) $selectedOrder['shipping_method']) as $shippingMethod): ?><option value="<?= h($shippingMethod) ?>" <?= (string) $selectedOrder['shipping_method'] === $shippingMethod ? 'selected' : '' ?>><?= co_e($shippingMethod) ?></option><?php endforeach; ?></select></div>
                          </div>
                          <div class="form-row">
                            <div class="form-group col-md-4 mb-1"><label><?= co_e('Customs / DDP') ?><?= customOrderHelp('customs_ddp_amount') ?></label><input type="number" step="0.01" name="customs_ddp_amount" class="form-control form-control-sm" value="<?= h(number_format((float) ($selectedOrder['customs_ddp_amount'] ?? 0), 2, '.', '')) ?>"></div>
                            <div class="form-group col-md-8 mb-1"><label><?= co_e('DDP Note') ?><?= customOrderHelp('customs_ddp_note') ?></label><input type="text" name="customs_ddp_note" class="form-control form-control-sm" value="<?= h((string) ($selectedOrder['customs_ddp_note'] ?? '')) ?>" placeholder="<?= co_e('UK DDP / customs handling') ?>"></div>
                          </div>
                        </div>
                        <div class="col-md-6">
                          <div class="custom-billing-sync-row">
                            <h6><?= co_e('Billing') ?><?= customOrderHelp('billing_address') ?></h6>
                            <input type="hidden" name="billing_same_as_shipping" value="0">
                            <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="billing_same_as_shipping" id="billing-same-shipping-<?= (int) $selectedOrder['id'] ?>" value="1" data-billing-same-toggle <?= $customBillingSameAsShipping ? 'checked' : '' ?>><label class="form-check-label" for="billing-same-shipping-<?= (int) $selectedOrder['id'] ?>"><?= co_e('Same as Shipping') ?></label></div>
                          </div>
                          <div class="custom-billing-fields<?= $customBillingSameAsShipping ? ' is-synced' : '' ?>" data-billing-fields>
                            <input name="billing_name" data-billing-field="name" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Name') ?>" value="<?= h($customBillingDisplay['name']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                            <div class="form-row mb-1"><div class="col-md-8"><input name="billing_company" data-billing-field="company" class="form-control form-control-sm" placeholder="<?= co_e('Company') ?>" value="<?= h($customBillingDisplay['company']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>></div><div class="col-md-4"><input name="billing_company_id" data-billing-field="company_id" class="form-control form-control-sm" placeholder="<?= co_e('Company ID') ?>" value="<?= h($customBillingDisplay['company_id']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>></div></div>
                            <input name="billing_street" data-billing-field="street" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Street') ?>" value="<?= h($customBillingDisplay['street']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                            <input name="billing_city" data-billing-field="city" class="form-control form-control-sm mb-1" placeholder="<?= co_e('City') ?>" value="<?= h($customBillingDisplay['city']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                            <input name="billing_zip" data-billing-field="zip" class="form-control form-control-sm mb-1" placeholder="<?= co_e('ZIP') ?>" value="<?= h($customBillingDisplay['zip']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                            <div class="mb-1 custom-country-state-row">
                              <div class="custom-country-col"><div class="custom-country-select-wrap no-flag"><span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span><select name="billing_country" data-billing-field="country" data-country-select class="form-control form-control-sm custom-country-select" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>><option value="<?= h((string) ($customBillingDisplay['country'] ?? '')) ?>" selected><?= h((string) ($customBillingDisplay['country'] ?? '')) ?></option></select></div></div>
                              <div class="custom-state-col" data-state-wrap hidden><select name="billing_state" data-billing-field="state" data-state-select data-current-state="<?= h((string) ($customBillingDisplay['state'] ?? '')) ?>" class="form-control form-control-sm" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>><option value=""><?= co_e('State') ?></option></select></div>
                            </div>
                            <input name="billing_email" data-billing-field="email" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Email') ?>" value="<?= h($customBillingDisplay['email']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                            <input name="billing_phone" data-billing-field="phone" class="form-control form-control-sm mb-1" placeholder="<?= co_e('Phone') ?>" value="<?= h($customBillingDisplay['phone']) ?>" <?= $customBillingSameAsShipping ? 'disabled' : '' ?>>
                          </div>
                          <div class="form-group mb-1"><label><?= co_e('Payment') ?><?= customOrderHelp('payment_method') ?></label><select name="payment_method" class="form-control form-control-sm"><?php foreach (customOrderOptionsWithCurrent($customOrderPaymentMethods, (string) $selectedOrder['payment_method']) as $paymentMethod): ?><option value="<?= h($paymentMethod) ?>" <?= (string) $selectedOrder['payment_method'] === $paymentMethod ? 'selected' : '' ?>><?= co_e($paymentMethod) ?></option><?php endforeach; ?></select></div>
                        </div>
                      </div>
                    </form>
                  </div>
                </div>

              </div>

              <div class="col-lg-4 mt-3 mt-lg-0 d-flex flex-column custom-twin-column-stack">
                <?php $customPaymentLines = is_array($summary['payment_lines'] ?? null) ? $summary['payment_lines'] : []; ?>
                <div class="custom-order-value-breakdown-card">
                  <div class="custom-order-value-breakdown-row custom-order-value-breakdown-total"><span><?= co_e('Total Order Value:') ?></span><span><?= number_format((float) $summary['gross_total'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                  <?php foreach (['G' => 'Graphics', 'P' => 'Plastics', 'S' => 'Seat Covers', 'F' => 'Fitting', 'T' => 'Accessories', 'M' => 'Other'] as $typeCode => $typeLabel): ?>
                    <?php if ($customTypeTotals[$typeCode] > 0): ?><div class="custom-order-value-breakdown-row"><span><?= co_e($typeLabel) ?>:</span><span><?= number_format($customTypeTotals[$typeCode], 2) ?> <?= h($selectedOrder['currency']) ?></span></div><?php endif; ?>
                  <?php endforeach; ?>
                  <div class="custom-order-value-breakdown-row"><span><?= co_e('Shipping:') ?></span><span><?= number_format((float) $summary['shipping'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                  <?php if ((float) ($summary['customs_ddp'] ?? 0) > 0): ?>
                    <div class="custom-order-value-breakdown-row"><span><?= co_e('Customs / DDP:') ?></span><span><?= number_format((float) $summary['customs_ddp'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                  <?php endif; ?>
                  <hr style="border-color:rgba(255,255,255,.14);">
                  <?php if (!empty($customPaymentLines)): ?>
                    <?php foreach ($customPaymentLines as $customPaymentLine): ?>
                      <?php
                      if (!is_array($customPaymentLine)) {
                        continue;
                      }
                      $customPaymentLineLabel = co_t(customOrdersPaymentKindLabel((string) ($customPaymentLine['kind'] ?? '')));
                      $customPaymentLineDate = customOrdersPaymentLineDateLabel($customPaymentLine['received_at'] ?? null);
                      if ($customPaymentLineDate !== '') $customPaymentLineLabel .= ' ' . $customPaymentLineDate;
                      $customPaymentLineCurrency = strtoupper(trim((string) ($customPaymentLine['currency'] ?? '')));
                      if ($customPaymentLineCurrency === '') {
                        $customPaymentLineCurrency = (string) ($selectedOrder['currency'] ?? 'EUR');
                      }
                      ?>
                      <div class="custom-order-value-breakdown-row"><span><?= h($customPaymentLineLabel) ?>:</span><span><?= number_format((float) ($customPaymentLine['amount'] ?? 0), 2) ?> <?= h($customPaymentLineCurrency) ?></span></div>
                    <?php endforeach; ?>
                    <?php if (count($customPaymentLines) > 1): ?>
                      <div class="custom-order-value-breakdown-row"><span><?= co_e('Paid total:') ?></span><span><?= number_format((float) $summary['payment_net'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                    <?php endif; ?>
                  <?php else: ?>
                    <div class="custom-order-value-breakdown-row"><span><?= co_e('Deposits:') ?></span><span><?= number_format((float) $summary['deposit_total'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                    <div class="custom-order-value-breakdown-row"><span><?= co_e('Paid net:') ?></span><span><?= number_format((float) $summary['payment_net'], 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                  <?php endif; ?>
                  <div class="custom-order-value-breakdown-row font-weight-bold"><span><?= co_e('Balance due:') ?></span><span><?= number_format((float) ($summary['gross_total'] - $summary['payment_net']), 2) ?> <?= h($selectedOrder['currency']) ?></span></div>
                </div>

                <fieldset class="custom-field-cluster custom-order-photos-card custom-twin-secondary-card" data-custom-order-photo-card data-order-id="<?= (int) $selectedOrder['id'] ?>">
                  <legend class="custom-field-cluster-title"><?= co_e('Order Photos') ?><?= customOrderHelp('order_photos') ?></legend>
                  <div class="custom-order-photo-dropzone" data-custom-order-photo-dropzone>
                    <input type="file" class="d-none" data-custom-order-photo-input accept="image/jpeg,image/png,image/webp,image/gif" multiple>
                    <div>
                      <i class="fas fa-cloud-upload-alt d-block mb-1"></i>
                      <b><?= co_e('Drag & drop photos') ?></b>
                      <div class="small text-muted"><?= co_e('or click to select · resize to max 1500 px') ?></div>
                    </div>
                  </div>
                  <div class="custom-order-photo-progress" data-custom-order-photo-progress><span></span></div>
                  <?php if ((int) ($selectedOrder['production_order_id'] ?? 0) > 0): ?>
                    <div class="small text-info mt-1"><?= co_e('New photos are synchronized directly with Production Order #') ?><?= (int) $selectedOrder['production_order_id'] ?>.</div>
                  <?php endif; ?>
                  <div class="custom-order-photo-grid" data-custom-order-photo-grid>
                    <?php foreach (($selectedOrder['photos'] ?? []) as $photo): ?>
                      <div class="custom-order-photo-wrap" data-photo-id="<?= (int) $photo['id'] ?>">
                        <img src="<?= h((string) $photo['file_path']) ?>" class="custom-order-photo-thumb" data-full-src="<?= h((string) $photo['file_path']) ?>" alt="<?= h((string) ($photo['original_name'] ?? co_t('Order photo'))) ?>">
                        <?php if ($customOrdersCanManage || ((int) ($photo['created_by'] ?? 0) === $customOrdersCurrentUserId)): ?><button type="button" class="btn btn-xs btn-danger custom-order-photo-delete" data-photo-id="<?= (int) $photo['id'] ?>" title="<?= co_e('Delete photo') ?>">&times;</button><?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                    <?php if (empty($selectedOrder['photos'])): ?><div class="text-muted small custom-order-photo-empty"><?= co_e('No photos yet.') ?></div><?php endif; ?>
                  </div>
                </fieldset>
              </div>
            </div>
          </div>
        </div>

        <?php $paymentsDefaultExpanded = !empty($customOrderSectionDefaults['payments']); ?>
        <div id="custom-order-payments-block" data-scroll-block data-custom-collapsible-panel data-section-key="payments" data-order-id="<?= (int) $selectedOrder['id'] ?>" data-default-expanded="<?= $paymentsDefaultExpanded ? '1' : '0' ?>" class="custom-orders-panel custom-collapsible-panel mt-3 mb-3<?= $paymentsDefaultExpanded ? ' is-expanded' : '' ?>">
          <button type="button" class="custom-collapsible-toggle" data-custom-collapsible-toggle aria-expanded="<?= $paymentsDefaultExpanded ? 'true' : 'false' ?>">
            <span class="custom-collapsible-toggle-title"><i class="fas fa-wallet" aria-hidden="true"></i><?= co_e('Payments, Deposits And Advance Invoices') ?><?= customOrderHelp('payments_block') ?></span>
            <span class="custom-collapsible-toggle-meta">
              <span class="badge badge-info"><?= count((array) ($selectedOrder['payments'] ?? [])) ?></span>
              <span><?= co_e('records') ?></span>
              <i class="fas fa-chevron-down custom-collapsible-toggle-chevron" aria-hidden="true"></i>
            </span>
          </button>
          <div class="panel-body custom-collapsible-body" data-custom-collapsible-body <?= $paymentsDefaultExpanded ? '' : 'hidden' ?>>
            <fieldset class="custom-field-cluster">
          <legend class="custom-field-cluster-title"><?= co_e('Payment Details') ?></legend>
          <form method="post" action="scripts/custom_orders/save_payment.php" class="custom-payment-add-box" data-scroll-target="#custom-order-payments-block" data-custom-detail-refresh-form>
            <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
            <div class="custom-payment-entry-grid">
              <div><label><?= co_e('Kind') ?><?= customOrderHelp('payment_kind') ?></label><select name="payment_kind"
                  class="form-control form-control-sm"><?php foreach ($paymentKinds as $code => $label): ?>
                    <option value="<?= h($code) ?>"><?= co_e($label) ?></option><?php endforeach; ?>
                </select></div>
              <div><label><?= co_e('Payment ID') ?><?= customOrderHelp('paypal_transaction_id') ?></label><input type="text"
                  name="paypal_transaction_id" class="form-control form-control-sm"></div>
              <div><label><?= co_e('Amount') ?><?= customOrderHelp('payment_amount') ?></label><input type="number" step="0.01"
                  name="amount" class="form-control form-control-sm" required></div>
              <div><label><?= co_e('Currency') ?><?= customOrderHelp('payment_currency') ?></label><input type="text" name="currency"
                  class="form-control form-control-sm" value="<?= h($selectedOrder['currency']) ?>"></div>
              <div><label><?= co_e('Received at') ?><?= customOrderHelp('payment_received_at') ?></label><input type="datetime-local"
                  name="received_at" class="form-control form-control-sm custom-payment-datetime-input"></div>
              <div><label><?= co_e('Invoice') ?><?= customOrderHelp('payment_invoice') ?></label><input type="text"
                  name="invoice_number" class="form-control form-control-sm custom-payment-invoice-input"></div>
            </div>
            <div class="custom-payment-note-row">
              <div><label><?= co_e('Note') ?><?= customOrderHelp('payment_note') ?></label><input type="text" name="note" class="form-control form-control-sm"></div>
              <button type="submit" class="btn btn-outline-light btn-sm"><?= co_e('Add Payment') ?></button>
            </div>
          </form>
          <div class="custom-payment-history-box">
            <table class="table table-sm table-dark table-striped custom-mini-table custom-payment-history">
            <thead>
              <tr>
                <th><?= co_e('Kind') ?><?= customOrderHelp('payment_kind') ?></th>
                <th><?= co_e('Amount') ?><?= customOrderHelp('payment_amount') ?></th>
                <th><?= co_e('Currency') ?><?= customOrderHelp('payment_currency') ?></th>
                <th><?= co_e('Payment ID') ?><?= customOrderHelp('paypal_transaction_id') ?></th>
                <th><?= co_e('Note') ?><?= customOrderHelp('payment_note') ?></th>
                <th><?= co_e('At') ?><?= customOrderHelp('payment_received_at') ?></th>
                <th><?= co_e('Invoice') ?><?= customOrderHelp('payment_invoice') ?></th>
                <th class="text-right"></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($selectedOrder['payments'] as $payment): ?>
                <?php
                $paymentId = (int) ($payment['id'] ?? 0);
                $paymentEditFormId = 'custom-payment-edit-' . $paymentId;
                $paymentReceivedValue = '';
                if (!empty($payment['received_at'])) {
                  $paymentTimestamp = strtotime((string) $payment['received_at']);
                  if ($paymentTimestamp !== false) {
                    $paymentReceivedValue = date('Y-m-d\TH:i', $paymentTimestamp);
                  }
                }
                ?>
                <tr>
                  <td>
                    <select name="payment_kind" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm custom-payment-kind-select">
                      <?php foreach ($paymentKinds as $code => $label): ?>
                        <option value="<?= h($code) ?>" <?= strtoupper((string) ($payment['payment_kind'] ?? '')) === strtoupper((string) $code) ? 'selected' : '' ?>><?= co_e($label) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </td>
                  <td><input type="number" step="0.01" name="amount" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm custom-payment-amount-input" value="<?= h(number_format((float) ($payment['amount'] ?? 0), 2, '.', '')) ?>" required></td>
                  <td><input type="text" name="currency" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm custom-payment-currency-input" value="<?= h((string) ($payment['currency'] ?? $selectedOrder['currency'])) ?>"></td>
                  <td><input type="text" name="paypal_transaction_id" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm" value="<?= h((string) ($payment['paypal_transaction_id'] ?? '')) ?>"></td>
                  <td><input type="text" name="note" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm" value="<?= h((string) ($payment['note'] ?? '')) ?>"></td>
                  <td><input type="datetime-local" name="received_at" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm custom-payment-datetime-input custom-payment-date-input" value="<?= h($paymentReceivedValue) ?>"></td>
                  <td><input type="text" name="invoice_number" form="<?= h($paymentEditFormId) ?>" class="form-control form-control-sm custom-payment-invoice-input" value="<?= h((string) ($payment['invoice_number'] ?? '')) ?>"></td>
                  <td class="text-right">
                    <span class="custom-payment-actions">
                      <form method="post" action="scripts/custom_orders/save_payment.php" id="<?= h($paymentEditFormId) ?>" class="mb-0" data-scroll-target="#custom-order-payments-block" data-custom-detail-refresh-form>
                        <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                        <input type="hidden" name="payment_id" value="<?= (int) $paymentId ?>">
                        <button type="submit" class="btn btn-outline-success btn-xs" title="<?= co_e('Save payment') ?>"><i class="fas fa-save"></i></button>
                      </form>
                      <form method="post" action="scripts/custom_orders/delete_payment.php" class="mb-0" data-scroll-target="#custom-order-payments-block" data-custom-detail-refresh-form onsubmit="return confirm(<?= h(json_encode(co_t('Delete this payment record?'), JSON_UNESCAPED_UNICODE)) ?>);">
                        <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                        <input type="hidden" name="payment_id" value="<?= (int) $paymentId ?>">
                        <button type="submit" class="btn btn-outline-danger btn-xs" title="<?= co_e('Delete payment') ?>"><i class="fas fa-trash-alt"></i></button>
                      </form>
                    </span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
            </table>
          </div>
            </fieldset>
          </div>
        </div>

        <div id="custom-order-builder-panel" data-scroll-block class="custom-orders-panel mb-3<?= isset($invalidFields['items']) ? ' custom-panel-invalid' : '' ?>">
          <div class="panel-body">
            <div class="custom-order-section-title"><?= co_e('3. Products') ?><?= customOrderHelp('products_block') ?></div>
            <?php $itemWorkflowStatusEnabled = false; ?>
            <?php $editOptions = $editItem ? (json_decode((string) $editItem['options_json'], true) ?: []) : []; ?>
            <?php $editInternalOptions = $editItem ? (json_decode((string) ($editItem['internal_options_json'] ?? ''), true) ?: []) : []; ?>
            <?php
            $builderCategoryFields = $editItem ? customOrdersCategoryFieldsFromOptions($editOptions) : [
              'category_info' => '',
              'category_brand' => '',
              'category_model' => '',
              'category_year_range' => '',
              'category_modelcode' => '',
            ];
            if (!$editItem) {
              foreach ((array) ($selectedOrder['items'] ?? []) as $builderSourceItem) {
                $candidateCategoryFields = customOrdersCategoryFieldsFromJson((string) ($builderSourceItem['options_json'] ?? '{}'));
                if (trim((string) ($candidateCategoryFields['category_info'] ?? '')) !== '') {
                  $builderCategoryFields = $candidateCategoryFields;
                  break;
                }
              }
            }
            ?>
            <?php $currentBuilderType = $editItem ? strtoupper((string) ($editItem['item_type_code'] ?? '')) : $builderType; ?>
            <?php $currentBuilderDepartment = customOrdersItemTypeToDepartment($currentBuilderType); ?>
            <?php $editingAssignedGraphics = !$customOrdersCanManage && $customGraphicsCanEdit && $editItem && $currentBuilderType === 'G'; ?>
            <?php $currentBuilderSubcategory = $currentBuilderDepartment === 'G' ? customOrdersGraphicsSubcategoryFromItemData((string) ($editInternalOptions['_subcat'] ?? ''), (string) ($editItem['custom_label'] ?? ''), (string) ($editItem['sku'] ?? '')) : ''; ?>
            <?php $builderTitleValue = $editItem ? (string) ($editItem['title'] ?? '') : ($currentBuilderType === 'F' ? 'Fitting' : ''); ?>
            <?php $builderUnitPriceValue = $editItem ? ($editItem['unit_price'] ?? 0) : ($currentBuilderType === 'F' ? '39.90' : 0); ?>
            <?php $builderFittingDefaultAttr = !$editItem && $currentBuilderType === 'F' ? 'data-custom-fitting-default="1"' : ''; ?>
            <?php
            $builderStatusItem = [
              'item_type_code' => $currentBuilderType !== '' ? $currentBuilderType : 'G',
              'sku' => (string) ($editItem['sku'] ?? 'MANUAL'),
              'custom_label' => (string) ($editItem['custom_label'] ?? ''),
              'internal_options_json' => json_encode(['_subcat' => $currentBuilderSubcategory]),
            ];
            $builderStatusDefinitions = customOrdersItemStatusDefinitions($conn, $builderStatusItem, true);
            $builderCurrentStatus = customOrdersResolveItemStatus($conn, $builderStatusItem, (string) ($editItem['status'] ?? ''));
            if (!isset($builderStatusDefinitions[$builderCurrentStatus])) {
              $builderStatusDefinitions[$builderCurrentStatus] = ['label' => str_replace('_', ' ', $builderCurrentStatus), 'color' => '#6c757d'];
            }
            ?>
            <form method="post" action="scripts/custom_orders/save_item.php" class="custom-inline-item-edit-form custom-add-item-form" data-scroll-target="#custom-order-builder-panel" <?= $editingAssignedGraphics ? 'data-custom-assigned-graphics-form' : '' ?> <?= $customExportFormAttr ?>>
              <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
              <input type="hidden" name="custom_item_id" value="<?= (int) ($editItem['id'] ?? 0) ?>">
              <input type="hidden" name="inline_edit" value="1">
              <div class="custom-item-builder-shell">
                <div class="custom-builder-picker">
                  <div class="custom-builder-picker-label">
                    <label><?= co_e('Product Type') ?><?= customOrderHelp('item_type_code') ?></label>
                    <?php if ($editingAssignedGraphics): ?><input type="hidden" name="item_type_code" value="G"><?php endif; ?>
                    <select name="item_type_code" class="form-control form-control-sm custom-item-type-select" <?= $editingAssignedGraphics ? 'disabled' : $customExportDisabled ?>>
                      <option value=""><?= co_e('Select product type...') ?></option>
                      <?php foreach ($allowedTypes as $code => $label): ?><option value="<?= h($code) ?>" <?= ($currentBuilderType === $code) ? 'selected' : '' ?>><?= co_e($label) ?></option><?php endforeach; ?>
                    </select>
                  </div>
                  <div class="custom-builder-picker-label" data-graphics-subcategory-wrap <?= $currentBuilderDepartment === 'G' ? '' : 'hidden' ?>>
                    <label><?= co_e('Graphics subcategory') ?><?= customOrderHelp('graphics_subcategory') ?></label>
                    <select name="graphics_subcategory" class="form-control form-control-sm custom-graphics-subcategory-select" <?= $customExportDisabled ?>>
                      <option value=""><?= co_e('Graphics Kit') ?></option>
                      <?php foreach ($graphicsSubcategoryLabels as $subcatCode => $subcatLabel): ?>
                        <option value="<?= h((string) $subcatCode) ?>" <?= $currentBuilderSubcategory === (string) $subcatCode ? 'selected' : '' ?>><?= h((string) $subcatLabel) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                </div>

                <div class="custom-builder-order-shell" data-builder-body <?= $currentBuilderType === '' ? 'hidden' : '' ?>>
                  <div class="custom-builder-subtitle"><?= co_e('Core Item Row') ?></div>
                  <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0 custom-builder-order-table">
                      <tbody>
                        <tr class="item-repeat-header-row">
                          <th class="text-center"><?= co_e('Assigned') ?><?= customOrderHelp('item_assigned') ?></th>
                          <th><?= co_e('Type') ?><?= customOrderHelp('item_type_code') ?></th>
                          <th class="text-center"><?= co_e('Item name') ?><?= customOrderHelp('item_title') ?></th>
                          <th><?= co_e('Qty') ?><?= customOrderHelp('item_qty') ?></th>
                          <th><?= co_e('Price') ?><?= customOrderHelp('item_unit_price') ?></th>
                          <th><?= co_e('Category Info') ?><?= customOrderHelp('item_category') ?></th>
                          <th><?= co_e('Link') ?><?= customOrderHelp('item_link') ?></th>
                          <th class="text-center"><?= co_e('Detail') ?><?= customOrderHelp('item_detail') ?></th>
                          <th><?= co_e('Action') ?><?= customOrderHelp('item_action') ?></th>
                          <th><?= co_e('Waiting') ?><?= customOrderHelp('item_waiting') ?></th>
                          <th class="text-center"><?= co_e('Save') ?><?= customOrderHelp('item_save') ?></th>
                          <th class="text-center"><?= co_e('Delete') ?><?= customOrderHelp('item_delete') ?></th>
                        </tr>
                        <tr class="item-info-row <?= $currentBuilderType !== '' ? 'item-type-' . h($currentBuilderType) : '' ?>" data-builder-row>
                          <td class="text-center" style="width:56px;">
                            <span class="custom-builder-assigned-placeholder" title="<?= co_e('Lead owner / production assignment context') ?>">
                              <?= h($selectedOrder['owner_name'] ? strtoupper(substr((string) $selectedOrder['owner_name'], 0, 1)) : '-') ?>
                            </span>
                          </td>
                          <td class="text-center" style="width:46px;">
                            <span class="custom-builder-type-badge" data-builder-type-badge><?= h($currentBuilderType !== '' ? $currentBuilderType : '?') ?></span>
                          </td>
                          <td style="min-width:280px;">
                            <input type="text" name="title" class="form-control form-control-sm mb-1" value="<?= h($builderTitleValue) ?>" placeholder="<?= co_e('Product name') ?>" required <?= $builderFittingDefaultAttr ?> <?= $customExportDisabled ?>>
                            <div class="custom-existing-item-meta-edit">
                              <input type="text" name="sku" class="form-control form-control-sm" value="<?= h($editItem['sku'] ?? '') ?>" placeholder="SKU / MANUAL" <?= $customExportDisabled ?>>
                              <input type="text" name="custom_label" class="form-control form-control-sm" value="<?= h($editItem['custom_label'] ?? '') ?>" placeholder="<?= co_e('Custom label') ?>" <?= $customExportDisabled ?>>
                            </div>
                          </td>
                          <td style="width:72px;">
                            <input type="number" min="1" name="qty" class="form-control form-control-sm" value="<?= h($editItem['qty'] ?? 1) ?>" <?= $customExportDisabled ?>>
                          </td>
                          <td style="width:92px;">
                            <input type="number" step="0.01" name="unit_price" class="form-control form-control-sm" value="<?= h($builderUnitPriceValue) ?>" <?= $builderFittingDefaultAttr ?> <?= $customExportDisabled ?>>
                          </td>
                          <td style="min-width:220px;">
                            <?php $builderCategoryInfo = trim((string) ($builderCategoryFields['category_info'] ?? '')); ?>
                            <div data-bike-category-picker <?= isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$currentBuilderSubcategory]) ? 'hidden' : '' ?>>
                              <input type="hidden" name="category_info" value="<?= h($builderCategoryInfo) ?>">
                              <input type="hidden" name="category_brand" value="<?= h($builderCategoryFields['category_brand'] ?? '') ?>">
                              <input type="hidden" name="category_model" value="<?= h($builderCategoryFields['category_model'] ?? '') ?>">
                              <input type="hidden" name="category_year_range" value="<?= h($builderCategoryFields['category_year_range'] ?? '') ?>">
                              <input type="hidden" name="category_modelcode" value="<?= h($builderCategoryFields['category_modelcode'] ?? '') ?>">
                              <button type="button" class="btn btn-sm btn-outline-info custom-category-info-trigger<?= $builderCategoryInfo === '' ? ' is-empty' : '' ?>" title="<?= co_e('Select or change Brand, Model, Year range and Model Code') ?>" <?= $customExportDisabled ?>>
                                <span class="custom-category-info-text"><?= h($builderCategoryInfo !== '' ? $builderCategoryInfo : co_t('Select Brand / Model / Year / Model Code')) ?></span>
                                <i class="fas fa-chevron-right" aria-hidden="true"></i>
                              </button>
                            </div>
                            <div class="custom-existing-item-upsell-edit">
                              <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="is_upsell" id="is_upsell" value="1" <?= (int) ($editItem['is_upsell'] ?? 0) === 1 ? 'checked' : '' ?> <?= $customExportDisabled ?>>
                                <label class="form-check-label" for="is_upsell"><?= co_e('Upsell') ?><?= customOrderHelp('item_is_upsell') ?></label>
                              </div>
                            </div>
                          </td>
                          <td class="text-center" style="width:76px;">
                            <button type="button" class="btn btn-sm btn-outline-info custom-builder-link-btn" disabled><i class="fas fa-external-link-alt"></i></button>
                          </td>
                          <td class="text-center" style="width:92px;">
                            <button type="button" class="btn btn-xs btn-outline-info custom-builder-mini-btn" disabled><?= co_e('Detail') ?></button>
                          </td>
                          <td style="min-width:140px;">
                            <select name="item_status" class="form-control form-control-sm custom-item-status-select<?= $itemWorkflowStatusEnabled ? '' : ' is-workflow-disabled' ?>" data-status-dynamic="1" <?= $itemWorkflowStatusEnabled ? '' : 'disabled aria-disabled="true" title="' . co_e('Item workflow is disabled in Custom Orders.') . '"' ?>>
                              <?php if (!$itemWorkflowStatusEnabled): ?>
                                <option value="" data-color="#6c757d" selected><?= co_e('Disabled in Custom Orders') ?></option>
                              <?php else: ?>
                              <?php foreach ($builderStatusDefinitions as $statusCode => $statusMeta): ?>
                                <option value="<?= h($statusCode) ?>" data-color="<?= h((string) ($statusMeta['color'] ?? '')) ?>" <?= $builderCurrentStatus === $statusCode ? 'selected' : '' ?>><?= h((string) ($statusMeta['label'] ?? $statusCode)) ?></option>
                              <?php endforeach; ?>
                              <?php endif; ?>
                            </select>
                          </td>
                          <td style="min-width:170px;">
                            <div class="input-group input-group-sm mb-1">
                              <input type="text" class="form-control form-control-sm" placeholder="<?= co_e('What are we waiting for?') ?>" disabled>
                              <div class="input-group-append">
                                <button type="button" class="btn btn-outline-success" disabled><i class="fas fa-save"></i></button>
                              </div>
                            </div>
                            <input type="date" class="form-control form-control-sm" disabled>
                          </td>
                          <td class="text-center" style="width:52px;">
                            <button type="submit" data-builder-body <?= $currentBuilderType === '' ? 'hidden' : '' ?> class="btn btn-xs btn-outline-success custom-builder-mini-btn" <?= $customExportDisabled ?>><?= co_e('Save') ?></button>
                          </td>
                          <td class="text-center" style="width:58px;">
                            <button type="button" class="btn btn-xs btn-outline-danger custom-builder-mini-btn" disabled><?= co_e('Delete') ?></button>
                          </td>
                        </tr>

                        <?php foreach ($productSpecDefinitions as $departmentCode => $definitions): ?>
                          <?php
                          $subcatScopes = [''];
                          if ($departmentCode === 'G') {
                            $subcatScopes = array_merge($subcatScopes, array_keys($graphicsSubcategoryLabels));
                          }
                          ?>
                          <?php foreach ($subcatScopes as $subcatScope): ?>
                            <?php
                            $filteredDefinitions = customOrdersFilterSpecDefinitionsForBuilder($definitions, $departmentCode, (string) $subcatScope);
                            $rowVisible = $currentBuilderDepartment === $departmentCode;
                            if ($rowVisible && $departmentCode === 'G') {
                              $rowVisible = (string) $currentBuilderSubcategory === (string) $subcatScope;
                            }
                            ?>

                            <?php if ($filteredDefinitions): ?>
                              <tr class="g-item-options-row <?= $currentBuilderType !== '' ? 'item-type-' . h($currentBuilderType) : '' ?> custom-item-spec-group" data-builder-row data-department="<?= h($departmentCode) ?>" data-subcategory="<?= h((string) $subcatScope) ?>" <?= $rowVisible ? '' : 'hidden' ?>>
                                <td colspan="99">
                                  <div class="g-options-bar">
                                    <?php foreach ($filteredDefinitions as $definition): ?>
                                      <label class="product-spec-label">
                                        <span class="product-spec-label-title"><?= co_e((string) $definition['label']) ?></span>
                                        <?= customOrderRenderSpecFieldInput($conn, $definition, $editOptions, $selectedOrder) ?>
                                      </label>
                                    <?php endforeach; ?>
                                  </div>
                                </td>
                              </tr>
                            <?php endif; ?>

                            <?php if (isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$subcatScope])): ?>
                              <tr class="g-item-options-row <?= $currentBuilderType !== '' ? 'item-type-' . h($currentBuilderType) : '' ?> custom-item-spec-group" data-builder-row data-department="<?= h($departmentCode) ?>" data-subcategory="<?= h((string) $subcatScope) ?>" <?= $rowVisible ? '' : 'hidden' ?>>
                                <td colspan="99">
                                  <?= renderProductSpecProductionDescription((string) ($editOptions[PRODUCT_SPEC_PRODUCTION_DESCRIPTION_KEY] ?? ''), $customOfficialNumberLocked) ?>
                                </td>
                              </tr>
                            <?php endif; ?>
                          <?php endforeach; ?>
                        <?php endforeach; ?>

                        <tr class="item-spacer-row" aria-hidden="true">
                          <td colspan="99"></td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>

              </div>
            </form>
            <div class="custom-optical-divider"></div>

            <div class="custom-field-cluster-title"><?= co_e('Existing Items And Upsells') ?><?= customOrderHelp('products_block') ?></div>
            <div class="custom-existing-items">
              <?php
              $inlineGraphicsDefinitions = [];
              foreach (array_merge([''], array_keys($graphicsSubcategoryLabels)) as $subcategory) {
                foreach (customOrdersFilterSpecDefinitionsForBuilder($productSpecDefinitions['G'], 'G', $subcategory) as $definition) {
                  $specKey = $definition['spec_key'];
                  $inlineGraphicsDefinitions[$specKey] ??= $definition;
                  $inlineGraphicsDefinitions[$specKey]['inline_subcategories'][] = $subcategory;
                }
              }
              ?>
              <?php foreach ($selectedOrder['items'] as $item): ?>
                <?php
                $itemOptions = json_decode((string) ($item['options_json'] ?? ''), true) ?: [];
                $itemInternalOptions = json_decode((string) ($item['internal_options_json'] ?? ''), true) ?: [];
                $itemTypeCode = strtoupper((string) ($item['item_type_code'] ?? 'M'));
                $itemDepartment = customOrdersItemTypeToDepartment($itemTypeCode);
                $itemSubcategory = $itemDepartment === 'G'
                  ? customOrdersGraphicsSubcategoryFromItemData(
                    (string) ($itemInternalOptions['_subcat'] ?? ''),
                    (string) ($item['custom_label'] ?? ''),
                    (string) ($item['sku'] ?? '')
                  )
                  : '';
                $graphicsItemEditable = $customGraphicsCanEdit && $itemTypeCode === 'G';
                $itemGraphicsSubcategoryEditable = $itemTypeCode === 'G' && !$customOfficialNumberLocked
                  && ($customOrdersCanManage || $graphicsItemEditable);
                $itemDefinitions = $itemGraphicsSubcategoryEditable ? $inlineGraphicsDefinitions : customOrdersFilterSpecDefinitionsForBuilder(
                  $productSpecDefinitions[$itemDepartment] ?? [],
                  $itemDepartment,
                  $itemSubcategory
                );
                $itemDescriptionJob = isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$itemSubcategory]);
                $itemCategoryFields = customOrdersCategoryFieldsFromOptions($itemOptions);
                $itemCategoryInfo = trim((string) ($itemCategoryFields['category_info'] ?? ''));
                $itemStatusDefinitions = customOrdersItemStatusDefinitions($conn, $item, true);
                $itemCurrentStatus = customOrdersResolveItemStatus($conn, $item, (string) ($item['status'] ?? ''));
                if (!isset($itemStatusDefinitions[$itemCurrentStatus])) {
                  $itemStatusDefinitions[$itemCurrentStatus] = ['label' => str_replace('_', ' ', $itemCurrentStatus), 'color' => '#6c757d'];
                }
                $itemModalId = 'custom-item-modal-' . (int) $item['id'];
                $itemEditFormId = 'custom-item-inline-edit-' . (int) $item['id'];
                $itemDeleteFormId = 'custom-item-inline-delete-' . (int) $item['id'];
                $itemAssignment = is_array($item['assignment'] ?? null) ? $item['assignment'] : null;
                $itemAssignmentEmployeeId = (int) ($itemAssignment['employee_id'] ?? 0);
                $itemAssignmentName = trim((string) ($itemAssignment['employee_name'] ?? ''));
                $itemAssignmentPhoto = trim((string) ($itemAssignment['employee_photo'] ?? ''));
                $itemAssignmentInitials = '';
                foreach (preg_split('/\s+/', $itemAssignmentName) as $assignmentNamePart) {
                  if ($assignmentNamePart !== '') {
                    $itemAssignmentInitials .= mb_strtoupper(mb_substr($assignmentNamePart, 0, 1));
                  }
                }
                $itemAssignmentInitials = mb_substr($itemAssignmentInitials, 0, 2);
                ?>
                <form method="post" action="scripts/custom_orders/save_item.php" id="<?= h($itemEditFormId) ?>" class="mb-0 custom-inline-item-edit-form" data-scroll-target="#custom-order-builder-panel" <?= $graphicsItemEditable ? 'data-custom-assigned-graphics-form' : '' ?> <?= $customExportFormAttr ?>>
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <input type="hidden" name="custom_item_id" value="<?= (int) $item['id'] ?>">
                  <input type="hidden" name="item_type_code" value="<?= h($itemTypeCode) ?>">
                  <input type="hidden" name="inline_edit" value="1">
                  <?php if ($itemDepartment === 'G' && !$itemGraphicsSubcategoryEditable): ?><input type="hidden" name="graphics_subcategory" value="<?= h($itemSubcategory) ?>"><?php endif; ?>
                <div class="custom-builder-order-shell">
                  <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0 custom-builder-order-table">
                      <tbody>
                        <tr class="item-repeat-header-row">
                          <th class="text-center"><?= co_e('Assigned') ?><?= customOrderHelp('item_assigned') ?></th>
                          <th><?= co_e('Type') ?><?= customOrderHelp('item_type_code') ?></th>
                          <th class="text-center"><?= co_e('Item name') ?><?= customOrderHelp('item_title') ?></th>
                          <th><?= co_e('Qty') ?><?= customOrderHelp('item_qty') ?></th>
                          <th><?= co_e('Price') ?><?= customOrderHelp('item_unit_price') ?></th>
                          <th><?= co_e('Category Info') ?><?= customOrderHelp('item_category') ?></th>
                          <th><?= co_e('Link') ?><?= customOrderHelp('item_link') ?></th>
                          <th class="text-center"><?= co_e('Detail') ?><?= customOrderHelp('item_detail') ?></th>
                          <th><?= co_e('Action') ?><?= customOrderHelp('item_action') ?></th>
                          <th><?= co_e('Waiting') ?><?= customOrderHelp('item_waiting') ?></th>
                          <th class="text-center"><?= co_e('Save') ?><?= customOrderHelp('item_save') ?></th>
                          <th class="text-center"><?= co_e('Delete') ?><?= customOrderHelp('item_delete') ?></th>
                        </tr>
                        <tr class="item-info-row item-type-<?= h($itemTypeCode) ?>">
                          <td class="text-center" style="width:74px;">
                            <span class="custom-item-assignment-cell">
                              <?php if ($itemAssignmentEmployeeId > 0): ?>
                                <?php if ($itemAssignmentPhoto !== ''): ?>
                                  <img src="images/<?= h($itemAssignmentPhoto) ?>" class="custom-order-item-assignee-avatar" alt="<?= h($itemAssignmentName ?: co_t('Assigned')) ?>" title="<?= h($itemAssignmentName ?: co_t('Assigned')) ?>">
                                <?php else: ?>
                                  <span class="custom-order-item-assignee-fallback" title="<?= h($itemAssignmentName ?: co_t('Assigned')) ?>"><?= h($itemAssignmentInitials !== '' ? $itemAssignmentInitials : '?') ?></span>
                                <?php endif; ?>
                              <?php else: ?>
                                <span class="text-muted">—</span>
                              <?php endif; ?>
                            </span>
                          </td>
                          <td class="text-center" style="width:46px;">
                            <span class="custom-builder-type-badge"><?= h($itemTypeCode) ?></span>
                            <?php if ($itemDescriptionJob && !$itemGraphicsSubcategoryEditable): ?><div class="small mt-1"><?= h($graphicsSubcategoryLabels[$itemSubcategory]) ?></div><?php endif; ?>
                          </td>
                          <td style="min-width:280px;">
                            <input type="text" name="title" class="form-control form-control-sm mb-1" value="<?= h($item['title']) ?>" placeholder="<?= co_e('Product name') ?>" required <?= $customExportDisabled ?>>
                            <div class="custom-existing-item-meta-edit">
                              <input name="sku" class="form-control form-control-sm" value="<?= h($item['sku'] ?: 'MANUAL') ?>" placeholder="SKU" <?= $customExportDisabled ?>>
                              <input name="custom_label" class="form-control form-control-sm" value="<?= h($item['custom_label']) ?>" placeholder="<?= co_e('Custom label') ?>" <?= $customExportDisabled ?>>
                            </div>
                            <?php if ($itemGraphicsSubcategoryEditable): ?>
                              <label class="d-flex flex-wrap align-items-center mt-1 mb-0">
                                <span class="small mr-2"><?= co_e('Graphics subcategory') ?></span>
                                <select name="graphics_subcategory" class="form-control form-control-sm w-auto custom-graphics-subcategory-select" data-inline-graphics-subcategory>
                                  <option value=""><?= co_e('Graphics Kit') ?></option>
                                  <?php foreach ($graphicsSubcategoryLabels as $subcatCode => $subcatLabel): ?>
                                    <option value="<?= h($subcatCode) ?>" <?= $itemSubcategory === $subcatCode ? 'selected' : '' ?>><?= h($subcatLabel) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </label>
                            <?php endif; ?>
                          </td>
                          <td style="width:72px;"><input type="number" min="1" name="qty" class="form-control form-control-sm" value="<?= (int) $item['qty'] ?>" <?= $customExportDisabled ?>></td>
                          <td style="width:92px;"><input type="number" step="0.01" name="unit_price" class="form-control form-control-sm" value="<?= number_format((float) $item['unit_price'], 2, '.', '') ?>" <?= $customExportDisabled ?>></td>
                          <td style="min-width:220px;">
                            <?php if (!$itemDescriptionJob || $itemGraphicsSubcategoryEditable): ?>
                              <div data-bike-category-picker <?= $itemDescriptionJob ? 'hidden' : '' ?>>
                                <input type="hidden" name="category_info" value="<?= h($itemCategoryInfo) ?>">
                                <input type="hidden" name="category_brand" value="<?= h($itemCategoryFields['category_brand'] ?? '') ?>">
                                <input type="hidden" name="category_model" value="<?= h($itemCategoryFields['category_model'] ?? '') ?>">
                                <input type="hidden" name="category_year_range" value="<?= h($itemCategoryFields['category_year_range'] ?? '') ?>">
                                <input type="hidden" name="category_modelcode" value="<?= h($itemCategoryFields['category_modelcode'] ?? '') ?>">
                                <button type="button" class="btn btn-sm btn-outline-info custom-category-info-trigger<?= $itemCategoryInfo === '' ? ' is-empty' : '' ?>" title="<?= co_e('Select or change Brand, Model, Year range and Model Code') ?>" <?= $customExportDisabled ?>>
                                  <span class="custom-category-info-text"><?= h($itemCategoryInfo !== '' ? $itemCategoryInfo : co_t('Select Brand / Model / Year / Model Code')) ?></span>
                                  <i class="fas fa-chevron-right" aria-hidden="true"></i>
                                </button>
                              </div>
                            <?php endif; ?>
                            <div class="custom-existing-item-upsell-edit">
                              <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="is_upsell" id="inline-upsell-<?= (int) $item['id'] ?>" value="1" <?= (int) $item['is_upsell'] === 1 ? 'checked' : '' ?> <?= $customExportDisabled ?>><label class="form-check-label" for="inline-upsell-<?= (int) $item['id'] ?>"><?= co_e('Upsell') ?><?= customOrderHelp('item_is_upsell') ?></label></div>
                            </div>
                          </td>
                          <td class="text-center" style="width:76px;"><button type="button" class="btn btn-sm btn-outline-info custom-builder-link-btn" disabled><i class="fas fa-external-link-alt"></i></button></td>
                          <td class="text-center" style="width:92px;"><button type="button" class="btn btn-xs btn-outline-info custom-builder-mini-btn" data-toggle="modal" data-target="#<?= h($itemModalId) ?>"><?= co_e('Detail') ?></button></td>
                          <td style="min-width:160px;">
                            <select name="item_status" class="form-control form-control-sm custom-item-status-select<?= $itemWorkflowStatusEnabled ? '' : ' is-workflow-disabled' ?>" <?= $itemWorkflowStatusEnabled ? '' : 'disabled aria-disabled="true" title="' . co_e('Item workflow is disabled in Custom Orders.') . '"' ?>>
                              <?php if (!$itemWorkflowStatusEnabled): ?>
                                <option value="" data-color="#6c757d" selected><?= co_e('Disabled in Custom Orders') ?></option>
                              <?php else: ?>
                              <?php foreach ($itemStatusDefinitions as $statusCode => $statusMeta): ?>
                                <option value="<?= h($statusCode) ?>" data-color="<?= h((string) ($statusMeta['color'] ?? '')) ?>" <?= $itemCurrentStatus === $statusCode ? 'selected' : '' ?>><?= h((string) ($statusMeta['label'] ?? $statusCode)) ?></option>
                              <?php endforeach; ?>
                              <?php endif; ?>
                            </select>
                          </td>
                          <td style="min-width:170px;">
                            <div class="input-group input-group-sm mb-1"><input class="form-control form-control-sm" placeholder="<?= co_e('What are we waiting for?') ?>" disabled><div class="input-group-append"><button type="button" class="btn btn-outline-success" disabled><i class="fas fa-save"></i></button></div></div>
                            <input type="date" class="form-control form-control-sm" disabled>
                          </td>
                          <td class="text-center" style="width:58px;">
                            <button type="submit" class="btn btn-xs btn-outline-success" <?= $customExportDisabled ?>><?= co_e('Save') ?></button>
                          </td>
                          <td class="text-center" style="width:62px;">
                            <?php if ($customOrdersCanDeleteItems): ?><button type="submit" form="<?= h($itemDeleteFormId) ?>" class="btn btn-xs btn-outline-danger" <?= $customExportDisabled ?>><?= co_e('Delete') ?></button><?php else: ?><button type="button" class="btn btn-xs btn-outline-danger" disabled title="<?= co_e('No permission to delete custom order items') ?>"><?= co_e('Delete') ?></button><?php endif; ?>
                          </td>
                        </tr>

                        <?php if ($itemDefinitions): ?>
                          <tr class="g-item-options-row item-type-<?= h($itemTypeCode) ?>">
                            <td colspan="99"><div class="g-options-bar">
                              <?php foreach ($itemDefinitions as $itemDefinition): ?>
                                <?php $subcategories = $itemDefinition['inline_subcategories'] ?? null; ?>
                                <label class="product-spec-label" <?php if ($subcategories !== null): ?>data-graphics-subcategories="<?= h(implode('|', $subcategories)) ?>" <?= in_array($itemSubcategory, $subcategories, true) ? '' : 'hidden' ?><?php endif; ?>>
                                  <span class="product-spec-label-title"><?= co_e((string) $itemDefinition['label']) ?></span>
                                  <?= customOrderRenderSpecFieldInput($conn, $itemDefinition, $itemOptions, $selectedOrder) ?>
                                </label>
                              <?php endforeach; ?>
                            </div></td>
                          </tr>
                        <?php endif; ?>

                        <?php if ($itemDescriptionJob || $itemGraphicsSubcategoryEditable): ?>
                          <tr class="g-item-options-row item-type-<?= h($itemTypeCode) ?>"
                              data-graphics-subcategories="<?= h(implode('|', array_keys(GRAPHICS_DESCRIPTION_SUBCATEGORIES))) ?>" <?= $itemDescriptionJob ? '' : 'hidden' ?>>
                            <td colspan="99"><?= renderProductSpecProductionDescription((string) ($itemOptions[PRODUCT_SPEC_PRODUCTION_DESCRIPTION_KEY] ?? ''), $customOfficialNumberLocked) ?></td>
                          </tr>
                        <?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
                </form>
                <form method="post" action="scripts/custom_orders/delete_item.php" id="<?= h($itemDeleteFormId) ?>" class="d-none" data-scroll-target="#custom-order-builder-panel" onsubmit="return confirm(<?= h(json_encode(co_t('Delete this custom order item?'), JSON_UNESCAPED_UNICODE)) ?>);" <?= $customExportFormAttr ?>>
                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                  <input type="hidden" name="custom_item_id" value="<?= (int) $item['id'] ?>">
                </form>
              <?php endforeach; ?>
              <?php if (empty($selectedOrder['items'])): ?><div class="text-muted"><?= co_e('No products added yet.') ?></div><?php endif; ?>
            </div>

            <?php foreach ($selectedOrder['items'] as $item): ?>
              <?php $modalItemTypeCode = strtoupper(trim((string) ($item['item_type_code'] ?? ''))); ?>
              <?php $itemOptions = json_decode((string) ($item['options_json'] ?? ''), true) ?: []; ?>
              <?php $itemCategoryInfo = trim((string) (customOrdersCategoryFieldsFromOptions($itemOptions)['category_info'] ?? '')); ?>
              <?php
              $modalSubcategory = $modalItemTypeCode === 'G' ? ordersResolveGraphicsSubcategory($item) : '';
              $modalDescriptionJob = isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$modalSubcategory]);
              $itemSpecificationRows = customOrderItemSpecificationRows(
                $conn,
                $modalItemTypeCode,
                $itemOptions,
                $modalSubcategory
              );
              ?>
              <?php $itemModalId = 'custom-item-modal-' . (int) $item['id']; ?>
              <div class="modal fade custom-item-modal item-type-<?= h($modalItemTypeCode) ?>" id="<?= h($itemModalId) ?>" tabindex="-1" role="dialog"
                aria-hidden="true">
                <div class="modal-dialog modal-lg" role="document">
                  <div class="modal-content">
                    <div class="modal-header">
                      <div>
                        <h5 class="modal-title">
                          <span class="custom-item-modal-icon"><i class="fas fa-box-open" aria-hidden="true"></i></span>
                          <span><?= h($item['title']) ?></span>
                        </h5>
                        <div class="modal-subtitle">
                          <span class="custom-item-type-chip"><?= h($modalItemTypeCode !== '' ? $modalItemTypeCode : '-') ?></span>
                          <span><?= h($modalDescriptionJob ? $graphicsSubcategoryLabels[$modalSubcategory] : co_t('Custom item detail')) ?></span>
                        </div>
                      </div>
                      <button type="button" class="close text-white" data-dismiss="modal" aria-label="<?= co_e('Close') ?>">
                        <span aria-hidden="true">&times;</span>
                      </button>
                    </div>
                    <div class="modal-body">
                      <div class="custom-item-summary">
                        <div class="custom-item-summary-card">
                          <div class="custom-item-summary-card-label"><?= co_e('Type') ?></div>
                          <div class="custom-item-summary-card-value"><?= h($item['item_type_code']) ?></div>
                        </div>
                        <div class="custom-item-summary-card">
                          <div class="custom-item-summary-card-label">SKU</div>
                          <div class="custom-item-summary-card-value"><?= h($item['sku'] ?: '-') ?></div>
                        </div>
                        <div class="custom-item-summary-card">
                          <div class="custom-item-summary-card-label"><?= co_e('Qty') ?></div>
                          <div class="custom-item-summary-card-value"><?= (int) $item['qty'] ?></div>
                        </div>
                        <div class="custom-item-summary-card">
                          <div class="custom-item-summary-card-label"><?= co_e('Unit price') ?></div>
                          <div class="custom-item-summary-card-value"><?= number_format((float) $item['unit_price'], 2) ?>
                          </div>
                        </div>
                      </div>

                      <div class="custom-item-sections">
                        <div class="custom-item-section">
                          <div class="custom-item-section-title"><i class="fas fa-info-circle" aria-hidden="true"></i><span><?= co_e('Core Info') ?></span></div>
                          <div class="custom-item-detail-grid">
                            <div class="custom-item-detail-row is-full">
                              <div class="custom-item-detail-label"><?= co_e('Title') ?></div>
                              <div class="custom-item-detail-value"><?= h($item['title']) ?></div>
                            </div>
                            <div class="custom-item-detail-row is-full">
                              <div class="custom-item-detail-label"><?= co_e('Custom label') ?></div>
                              <div class="custom-item-detail-value"><?= h($item['custom_label'] ?: '-') ?></div>
                            </div>
                            <?php if (!$modalDescriptionJob): ?>
                              <div class="custom-item-detail-row is-full">
                                <div class="custom-item-detail-label"><?= co_e('Category info') ?></div>
                                <div class="custom-item-detail-value"><?= h($itemCategoryInfo ?: '-') ?></div>
                              </div>
                              <div class="custom-item-detail-row">
                                <div class="custom-item-detail-label"><?= co_e('Rider name') ?></div>
                                <div class="custom-item-detail-value"><?= h((string) ($itemOptions['name'] ?? '-')) ?></div>
                              </div>
                              <div class="custom-item-detail-row">
                                <div class="custom-item-detail-label"><?= co_e('Rider number') ?></div>
                                <div class="custom-item-detail-value"><?= h((string) ($itemOptions['number'] ?? '-')) ?></div>
                              </div>
                            <?php endif; ?>
                          </div>
                        </div>

                        <div class="custom-item-section">
                          <div class="custom-item-section-title"><i class="fas fa-tags" aria-hidden="true"></i><span><?= co_e('Sales Flags') ?></span></div>
                          <div class="custom-item-meta-list">
                            <div class="custom-item-meta-pill">
                              <strong><?= co_e('Upsell') ?></strong><span><?= (int) $item['is_upsell'] === 1 ? co_t('Yes') : co_t('No') ?></span></div>
                            <div class="custom-item-meta-pill"><strong><?= co_e('Upsell source') ?></strong><span><?= h((string) ($item['upsell_source'] ?? '-')) ?></span></div>
                          </div>
                        </div>
                      </div>

                      <div class="custom-item-sections mt-3">
                        <div class="custom-item-section">
                          <div class="custom-item-section-title"><i class="fas fa-sliders-h" aria-hidden="true"></i><span><?= co_e('Specification') ?></span></div>
                          <div class="custom-item-detail-grid">
                            <?php if ($itemSpecificationRows): ?>
                              <?php foreach ($itemSpecificationRows as $specRow): ?>
                                <div class="custom-item-detail-row">
                                  <div class="custom-item-detail-label"><?= co_e((string) ($specRow['label'] ?? '')) ?></div>
                                  <div class="custom-item-detail-value"><?= h((string) ($specRow['value'] ?? '-')) ?></div>
                                </div>
                              <?php endforeach; ?>
                            <?php else: ?>
                              <div class="custom-item-detail-row is-full">
                                <div class="custom-item-detail-label"><?= co_e('Specification') ?></div>
                                <div class="custom-item-detail-value">-</div>
                              </div>
                            <?php endif; ?>
                          </div>
                        </div>

                        <?php if ($modalDescriptionJob): ?>
                          <div class="custom-item-section">
                            <div class="custom-item-section-title"><i class="fas fa-pen" aria-hidden="true"></i><span><?= co_e('Production description') ?></span></div>
                            <div class="custom-item-note-box"><?= customOrderFormatMultiline((string) ($itemOptions[PRODUCT_SPEC_PRODUCTION_DESCRIPTION_KEY] ?? '')) ?></div>
                          </div>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div class="modal-footer">
                      <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal"><?= co_e('Close') ?></button>
                    </div>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>

            <div class="modal fade custom-category-picker-modal" tabindex="-1" role="dialog" aria-hidden="true" data-category-picker-modal>
              <div class="modal-dialog modal-lg" role="document">
                <div class="modal-content">
                  <div class="modal-header">
                    <div>
                      <h5 class="modal-title mb-1"><?= co_e('Select Category Info') ?></h5>
                      <div class="small text-muted"><?= co_e('Choose compatibility in the same order as in Product Chart.') ?></div>
                    </div>
                    <button type="button" class="close text-white" data-dismiss="modal" aria-label="<?= co_e('Close') ?>"><span aria-hidden="true">&times;</span></button>
                  </div>
                  <div class="modal-body">
                    <div class="custom-category-picker-steps">
                      <div class="custom-category-picker-step">
                        <label><span class="custom-category-picker-step-number">1</span> <?= co_e('Brand') ?><?= customOrderHelp('category_brand') ?></label>
                        <select class="form-control form-control-sm" data-category-brand>
                          <option value=""><?= co_e('Loading brands...') ?></option>
                        </select>
                      </div>
                      <div class="custom-category-picker-step">
                        <label><span class="custom-category-picker-step-number">2</span> <?= co_e('Model') ?><?= customOrderHelp('category_model') ?></label>
                        <select class="form-control form-control-sm" data-category-model disabled>
                          <option value=""><?= co_e('Select brand first') ?></option>
                        </select>
                      </div>
                      <div class="custom-category-picker-step">
                        <label><span class="custom-category-picker-step-number">3</span> <?= co_e('Year range / Model Code') ?><?= customOrderHelp('category_year_range') ?></label>
                        <select class="form-control form-control-sm" data-category-year disabled>
                          <option value=""><?= co_e('Select model first') ?></option>
                        </select>
                      </div>
                    </div>
                    <div class="custom-category-picker-preview" data-category-preview><?= co_e('Select Brand, Model and Year range to load Model Code.') ?></div>
                    <div class="small text-danger mt-2" data-category-error hidden></div>
                  </div>
                  <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-danger mr-auto" data-category-clear><?= co_e('Clear Category Info') ?></button>
                    <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal"><?= co_e('Cancel') ?></button>
                    <button type="button" class="btn btn-sm btn-success" data-category-apply disabled><?= co_e('Apply') ?></button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <?php
        $notesDefaultExpanded = !empty($customOrderSectionDefaults['notes']);
        $visibleDiscussionNotes = array_values(array_filter(
          (array) ($selectedOrder['notes'] ?? []),
          static function (array $note) use ($customOrdersCanViewNoteAudit, $focusNoteId): bool {
            return $customOrdersCanViewNoteAudit
              || empty($note['deleted_at'])
              || (int) ($note['id'] ?? 0) === $focusNoteId;
          }
        ));
        ?>
        <div id="custom-order-notes-panel" data-scroll-block data-custom-collapsible-panel data-section-key="notes" data-order-id="<?= (int) $selectedOrder['id'] ?>" data-focus-note-id="<?= (int) $focusNoteId ?>" data-default-expanded="<?= $notesDefaultExpanded ? '1' : '0' ?>" class="custom-orders-panel custom-collapsible-panel mb-3<?= $notesDefaultExpanded ? ' is-expanded' : '' ?>">
          <button type="button" class="custom-collapsible-toggle" data-custom-collapsible-toggle aria-expanded="<?= $notesDefaultExpanded ? 'true' : 'false' ?>">
            <span class="custom-collapsible-toggle-title"><i class="fas fa-comment-alt" aria-hidden="true"></i><?= co_e('4. Append-Only Notes') ?><?= customOrderHelp('notes_block') ?></span>
            <span class="custom-collapsible-toggle-meta">
              <span class="badge badge-info"><?= count($visibleDiscussionNotes) ?></span>
              <span><?= co_e('messages') ?></span>
              <i class="fas fa-chevron-down custom-collapsible-toggle-chevron" aria-hidden="true"></i>
            </span>
          </button>
          <div class="panel-body custom-collapsible-body" data-custom-collapsible-body <?= $notesDefaultExpanded ? '' : 'hidden' ?>>
            <?php
            $rootNotes = [];
            $noteReplies = [];
            foreach ($visibleDiscussionNotes as $discussionNote) {
              $discussionNoteId = (int) ($discussionNote['id'] ?? 0);
              $discussionParentId = (int) ($discussionNote['parent_note_id'] ?? 0);
              if ($discussionParentId > 0) {
                $noteReplies[$discussionParentId][] = $discussionNote;
              } else {
                $rootNotes[$discussionNoteId] = $discussionNote;
              }
            }
            foreach ($noteReplies as $discussionParentId => $orphanCheckReplies) {
              if (!isset($rootNotes[$discussionParentId])) {
                foreach ($orphanCheckReplies as $orphanReply) {
                  $rootNotes[(int) ($orphanReply['id'] ?? 0)] = $orphanReply;
                }
                unset($noteReplies[$discussionParentId]);
              }
            }
            ?>
            <div class="custom-notes-timeline">
              <?php foreach ($rootNotes as $noteId => $note): ?>
                <?php
                $replyFormId = 'custom-note-reply-' . (int) $noteId;
                $editFormId = 'custom-note-edit-' . (int) $noteId;
                $noteIsDeleted = !empty($note['deleted_at']);
                $noteCanModify = !$noteIsDeleted && ($customOrdersCanManage || (int) ($note['created_by'] ?? 0) === $customOrdersCurrentUserId);
                $noteAuditRevisions = (array) (($selectedOrder['note_revisions'] ?? [])[(int) $noteId] ?? []);
                $noteHasReply = !empty($noteReplies[$noteId]);
                ?>
                <div class="custom-note-thread">
                  <article id="custom-note-<?= (int) $noteId ?>" class="custom-note-entry<?= $noteIsDeleted ? ' is-deleted' : '' ?>">
                    <div><?= customOrderNoteAuthorAvatar($note) ?></div>
                    <div class="custom-note-entry-content">
                      <div class="custom-note-entry-meta">
                        <span><?= h((string) ($note['created_at'] ?? '')) ?></span>
                        <span class="custom-note-entry-actions">
                          <?php if (!empty($note['updated_at'])): ?><span class="custom-note-audit-badge"><?= co_e('Edited') ?></span><?php endif; ?>
                          <?php if ($noteIsDeleted): ?><span class="custom-note-audit-badge is-deleted"><?= co_e('Deleted') ?></span><?php endif; ?>
                          <?php if (!$noteIsDeleted && !$noteHasReply): ?><button type="button" class="custom-note-reply-button" data-note-reply-toggle data-reply-form="#<?= h($replyFormId) ?>"><?= co_e('Reply') ?></button><?php endif; ?>
                          <?php if ($noteCanModify): ?>
                            <button type="button" class="custom-note-reply-button" data-note-edit-toggle data-edit-form="#<?= h($editFormId) ?>"><?= co_e('Edit') ?></button>
                            <form method="post" action="scripts/custom_orders/delete_note.php" data-scroll-target="#custom-order-notes-panel" onsubmit="return confirm(<?= h(json_encode(co_t('Delete this note?'), JSON_UNESCAPED_UNICODE)) ?>);">
                              <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                              <input type="hidden" name="note_id" value="<?= (int) $noteId ?>">
                              <button type="submit" class="custom-note-reply-button text-danger"><?= co_e('Delete') ?></button>
                            </form>
                          <?php endif; ?>
                        </span>
                      </div>
                      <div class="custom-note-entry-body"><?= h($noteIsDeleted && !$customOrdersCanViewNoteAudit ? co_t('This note was deleted.') : (string) ($note['note_body'] ?? '')) ?></div>
                      <?php if ($noteCanModify): ?>
                        <form method="post" action="scripts/custom_orders/edit_note.php" id="<?= h($editFormId) ?>" class="custom-note-edit-form" data-scroll-target="#custom-order-notes-panel" hidden>
                          <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                          <input type="hidden" name="note_id" value="<?= (int) $noteId ?>">
                          <textarea name="note_body" rows="3" class="form-control form-control-sm" required><?= h((string) ($note['note_body'] ?? '')) ?></textarea>
                          <div class="custom-note-reply-actions">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-note-edit-cancel><?= co_e('Cancel') ?></button>
                            <button type="submit" class="btn btn-outline-warning btn-sm"><?= co_e('Save edit') ?></button>
                          </div>
                        </form>
                      <?php endif; ?>
                      <?php if ($customOrdersCanViewNoteAudit): ?><?= customOrderNoteAuditHistoryHtml($noteAuditRevisions) ?><?php endif; ?>
                    </div>
                  </article>

                  <?php if (!empty($noteReplies[$noteId])): ?>
                    <div class="custom-note-replies">
                      <?php foreach ($noteReplies[$noteId] as $reply): ?>
                        <?php
                        $replyId = (int) ($reply['id'] ?? 0);
                        $replyEditFormId = 'custom-note-edit-' . $replyId;
                        $replyIsDeleted = !empty($reply['deleted_at']);
                        $replyCanModify = !$replyIsDeleted && ($customOrdersCanManage || (int) ($reply['created_by'] ?? 0) === $customOrdersCurrentUserId);
                        $replyAuditRevisions = (array) (($selectedOrder['note_revisions'] ?? [])[$replyId] ?? []);
                        ?>
                        <div class="custom-note-reply-wrap">
                          <article id="custom-note-<?= $replyId ?>" class="custom-note-entry is-reply<?= $replyIsDeleted ? ' is-deleted' : '' ?>">
                            <div><?= customOrderNoteAuthorAvatar($reply) ?></div>
                            <div class="custom-note-entry-content">
                              <div class="custom-note-entry-meta">
                                <span><?= h((string) ($reply['created_at'] ?? '')) ?></span>
                                <span class="custom-note-entry-actions">
                                  <?php if (!empty($reply['updated_at'])): ?><span class="custom-note-audit-badge"><?= co_e('Edited') ?></span><?php endif; ?>
                                  <?php if ($replyIsDeleted): ?><span class="custom-note-audit-badge is-deleted"><?= co_e('Deleted') ?></span><?php endif; ?>
                                  <?php if ($replyCanModify): ?>
                                    <button type="button" class="custom-note-reply-button" data-note-edit-toggle data-edit-form="#<?= h($replyEditFormId) ?>"><?= co_e('Edit') ?></button>
                                    <form method="post" action="scripts/custom_orders/delete_note.php" data-scroll-target="#custom-order-notes-panel" onsubmit="return confirm(<?= h(json_encode(co_t('Delete this reply?'), JSON_UNESCAPED_UNICODE)) ?>);">
                                      <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                                      <input type="hidden" name="note_id" value="<?= $replyId ?>">
                                      <button type="submit" class="custom-note-reply-button text-danger"><?= co_e('Delete') ?></button>
                                    </form>
                                  <?php endif; ?>
                                </span>
                              </div>
                              <div class="custom-note-entry-body"><?= h($replyIsDeleted && !$customOrdersCanViewNoteAudit ? co_t('This reply was deleted.') : (string) ($reply['note_body'] ?? '')) ?></div>
                              <?php if ($replyCanModify): ?>
                                <form method="post" action="scripts/custom_orders/edit_note.php" id="<?= h($replyEditFormId) ?>" class="custom-note-edit-form" data-scroll-target="#custom-order-notes-panel" hidden>
                                  <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                                  <input type="hidden" name="note_id" value="<?= $replyId ?>">
                                  <textarea name="note_body" rows="3" class="form-control form-control-sm" required><?= h((string) ($reply['note_body'] ?? '')) ?></textarea>
                                  <div class="custom-note-reply-actions">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-note-edit-cancel><?= co_e('Cancel') ?></button>
                                    <button type="submit" class="btn btn-outline-warning btn-sm"><?= co_e('Save edit') ?></button>
                                  </div>
                                </form>
                              <?php endif; ?>
                              <?php if ($customOrdersCanViewNoteAudit): ?><?= customOrderNoteAuditHistoryHtml($replyAuditRevisions) ?><?php endif; ?>
                            </div>
                          </article>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>

                  <?php if (!$noteIsDeleted && !$noteHasReply): ?>
                  <form method="post" action="scripts/custom_orders/save_note.php" id="<?= h($replyFormId) ?>" class="custom-note-reply-form" data-scroll-target="#custom-order-notes-panel" hidden>
                    <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                    <input type="hidden" name="parent_note_id" value="<?= (int) $noteId ?>">
                    <label><?= co_e('Reply') ?><?= customOrderHelp('note_body') ?></label>
                    <textarea name="note_body" rows="2" class="form-control form-control-sm" placeholder="<?= co_e('Write a reply...') ?>" required></textarea>
                    <div class="custom-note-reply-actions">
                      <button type="button" class="btn btn-outline-secondary btn-sm" data-note-reply-cancel><?= co_e('Cancel') ?></button>
                      <button type="submit" class="btn btn-outline-info btn-sm"><?= co_e('Submit') ?></button>
                    </div>
                  </form>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
              <?php if (!$rootNotes): ?><div class="text-muted"><?= co_e('No notes yet. Start the discussion below.') ?></div><?php endif; ?>
            </div>

            <form method="post" action="scripts/custom_orders/save_note.php" class="custom-note-compose" data-scroll-target="#custom-order-notes-panel">
              <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
              <label><?= co_e('New note') ?><?= customOrderHelp('note_body') ?></label>
              <textarea name="note_body" rows="3" class="form-control form-control-sm" placeholder="<?= co_e('Write a new message...') ?>" required></textarea>
              <div class="custom-note-compose-actions"><button type="submit" class="btn btn-outline-light btn-sm"><?= co_e('Submit') ?></button></div>
            </form>
          </div>
        </div>

        <?php $followupsDefaultExpanded = !empty($customOrderSectionDefaults['followups']); ?>
        <div id="custom-order-service-panel" data-scroll-block data-custom-collapsible-panel data-section-key="followups" data-order-id="<?= (int) $selectedOrder['id'] ?>" data-default-expanded="<?= $followupsDefaultExpanded ? '1' : '0' ?>" class="custom-orders-panel custom-order-block custom-collapsible-panel<?= $followupsDefaultExpanded ? ' is-expanded' : '' ?>">
          <button type="button" class="custom-collapsible-toggle" data-custom-collapsible-toggle aria-expanded="<?= $followupsDefaultExpanded ? 'true' : 'false' ?>">
            <span class="custom-collapsible-toggle-title"><i class="fas fa-comments" aria-hidden="true"></i><?= co_e('Contact Attempts And Follow-ups') ?><?= customOrderHelp('followups_block') ?></span>
            <span class="custom-collapsible-toggle-meta">
              <span class="badge badge-info"><?= count((array) ($selectedOrder['followups'] ?? [])) ?></span>
              <span><?= co_e('records') ?></span>
              <?php if (!empty($selectedOrder['next_followup_at'])): ?><span><?= co_e('Next:') ?> <?= h(date('d.m.Y H:i', strtotime((string) $selectedOrder['next_followup_at']))) ?></span><?php endif; ?>
              <i class="fas fa-chevron-down custom-collapsible-toggle-chevron" aria-hidden="true"></i>
            </span>
          </button>
          <div class="panel-body custom-collapsible-body" data-custom-collapsible-body <?= $followupsDefaultExpanded ? '' : 'hidden' ?>>
            <fieldset class="custom-field-cluster" id="custom-order-followups-block" data-scroll-block <?= $customExportDisabled ?>>
              <legend class="custom-field-cluster-title"><?= co_e('Follow-up Details') ?><?= customOrderHelp('followups_block') ?></legend>
              <?php $deadOrderLocked = !empty($selectedOrder['exported_at']) || !empty($selectedOrder['production_order_id']) || (string) ($selectedOrder['status'] ?? '') === 'EXPORTED'; ?>
              <div class="custom-followup-layout">
                <div class="custom-followup-card">
                  <div class="custom-followup-card-title"><?= co_e('Follow-up Status') ?></div>
                  <form method="post" action="scripts/custom_orders/save_order.php" data-scroll-target="#custom-order-followups-block">
                    <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                    <input type="hidden" name="dead_order_flag" value="<?= $deadOrderLocked ? (int) $selectedOrder['dead_order_flag'] : 0 ?>">
                    <div class="custom-followup-status-controls">
                      <div><label><?= co_e('Next follow-up') ?><?= customOrderHelp('next_followup_at') ?></label><input type="datetime-local" name="next_followup_at" class="form-control form-control-sm" value="<?= h($selectedOrder['next_followup_at'] ? date('Y-m-d\TH:i', strtotime((string) $selectedOrder['next_followup_at'])) : '') ?>"></div>
                      <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="dead_order_flag" id="dead_order_flag_followups" value="1" <?= (int) $selectedOrder['dead_order_flag'] === 1 ? 'checked' : '' ?> <?= $deadOrderLocked ? 'disabled' : '' ?>><label class="form-check-label" for="dead_order_flag_followups"><?= co_e('Dead order') ?><?= customOrderHelp('dead_order_flag') ?></label></div>
                    </div>
                    <?php if ($deadOrderLocked): ?><div class="text-muted small mt-1"><?= co_e('Locked after export to production.') ?></div><?php endif; ?>
                    <button type="submit" class="btn btn-outline-light btn-sm mt-2"><?= co_e('Save Status') ?></button>
                  </form>
                </div>

                <div class="custom-followup-card">
                  <div class="custom-followup-card-title"><?= co_e('Add Follow-up') ?></div>
                  <form method="post" action="scripts/custom_orders/save_followup.php" data-scroll-target="#custom-order-followups-block">
                    <input type="hidden" name="custom_order_id" value="<?= (int) $selectedOrder['id'] ?>">
                    <div class="custom-followup-add-grid">
                      <div><label><?= co_e('Contacted at') ?><?= customOrderHelp('followup_contacted_at') ?></label><input type="datetime-local" name="contacted_at" class="form-control form-control-sm"></div>
                      <div><label><?= co_e('Channel') ?><?= customOrderHelp('followup_channel') ?></label><input type="text" name="channel" class="form-control form-control-sm" placeholder="IG / WhatsApp / Email"></div>
                      <div class="custom-followup-add-note"><label><?= co_e('Note') ?><?= customOrderHelp('followup_note') ?></label><input type="text" name="note" class="form-control form-control-sm" placeholder="<?= co_e('Requested address, clarified plastics generation, etc.') ?>"></div>
                    </div>
                    <button type="submit" class="btn btn-outline-light btn-sm mt-2"><?= co_e('Add Follow-up') ?></button>
                  </form>
                </div>

                <div class="custom-followup-card custom-followup-history-card">
                  <div class="custom-followup-card-title"><?= co_e('History') ?></div>
                  <div class="custom-followup-history-scroll">
                    <table class="table table-sm table-dark table-striped custom-mini-table custom-followup-history">
                      <thead><tr><th><?= co_e('When') ?><?= customOrderHelp('followup_contacted_at') ?></th><th><?= co_e('Channel') ?><?= customOrderHelp('followup_channel') ?></th><th><?= co_e('Note') ?><?= customOrderHelp('followup_note') ?></th></tr></thead>
                      <tbody>
                        <?php foreach ($selectedOrder['followups'] as $followup): ?>
                          <tr><td><?= h($followup['contacted_at']) ?></td><td><?= h($followup['channel']) ?></td><td><?= h($followup['note']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (empty($selectedOrder['followups'])): ?><tr><td colspan="3" class="text-muted"><?= co_e('No follow-ups yet.') ?></td></tr><?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </fieldset>
          </div>
        </div>


        <?php $recentActivity = $selectedOrder['activity'] ?? []; ?>
        <?php $recentActivityVisibleLimit = 5; ?>
        <div class="modal fade custom-order-activity-modal" id="custom-order-activity-modal-<?= (int) $selectedOrder['id'] ?>" tabindex="-1" role="dialog" aria-hidden="true">
          <div class="modal-dialog modal-xl" role="document">
            <div class="modal-content bg-dark text-light">
              <div class="modal-header">
                <div>
                  <h5 class="modal-title mb-1"><?= co_e('Recent Activity') ?><?= customOrderHelp('activity_history') ?></h5>
                  <div class="small text-muted"><?= h($customDisplayNumber) ?> · <?= count($recentActivity) ?> <?= co_e('recorded actions') ?></div>
                </div>
                <button type="button" class="close text-white custom-activity-modal-close" data-dismiss="modal" aria-label="<?= co_e('Close') ?>"><span aria-hidden="true">&times;</span></button>
              </div>
              <div class="modal-body">
                <div class="table-responsive">
                  <table class="table table-sm table-dark table-striped custom-mini-table mb-0">
                    <thead>
                      <tr><th><?= co_e('When') ?><?= customOrderHelp('activity_when') ?></th><th><?= co_e('Who') ?><?= customOrderHelp('activity_who') ?></th><th><?= co_e('Action') ?><?= customOrderHelp('activity_action') ?></th><th><?= co_e('Detail') ?><?= customOrderHelp('activity_detail') ?></th></tr>
                    </thead>
                    <tbody>
                      <?php foreach ($recentActivity as $activityIndex => $activity): ?>
                        <tr<?= $activityIndex >= $recentActivityVisibleLimit ? ' class="custom-activity-extra-row" hidden' : '' ?>>
                          <td style="white-space:nowrap;"><?= h($activity['created_at']) ?></td>
                          <td style="white-space:nowrap;"><?= h(trim((string) ($activity['actor_name'] ?? '')) !== '' ? (string) $activity['actor_name'] : ((int) ($activity['actor_employee_id'] ?? 0) > 0 ? co_t('Employee #{id}', ['id' => (int) $activity['actor_employee_id']]) : co_t('System'))) ?></td>
                          <td style="white-space:nowrap;"><?= co_e(customOrdersActivityActionLabel((string) ($activity['action'] ?? ''))) ?></td>
                          <td><?= h(customOrdersActivityDetail($activity, 'co_t')) ?></td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if (!$recentActivity): ?><tr><td colspan="4" class="text-muted"><?= co_e('No activity recorded yet.') ?></td></tr><?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
              <div class="modal-footer">
                <?php if (count($recentActivity) > $recentActivityVisibleLimit): ?>
                  <button type="button" class="btn btn-outline-light btn-sm mr-auto custom-order-activity-toggle" aria-expanded="false"><?= co_e('Show more') ?></button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary btn-sm custom-activity-modal-close" data-dismiss="modal"><?= co_e('Close') ?></button>
              </div>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>
    <!-- CUSTOM_ORDER_DETAIL_END -->
  </div>
</div>

<script>
  (function () {
    var customOrdersScrollStorageKey = 'custom-orders-scroll:' + window.location.pathname;
    var customOrdersHighlightStorageKey = 'custom-orders-highlight:' + window.location.pathname;
    var customBuilderStatusMap = <?= json_encode($customBuilderStatusMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    var customOrdersCanManage = <?= $customOrdersCanManage ? 'true' : 'false' ?>;
    var customOrderComplexityOptions = <?= json_encode($customOrderComplexityOptions) ?>;
    var customOrderDescriptionSubcategories = <?= json_encode(array_keys(GRAPHICS_DESCRIPTION_SUBCATEGORIES)) ?>;
    var customOrdersCanDeleteItems = <?= $customOrdersCanDeleteItems ? 'true' : 'false' ?>;
    var customItemWorkflowStatusEnabled = false;
    var customOrdersLocale = <?= json_encode($customOrdersLocale) ?>;
    var customOrderHelpOverride = <?= json_encode($customOrderHelpOverride) ?>;
    var translations = <?= json_encode($customOrdersLocale === 'sk' ? co_dictionary() : new stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var messageTemplates = <?= json_encode(co_message_templates(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function t(text, values) {
      var translated = Object.prototype.hasOwnProperty.call(translations, text) ? translations[text] : text;
      return values ? translated.replace(/\{(\w+)\}/g, function (match, key) {
        return Object.prototype.hasOwnProperty.call(values, key) ? String(values[key]) : match;
      }) : translated;
    }

    function translateMessage(text) {
      if (customOrdersLocale !== 'sk') return text;
      var translated = t(text);
      if (translated !== text) return translated;
      for (var template of messageTemplates) {
        var names = [];
        var pattern = template.split(/(\{\w+\})/).map(function (part) {
          var placeholder = /^\{(\w+)\}$/.exec(part);
          if (!placeholder) return part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
          names.push(placeholder[1]);
          return '(.+?)';
        }).join('');
        var match = new RegExp('^' + pattern + '$', 's').exec(text);
        if (match) {
          var values = {};
          names.forEach(function (name, index) {
            values[name] = name === 'reason' ? translateMessage(match[index + 1]) : match[index + 1];
          });
          return t(template, values);
        }
      }
      return text;
    }

    function escapeUi(text) {
      return String(text).replace(/[&<>"']/g, function (char) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[char];
      });
    }

    function customOrderRequestUrl(url) {
      if (!customOrderHelpOverride) return url;
      var localized = new URL(url, document.baseURI);
      localized.searchParams.set('help_lang', customOrderHelpOverride);
      return localized;
    }

    function customOrderFetch(url, options) {
      return fetch(customOrderRequestUrl(url), options);
    }

    document.addEventListener('invalid', function (event) {
      var field = event.target;
      if (!field.closest('[data-custom-orders-app]') || !field.setCustomValidity || field.validity.customError) return;
      var message = field.validity.valueMissing
        ? (field.tagName === 'SELECT' ? 'Please select an option.' : 'Please fill out this field.')
        : 'Please enter a valid value.';
      field.setCustomValidity(t(message));
      field.dataset.customLocalizedValidity = '1';
    }, true);

    ['input', 'change', 'reset'].forEach(function (name) {
      document.addEventListener(name, function (event) {
        var target = event.target;
        var fields = name === 'reset' ? target.querySelectorAll('[data-custom-localized-validity]') : [target];
        fields.forEach(function (field) {
          if (!field.dataset.customLocalizedValidity) return;
          field.setCustomValidity('');
          delete field.dataset.customLocalizedValidity;
        });
      });
    });

    function initializeNewCustomLeadGuard(root) {
      (root || document).querySelectorAll('form[data-new-custom-lead-form]').forEach(function (form) {
        if (form.dataset.newCustomLeadGuardBound === '1') return;
        form.dataset.newCustomLeadGuardBound = '1';
        form.addEventListener('submit', function (event) {
          if (form.dataset.submitting === '1') {
            event.preventDefault();
            return false;
          }

          form.dataset.submitting = '1';
          var button = form.querySelector('[data-new-custom-lead-button]') || form.querySelector('button[type="submit"]');
          if (button) {
            button.disabled = true;
            button.classList.remove('btn-success');
            button.classList.add('btn-warning');
            button.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span>' + escapeUi(t('Opening new lead...'));
          }
          return true;
        });
      });
    }

    function customOrderHeaderSnapshot(form) {
      return JSON.stringify(Array.from(new FormData(form).entries()));
    }

    function initializeCustomExportSnapshots(root) {
      root.querySelectorAll('form[id^="custom-twin-header-form-"]').forEach(function (form) {
        if (form.dataset.exportSavedSnapshot !== undefined) return;
        form.dataset.exportSavedSnapshot = customOrderHeaderSnapshot(form);
      });
    }

    function confirmCustomOrderProductionExport(form) {
      var orderIdInput = form.querySelector('input[name="custom_order_id"]');
      var headerForm = orderIdInput ? document.getElementById('custom-twin-header-form-' + orderIdInput.value) : null;
      if (headerForm && headerForm.dataset.exportSavedSnapshot !== customOrderHeaderSnapshot(headerForm)) {
        window.alert(t('The order has unsaved changes. Click Save changes before exporting to Production.'));
        return false;
      }
      var orderNumber = String(form.getAttribute('data-export-order-number') || t('this custom order')).trim();
      var currency = String(form.getAttribute('data-export-currency') || '').trim();
      var total = parseFloat(String(form.getAttribute('data-export-total') || '0').replace(',', '.'));
      if (!Number.isFinite(total)) total = 0;
      var formattedTotal = total.toFixed(2) + (currency ? ' ' + currency : '');
      var missingFields = JSON.parse(form.getAttribute('data-export-missing-fields') || '[]');
      var warnings = [];

      if (missingFields.length > 0) {
        warnings.push(t('The saved order is missing:') + '\n- ' + missingFields.join('\n- '));
      }
      if (Math.abs(total) < 0.005) {
        warnings.push(t('The order has zero total value ({total}).', { total: formattedTotal }));
      }
      if (warnings.length > 0) {
        return window.confirm(t('Warning before exporting {order} to Production!', { order: orderNumber }) + '\n\n' + warnings.join('\n\n') + '\n\n' +
          t('By clicking OK, I acknowledge these warnings and accept responsibility for continuing.\nCancel = go back, fill in and save the missing details.'));
      }

      return window.confirm(t('Export {order} to Production Orders? After export it will enter the standard production workflow.', { order: orderNumber }));
    }

    function initializeCustomOfficialNumberModal() {
      var modal = document.getElementById('custom-order-number-modal');
      var form = document.getElementById('custom-order-number-form');
      if (!modal || !form || form.dataset.officialNumberModalBound === '1') return;
      form.dataset.officialNumberModalBound = '1';

      var orderIdInput = form.querySelector('input[name="custom_order_id"]');
      var prefixSelect = form.querySelector('select[name="official_prefix"]');
      var numberInput = form.querySelector('input[name="official_sequence_value"]');
      var complexityGroup = form.querySelector('[data-official-number-complexity]');
      var complexitySelect = form.querySelector('select[name="number_complexity_level"]');
      var preview = form.querySelector('[data-official-number-preview]');
      var warning = form.querySelector('[data-official-number-warning]');
      var confirmButton = form.querySelector('[data-official-number-confirm]');
      var requestVersion = 0;
      var inputTimer = 0;
      var selectedInHeader = '';

      function setWarning(message) {
        warning.textContent = translateMessage(message || '');
        warning.hidden = !message;
      }

      function updateComplexityField() {
        var required = prefixSelect.value === 'SO' && !Number(form.dataset.complexityLevel);
        complexityGroup.hidden = !required || !!selectedInHeader;
        complexitySelect.disabled = !required;
        complexitySelect.required = required;
        confirmButton.disabled = form.dataset.numberAvailable !== '1' || (required && !complexitySelect.value);
      }

      function setChecking() {
        form.dataset.numberAvailable = '0';
        confirmButton.disabled = true;
        preview.textContent = t('Checking number…');
        setWarning('');
      }

      function checkNumber(useSuggestion) {
        var version = ++requestVersion;
        setChecking();
        var body = new URLSearchParams();
        body.set('custom_order_id', orderIdInput.value || '0');
        body.set('official_prefix', prefixSelect.value || 'SO');
        if (!useSuggestion) body.set('official_sequence_value', numberInput.value || '');

        customOrderFetch('scripts/custom_orders/check_official_number.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        })
          .then(function (response) {
            return response.json().catch(function () { throw new Error(t('Invalid server response.')); }).then(function (payload) {
              if (!response.ok || !payload.ok) throw new Error(payload.message || t('Number could not be checked.'));
              return payload;
            });
          })
          .then(function (payload) {
            if (version !== requestVersion) return;
            if (useSuggestion) numberInput.value = String(payload.suggested_value || '');
            preview.textContent = payload.official_number ? t('Official number: {number}', { number: payload.official_number }) : '';
            if (!payload.valid || payload.exists) {
              form.dataset.numberAvailable = '0';
              confirmButton.disabled = true;
              setWarning(payload.message || t('This number cannot be used.'));
              return;
            }
            form.dataset.numberAvailable = '1';
            updateComplexityField();
            setWarning('');
          })
          .catch(function (error) {
            if (version !== requestVersion) return;
            form.dataset.numberAvailable = '0';
            confirmButton.disabled = true;
            preview.textContent = '';
            setWarning(error && error.message ? error.message : String(error));
          });
      }

      document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('.custom-assign-official-number-btn') : null;
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        orderIdInput.value = button.getAttribute('data-custom-order-id') || '0';
        form.dataset.complexityLevel = button.dataset.complexityLevel || '0';
        var headerForm = document.getElementById('custom-twin-header-form-' + orderIdInput.value);
        var headerComplexity = headerForm && headerForm.elements.namedItem('complexity_level');
        selectedInHeader = headerComplexity && !headerComplexity.disabled ? headerComplexity.value : '';
        prefixSelect.value = 'SO';
        numberInput.value = '';
        complexitySelect.value = selectedInHeader;
        form.dataset.numberAvailable = '0';
        updateComplexityField();
        checkNumber(true);
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
          window.jQuery(modal).modal('show');
        }
      });

      prefixSelect.addEventListener('change', function () {
        numberInput.value = '';
        updateComplexityField();
        checkNumber(true);
      });
      complexitySelect.addEventListener('change', updateComplexityField);
      numberInput.addEventListener('input', function () {
        window.clearTimeout(inputTimer);
        setChecking();
        inputTimer = window.setTimeout(function () { checkNumber(false); }, 250);
      });
      modal.querySelectorAll('.custom-official-number-modal-close').forEach(function (closeButton) {
        closeButton.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          ++requestVersion;
          window.clearTimeout(inputTimer);
          if (window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
            window.jQuery(modal).modal('hide');
            return;
          }
          modal.classList.remove('show');
          modal.style.display = 'none';
          modal.setAttribute('aria-hidden', 'true');
          document.body.classList.remove('modal-open');
          document.querySelectorAll('.modal-backdrop').forEach(function (backdrop) { backdrop.remove(); });
        });
      });
      form.addEventListener('submit', function (event) {
        if (form.dataset.numberAvailable !== '1') {
          event.preventDefault();
          checkNumber(false);
        } else if (complexitySelect.required && !complexitySelect.value) {
          event.preventDefault();
          complexitySelect.focus();
        }
      });
    }

    function promptCustomOrderComplexity() {
      var modal = document.getElementById('custom-order-complexity-modal');
      if (!modal || !window.jQuery || !window.jQuery.fn.modal) return Promise.resolve('');

      return new Promise(function (resolve) {
        var form = modal.querySelector('form');
        var select = form.querySelector('select');
        var closeButtons = modal.querySelectorAll('[data-close-complexity-modal]');
        var selection = '';
        var $modal = window.jQuery(modal);
        function closeModal() { $modal.modal('hide'); }
        select.value = '';
        closeButtons.forEach(function (button) { button.addEventListener('click', closeModal); });
        form.onsubmit = function (event) {
          event.preventDefault();
          if (!select.value) return;
          selection = select.value;
          $modal.modal('hide');
        };
        $modal.one('shown.bs.modal', function () { select.focus(); });
        $modal.one('hidden.bs.modal', function () {
          form.onsubmit = null;
          closeButtons.forEach(function (button) { button.removeEventListener('click', closeModal); });
          resolve(selection);
        });
        $modal.modal('show');
      });
    }

    function initializeCustomNumberComplexityForms(root) {
      root.querySelectorAll('form[data-needs-official-number], form[data-number-complexity-required]').forEach(function (form) {
        if (form.dataset.numberComplexityBound === '1') return;
        form.dataset.numberComplexityBound = '1';
        form.addEventListener('submit', function (event) {
          var status = form.elements.namedItem('status');
          var complexity = form.elements.namedItem('complexity_level');
          var needsComplexity = form.dataset.numberComplexityRequired === '1' || (
            form.dataset.needsOfficialNumber === '1' && status && status.value === 'DRAFT_X'
            && !Number(form.dataset.complexityLevel) && !(complexity && complexity.value)
          );
          if (!needsComplexity || form.elements.namedItem('number_complexity_level')) return;
          event.preventDefault();
          event.stopImmediatePropagation();
          var submitter = event.submitter;
          promptCustomOrderComplexity().then(function (level) {
            if (!level) return;
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'number_complexity_level';
            input.value = level;
            form.appendChild(input);
            form.requestSubmit(submitter || undefined);
            input.remove();
          });
        }, true);
      });
    }

    function applyCustomOrdersExportLock(root) {
      if (!root) return;
      root.querySelectorAll('[data-custom-export-locked]').forEach(function (control) {
        control.disabled = true;
      });
      root.querySelectorAll('form[data-custom-export-locked-form]').forEach(function (form) {
        if (form.dataset.exportLockBound === '1') return;
        form.dataset.exportLockBound = '1';
        form.addEventListener('submit', function (event) {
          event.preventDefault();
          event.stopImmediatePropagation();
        }, true);
      });
    }

    function applyCustomOrdersAccess(root) {
      if (!root) return;
      applyCustomOrdersExportLock(root);
      if (customOrdersCanManage) return;

      root.querySelectorAll('form[action^="scripts/custom_orders/"]').forEach(function (form) {
        var action = String(form.getAttribute('action') || '').toLowerCase();
        if (!form.hasAttribute('data-custom-export-locked-form') && (
          form.hasAttribute('data-custom-assigned-graphics-form') || form.hasAttribute('data-custom-graphics-complexity-form')
        )) return;
        if (action.endsWith('/save_note.php') || action.endsWith('/edit_note.php') || action.endsWith('/delete_note.php')) return;
        if (customOrdersCanDeleteItems && action.endsWith('/delete_item.php')) return;

        form.classList.add('custom-orders-readonly-form');
        form.querySelectorAll('input, select, textarea, button').forEach(function (control) {
          if (action.endsWith('/save_order.php') && String(control.getAttribute('name') || '') === 'custom_order_id') return;
          if (control.classList.contains('btn-copy-inline')) return;
          var modalTarget = String(control.getAttribute('data-target') || '');
          if (control.matches('[data-toggle="modal"]') && modalTarget.indexOf('#custom-item-modal-') === 0) return;
          control.disabled = true;
        });
      });

      root.querySelectorAll('[form^="custom-twin-header-form-"]').forEach(function (control) {
        if (control.classList.contains('btn-copy-inline')) return;
        if (control.classList.contains('custom-status-control') || control.classList.contains('custom-status-save-btn')) {
          control.disabled = control.hasAttribute('data-custom-export-locked');
          return;
        }
        control.disabled = true;
      });
    }

    function syncCustomItemStatusColor(select) {
      if (!select) return;
      var option = select.options[select.selectedIndex];
      select.style.setProperty('--item-status-color', option ? (option.getAttribute('data-color') || '#17a2b8') : '#17a2b8');
    }

    function initializeCustomOfficialNumberEditors(root) {
      if (!root) return;
      root.querySelectorAll('[data-official-number-editor]').forEach(function (editor) {
        if (editor.dataset.officialNumberBound === '1') return;
        editor.dataset.officialNumberBound = '1';
        var toggle = editor.querySelector('[data-official-number-toggle]');
        var input = editor.querySelector('.custom-official-number-input');
        var display = editor.querySelector('.custom-official-number-display');
        if (!toggle || !input || !display) return;
        toggle.addEventListener('click', function () {
          var willOpen = !!input.hidden;
          input.hidden = !willOpen;
          if (willOpen) {
            input.focus();
            input.select();
          }
        });
        input.addEventListener('input', function () {
          var value = String(input.value || '').trim();
          display.textContent = '#' + (value || input.getAttribute('placeholder') || '');
          display.setAttribute('data-copy', value);
        });
      });
    }

    function showCustomCopyFeedback(btn) {
      if (!btn) return;
      if (navigator.vibrate) {
        try { navigator.vibrate(18); } catch (vibrateError) {}
      }
      btn.classList.add('is-copied');
      if (btn._customCopyTimer) window.clearTimeout(btn._customCopyTimer);
      var parent = btn.parentNode;
      if (parent) {
        var existing = parent.querySelector('.custom-copy-feedback');
        if (existing) existing.remove();
        var feedback = document.createElement('span');
        feedback.className = 'custom-copy-feedback';
        feedback.textContent = t('Copied');
        btn.insertAdjacentElement('afterend', feedback);
        window.setTimeout(function () { if (feedback.parentNode) feedback.remove(); }, 1100);
      }
      btn._customCopyTimer = window.setTimeout(function () {
        btn.classList.remove('is-copied');
      }, 900);
    }

    function copyCustomInlineValue(btn) {
      if (!btn) return;
      var value = btn.getAttribute('data-copy') || '';
      var inputSelector = btn.getAttribute('data-copy-input') || '';
      if (inputSelector) {
        try {
          var input = document.querySelector(inputSelector);
          if (input) {
            var prefix = String(btn.getAttribute('data-copy-prefix') || '').trim();
            var inputValue = String(input.value || '').trim();
            var parts = [];
            if (prefix !== '') parts.push(prefix);
            if (inputValue !== '') parts.push(inputValue);
            value = parts.join(' ');
            btn.setAttribute('data-copy', value);
          }
        } catch (selectorError) {}
      }
      if (!value) return;
      var done = function () { showCustomCopyFeedback(btn); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(value).then(done).catch(done);
        return;
      }
      var textarea = document.createElement('textarea');
      textarea.value = value;
      textarea.setAttribute('readonly', 'readonly');
      textarea.style.position = 'fixed';
      textarea.style.left = '-9999px';
      document.body.appendChild(textarea);
      textarea.select();
      try { document.execCommand('copy'); } catch (copyError) {}
      textarea.remove();
      done();
    }

    function bindCustomCopyButtons(root) {
      if (!root) return;
      root.querySelectorAll('.btn-copy-inline').forEach(function (btn) {
        if (btn.dataset.copyBound === '1') return;
        btn.dataset.copyBound = '1';
        btn.addEventListener('click', function () {
          copyCustomInlineValue(btn);
        });
      });
    }

    function refreshCustomOrderDetailFromForm(form) {
      var orderIdInput = form ? form.querySelector('input[name="custom_order_id"]') : null;
      var orderId = orderIdInput ? parseInt(orderIdInput.value || '0', 10) : 0;
      var detailWrap = form ? form.closest('.custom-order-detail-wrap') : null;
      if (detailWrap && orderId > 0) {
        detailWrap.style.minHeight = detailWrap.offsetHeight + 'px';
        detailWrap.dataset.loaded = '0';
        openCustomOrderDetail(orderId);
        return;
      }
      if (orderId > 0) {
        rememberCustomOrdersScroll(form);
        window.location.reload();
      }
    }

    function refreshCustomOrderAssignmentAccess(orderId) {
      if (customOrdersCanManage) return;
      var wrap = document.getElementById('custom-detail-' + orderId);
      if (wrap) {
        wrap.dataset.loaded = '0';
        var row = document.querySelector('.custom-order-table-row[data-order-id="' + orderId + '"]');
        if (row && row.classList.contains('order-row-open')) openCustomOrderDetail(orderId);
        return;
      }
      var form = document.getElementById('custom-twin-header-form-' + orderId);
      if (form) refreshCustomOrderDetailFromForm(form);
    }

    function initializeCustomDetailRefreshForms(root) {
      if (!root) return;
      root.querySelectorAll('form[data-custom-detail-refresh-form]').forEach(function (form) {
        if (form.dataset.detailRefreshBound === '1') return;
        form.dataset.detailRefreshBound = '1';
        form.addEventListener('submit', function (event) {
          if (event.defaultPrevented) return;
          event.preventDefault();
          var submitButton = event.submitter || form.querySelector('button[type="submit"]');
          var originalText = submitButton ? submitButton.innerHTML : '';
          if (submitButton) {
            submitButton.disabled = true;
            submitButton.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
          }
          customOrderFetch(form.action, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(form)
          })
            .then(function (response) {
              return response.text().then(function (rawBody) {
                var payload;
                try {
                  payload = JSON.parse(rawBody);
                } catch (parseError) {
                  throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 400));
                }
                if (!response.ok || !payload.ok) throw new Error(payload.message || t('Payment could not be saved.'));
                return payload;
              });
            })
            .then(function () {
              refreshCustomOrderDetailFromForm(form);
            })
            .catch(function (error) {
              if (submitButton) {
                submitButton.disabled = false;
                submitButton.innerHTML = originalText;
              }
              alert(translateMessage(error && error.message ? error.message : String(error)));
            });
          });
      });
    }

    function initializeCustomInlineStatusSelects(root) {
      if (!root) return;
      root.querySelectorAll('[data-custom-inline-status-select]').forEach(function (select) {
        if (select.dataset.inlineStatusBound === '1') return;
        select.dataset.inlineStatusBound = '1';
        select.addEventListener('change', async function (event) {
          event.preventDefault();
          event.stopPropagation();

          var orderId = parseInt(select.getAttribute('data-order-id') || '0', 10);
          var previousStatus = select.getAttribute('data-current-status') || select.defaultValue || '';
          var nextStatus = select.value || '';
          if (!orderId || nextStatus === '' || nextStatus === previousStatus) {
            select.value = previousStatus;
            return;
          }

          var numberComplexity = '';
          if (nextStatus === 'DRAFT_X' && select.dataset.needsOfficialNumber === '1' && !Number(select.dataset.complexityLevel)) {
            select.disabled = true;
            numberComplexity = await promptCustomOrderComplexity();
            select.disabled = false;
            if (!numberComplexity) {
              select.value = previousStatus;
              return;
            }
          }

          var cell = select.closest('[data-custom-inline-status-cell]');
          if (cell) {
            cell.classList.remove('is-error');
            cell.classList.add('is-saving');
          }
          select.disabled = true;

          var formData = new FormData();
          formData.append('custom_order_id', String(orderId));
          formData.append('status', nextStatus);
          if (numberComplexity) formData.append('number_complexity_level', numberComplexity);

          customOrderFetch('scripts/custom_orders/update_status.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData
          })
            .then(function (response) {
              return response.text().then(function (rawBody) {
                var payload;
                try {
                  payload = JSON.parse(rawBody || '{}');
                } catch (parseError) {
                  throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 400));
                }
                if (!response.ok || !payload.ok) {
                  throw new Error(payload.message || t('Status could not be saved.'));
                }
                return payload;
              });
            })
            .then(function (payload) {
              var savedStatus = String(payload.status || nextStatus);
              var savedLabel = t(String(payload.label || ''));
              if (savedLabel === '') {
                var selectedOption = select.options[select.selectedIndex];
                savedLabel = selectedOption ? selectedOption.textContent : savedStatus;
              }

              select.setAttribute('data-current-status', savedStatus);
              select.value = savedStatus;
              if (cell) {
                var label = cell.querySelector('[data-custom-inline-status-label]');
                if (label) label.textContent = savedLabel;
                cell.classList.remove('is-saving', 'is-error');
              }

              var row = document.querySelector('.custom-order-table-row[data-order-id="' + orderId + '"]');
              if (row && payload.official_order_number) {
                select.dataset.needsOfficialNumber = '0';
                var numberLabel = row.querySelector('[data-custom-order-number-label]');
                var numberMeta = row.querySelector('[data-custom-order-number-meta]');
                if (numberLabel) numberLabel.textContent = payload.official_order_number;
                if (numberMeta && payload.internal_code) numberMeta.textContent = payload.internal_code;
              }
              if (payload.complexity_level) {
                select.dataset.complexityLevel = String(payload.complexity_level);
                var complexityLabel = row && row.querySelector('[data-custom-complexity-label]');
                var complexityText = customOrderComplexityOptions[payload.complexity_level];
                if (complexityLabel && complexityText) {
                  complexityLabel.textContent = complexityText;
                  complexityLabel.title = complexityText;
                }
              }

              var detailForm = document.getElementById('custom-twin-header-form-' + orderId);
              if (detailForm) {
                var detailStatus = detailForm.elements.namedItem('status');
                if (detailStatus) detailStatus.value = savedStatus;
                if (payload.official_order_number) detailForm.dataset.needsOfficialNumber = '0';
                if (payload.complexity_level) detailForm.dataset.complexityLevel = String(payload.complexity_level);
                var graphicsComplexityForm = document.getElementById('custom-graphics-complexity-form-' + orderId);
                var detailComplexity = (graphicsComplexityForm || detailForm).elements.namedItem('complexity_level');
                if (detailComplexity && !detailComplexity.value && payload.complexity_level) detailComplexity.value = String(payload.complexity_level);
              }
            })
            .catch(function (error) {
              select.value = previousStatus;
              select.setAttribute('data-current-status', previousStatus);
              if (cell) {
                cell.classList.remove('is-saving');
                cell.classList.add('is-error');
                cell.title = translateMessage(error && error.message ? error.message : String(error));
              }
              alert(translateMessage(error && error.message ? error.message : String(error)));
            })
            .finally(function () {
              select.disabled = false;
            });
        });
      });
    }
    function syncCustomBuilderStatusOptions(form, typeCode, subcategory) {
      if (!form) return;
      var select = form.querySelector('select[data-status-dynamic="1"]');
      if (!select) return;
      if (!customItemWorkflowStatusEnabled) {
        select.innerHTML = '';
        var option = document.createElement('option');
        option.value = '';
        option.textContent = t('Disabled in Custom Orders');
        option.setAttribute('data-color', '#6c757d');
        option.selected = true;
        select.appendChild(option);
        syncCustomItemStatusColor(select);
        return;
      }
      var key = String(typeCode || '').toUpperCase() + '|' + String(subcategory || '').toUpperCase();
      var definitions = customBuilderStatusMap[key] || customBuilderStatusMap[String(typeCode || '').toUpperCase() + '|'] || {};
      var previous = String(select.value || '').toUpperCase();
      select.innerHTML = '';
      Object.keys(definitions).forEach(function (code) {
        var option = document.createElement('option');
        option.value = code;
        option.textContent = definitions[code].label || code.replace(/_/g, ' ');
        option.setAttribute('data-color', definitions[code].color || '');
        select.appendChild(option);
      });
      if (Object.prototype.hasOwnProperty.call(definitions, previous)) select.value = previous;
      else if (Object.prototype.hasOwnProperty.call(definitions, 'DRAFT_✗')) select.value = 'DRAFT_✗';
      syncCustomItemStatusColor(select);
    }

    function resolveScrollTargetSelector(element) {
      if (!element) return '';
      var explicitTarget = String(element.getAttribute('data-scroll-target') || '').trim();
      if (explicitTarget !== '') {
        return explicitTarget;
      }
      var nearestBlock = element.closest('[data-scroll-block]');
      if (nearestBlock && nearestBlock.id) {
        return '#' + nearestBlock.id;
      }
      return '';
    }

    function ensureHighlightStyles() {
      if (document.getElementById('custom-orders-scroll-highlight-style')) {
        return;
      }
      var style = document.createElement('style');
      style.id = 'custom-orders-scroll-highlight-style';
      style.textContent = ''
        + '.custom-orders-scroll-highlight {'
        + ' box-shadow: 0 0 0 1px rgba(53, 208, 127, 0.55), 0 0 0 10px rgba(53, 208, 127, 0.10);'
        + ' transition: box-shadow 0.45s ease;'
        + '}'
        + '.custom-orders-scroll-highlight-fade {'
        + ' transition: box-shadow 1.4s ease;'
        + ' box-shadow: 0 0 0 1px rgba(53, 208, 127, 0), 0 0 0 0 rgba(53, 208, 127, 0);'
        + '}';
      document.head.appendChild(style);
    }

    function flashCustomOrdersTarget(target) {
      if (!target) return;
      ensureHighlightStyles();
      target.classList.remove('custom-orders-scroll-highlight', 'custom-orders-scroll-highlight-fade');
      void target.offsetWidth;
      target.classList.add('custom-orders-scroll-highlight');
      window.setTimeout(function () {
        target.classList.add('custom-orders-scroll-highlight-fade');
      }, 220);
      window.setTimeout(function () {
        target.classList.remove('custom-orders-scroll-highlight', 'custom-orders-scroll-highlight-fade');
      }, 1900);
    }

    function rememberCustomOrdersScroll(element) {
      try {
        sessionStorage.setItem(customOrdersScrollStorageKey, String(window.scrollY || window.pageYOffset || 0));
        var targetSelector = resolveScrollTargetSelector(element);
        if (targetSelector !== '') {
          sessionStorage.setItem(customOrdersHighlightStorageKey, targetSelector);
        } else {
          sessionStorage.removeItem(customOrdersHighlightStorageKey);
        }
      } catch (err) {
      }
    }

    function restoreCustomOrdersScroll() {
      try {
        var stored = sessionStorage.getItem(customOrdersScrollStorageKey);
        if (stored === null) {
          return;
        }
        sessionStorage.removeItem(customOrdersScrollStorageKey);
        var targetSelector = sessionStorage.getItem(customOrdersHighlightStorageKey);
        if (targetSelector !== null) {
          sessionStorage.removeItem(customOrdersHighlightStorageKey);
        }
        var top = parseInt(stored, 10);
        if (!isNaN(top)) {
          window.requestAnimationFrame(function () {
            window.scrollTo(0, top);
            if (targetSelector) {
              window.setTimeout(function () {
                flashCustomOrdersTarget(document.querySelector(targetSelector));
              }, 140);
            }
          });
        } else if (targetSelector) {
          flashCustomOrdersTarget(document.querySelector(targetSelector));
        }
      } catch (err) {
      }
    }

    restoreCustomOrdersScroll();
    window.addEventListener('DOMContentLoaded', restoreCustomOrdersScroll);
    window.addEventListener('load', restoreCustomOrdersScroll);

    function customOrdersElementHeight(selector, fallback) {
      var element = document.querySelector(selector);
      if (!element) return fallback;
      var rect = element.getBoundingClientRect();
      return Math.ceil(rect.height || fallback);
    }

    function updateCustomOrdersStickyOffsets() {
      var baseTop = 50;
      var headerH = customOrdersElementHeight('.custom-orders-page-header', 58);
      var tabsH = customOrdersElementHeight('.custom-status-tabs', 42);
      var toolbarH = customOrdersElementHeight('.custom-orders-filter-toolbar', 42);

      document.documentElement.style.setProperty('--custom-orders-header-h', headerH + 'px');
      document.documentElement.style.setProperty('--custom-orders-tabs-h', tabsH + 'px');
      document.documentElement.style.setProperty('--custom-orders-filter-toolbar-h', toolbarH + 'px');
      document.documentElement.style.setProperty('--custom-orders-table-head-top', (baseTop + headerH + tabsH + toolbarH) + 'px');
    }

    function forceCustomOrdersTheadReflow() {
      var ths = document.querySelectorAll('#customOrdersTable > thead > tr > th');
      if (!ths.length) return;
      ths.forEach(function (th) { th.style.position = 'static'; });
      void document.body.offsetHeight;
      ths.forEach(function (th) { th.style.position = 'sticky'; });
    }

    function refreshCustomOrdersStickySoon() {
      updateCustomOrdersStickyOffsets();
      forceCustomOrdersTheadReflow();
      [50, 180, 360].forEach(function (delay) {
        window.setTimeout(function () {
          updateCustomOrdersStickyOffsets();
          forceCustomOrdersTheadReflow();
        }, delay);
      });
    }

    if (typeof ResizeObserver !== 'undefined') {
      var customOrdersStickyResizeObserver = new ResizeObserver(function () {
        updateCustomOrdersStickyOffsets();
        forceCustomOrdersTheadReflow();
      });
      ['.custom-orders-page-header', '.custom-status-tabs', '.custom-orders-filter-toolbar'].forEach(function (selector) {
        var element = document.querySelector(selector);
        if (element) customOrdersStickyResizeObserver.observe(element);
      });
    }

    refreshCustomOrdersStickySoon();
    window.addEventListener('DOMContentLoaded', refreshCustomOrdersStickySoon);
    window.addEventListener('load', refreshCustomOrdersStickySoon);
    window.addEventListener('resize', refreshCustomOrdersStickySoon);
    window.addEventListener('scroll', updateCustomOrdersStickyOffsets, { passive: true });
    if (window.jQuery) {
      window.jQuery('#customOrdersFilterCollapse').on('shown.bs.collapse hidden.bs.collapse', refreshCustomOrdersStickySoon);
    }

    function mapTypeToDepartment(typeCode) {
      var code = String(typeCode || '').toUpperCase();
      if (!code) return '';
      if (code === 'S') return 'S';
      if (code === 'F') return 'F';
      if (code === 'P' || code === 'T' || code === 'M') return 'P';
      return 'G';
    }

    function applyCustomFittingDefaults(form, typeCode) {
      if (!form) return;
      var itemIdInput = form.querySelector('input[name="custom_item_id"]');
      if (itemIdInput && parseInt(itemIdInput.value || '0', 10) > 0) return;
      var isFitting = String(typeCode || '').toUpperCase() === 'F';
      ['title', 'unit_price'].forEach(function (fieldName) {
        var input = form.querySelector('input[name="' + fieldName + '"]');
        if (!input) return;
        var defaultValue = fieldName === 'title' ? 'Fitting' : '39.90';
        var emptyValue = fieldName === 'title' ? '' : '0';
        function forgetDefault() {
          delete input.dataset.customFittingDefault;
          delete input.dataset.customFittingPrevious;
        }
        if (input.dataset.customFittingInputBound !== '1') {
          input.dataset.customFittingInputBound = '1';
          input.addEventListener('input', forgetDefault);
        }
        if (!isFitting) {
          // Remove only values supplied automatically for Fitting, not manual edits.
          if (input.dataset.customFittingDefault === '1') {
            if (input.value === defaultValue) {
              input.value = input.dataset.customFittingPrevious !== undefined
                ? input.dataset.customFittingPrevious : emptyValue;
            }
            forgetDefault();
          }
          return;
        }
        var currentPrice = parseFloat(String(input.value || '').replace(',', '.'));
        var needsDefault = fieldName === 'title'
          ? input.value.trim() === '' : (!Number.isFinite(currentPrice) || currentPrice <= 0);
        if (needsDefault) {
          input.dataset.customFittingPrevious = input.value;
          input.dataset.customFittingDefault = '1';
          input.value = defaultValue;
        }
      });
    }

    function syncCustomItemSpecGroups(selectEl) {
      if (!selectEl) return;
      var form = selectEl.closest('form');
      if (!form) return;
      var typeCode = String(selectEl.value || '').toUpperCase();
      var department = mapTypeToDepartment(typeCode);
      var subcategoryWrap = form.querySelector('[data-graphics-subcategory-wrap]');
      var subcategorySelect = form.querySelector('.custom-graphics-subcategory-select');
      var subcategory = subcategorySelect ? String(subcategorySelect.value || '').toUpperCase() : '';

      form.querySelectorAll('[data-builder-body]').forEach(function (block) {
        block.hidden = typeCode === '';
      });

      form.querySelectorAll('[data-builder-empty-note]').forEach(function (note) {
        note.hidden = typeCode !== '';
      });

      if (subcategoryWrap) {
        subcategoryWrap.hidden = department !== 'G';
      }
      if (department !== 'G' && subcategorySelect) {
        subcategorySelect.value = '';
        subcategory = '';
      }

      var categoryPicker = form.querySelector('[data-bike-category-picker]');
      if (categoryPicker) categoryPicker.hidden = customOrderDescriptionSubcategories.indexOf(subcategory) !== -1;

      var formLocked = form.classList.contains('custom-orders-readonly-form') || form.hasAttribute('data-custom-export-locked-form');

      form.querySelectorAll('.custom-item-spec-group').forEach(function (group) {
        var visible = !!department && group.getAttribute('data-department') === department;
        if (visible && department === 'G') {
          visible = String(group.getAttribute('data-subcategory') || '').toUpperCase() === subcategory;
        }
        group.hidden = !visible;
        group.querySelectorAll('input, select, textarea').forEach(function (control) {
          control.disabled = !visible || formLocked || control.hasAttribute('data-custom-export-locked');
        });
      });

      form.querySelectorAll('[data-graphics-subcategories]').forEach(function (group) {
        var visible = group.dataset.graphicsSubcategories.split('|').indexOf(subcategory) !== -1;
        group.hidden = !visible;
        group.querySelectorAll('input, select, textarea').forEach(function (control) {
          control.disabled = !visible || formLocked || control.hasAttribute('data-custom-export-locked');
        });
      });

      form.querySelectorAll('[data-builder-row]').forEach(function (row) {
        row.classList.remove('item-type-G', 'item-type-P', 'item-type-S', 'item-type-F', 'item-type-T', 'item-type-M');
        if (typeCode) {
          row.classList.add('item-type-' + typeCode);
        }
      });

      form.querySelectorAll('[data-builder-type-badge]').forEach(function (badge) {
        badge.textContent = typeCode || '?';
      });
      applyCustomFittingDefaults(form, typeCode);
      syncCustomBuilderStatusOptions(form, typeCode, subcategory);
    }


    function customOrderItemTypeNeedsCategoryWarning(form) {
      var field = form.querySelector('[name="item_type_code"]');
      var typeCode = String(field ? field.value : '').toUpperCase();
      var subcategory = form.querySelector('[name="graphics_subcategory"]');
      if (typeCode === 'G' && subcategory && customOrderDescriptionSubcategories.indexOf(subcategory.value) !== -1) return false;
      return ['G', 'P', 'S', 'F'].indexOf(typeCode) !== -1;
    }

    function confirmCustomOrderMissingCategoryInfo(form) {
      var categoryInput = form.querySelector('input[name="category_info"]');
      var modelCodeInput = form.querySelector('input[name="category_modelcode"]');
      var categoryInfo = categoryInput ? String(categoryInput.value || '').trim() : '';
      var modelCode = modelCodeInput ? String(modelCodeInput.value || '').trim() : '';
      if ((categoryInfo !== '' && modelCode !== '') || !customOrderItemTypeNeedsCategoryWarning(form)) return true;

      var message = t('Category Info or model code is missing. Most custom products need it for compatibility.\n\nOK = save without Category Info\nCancel = go back and fill it in');

      if (window.confirm(message)) return true;

      var trigger = form.querySelector('.custom-category-info-trigger');
      if (trigger) {
        trigger.focus();
        trigger.click();
      }
      return false;
    }
    function syncBuilderPreview(form) {
      if (!form) return;
      var skuInput = form.querySelector('input[name="sku"]');
      var labelInput = form.querySelector('input[name="custom_label"]');
      var skuPreview = form.querySelector('[data-builder-sku-preview]');
      var labelPreview = form.querySelector('[data-builder-label-preview]');

      if (skuPreview) {
        skuPreview.textContent = skuInput && skuInput.value.trim() !== '' ? skuInput.value.trim() : 'MANUAL';
      }

      if (labelPreview) {
        labelPreview.textContent = labelInput && labelInput.value.trim() !== '' ? labelInput.value.trim() : '-';
      }
    }

    document.querySelectorAll('form[action^="scripts/custom_orders/"]').forEach(function (form) {
      form.addEventListener('submit', function (event) {
        if (form.classList.contains('custom-export-production-form') && !confirmCustomOrderProductionExport(form)) {
          event.preventDefault();
          return;
        }
        rememberCustomOrdersScroll(form);
      });
    });

    document.querySelectorAll('a.custom-order-remember-position').forEach(function (link) {
      link.addEventListener('click', function () {
        rememberCustomOrdersScroll(link);
      });
    });

    function closeCustomOrderDetail(orderId) {
      var row = document.querySelector('.custom-order-table-row[data-order-id="' + orderId + '"]');
      var wrap = document.getElementById('custom-detail-' + orderId);
      if (wrap) {
        if (window.jQuery) {
          window.jQuery(wrap).stop(true, true).slideUp(120);
        } else {
          wrap.style.display = 'none';
        }
      }
      if (row) {
        row.classList.remove('order-row-open');
        var table = row.closest('table');
        if (table && !table.querySelector('.custom-order-table-row.order-row-open')) {
          table.classList.remove('table-has-open');
        }
      }
    }

    function customCategoryPickerSetOptions(select, values, placeholder, selectedValue, selectedModelCode) {
      if (!select) return false;
      select.innerHTML = '';
      var placeholderOption = document.createElement('option');
      placeholderOption.value = '';
      placeholderOption.textContent = placeholder;
      select.appendChild(placeholderOption);

      var selectedFound = false;
      (values || []).forEach(function (entry) {
        var isStructured = entry && typeof entry === 'object';
        var value = isStructured ? String(entry.value || '') : String(entry);
        var modelcode = isStructured ? String(entry.modelcode || '').trim() : '';
        var option = document.createElement('option');
        option.value = value;
        option.textContent = modelcode ? (value + ' | ' + modelcode) : value;
        option.setAttribute('data-modelcode', modelcode);
        var valueMatches = selectedValue && value === String(selectedValue);
        var codeMatches = !selectedModelCode || modelcode === String(selectedModelCode);
        if (!selectedFound && valueMatches && codeMatches) {
          option.selected = true;
          selectedFound = true;
        }
        select.appendChild(option);
      });
      select.disabled = false;
      if (!selectedFound) select.value = '';
      return selectedFound;
    }

    function customCategoryPickerLoad(level, brand, model) {
      var url = 'scripts/custom_orders/category_info_options.php?level=' + encodeURIComponent(level);
      if (brand) url += '&brand=' + encodeURIComponent(brand);
      if (model) url += '&model=' + encodeURIComponent(model);
      return customOrderFetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (response) {
          return response.text().then(function (rawBody) {
            var payload;
            try {
              payload = JSON.parse(rawBody);
            } catch (parseError) {
              throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 300));
            }
            if (!response.ok || !payload.ok) throw new Error(payload.error || t('Category options could not be loaded.'));
            return payload.values || [];
          });
        });
    }

    function initializeCustomCategoryPicker(root) {
      var modal = root.querySelector('[data-category-picker-modal]');
      if (!modal || modal.dataset.categoryPickerBound === '1') return;
      modal.dataset.categoryPickerBound = '1';

      var brandSelect = modal.querySelector('[data-category-brand]');
      var modelSelect = modal.querySelector('[data-category-model]');
      var yearSelect = modal.querySelector('[data-category-year]');
      var preview = modal.querySelector('[data-category-preview]');
      var errorBox = modal.querySelector('[data-category-error]');
      var applyButton = modal.querySelector('[data-category-apply]');
      var clearButton = modal.querySelector('[data-category-clear]');
      var targetForm = null;
      var requestSerial = 0;

      function selectedModelCode() {
        var option = yearSelect.options[yearSelect.selectedIndex];
        return option ? String(option.getAttribute('data-modelcode') || '').trim() : '';
      }

      function showError(error) {
        errorBox.textContent = translateMessage(error && error.message ? error.message : String(error));
        errorBox.hidden = false;
      }

      function clearError() {
        errorBox.textContent = '';
        errorBox.hidden = true;
      }

      function updatePreview() {
        var values = [brandSelect.value, modelSelect.value, yearSelect.value, selectedModelCode()];
        var complete = values.every(function (value) { return value !== ''; });
        preview.textContent = complete ? values.join(' | ') : t('Select Brand, Model and Year range to load Model Code.');
        applyButton.disabled = !complete;
      }

      function setWaiting(select, text) {
        select.innerHTML = '';
        var option = document.createElement('option');
        option.value = '';
        option.textContent = text;
        select.appendChild(option);
        select.disabled = true;
      }

      function hideModal() {
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
          window.jQuery(modal).modal('hide');
          return;
        }
        modal.classList.remove('show');
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
      }

      function selectedState(form) {
        function valueOf(name) {
          var input = form.querySelector('input[name="' + name + '"]');
          return input ? input.value.trim() : '';
        }
        var state = {
          brand: valueOf('category_brand'),
          model: valueOf('category_model'),
          year: valueOf('category_year_range'),
          modelcode: valueOf('category_modelcode')
        };
        var legacyParts = valueOf('category_info').split(/\s*\|\s*/).filter(function (value) { return value !== ''; });
        if (legacyParts.length >= 3) {
          if (!state.brand) state.brand = legacyParts[0];
          if (!state.model) state.model = legacyParts[1];
          if (!state.year) state.year = legacyParts[2];
          if (!state.modelcode && legacyParts.length >= 4) state.modelcode = legacyParts[3];
        }
        return state;
      }

      function openPicker(form) {
        targetForm = form;
        clearError();
        applyButton.disabled = true;
        var state = selectedState(form);
        var serial = ++requestSerial;
        setWaiting(brandSelect, t('Loading brands...'));
        setWaiting(modelSelect, t('Select brand first'));
        setWaiting(yearSelect, t('Select model first'));
        updatePreview();

        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
          window.jQuery(modal).modal('show');
        }

        customCategoryPickerLoad('brands').then(function (brands) {
          if (serial !== requestSerial) return;
          var hasBrand = customCategoryPickerSetOptions(brandSelect, brands, t('Select brand...'), state.brand);
          if (!hasBrand) {
            updatePreview();
            return;
          }
          setWaiting(modelSelect, t('Loading models...'));
          return customCategoryPickerLoad('models', state.brand).then(function (models) {
            if (serial !== requestSerial) return;
            var hasModel = customCategoryPickerSetOptions(modelSelect, models, t('Select model...'), state.model);
            if (!hasModel) {
              updatePreview();
              return;
            }
            setWaiting(yearSelect, t('Loading year ranges...'));
            return customCategoryPickerLoad('years', state.brand, state.model).then(function (years) {
              if (serial !== requestSerial) return;
              customCategoryPickerSetOptions(yearSelect, years, t('Select year range...'), state.year, state.modelcode);
              updatePreview();
            });
          });
        }).catch(showError);
      }

      root.querySelectorAll('.custom-category-info-trigger').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
          var form = trigger.closest('form.custom-inline-item-edit-form');
          if (form) openPicker(form);
        });
      });

      modal.querySelectorAll('[data-dismiss="modal"]').forEach(function (closeButton) {
        closeButton.addEventListener('click', function (event) {
          event.preventDefault();
          hideModal();
        });
      });

      brandSelect.addEventListener('change', function () {
        clearError();
        var serial = ++requestSerial;
        setWaiting(modelSelect, brandSelect.value ? t('Loading models...') : t('Select brand first'));
        setWaiting(yearSelect, t('Select model first'));
        updatePreview();
        if (!brandSelect.value) return;
        customCategoryPickerLoad('models', brandSelect.value).then(function (models) {
          if (serial !== requestSerial) return;
          customCategoryPickerSetOptions(modelSelect, models, t('Select model...'), '');
          updatePreview();
        }).catch(showError);
      });

      modelSelect.addEventListener('change', function () {
        clearError();
        var serial = ++requestSerial;
        setWaiting(yearSelect, modelSelect.value ? t('Loading year ranges...') : t('Select model first'));
        updatePreview();
        if (!brandSelect.value || !modelSelect.value) return;
        customCategoryPickerLoad('years', brandSelect.value, modelSelect.value).then(function (years) {
          if (serial !== requestSerial) return;
          customCategoryPickerSetOptions(yearSelect, years, t('Select year range...'), '');
          updatePreview();
        }).catch(showError);
      });

      yearSelect.addEventListener('change', updatePreview);

      applyButton.addEventListener('click', function () {
        if (!targetForm || applyButton.disabled) return;
        var selection = [brandSelect.value, modelSelect.value, yearSelect.value, selectedModelCode()];
        var fieldValues = {
          category_info: selection.join(' | '),
          category_brand: selection[0],
          category_model: selection[1],
          category_year_range: selection[2],
          category_modelcode: selection[3]
        };
        Object.keys(fieldValues).forEach(function (name) {
          var input = targetForm.querySelector('input[name="' + name + '"]');
          if (input) input.value = fieldValues[name];
        });
        var trigger = targetForm.querySelector('.custom-category-info-trigger');
        if (trigger) {
          trigger.classList.remove('is-empty');
          var textNode = trigger.querySelector('.custom-category-info-text');
          if (textNode) textNode.textContent = fieldValues.category_info;
        }
        hideModal();
      });

      clearButton.addEventListener('click', function () {
        if (!targetForm) return;
        ['category_info', 'category_brand', 'category_model', 'category_year_range', 'category_modelcode'].forEach(function (name) {
          var input = targetForm.querySelector('input[name="' + name + '"]');
          if (input) input.value = '';
        });
        var trigger = targetForm.querySelector('.custom-category-info-trigger');
        if (trigger) {
          trigger.classList.add('is-empty');
          var textNode = trigger.querySelector('.custom-category-info-text');
          if (textNode) textNode.textContent = t('Select Brand / Model / Year / Model Code');
        }
        hideModal();
      });
    }

    function initializeCustomOrderPhotos(root) {
      function ensureLightbox() {
        var existing = document.querySelector('.custom-order-photo-lightbox');
        if (existing) return existing;
        var lightbox = document.createElement('div');
        lightbox.className = 'custom-order-photo-lightbox';
      lightbox.innerHTML = '<button type="button" class="btn btn-sm btn-light custom-order-photo-lightbox-close" aria-label="' + escapeUi(t('Close')) + '">&times;</button><img src="" alt="' + escapeUi(t('Order photo')) + '">';
        function closeLightbox() {
          lightbox.classList.remove('is-open');
          lightbox.querySelector('img').removeAttribute('src');
        }
        lightbox.addEventListener('click', function (event) {
          if (event.target.tagName !== 'IMG') closeLightbox();
        });
        document.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && lightbox.classList.contains('is-open')) closeLightbox();
        });
        document.body.appendChild(lightbox);
        return lightbox;
      }

      function reloadPhotoDetail(card) {
        var orderId = parseInt(card.getAttribute('data-order-id') || '0', 10);
        var detailWrap = card.closest('.custom-order-detail-wrap');
        if (!orderId) return;
        if (!detailWrap) {
          rememberCustomOrdersScroll(card);
          window.location.reload();
          return;
        }
        detailWrap.style.minHeight = detailWrap.offsetHeight + 'px';
        detailWrap.dataset.loaded = '0';
        openCustomOrderDetail(orderId);
      }

      root.querySelectorAll('[data-custom-order-photo-card]').forEach(function (card) {
        if (card.dataset.customPhotoBound === '1') return;
        card.dataset.customPhotoBound = '1';
        var orderId = parseInt(card.getAttribute('data-order-id') || '0', 10);
        var dropzone = card.querySelector('[data-custom-order-photo-dropzone]');
        var input = card.querySelector('[data-custom-order-photo-input]');
        var progress = card.querySelector('[data-custom-order-photo-progress]');
        var progressBar = progress ? progress.querySelector('span') : null;

        function uploadPhotos(fileList) {
          var files = Array.prototype.slice.call(fileList || []).filter(function (file) {
            return file && /^image\//i.test(file.type || '');
          });
          if (!files.length || !orderId) return;
          var formData = new FormData();
          formData.append('custom_order_id', String(orderId));
          files.forEach(function (file) { formData.append('photos[]', file); });
          if (progress) progress.style.display = 'block';
          if (progressBar) progressBar.style.width = '0%';

          var xhr = new XMLHttpRequest();
          xhr.open('POST', customOrderRequestUrl('scripts/custom_orders/upload_photos.php'), true);
          xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
          xhr.upload.addEventListener('progress', function (event) {
            if (progressBar && event.lengthComputable) {
              progressBar.style.width = Math.round((event.loaded / event.total) * 100) + '%';
            }
          });
          xhr.addEventListener('load', function () {
            var payload;
            try {
              payload = JSON.parse(xhr.responseText || '{}');
            } catch (error) {
              payload = { ok: false, error: (xhr.responseText || t('Invalid server response')).substring(0, 400) };
            }
            if (xhr.status < 200 || xhr.status >= 300 || !payload.ok) {
              alert(translateMessage(payload.error || t('Photo upload failed.')));
              if (progress) progress.style.display = 'none';
              return;
            }
            reloadPhotoDetail(card);
          });
          xhr.addEventListener('error', function () {
            alert(t('Photo upload failed.'));
            if (progress) progress.style.display = 'none';
          });
          xhr.send(formData);
        }

        if (dropzone && input) {
          dropzone.addEventListener('click', function (event) {
            if (event.target !== input) input.click();
          });
          input.addEventListener('change', function () {
            uploadPhotos(input.files);
            input.value = '';
          });
          ['dragenter', 'dragover'].forEach(function (eventName) {
            dropzone.addEventListener(eventName, function (event) {
              event.preventDefault();
              event.stopPropagation();
              dropzone.classList.add('is-dragover');
            });
          });
          ['dragleave', 'drop'].forEach(function (eventName) {
            dropzone.addEventListener(eventName, function (event) {
              event.preventDefault();
              event.stopPropagation();
              dropzone.classList.remove('is-dragover');
              if (eventName === 'drop') uploadPhotos(event.dataTransfer.files);
            });
          });
        }

        card.querySelectorAll('.custom-order-photo-thumb').forEach(function (thumb) {
          thumb.addEventListener('click', function () {
            var lightbox = ensureLightbox();
            var image = lightbox.querySelector('img');
            image.src = thumb.getAttribute('data-full-src') || thumb.src;
            image.alt = thumb.alt || t('Order photo');
            lightbox.classList.add('is-open');
          });
        });

        card.querySelectorAll('.custom-order-photo-delete').forEach(function (button) {
          button.addEventListener('click', function () {
            if (!confirm(t('Delete this photo from the custom order?'))) return;
            var body = 'custom_order_id=' + encodeURIComponent(orderId) + '&photo_id=' + encodeURIComponent(button.getAttribute('data-photo-id') || '0');
            customOrderFetch('scripts/custom_orders/delete_photo.php', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
              },
              body: body
            }).then(function (response) {
              return response.text().then(function (rawBody) {
                var payload;
                try { payload = JSON.parse(rawBody); }
                catch (error) { throw new Error(rawBody || t('Invalid server response.')); }
                if (!response.ok || !payload.ok) throw new Error(payload.error || t('Photo could not be deleted.'));
                return payload;
              });
            }).then(function () {
              var wrap = button.closest('.custom-order-photo-wrap');
              if (wrap) wrap.remove();
              var grid = card.querySelector('[data-custom-order-photo-grid]');
              if (grid && !grid.querySelector('.custom-order-photo-wrap')) {
                grid.innerHTML = '<div class="text-muted small custom-order-photo-empty">' + escapeUi(t('No photos yet.')) + '</div>';
              }
            }).catch(function (error) {
              alert(translateMessage(error && error.message ? error.message : String(error)));
            });
          });
        });
      });
    }

    var CUSTOM_ORDER_COUNTRY_CODES = ['AF','AX','AL','DZ','AS','AD','AO','AI','AQ','AG','AR','AM','AW','AU','AT','AZ','BS','BH','BD','BB','BY','BE','BZ','BJ','BM','BT','BO','BQ','BA','BW','BV','BR','IO','BN','BG','BF','BI','CV','KH','CM','CA','KY','CF','TD','CL','CN','CX','CC','CO','KM','CG','CD','CK','CR','CI','HR','CU','CW','CY','CZ','DK','DJ','DM','DO','EC','EG','SV','GQ','ER','EE','SZ','ET','FK','FO','FJ','FI','FR','GF','PF','TF','GA','GM','GE','DE','GH','GI','GR','GL','GD','GP','GU','GT','GG','GN','GW','GY','HT','HM','VA','HN','HK','HU','IS','IN','ID','IR','IQ','IE','IM','IL','IT','JM','JP','JE','JO','KZ','KE','KI','KP','KR','KW','KG','LA','LV','LB','LS','LR','LY','LI','LT','LU','MO','MG','MW','MY','MV','ML','MT','MH','MQ','MR','MU','YT','MX','FM','MD','MC','MN','ME','MS','MA','MZ','MM','NA','NR','NP','NL','NC','NZ','NI','NE','NG','NU','NF','MK','MP','NO','OM','PK','PW','PS','PA','PG','PY','PE','PH','PN','PL','PT','PR','QA','RE','RO','RU','RW','BL','SH','KN','LC','MF','PM','VC','WS','SM','ST','SA','SN','RS','SC','SL','SG','SX','SK','SI','SB','SO','ZA','GS','SS','ES','LK','SD','SR','SJ','SE','CH','SY','TW','TJ','TZ','TH','TL','TG','TK','TO','TT','TN','TR','TM','TC','TV','UG','UA','AE','GB','US','UM','UY','UZ','VU','VE','VN','VG','VI','WF','EH','YE','ZM','ZW','XK'];
    var CUSTOM_ORDER_STATE_OPTIONS = {
      US: [['AL','Alabama'],['AK','Alaska'],['AZ','Arizona'],['AR','Arkansas'],['CA','California'],['CO','Colorado'],['CT','Connecticut'],['DE','Delaware'],['DC','District of Columbia'],['FL','Florida'],['GA','Georgia'],['HI','Hawaii'],['ID','Idaho'],['IL','Illinois'],['IN','Indiana'],['IA','Iowa'],['KS','Kansas'],['KY','Kentucky'],['LA','Louisiana'],['ME','Maine'],['MD','Maryland'],['MA','Massachusetts'],['MI','Michigan'],['MN','Minnesota'],['MS','Mississippi'],['MO','Missouri'],['MT','Montana'],['NE','Nebraska'],['NV','Nevada'],['NH','New Hampshire'],['NJ','New Jersey'],['NM','New Mexico'],['NY','New York'],['NC','North Carolina'],['ND','North Dakota'],['OH','Ohio'],['OK','Oklahoma'],['OR','Oregon'],['PA','Pennsylvania'],['PR','Puerto Rico'],['RI','Rhode Island'],['SC','South Carolina'],['SD','South Dakota'],['TN','Tennessee'],['TX','Texas'],['UT','Utah'],['VT','Vermont'],['VA','Virginia'],['WA','Washington'],['WV','West Virginia'],['WI','Wisconsin'],['WY','Wyoming']],
      CA: [['AB','Alberta'],['BC','British Columbia'],['MB','Manitoba'],['NB','New Brunswick'],['NL','Newfoundland and Labrador'],['NS','Nova Scotia'],['NT','Northwest Territories'],['NU','Nunavut'],['ON','Ontario'],['PE','Prince Edward Island'],['QC','Quebec'],['SK','Saskatchewan'],['YT','Yukon']],
      AU: [['ACT','Australian Capital Territory'],['NSW','New South Wales'],['NT','Northern Territory'],['QLD','Queensland'],['SA','South Australia'],['TAS','Tasmania'],['VIC','Victoria'],['WA','Western Australia']]
    };

    function customOrderCountryFlagUrl(code) {
      code = String(code || '').toLowerCase();
      if (!/^[a-z]{2}$/.test(code)) return '';
      return 'plugins/flag-icon-css/flags/4x3/' + code + '.svg';
    }

    function updateCustomCountryFlag(countrySelect) {
      if (!countrySelect) return;
      var wrap = countrySelect.closest('.custom-country-select-wrap');
      if (!wrap) return;
      var flag = wrap.querySelector('[data-country-flag]');
      if (!flag) return;
      var countryCode = normalizeCustomOrderCountryValue(countrySelect.value);
      var flagUrl = customOrderCountryFlagUrl(countryCode);
      flag.classList.toggle('is-empty', !flagUrl);
      wrap.classList.toggle('no-flag', !flagUrl);
      flag.style.backgroundImage = flagUrl ? 'url("' + flagUrl + '")' : '';
      flag.title = countryCode || '';
    }

    function customOrderCountryName(code, locale) {
      code = String(code || '').toUpperCase();
      if (code === 'XK') return 'Kosovo';
      if (typeof Intl !== 'undefined' && Intl.DisplayNames) {
        try {
          return new Intl.DisplayNames([locale || customOrdersLocale], { type: 'region' }).of(code) || code;
        } catch (error) {}
      }
      return code;
    }

    function normalizeCustomOrderCountryValue(value) {
      var raw = String(value || '').trim();
      var upper = raw.toUpperCase();
      var aliases = {
        UK: 'GB', EN: 'GB', USA: 'US',
        'UNITED STATES': 'US', 'UNITED STATES OF AMERICA': 'US',
        'UNITED KINGDOM': 'GB', 'GREAT BRITAIN': 'GB',
        GERMANY: 'DE', SLOVAKIA: 'SK', 'SLOVAK REPUBLIC': 'SK',
        CZECHIA: 'CZ', 'CZECH REPUBLIC': 'CZ', MEXICO: 'MX',
        AUSTRIA: 'AT', POLAND: 'PL', CANADA: 'CA', AUSTRALIA: 'AU',
        FRANCE: 'FR', ITALY: 'IT', SWITZERLAND: 'CH',
        NETHERLANDS: 'NL', 'THE NETHERLANDS': 'NL', BELGIUM: 'BE', SPAIN: 'ES'
      };
      if (aliases[upper]) return aliases[upper];
      if (/^[A-Z]{2}$/.test(upper)) return upper;
      for (var i = 0; i < CUSTOM_ORDER_COUNTRY_CODES.length; i++) {
        var code = CUSTOM_ORDER_COUNTRY_CODES[i];
        if (customOrderCountryName(code).toUpperCase() === upper || customOrderCountryName(code, 'en').toUpperCase() === upper) return code;
      }
      return upper;
    }

    function customOrderCountryLabel(code) {
      code = String(code || '').toUpperCase();
      return code ? code + ' - ' + customOrderCountryName(code) : '';
    }

    function populateCustomCountrySelect(select) {
      if (!select || select.dataset.countryPopulated === '1') return;
      var current = normalizeCustomOrderCountryValue(select.value);
      var countries = CUSTOM_ORDER_COUNTRY_CODES.map(function (code) {
        return { code: code, name: customOrderCountryName(code) };
      }).sort(function (a, b) {
        return a.name.localeCompare(b.name, customOrdersLocale);
      });
      select.innerHTML = '';
      var emptyOption = document.createElement('option');
      emptyOption.value = '';
      emptyOption.textContent = select.getAttribute('data-country-placeholder') || t('Country');
      select.appendChild(emptyOption);
      countries.forEach(function (country) {
        var option = document.createElement('option');
        option.value = country.code;
        option.textContent = customOrderCountryLabel(country.code);
        select.appendChild(option);
      });
      if (current && CUSTOM_ORDER_COUNTRY_CODES.indexOf(current) === -1) {
        var legacyOption = document.createElement('option');
        legacyOption.value = current;
        legacyOption.textContent = current;
        select.appendChild(legacyOption);
      }
      select.value = current;
      select.dataset.countryPopulated = '1';
    }

    function updateCustomCountryState(countrySelect) {
      if (!countrySelect) return;
      var countryCode = normalizeCustomOrderCountryValue(countrySelect.value);
      if (countrySelect.value !== countryCode && CUSTOM_ORDER_COUNTRY_CODES.indexOf(countryCode) !== -1) countrySelect.value = countryCode;
      updateCustomCountryFlag(countrySelect);
      var row = countrySelect.closest('.custom-country-state-row');
      if (!row) return;
      var stateWrap = row.querySelector('[data-state-wrap]');
      var stateSelect = row.querySelector('[data-state-select]');
      if (!stateWrap || !stateSelect) return;
      var states = CUSTOM_ORDER_STATE_OPTIONS[countryCode] || [];
      var currentState = String(stateSelect.value || stateSelect.getAttribute('data-current-state') || '').toUpperCase();
      stateSelect.innerHTML = '';
      row.classList.toggle('has-state', states.length > 0);
      if (!states.length) {
          var emptyStateOption = document.createElement('option');
          emptyStateOption.value = '';
          emptyStateOption.textContent = t('State');
          stateSelect.appendChild(emptyStateOption);
        stateWrap.hidden = true;
        stateSelect.value = '';
        stateSelect.disabled = countrySelect.disabled;
        stateSelect.setAttribute('data-current-state', '');
        return;
      }
      stateWrap.hidden = false;
      var placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = t('State / Province');
      stateSelect.appendChild(placeholder);
      var hasCurrent = false;
      states.forEach(function (state) {
        var option = document.createElement('option');
        option.value = state[0];
        option.textContent = state[0] + ' - ' + state[1];
        if (state[0] === currentState) hasCurrent = true;
        stateSelect.appendChild(option);
      });
      stateSelect.value = hasCurrent ? currentState : '';
      stateSelect.disabled = countrySelect.disabled;
      stateSelect.setAttribute('data-current-state', stateSelect.value);
    }

    function initializeCustomCountryState(root) {
      root.querySelectorAll('[data-country-select]').forEach(function (countrySelect) {
        if (countrySelect.dataset.countryStateBound !== '1') {
          countrySelect.dataset.countryStateBound = '1';
          countrySelect.addEventListener('change', function () {
            updateCustomCountryState(countrySelect);
          });
        }
        populateCustomCountrySelect(countrySelect);
        updateCustomCountryState(countrySelect);
      });
    }
    function initializeCustomBillingSame(root) {
      root.querySelectorAll('form[id^="custom-twin-header-form-"]').forEach(function (form) {
        if (form.dataset.billingSameBound === '1') return;
        form.dataset.billingSameBound = '1';
        var toggle = form.querySelector('[data-billing-same-toggle]');
        var billingWrap = form.querySelector('[data-billing-fields]');
        if (!toggle || !billingWrap) return;
        var billingFields = Array.prototype.slice.call(form.querySelectorAll('[data-billing-field]'));
        var shippingFields = {};
        Array.prototype.slice.call(form.querySelectorAll('[data-shipping-field]')).forEach(function (field) {
          shippingFields[field.getAttribute('data-shipping-field')] = field;
        });

        function copyShippingToBilling() {
          billingFields.forEach(function (field) {
            var source = shippingFields[field.getAttribute('data-billing-field')];
            if (source) {
              field.value = source.value;
              if (field.hasAttribute('data-country-select')) updateCustomCountryState(field);
            }
          });
        }

        function clearBilling() {
          billingFields.forEach(function (field) { field.value = ''; });
        }

        function applyBillingMode(clearWhenUnlocked) {
          var synced = toggle.checked;
          billingWrap.classList.toggle('is-synced', synced);
          if (synced) copyShippingToBilling();
          else if (clearWhenUnlocked) clearBilling();
          billingFields.forEach(function (field) {
            field.disabled = synced;
            if (field.hasAttribute('data-country-select')) updateCustomCountryState(field);
          });
        }

        toggle.addEventListener('change', function () {
          applyBillingMode(!toggle.checked);
        });
        Object.keys(shippingFields).forEach(function (key) {
          var field = shippingFields[key];
          field.addEventListener('input', function () { if (toggle.checked) copyShippingToBilling(); });
          field.addEventListener('change', function () { if (toggle.checked) copyShippingToBilling(); });
        });
        applyBillingMode(false);
      });
    }

    function initializeCustomContactSuggestions(root) {
      var searchableFields = [
        'customer_name', 'social_handle',
        'billing_name', 'billing_company', 'billing_company_id', 'billing_email', 'billing_phone',
        'shipping_name', 'shipping_company', 'shipping_company_id', 'shipping_email', 'shipping_phone'
      ];

      root.querySelectorAll('form[id^="custom-twin-header-form-"]').forEach(function (form) {
        if (form.dataset.contactSuggestionsBound === '1') return;
        form.dataset.contactSuggestionsBound = '1';

        var menu = document.createElement('div');
        menu.className = 'custom-contact-suggestion-menu';
        menu.setAttribute('role', 'listbox');
        document.body.appendChild(menu);
        var activeInput = null;
        var debounceTimer = null;
        var requestController = null;
        var orderIdField = form.elements.namedItem('custom_order_id');
        var currentOrderId = orderIdField ? String(orderIdField.value || '0') : '0';

        function closeMenu() {
          menu.classList.remove('is-open');
          menu.innerHTML = '';
        }

        function positionMenu(input) {
          var rect = input.getBoundingClientRect();
          menu.style.left = (window.scrollX + rect.left) + 'px';
          menu.style.top = (window.scrollY + rect.bottom + 3) + 'px';
          menu.style.width = Math.max(rect.width, 310) + 'px';
        }

        function setFormValue(fieldName, value) {
          var field = form.elements.namedItem(fieldName);
          if (!field) return;
          value = value === null || value === undefined ? '' : String(value);
          if (field.hasAttribute('data-country-select')) {
            value = normalizeCustomOrderCountryValue(value);
            populateCustomCountrySelect(field);
          }
          if (field.tagName === 'SELECT' && value !== '' && !Array.prototype.some.call(field.options, function (option) { return option.value === value; })) {
            var legacyOption = document.createElement('option');
            legacyOption.value = value;
            legacyOption.textContent = value;
            field.appendChild(legacyOption);
          }
          field.value = value;
          field.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function applyProfile(profile) {
          Object.keys(profile || {}).forEach(function (fieldName) {
            setFormValue(fieldName, profile[fieldName]);
          });
          closeMenu();
        }

        function renderResults(input, results) {
          menu.innerHTML = '';
          if (!results.length || document.activeElement !== input) {
            closeMenu();
            return;
          }
          results.forEach(function (result) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'custom-contact-suggestion-item';
            button.setAttribute('role', 'option');
            var label = document.createElement('span');
            label.className = 'custom-contact-suggestion-label';
            label.textContent = result.label || t('Saved contact');
            button.appendChild(label);
            if (result.detail) {
              var detail = document.createElement('span');
              detail.className = 'custom-contact-suggestion-detail';
              detail.textContent = result.detail;
              button.appendChild(detail);
            }
            button.addEventListener('mousedown', function (event) {
              event.preventDefault();
              applyProfile(result.profile || {});
            });
            menu.appendChild(button);
          });
          positionMenu(input);
          menu.classList.add('is-open');
        }

        searchableFields.forEach(function (fieldName) {
          var input = form.elements.namedItem(fieldName);
          if (!input || input.tagName !== 'INPUT') return;
          input.setAttribute('autocomplete', 'off');
          input.addEventListener('input', function () {
            activeInput = input;
            window.clearTimeout(debounceTimer);
            var query = String(input.value || '').trim();
            if (query.length < 2) {
              if (requestController) requestController.abort();
              closeMenu();
              return;
            }
            debounceTimer = window.setTimeout(function () {
              if (requestController) requestController.abort();
              requestController = typeof AbortController !== 'undefined' ? new AbortController() : null;
              customOrderFetch('scripts/custom_orders/contact_suggestions.php?q=' + encodeURIComponent(query) + '&exclude_id=' + encodeURIComponent(currentOrderId), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal: requestController ? requestController.signal : undefined
              }).then(function (response) {
                return response.text().then(function (rawBody) {
                  var payload;
                  try { payload = JSON.parse(rawBody); }
                  catch (error) { throw new Error(rawBody || t('Invalid suggestion response.')); }
                  if (!response.ok || !payload.ok) throw new Error(payload.error || t('Suggestions could not be loaded.'));
                  return payload.results || [];
                });
              }).then(function (results) {
                if (activeInput === input) renderResults(input, results);
              }).catch(function (error) {
                if (error && error.name === 'AbortError') return;
                closeMenu();
              });
            }, 220);
          });
          input.addEventListener('focus', function () { activeInput = input; });
          input.addEventListener('blur', function () {
            window.setTimeout(function () {
              if (!menu.matches(':hover')) closeMenu();
            }, 120);
          });
        });

        window.addEventListener('resize', function () {
          if (activeInput && menu.classList.contains('is-open')) positionMenu(activeInput);
        });
        document.addEventListener('mousedown', function (event) {
          if (!menu.contains(event.target) && !form.contains(event.target)) closeMenu();
        });
      });
    }

    function alignCustomHelpIcons(root) {
      if (!root) return;
      root.querySelectorAll('.custom-help-icon').forEach(function (icon) {
        icon.classList.remove('help-align-left', 'help-align-right', 'help-align-bottom');
        var iconRect = icon.getBoundingClientRect();
        if (!iconRect.width) return;
        var clippingParent = icon.closest('.custom-twin-edit-card, .custom-builder-order-shell, .table-responsive, .modal-content, .custom-twin-order-card, .custom-orders-panel');
        var bounds = clippingParent
          ? clippingParent.getBoundingClientRect()
          : { left: 0, right: window.innerWidth, top: 0, bottom: window.innerHeight };
        var leftSpace = iconRect.left - Math.max(0, bounds.left);
        var rightSpace = Math.min(window.innerWidth, bounds.right) - iconRect.right;
        var topSpace = iconRect.top - Math.max(0, bounds.top);
        if (leftSpace < 170) {
          icon.classList.add('help-align-left');
        } else if (rightSpace < 170) {
          icon.classList.add('help-align-right');
        }
        if (topSpace < 90) {
          icon.classList.add('help-align-bottom');
        }
      });
    }

    function initializeCustomCollapsiblePanels(root) {
      if (!root) return;

      root.querySelectorAll('[data-custom-collapsible-panel]').forEach(function (panel) {
        var toggle = panel.querySelector('[data-custom-collapsible-toggle]');
        var body = panel.querySelector('[data-custom-collapsible-body]');
        if (!toggle || !body) return;

        var orderId = panel.getAttribute('data-order-id') || '0';
        var sectionKey = panel.getAttribute('data-section-key') || 'section';
        var storageKey = 'custom-order-section-expanded:' + sectionKey + ':' + orderId;

        function setExpanded(expanded, remember) {
          toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          panel.classList.toggle('is-expanded', expanded);
          if (remember && window.jQuery) {
            var $body = window.jQuery(body);
            $body.stop(true, true);
            if (expanded) {
              body.hidden = false;
              $body.hide().slideDown(140);
            } else {
              $body.slideUp(140, function () {
                body.hidden = true;
                body.style.display = '';
              });
            }
          } else {
            body.hidden = !expanded;
            body.style.display = '';
          }
          if (remember) {
            try {
              window.sessionStorage.setItem(storageKey, expanded ? '1' : '0');
            } catch (storageError) {
            }
          }
          if (expanded) {
            window.requestAnimationFrame(function () { alignCustomHelpIcons(panel); });
          }
        }

        var initiallyExpanded = panel.getAttribute('data-default-expanded') === '1';
        try {
          var storedState = window.sessionStorage.getItem(storageKey);
          if (storedState === '1' || storedState === '0') {
            initiallyExpanded = storedState === '1';
          }
        } catch (storageError) {
        }
        setExpanded(initiallyExpanded, false);

        if (toggle.dataset.collapsibleBound === '1') return;
        toggle.dataset.collapsibleBound = '1';
        toggle.addEventListener('click', function () {
          setExpanded(toggle.getAttribute('aria-expanded') !== 'true', true);
        });
      });
    }

    function initializeCustomNoteReplies(root) {
      if (!root) return;

      root.querySelectorAll('[data-note-reply-toggle]').forEach(function (button) {
        if (button.dataset.noteReplyBound === '1') return;
        button.dataset.noteReplyBound = '1';
        button.addEventListener('click', function () {
          var selector = button.getAttribute('data-reply-form') || '';
          var notesPanel = button.closest('#custom-order-notes-panel') || root;
          var form = selector ? notesPanel.querySelector(selector) : null;
          if (!form) return;
          var shouldOpen = form.hidden;
          notesPanel.querySelectorAll('.custom-note-reply-form').forEach(function (otherForm) {
            otherForm.hidden = true;
          });
          form.hidden = !shouldOpen;
          if (shouldOpen) {
            var textarea = form.querySelector('textarea[name="note_body"]');
            if (textarea) textarea.focus();
          }
        });
      });

      root.querySelectorAll('[data-note-reply-cancel]').forEach(function (button) {
        if (button.dataset.noteReplyCancelBound === '1') return;
        button.dataset.noteReplyCancelBound = '1';
        button.addEventListener('click', function () {
          var form = button.closest('.custom-note-reply-form');
          if (!form) return;
          form.hidden = true;
          var textarea = form.querySelector('textarea[name="note_body"]');
          if (textarea) textarea.value = '';
        });
      });

      root.querySelectorAll('[data-note-edit-toggle]').forEach(function (button) {
        if (button.dataset.noteEditBound === '1') return;
        button.dataset.noteEditBound = '1';
        button.addEventListener('click', function () {
          var selector = button.getAttribute('data-edit-form') || '';
          var notesPanel = button.closest('#custom-order-notes-panel') || root;
          var form = selector ? notesPanel.querySelector(selector) : null;
          if (!form) return;
          var shouldOpen = form.hidden;
          notesPanel.querySelectorAll('.custom-note-edit-form').forEach(function (otherForm) {
            otherForm.hidden = true;
          });
          form.hidden = !shouldOpen;
          if (shouldOpen) {
            var textarea = form.querySelector('textarea[name="note_body"]');
            if (textarea) textarea.focus();
          }
        });
      });

      root.querySelectorAll('[data-note-edit-cancel]').forEach(function (button) {
        if (button.dataset.noteEditCancelBound === '1') return;
        button.dataset.noteEditCancelBound = '1';
        button.addEventListener('click', function () {
          var form = button.closest('.custom-note-edit-form');
          if (form) form.hidden = true;
        });
      });
    }

    function focusCustomOrderNote(root) {
      if (!root) return;
      var notesPanel = root.querySelector('#custom-order-notes-panel');
      if (!notesPanel) return;
      var noteId = parseInt(notesPanel.getAttribute('data-focus-note-id') || '0', 10);
      if (!noteId) return;
      var target = root.querySelector('#custom-note-' + noteId);
      if (!target) return;

      var body = notesPanel.querySelector('[data-custom-collapsible-body]');
      var toggle = notesPanel.querySelector('[data-custom-collapsible-toggle]');
      var wasCollapsed = !!(body && body.hidden);
      if (wasCollapsed && toggle) {
        toggle.click();
      }

      window.setTimeout(function () {
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        flashCustomOrdersTarget(target);
      }, wasCollapsed ? 220 : 80);

      notesPanel.setAttribute('data-focus-note-id', '0');
      try {
        var cleanUrl = new URL(window.location.href);
        cleanUrl.searchParams.delete('focus_note_id');
        window.history.replaceState({}, document.title, cleanUrl.toString());
      } catch (urlError) {
      }
    }

    function initializeCustomInlineItemEditForms(root) {
      if (!root) return;

      root.querySelectorAll('form.custom-inline-item-edit-form').forEach(function (form) {
        if (form.dataset.inlineSaveBound === '1') return;
        form.dataset.inlineSaveBound = '1';
        var inlineSubcategory = form.querySelector('[data-inline-graphics-subcategory]');
        if (inlineSubcategory) {
          var itemType = form.querySelector('input[name="item_type_code"]');
          syncCustomItemSpecGroups(itemType);
          inlineSubcategory.addEventListener('change', function () { syncCustomItemSpecGroups(itemType); });
        }
        form.addEventListener('submit', function (event) {
          event.preventDefault();
          if (!confirmCustomOrderMissingCategoryInfo(form)) return;
          var saveButton = form.querySelector('button[type="submit"]');
          var originalText = saveButton ? saveButton.textContent : t('Save');
          if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = t('Saving…');
          }

          customOrderFetch(form.action, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(form)
          })
            .then(function (response) {
              return response.text().then(function (rawBody) {
                var payload;
                try {
                  payload = JSON.parse(rawBody);
                } catch (parseError) {
                  throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 400));
                }
                if (!response.ok || !payload.ok) throw new Error(payload.message || t('Item could not be saved.'));
                return payload;
              });
            })
            .then(function () {
              var refreshedOrderIdInput = form.querySelector('input[name="custom_order_id"]');
              var refreshedOrderId = refreshedOrderIdInput ? parseInt(refreshedOrderIdInput.value || '0', 10) : 0;
              var refreshedDetailWrap = form.closest('.custom-order-detail-wrap');
              if (refreshedDetailWrap && refreshedOrderId > 0) {
                refreshedDetailWrap.style.minHeight = refreshedDetailWrap.offsetHeight + 'px';
                refreshedDetailWrap.dataset.loaded = '0';
                openCustomOrderDetail(refreshedOrderId);
                return;
              }
              if (refreshedOrderId > 0) {
                rememberCustomOrdersScroll(form);
                window.location.reload();
                return;
              }
              if (!saveButton) return;
              saveButton.classList.remove('btn-outline-success', 'btn-outline-danger');
              saveButton.classList.add('btn-success');
              saveButton.textContent = t('Saved');
              window.setTimeout(function () {
                saveButton.classList.remove('btn-success');
                saveButton.classList.add('btn-outline-success');
                saveButton.textContent = originalText;
                saveButton.disabled = false;
              }, 1200);
            })
            .catch(function (error) {
              if (!saveButton) return;
              saveButton.classList.remove('btn-outline-success', 'btn-success');
              saveButton.classList.add('btn-outline-danger');
              saveButton.textContent = t('Error');
              saveButton.title = error && error.message ? error.message : String(error);
              saveButton.disabled = false;
            });
        });
      });
    }

    function initializeInjectedDetail(root) {
      if (!root) return;

      applyCustomOrdersAccess(root);
      initializeCustomCountryState(root);
      initializeCustomBillingSame(root);
      initializeCustomOfficialNumberEditors(root);
      initializeCustomNumberComplexityForms(root);
      initializeCustomDetailRefreshForms(root);
      initializeCustomInlineStatusSelects(root);
      initializeCustomCategoryPicker(root);
      initializeCustomOrderPhotos(root);
      initializeCustomContactSuggestions(root);
      initializeCustomExportSnapshots(root);
      initializeCustomCollapsiblePanels(root);
      initializeCustomNoteReplies(root);
      focusCustomOrderNote(root);
      alignCustomHelpIcons(root);
      root.querySelectorAll('.table-responsive').forEach(function (tableWrap) {
        if (tableWrap.dataset.helpAlignmentBound === '1') return;
        tableWrap.dataset.helpAlignmentBound = '1';
        tableWrap.addEventListener('scroll', function () { alignCustomHelpIcons(tableWrap); }, { passive: true });
      });

      var accountingPanel = root.querySelector('#custom-order-accounting-panel');
      var paymentsPanel = root.querySelector('#custom-order-payments-block');
      var productBuilderPanel = root.querySelector('#custom-order-builder-panel');
      if (accountingPanel && paymentsPanel && accountingPanel.nextElementSibling !== paymentsPanel) {
        accountingPanel.insertAdjacentElement('afterend', paymentsPanel);
      }
      var productAnchorPanel = paymentsPanel || accountingPanel;
      if (productAnchorPanel && productBuilderPanel && productAnchorPanel.nextElementSibling !== productBuilderPanel) {
        productAnchorPanel.insertAdjacentElement('afterend', productBuilderPanel);
      }

      root.querySelectorAll('form[action^="scripts/custom_orders/"]').forEach(function (form) {
        if (form.classList.contains('custom-inline-item-edit-form')) return;
        if (form.dataset.customOrdersBound === '1') return;
        form.dataset.customOrdersBound = '1';
        form.addEventListener('submit', function (event) {
          if (form.classList.contains('custom-export-production-form') && !confirmCustomOrderProductionExport(form)) {
            event.preventDefault();
            return;
          }
          rememberCustomOrdersScroll(form);
        });
      });

      initializeCustomInlineItemEditForms(root);

      root.querySelectorAll('form[action="scripts/custom_orders/save_item.php"]').forEach(function (form) {
        if (form.dataset.customBuilderBound === '1') return;
        form.dataset.customBuilderBound = '1';
        var typeSelect = form.querySelector('.custom-item-type-select');
        var subcategorySelect = form.querySelector('.custom-graphics-subcategory-select');
        if (typeSelect) {
          syncCustomItemSpecGroups(typeSelect);
          typeSelect.addEventListener('change', function () { syncCustomItemSpecGroups(typeSelect); });
        }
        if (subcategorySelect && typeSelect) {
          subcategorySelect.addEventListener('change', function () { syncCustomItemSpecGroups(typeSelect); });
        }
        ['sku', 'custom_label'].forEach(function (fieldName) {
          var input = form.querySelector('input[name="' + fieldName + '"]');
          if (input) input.addEventListener('input', function () { syncBuilderPreview(form); });
        });
        syncBuilderPreview(form);
      });

      root.querySelectorAll('.custom-item-status-select').forEach(function (select) {
        syncCustomItemStatusColor(select);
        if (select.dataset.statusColorBound === '1') return;
        select.dataset.statusColorBound = '1';
        select.addEventListener('change', function () { syncCustomItemStatusColor(select); });
      });

      bindCustomCopyButtons(root);

      root.querySelectorAll('.custom-order-activity-toggle').forEach(function (activityToggle) {
        if (activityToggle.dataset.activityToggleBound === '1') return;
        activityToggle.dataset.activityToggleBound = '1';
        activityToggle.addEventListener('click', function () {
          var expanded = activityToggle.getAttribute('aria-expanded') === 'true';
          var activityModal = activityToggle.closest('.custom-order-activity-modal') || root;
          activityModal.querySelectorAll('.custom-activity-extra-row').forEach(function (activityRow) {
            activityRow.hidden = expanded;
          });
          activityToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
          activityToggle.textContent = expanded ? t('Show more') : t('Show less');
        });
      });

      root.querySelectorAll('.custom-activity-modal-close').forEach(function (closeButton) {
        if (closeButton.dataset.activityCloseBound === '1') return;
        closeButton.dataset.activityCloseBound = '1';
        closeButton.addEventListener('click', function (event) {
          event.preventDefault();
          var activityModal = closeButton.closest('.custom-order-activity-modal');
          if (activityModal && window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
            window.jQuery(activityModal).modal('hide');
          }
        });
      });
    }

    function openCustomOrderDetail(orderId, editItemId, focusNoteId, shouldScroll) {
      var row = document.querySelector('.custom-order-table-row[data-order-id="' + orderId + '"]');
      var wrap = document.getElementById('custom-detail-' + orderId);
      if (!row || !wrap) return;

      document.querySelectorAll('.custom-order-table-row.order-row-open').forEach(function (openRow) {
        var openId = parseInt(openRow.getAttribute('data-order-id') || '0', 10);
        if (openId && openId !== orderId) closeCustomOrderDetail(openId);
      });

      if (wrap.dataset.loaded === '1') {
        row.classList.add('order-row-open');
        var loadedTable = row.closest('table');
        if (loadedTable) loadedTable.classList.add('table-has-open');
        if (window.jQuery) window.jQuery(wrap).stop(true, true).slideDown(120);
        else wrap.style.display = 'block';
        if (shouldScroll) row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (focusNoteId) {
          var loadedNotesPanel = wrap.querySelector('#custom-order-notes-panel');
          if (loadedNotesPanel) loadedNotesPanel.setAttribute('data-focus-note-id', String(focusNoteId));
          focusCustomOrderNote(wrap);
        }
        return;
      }

      row.classList.add('order-row-open');
      var table = row.closest('table');
      if (table) table.classList.add('table-has-open');
      wrap.style.display = 'block';
      wrap.innerHTML = '<div class="p-3 text-muted"><span class="spinner-border spinner-border-sm mr-2"></span>' + escapeUi(t('Loading custom order detail…')) + '</div>';

      customOrderFetch('scripts/custom_orders/get_order_detail.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: 'custom_order_id=' + encodeURIComponent(orderId) +
          (customOrderHelpOverride ? '&help_lang=' + encodeURIComponent(customOrderHelpOverride) : '') +
          (editItemId ? '&edit_item_id=' + encodeURIComponent(editItemId) : '') +
          (focusNoteId ? '&focus_note_id=' + encodeURIComponent(focusNoteId) : '')
      })
        .then(function (response) {
          return response.text().then(function (rawBody) {
            var payload = null;
            try {
              payload = JSON.parse(rawBody);
            } catch (parseError) {
              var serverMessage = String(rawBody || '').trim().substring(0, 500);
              throw new Error(
                t('The custom order detail endpoint returned HTTP {status} instead of JSON', { status: response.status }) +
                (serverMessage ? ': ' + serverMessage : '.')
              );
            }
            if (!response.ok || !payload || !payload.ok) {
              throw new Error(payload && payload.error ? payload.error : t('Detail request failed (HTTP {status}).', { status: response.status }));
            }
            return payload;
          });
        })
        .then(function (payload) {
          wrap.innerHTML = payload.html;
          wrap.dataset.loaded = '1';
          initializeInjectedDetail(wrap);
          wrap.style.minHeight = '';
          if (shouldScroll) wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
        })
        .catch(function (error) {
          wrap.style.minHeight = '';
          wrap.innerHTML = '<div class="alert alert-danger mb-0">' + escapeUi(t('Custom order detail could not be loaded:')) + ' ' +
            escapeUi(translateMessage(error && error.message ? error.message : String(error))) + '</div>';
        });
    }

    document.querySelectorAll('.custom-order-table-row[data-order-id]').forEach(function (row) {
      row.addEventListener('click', function (event) {
        if (event.target && event.target.closest('a, button, input, select, textarea, label')) return;
        var orderId = parseInt(row.getAttribute('data-order-id') || '0', 10);
        var wrap = document.getElementById('custom-detail-' + orderId);
        if (row.classList.contains('order-row-open') && wrap && wrap.style.display !== 'none') closeCustomOrderDetail(orderId);
        else openCustomOrderDetail(orderId);
      });
    });

    document.addEventListener('click', function (event) {
      var button = event.target && event.target.closest ? event.target.closest('.custom-order-take-btn') : null;
      if (!button) return;
      event.preventDefault();
      event.stopPropagation();
      if (button.dataset.takeOrderBusy === '1') return;

      var orderId = parseInt(button.getAttribute('data-custom-order-id') || '0', 10);
      if (!orderId) return;

      var originalText = button.textContent || t('Take');
      button.dataset.takeOrderBusy = '1';
      button.disabled = true;
      button.textContent = t('Taking...');

      var formData = new FormData();
      formData.append('custom_order_id', String(orderId));
      customOrderFetch(button.getAttribute('data-action') || 'scripts/custom_orders/take_order.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
      })
        .then(function (response) {
          return response.text().then(function (rawBody) {
            var payload;
            try {
              payload = JSON.parse(rawBody);
            } catch (parseError) {
              throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 400));
            }
            if (!response.ok || !payload.ok) throw new Error(payload.message || t('Custom order could not be taken.'));
            return payload;
          });
        })
        .then(function (payload) {
          document.querySelectorAll('[data-custom-assigned-cell="' + orderId + '"]').forEach(function (cell) {
            cell.innerHTML = payload.assignment_html || '';
          });
          refreshCustomOrderAssignmentAccess(orderId);
        })
        .catch(function (error) {
          button.dataset.takeOrderBusy = '0';
          button.disabled = false;
          button.textContent = originalText;
          alert(translateMessage(error && error.message ? error.message : String(error)));
        });
    });

    document.addEventListener('click', function (event) {
      var button = event.target && event.target.closest ? event.target.closest('.custom-order-remove-assignment-btn') : null;
      if (!button) return;
      event.preventDefault();
      event.stopPropagation();
      if (button.dataset.removeAssignmentBusy === '1') return;
      if (!confirm(t('Remove this assignment?'))) return;

      var assignmentId = parseInt(button.getAttribute('data-assignment-id') || '0', 10);
      var orderId = parseInt(button.getAttribute('data-custom-order-id') || '0', 10);
      if (!assignmentId || !orderId) return;

      button.dataset.removeAssignmentBusy = '1';
      button.disabled = true;

      var formData = new FormData();
      formData.append('assignment_id', String(assignmentId));
      formData.append('custom_order_id', String(orderId));
      customOrderFetch('scripts/custom_orders/remove_order_assignment.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
      })
        .then(function (response) {
          return response.text().then(function (rawBody) {
            var payload;
            try {
              payload = JSON.parse(rawBody);
            } catch (parseError) {
              throw new Error(String(rawBody || t('Invalid server response')).trim().substring(0, 400));
            }
            if (!response.ok || !payload.ok) throw new Error(payload.message || t('Assignment could not be removed.'));
            return payload;
          });
        })
        .then(function (payload) {
          document.querySelectorAll('[data-custom-assigned-cell="' + orderId + '"]').forEach(function (cell) {
            cell.innerHTML = cell.classList.contains('custom-order-assigned-cell')
              ? (payload.assignment_list_html || '')
              : (payload.assignment_html || '');
          });
          refreshCustomOrderAssignmentAccess(orderId);
        })
        .catch(function (error) {
          button.dataset.removeAssignmentBusy = '0';
          button.disabled = false;
          alert(translateMessage(error && error.message ? error.message : String(error)));
        });
    });

    document.addEventListener('click', function (event) {
      var closeButton = event.target.closest('.btn-close-custom-order-detail');
      if (!closeButton) return;
      event.preventDefault();
      event.stopPropagation();
      closeCustomOrderDetail(parseInt(closeButton.getAttribute('data-order-id') || '0', 10));
    });

    var autoOpenOrderId = <?= (int) $customOrdersAutoOpenId ?>;
    var autoEditItemId = <?= (int) $customOrdersAutoEditItemId ?>;
    var autoFocusNoteId = <?= (int) $customOrdersAutoFocusNoteId ?>;
    if (autoOpenOrderId > 0) {
      window.setTimeout(function () { openCustomOrderDetail(autoOpenOrderId, autoEditItemId, autoFocusNoteId, true); }, 0);
    }

    document.querySelectorAll('form[action="scripts/custom_orders/save_item.php"]').forEach(function (form) {
      var typeSelect = form.querySelector('.custom-item-type-select');
      var subcategorySelect = form.querySelector('.custom-graphics-subcategory-select');
      if (typeSelect) {
        syncCustomItemSpecGroups(typeSelect);
        typeSelect.addEventListener('change', function () {
          syncCustomItemSpecGroups(typeSelect);
        });
      }
      if (subcategorySelect && typeSelect) {
        subcategorySelect.addEventListener('change', function () {
          syncCustomItemSpecGroups(typeSelect);
        });
      }

      ['sku', 'custom_label'].forEach(function (fieldName) {
        var input = form.querySelector('input[name="' + fieldName + '"]');
        if (!input) return;
        input.addEventListener('input', function () {
          syncBuilderPreview(form);
        });
      });

      syncBuilderPreview(form);
    });

    bindCustomCopyButtons(document);

    document.querySelectorAll('.custom-order-activity-toggle').forEach(function (activityToggle) {
      if (activityToggle.dataset.activityToggleBound === '1') return;
      activityToggle.dataset.activityToggleBound = '1';
      activityToggle.addEventListener('click', function () {
        var expanded = activityToggle.getAttribute('aria-expanded') === 'true';
        var activityModal = activityToggle.closest('.custom-order-activity-modal') || document;
        activityModal.querySelectorAll('.custom-activity-extra-row').forEach(function (row) {
          row.hidden = expanded;
        });
        activityToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        activityToggle.textContent = expanded ? t('Show more') : t('Show less');
      });
    });

    document.querySelectorAll('.custom-activity-modal-close').forEach(function (closeButton) {
      if (closeButton.dataset.activityCloseBound === '1') return;
      closeButton.dataset.activityCloseBound = '1';
      closeButton.addEventListener('click', function (event) {
        event.preventDefault();
        var activityModal = closeButton.closest('.custom-order-activity-modal');
        if (activityModal && window.jQuery && window.jQuery.fn && window.jQuery.fn.modal) {
          window.jQuery(activityModal).modal('hide');
        }
      });
    });

    initializeCustomCountryState(document);
    initializeCustomBillingSame(document);
    initializeCustomOfficialNumberModal();
    initializeCustomOfficialNumberEditors(document);
    initializeCustomNumberComplexityForms(document);
    initializeCustomDetailRefreshForms(document);
    initializeCustomInlineStatusSelects(document);
    initializeCustomInlineItemEditForms(document);
    initializeCustomCategoryPicker(document);
    initializeCustomOrderPhotos(document);
    initializeCustomContactSuggestions(document);
    initializeCustomExportSnapshots(document);
    initializeNewCustomLeadGuard(document);
    applyCustomOrdersAccess(document);
    initializeCustomCollapsiblePanels(document);
    initializeCustomNoteReplies(document);
    focusCustomOrderNote(document);
    alignCustomHelpIcons(document);
    var helpAlignmentFrame = 0;
    window.addEventListener('resize', function () {
      window.cancelAnimationFrame(helpAlignmentFrame);
      helpAlignmentFrame = window.requestAnimationFrame(function () {
        alignCustomHelpIcons(document);
      });
    });
    document.querySelectorAll('.table-responsive').forEach(function (tableWrap) {
      tableWrap.addEventListener('scroll', function () { alignCustomHelpIcons(tableWrap); }, { passive: true });
    });
    if (window.jQuery) {
      window.jQuery(document).on('shown.bs.modal.customOrderHelp', '.modal', function () {
        alignCustomHelpIcons(this);
      });
    }
  })();
</script>
