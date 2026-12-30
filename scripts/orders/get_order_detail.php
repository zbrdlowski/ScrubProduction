<?php
declare(strict_types=1);
ob_start();
register_shutdown_function(function () {
  $err = error_get_last();
  if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
    while (ob_get_level() > 0)
      ob_end_clean();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'PHP Fatal: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']]);
  }
});
// pozor, odskoky v textarea sposobuje <div class="g-opt-note-display"> Ak dám formatovať dokument
session_start();
header('Content-Type: application/json; charset=utf-8');
function seatCoverOptionIsFilled($value): bool
{
  if (is_array($value) || is_object($value)) {
    return false;
  }

  $value = trim((string) $value);
  if ($value === '') {
    return false;
  }

  $negativeValues = ['no', 'nie', 'nein', 'non', 'false', '0', 'n/a', '-', 'x'];
  return !in_array(mb_strtolower($value), $negativeValues, true);
}

function orderDetailMoneyValue($value): ?float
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

function orderDetailBooleanValue($value): bool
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

function orderDetailSourceMetaIsFollowup(array $sourceMeta): bool
{
  return is_array($sourceMeta['_followup'] ?? null) && !empty($sourceMeta['_followup']['is_followup']);
}

function orderDetailSanitizeFollowupSourceMeta(array $sourceMeta): array
{
  if (!orderDetailSourceMetaIsFollowup($sourceMeta)) {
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

function orderDetailTableColumns(mysqli $conn, string $tableName): array
{
  static $cache = [];
  if (isset($cache[$tableName])) {
    return $cache[$tableName];
  }

  $columns = [];
  $stmt = $conn->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
  if (!$stmt) {
    $cache[$tableName] = $columns;
    return $columns;
  }

  $stmt->bind_param('s', $tableName);
  $stmt->execute();
  $res = $stmt->get_result();
  while ($row = $res->fetch_assoc()) {
    $columns[] = (string) ($row['COLUMN_NAME'] ?? '');
  }
  $stmt->close();

  $cache[$tableName] = $columns;
  return $columns;
}

/**
 * odhadované rozdelenie nákladov pre jednotlivé dpt....
 * Hodnoty sú v percentách a mali by sa sčítať na 100 pre každý zdroj.
 */
/**
 * Percentuálne rozdelenie hodnoty objednávky podľa zdroja a kombinácie typov.
 *
 * Štruktúra: [ 'ZDROJ' => [ 'TYPY' => [ 'kategoria' => %, ... ], ... ], ... ]
 *
 * TYPY sú vždy zoradené ako G, F, P, S (napr. GFP, GPS, GFPS).
 * Percentá v každom riadku sa MUSIA sčítať na 100.
 * Kategórie s 0% vynechať — nezobrazujú sa v breakdowne.
 * Shipping je vždy prítomný (okrem prípadov kde je reálne 0).
 *
 * Dostupné kľúče: graphics | plastics | seat_covers | fitting | shipping | other
 */
function orderDetailPercentageBreakdownBySource(): array
{
  $ebay = [
    // ── Iba grafika ──────────────────────────────────────── súčet = 100
    'G' => [
      'graphics' => 90,
      'shipping' => 10,
    ],
    // ── Grafika + Plasty ─────────────────────────────────── súčet = 100
    'GP' => [
      'graphics' => 45,
      'plastics' => 45,
      'shipping' => 10,
    ],
    // ── Grafika + Fitting + Plasty ───────────────────────── súčet = 100
    'GFP' => [
      'graphics' => 40,
      'fitting'  => 10,
      'plastics' => 40,
      'shipping' => 10,
    ],
    // ── Grafika + Fitting + Plasty + Seat Cover ──────────── súčet = 100
    'GFPS' => [
      'graphics'    => 35,
      'fitting'     => 10,
      'plastics'    => 35,
      'seat_covers' => 10,
      'shipping'    => 10,
    ],
    // ── Grafika + Plasty + Seat Cover ────────────────────── súčet = 100
    'GPS' => [
      'graphics'    => 40,
      'plastics'    => 40,
      'seat_covers' => 10,
      'shipping'    => 10,
    ],
    // ── Iba Plasty ───────────────────────────────────────── súčet = 100
    'P' => [
      'plastics' => 90,
      'shipping' => 10,
    ],
    // ── Iba Seat Cover ───────────────────────────────────── súčet = 100
    'S' => [
      'seat_covers' => 90,
      'shipping'    => 10,
    ],
  ];

  // MX Locker — upraviť podľa potreby (zatiaľ rovnaké ako eBay)
  $mxLocker = $ebay;

  return [
    'EBAY'      => $ebay,
    'MX_LOCKER' => $mxLocker,
  ];
}

function productSpecDepartmentForItemType(string $itemTypeCode): string
{
  $itemTypeCode = strtoupper(trim($itemTypeCode));
  if ($itemTypeCode === 'M') {
    $itemTypeCode = 'G';
  }
  if ($itemTypeCode === 'T') {
    $itemTypeCode = 'P';
  }

  return in_array($itemTypeCode, ['G', 'S', 'P', 'F'], true) ? $itemTypeCode : '';
}

function productSpecDepartmentForItem(array $item): string
{
  $department = productSpecDepartmentForItemType((string) ($item['item_type_code'] ?? ''));
  if ($department !== '') {
    return $department;
  }

  if (function_exists('dept_get_departments')) {
    $departments = dept_get_departments(
      (string) ($item['custom_label'] ?? ''),
      (string) ($item['sku'] ?? '')
    );

    if (count($departments) === 1) {
      $resolvedDepartment = strtoupper(trim((string) $departments[0]));
      if (in_array($resolvedDepartment, ['G', 'S', 'P', 'F'], true)) {
        return $resolvedDepartment;
      }
    }
  }

  return '';
}

function productSpecValueIsFilled($value): bool
{
  if (is_array($value) || is_object($value) || $value === null) {
    return false;
  }

  return trim((string) $value) !== '';
}

function productSpecNormalizeKey(string $key): string
{
  $key = trim(mb_strtolower($key, 'UTF-8'));
  $key = preg_replace('/[^a-z0-9]+/u', '-', $key) ?? $key;
  $key = trim($key, '-');
  return preg_replace('/-+/', '-', $key) ?? $key;
}

function productSpecNormalizedValueMap(array $data): array
{
  $normalized = [];
  foreach ($data as $rawKey => $rawValue) {
    if (!is_scalar($rawValue) && $rawValue !== null) {
      continue;
    }

    $normalizedKey = productSpecNormalizeKey((string) $rawKey);
    if ($normalizedKey === '') {
      continue;
    }

    $normalized[$normalizedKey] = $rawValue;
  }

  return $normalized;
}

function productSpecValueFromKeys(array $data, array $keys): string
{
  $normalizedMap = productSpecNormalizedValueMap($data);
  foreach ($keys as $key) {
    if (!array_key_exists($key, $data)) {
      $normalizedKey = productSpecNormalizeKey((string) $key);
      if ($normalizedKey === '' || !array_key_exists($normalizedKey, $normalizedMap)) {
        continue;
      }
      $value = $normalizedMap[$normalizedKey];
      if (is_array($value) || is_object($value) || $value === null) {
        continue;
      }

      $value = trim((string) $value);
      if ($value !== '') {
        return $value;
      }
      continue;
    }

    $value = $data[$key];
    if (is_array($value) || is_object($value) || $value === null) {
      continue;
    }

    $value = trim((string) $value);
    if ($value !== '') {
      return $value;
    }
  }

  return '';
}

function productSpecFieldRoleFromParts(string $specKey, string $sourceKey, string $label): string
{
  $candidates = array_values(array_filter([
    productSpecNormalizeKey($specKey),
    productSpecNormalizeKey($sourceKey),
    productSpecNormalizeKey($label),
  ]));

  foreach ($candidates as $candidate) {
    if (
      in_array($candidate, ['material', 'base-material', 'graphics-material'], true)
      || preg_match('/(?:^|-)base-material$/', $candidate)
      || preg_match('/(?:^|-)graphics-material$/', $candidate)
    ) {
      return 'material';
    }

    if (
      in_array($candidate, ['finish', 'graphics-finish'], true)
      || preg_match('/(?:^|-)graphics-finish$/', $candidate)
    ) {
      return 'finish';
    }

    if ($candidate === 'grip' || preg_match('/(?:^|-)grip$/', $candidate)) {
      return 'grip';
    }

    if (
      in_array($candidate, ['tr-swingarms', 'swingarms'], true)
      || preg_match('/(?:^|-)tr-swingarms$/', $candidate)
    ) {
      return 'tr_swingarms';
    }

    if (
      in_array($candidate, ['waterproof-seams', 'seat-waterproof-seams'], true)
      || preg_match('/(?:^|-)waterproof-seams$/', $candidate)
    ) {
      return 'waterproof_seams';
    }

    if (preg_match('/(?:^|-)printed-ribs$/', $candidate)) {
      return 'printed_ribs';
    }

    if ($candidate === 'printer' || preg_match('/(?:^|-)printer$/', $candidate)) {
      return 'printer';
    }
  }

  return '';
}

function productSpecFieldRole(array $meta): string
{
  return productSpecFieldRoleFromParts(
    (string) ($meta['spec_key'] ?? ''),
    (string) ($meta['source_key'] ?? ''),
    (string) ($meta['label'] ?? '')
  );
}

function productSpecAddControlClass(array &$meta, string $class): void
{
  $classes = preg_split('/\s+/', trim((string) ($meta['control_class'] ?? ''))) ?: [];
  if (!in_array($class, $classes, true)) {
    $classes[] = $class;
  }
  $meta['control_class'] = trim(implode(' ', array_filter($classes)));
}

function productSpecFieldMeta(array $definition): array
{
  $specKey = (string) ($definition['spec_key'] ?? '');
  $department = (string) ($definition['department'] ?? '');
  $sourceKey = (string) ($definition['source_key'] ?? '');
  $fieldType = (string) ($definition['field_type'] ?? 'dropdown');
  $label = (string) ($definition['label'] ?? $specKey);

  $meta = [
    'spec_key' => $specKey,
    'department' => $department,
    'field_type' => $fieldType,
    'label' => $label,
    'apply_to_subcategories' => (int) (($definition['apply_to_subcategories'] ?? 0) ? 1 : 0),
    'field_sort_order' => (int) ($definition['field_sort_order'] ?? 999),
    'source_key' => $sourceKey,
    'source_keys' => array_values(array_unique(array_filter([
      $sourceKey,
      str_replace('-', '_', $sourceKey),
    ]))),
    'internal_key' => '_' . $specKey,
    'render' => $fieldType === 'text' ? 'input' : 'select',
    'wrapper_class' => 'print-setting-field product-spec-label',
    'control_class' => 'item-print-generic item-product-spec-field',
    'placeholder' => '',
    'empty_label' => 'Select...',
    'fallback_options' => [],
    'autocomplete_key' => '',
    'write_source_key' => true,
  ];
  $isNoteLikeField = (
  preg_match('/(?:^|_)(note|buyer_note|my_item_note)$/i', $specKey)
  || in_array(productSpecNormalizeKey($sourceKey), ['note', 'buyer-note', 'my-item-note'], true)
  || in_array(productSpecNormalizeKey($label), ['note', 'buyer-note', 'my-item-note'], true)
);

  switch ($specKey) {
    case 'graphics_material':
      $meta['internal_key'] = '_print_material';
      $meta['source_keys'] = ['base-material', 'base_material', 'material', 'graphics-material', 'graphics_material'];
      $meta['control_class'] = 'item-print-material item-product-spec-field';
      break;
    case 'graphics_finish':
      $meta['internal_key'] = '_print_finish';
      $meta['source_keys'] = ['graphics-finish', 'graphics_finish', 'finish'];
      $meta['control_class'] = 'item-print-finish item-product-spec-field';
      break;
    case 'graphics_grip':
      $meta['internal_key'] = '_print_grip';
      $meta['source_keys'] = ['grip'];
      $meta['control_class'] = 'item-print-grip item-product-spec-field';
      $meta['wrapper_class'] .= ' print-setting-field-grip';
      break;
    case 'graphics_tr_swingarms':
      $meta['internal_key'] = '_print_tr_swingarms';
      $meta['source_keys'] = ['tr-swingarms', 'tr_swingarms'];
      $meta['control_class'] = 'item-print-tr-swingarms item-product-spec-field';
      $meta['wrapper_class'] .= ' print-setting-field-swingarms';
      break;
    case 'graphics_printer':
      $meta['internal_key'] = '_printer';
      $meta['source_keys'] = [];
      $meta['control_class'] = 'item-print-printer item-product-spec-field';
      break;
    case 'graphics_name':
      $meta['internal_key'] = '_graphics_name';
      $meta['source_keys'] = ['name', 'rider-name', 'rider_name', 'custom-name'];
      $meta['render'] = 'autocomplete';
      break;
    case 'graphics_number':
      $meta['internal_key'] = '_graphics_number';
      $meta['source_keys'] = ['number', 'race-number', 'race_number', 'rider-number'];
      $meta['render'] = 'autocomplete';
      break;
    case 'graphics_note':
      $meta['internal_key'] = '_graphics_note';
      $meta['source_keys'] = ['note'];
      $meta['source_key'] = 'note';
      $meta['render'] = 'textarea';
      $meta['control_class'] = 'item-print-generic item-product-spec-field g-opt-note-textarea';
      $meta['write_source_key'] = true;
      $meta['placeholder'] = 'Poznámka...';
      break;
    case 'seat_patch_applied':
      $meta['internal_key'] = '_seat_patch_applied';
      $meta['source_keys'] = ['patch-style'];
      $meta['fallback_options'] = ['0' => '✗', '1' => '✓'];
      break;
  }

  $fieldRole = productSpecFieldRoleFromParts($specKey, $sourceKey, $label);
  if ($fieldRole === 'material') {
    productSpecAddControlClass($meta, 'item-print-material');
    productSpecAddControlClass($meta, 'item-print-generic');
  } elseif ($fieldRole === 'finish') {
    productSpecAddControlClass($meta, 'item-print-finish');
    productSpecAddControlClass($meta, 'item-print-generic');
  } elseif ($fieldRole === 'grip') {
    productSpecAddControlClass($meta, 'item-print-grip');
  } elseif ($fieldRole === 'tr_swingarms') {
    productSpecAddControlClass($meta, 'item-print-tr-swingarms');
  } elseif (in_array($fieldRole, ['waterproof_seams', 'printed_ribs'], true)) {
    productSpecAddControlClass($meta, 'item-print-seat-attention');
    $meta['wrapper_class'] .= ' print-setting-field-seat-attention';
  } elseif ($fieldRole === 'printer') {
    productSpecAddControlClass($meta, 'item-print-printer');
  }

  if ($isNoteLikeField) {
    $meta['render'] = 'textarea';
    $meta['control_class'] = 'item-print-generic item-product-spec-field g-opt-note-textarea';
    $meta['placeholder'] = 'Poznámka...';
    $meta['wrapper_class'] = 'product-spec-label g-opt-note-field';
  }

  if ($specKey === 'graphics_name') {
    $meta['wrapper_class'] = 'print-setting-field product-spec-label';
    $meta['autocomplete_key'] = 'graphics_name';
    $meta['placeholder'] = 'Rider name';
  } elseif ($specKey === 'graphics_number') {
    $meta['wrapper_class'] = 'print-setting-field product-spec-label';
    $meta['autocomplete_key'] = 'graphics_number';
    $meta['placeholder'] = 'Race #';
  }

  if ($meta['source_key'] === '' && !empty($meta['source_keys'][0])) {
    $meta['source_key'] = (string) $meta['source_keys'][0];
  }

  return $meta;
}

function productSpecFieldCurrentValue(array $meta, array $extOptArr, array $internalOptArr, string $sourceCode = '', string $orderBuyerNote = '', array $sourceMeta = [], string $itemTitle = ''): string
{
  $internalKey = (string) ($meta['internal_key'] ?? '');
  if ($internalKey !== '' && array_key_exists($internalKey, $internalOptArr)) {
    $internalValue = $internalOptArr[$internalKey];
    if (!is_array($internalValue) && !is_object($internalValue) && $internalValue !== null) {
      $internalValue = trim((string) $internalValue);
      if ($internalValue !== '') {
        return $internalValue;
      }
    } else {
      return '';
    }
  }

  if ((string) ($meta['spec_key'] ?? '') === 'graphics_note') {
    $parts = [];
    $seenNormalizedKeys = [];
    $seenValues = [];

    foreach ((array) ($meta['source_keys'] ?? []) as $key) {
      $normalizedKey = productSpecNormalizeKey((string) $key);

      if ($normalizedKey === '' || isset($seenNormalizedKeys[$normalizedKey])) {
        continue;
      }

      $seenNormalizedKeys[$normalizedKey] = true;

      $value = productSpecValueFromKeys($extOptArr, [(string) $key]);
      $value = trim((string) $value);

      if ($value === '') {
        continue;
      }

      $valueHash = md5($value);
      if (isset($seenValues[$valueHash])) {
        continue;
      }

      $seenValues[$valueHash] = true;

      if ($normalizedKey === 'note') {
        $parts[] = "Note:\n" . $value;
        continue;
      }

      if ($normalizedKey === 'buyer-note') {
        $parts[] = "Buyer note:\n" . $value;
        continue;
      }

      $parts[] = $value;
    }

    if (!empty($parts)) {
      return trim(implode("\n\n", $parts));
    }
  }

  $currentValue = productSpecValueFromKeys($extOptArr, (array) ($meta['source_keys'] ?? []));
  if ($currentValue !== '') {
    return $currentValue;
  }

  $sourceCode = strtoupper(trim($sourceCode));
  $sourceKeyNormalized = productSpecNormalizeKey((string) ($meta['source_key'] ?? ''));
  $labelNormalized = productSpecNormalizeKey((string) ($meta['label'] ?? ''));
  $specKeyNormalized = productSpecNormalizeKey((string) ($meta['spec_key'] ?? ''));
  $isEbaySource = strpos($sourceCode, 'EBAY') !== false;

  $isMyItemNoteField = (
    $sourceKeyNormalized === 'my-item-note'
    || $labelNormalized === 'my-item-note'
    || $labelNormalized === 'scrub-note'
    || preg_match('/(?:^|-)my-item-note$/', $specKeyNormalized)
  );
  if ($isMyItemNoteField) {
    $myItemNote = orderDetailSourceRawValueFromKeys($extOptArr['_source_raw'] ?? null, [
      'my-item-note',
      'my_item_note',
      'My item note',
      'My Item Note',
      'internal_note',
      'internal-note',
      'Internal note',
      'Internal Note',
    ]);
    if ($myItemNote === '' && $isEbaySource) {
      $myItemNote = productSpecValueFromKeys($sourceMeta, [
        'my_item_note',
        'my-item-note',
        'My item note',
        'My Item Note',
        'internal_note',
        'internal-note',
        'Internal note',
        'Internal Note',
      ]);
    }
    if ($myItemNote === '' && $isEbaySource) {
      $myItemNote = orderDetailEbayMyItemNoteFromTitle($itemTitle, $extOptArr);
    }
    return $myItemNote;
  }

  $isBuyerNoteField = (
    $sourceKeyNormalized === 'buyer-note'
    || $labelNormalized === 'buyer-note'
    || preg_match('/(?:^|-)buyer-note$/', $specKeyNormalized)
  );
  if ($isBuyerNoteField) {
    $buyerNote = orderDetailSourceRawBuyerNoteValue($extOptArr['_source_raw'] ?? null);
    if ($buyerNote === '') {
      $buyerNote = productSpecValueFromKeys($sourceMeta, [
        'customer_note',
        'customer-note',
        'buyer_note',
        'buyer-note',
        'Buyer note',
        'Buyer Note',
      ]);
    }
    if ($buyerNote !== '') {
      return $buyerNote;
    }
  }

  if (
    strpos($sourceCode, 'SHOPTET') !== false
    && (
      $sourceKeyNormalized === 'buyer-note'
      || $labelNormalized === 'buyer-note'
      || preg_match('/(?:^|-)buyer-note$/', $specKeyNormalized)
    )
  ) {
    $buyerNote = productSpecValueFromKeys($extOptArr, ['buyer-note', 'buyer_note', 'Buyer note', 'Buyer Note', 'note', 'Note']);
    if ($buyerNote === '') {
      $buyerNote = orderDetailSourceRawBuyerNoteValue($extOptArr['_source_raw'] ?? null);
    }
    return $buyerNote !== '' ? $buyerNote : trim($orderBuyerNote);
  }

  return '';
}

function orderDetailSourceRawValueFromKeys($sourceRaw, array $keys): string
{
  if (is_array($sourceRaw)) {
    $data = $sourceRaw;
  } elseif (is_string($sourceRaw) && trim($sourceRaw) !== '') {
    $data = json_decode($sourceRaw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($data)) {
      return '';
    }
  } else {
    return '';
  }

  return productSpecValueFromKeys($data, $keys);
}

function orderDetailEbayMyItemNoteFromTitle(string $itemTitle, array $extOptArr): string
{
  $itemTitle = trim($itemTitle);
  if ($itemTitle === '') {
    return '';
  }

  $sourceTitle = productSpecValueFromKeys($extOptArr, [
    'Item title',
    'Item Title',
    'item_title',
    'itemName',
    'item_name',
  ]);

  if ($sourceTitle === '') {
    $sourceTitle = orderDetailSourceRawValueFromKeys($extOptArr['_source_raw'] ?? null, [
      'Item title',
      'Item Title',
      'item_title',
      'itemName',
      'item_name',
    ]);
  }

  if ($sourceTitle === '' || strcasecmp($itemTitle, $sourceTitle) === 0) {
    return '';
  }

  $note = preg_replace('/^\s*(?:plastics\s*\+\s*graphics|graphics|plastics|seat\s*cover|fitting)\s*/iu', '', $itemTitle) ?? $itemTitle;
  $note = trim($note);

  return $note !== '' && strcasecmp($note, $sourceTitle) !== 0 ? $note : '';
}

function orderDetailSourceRawBuyerNoteValue($sourceRaw): string
{
  return orderDetailSourceRawValueFromKeys($sourceRaw, [
    'customer_note',
    'customer-note',
    'buyer_note',
    'buyer-note',
    'Buyer note',
    'Buyer Note',
    'remark',
    'Remark',
    'note',
    'Note',
  ]);
}
function orderDetailBuyerNoteValue(array $order, array $sourceMeta): string
{
  $note = productSpecValueFromKeys($sourceMeta, [
    'customer_note',
    'customer-note',
    'buyer_note',
    'buyer-note',
    'Buyer note',
    'Buyer Note',
    'remark',
    'Remark',
  ]);
  if ($note !== '') {
    return $note;
  }

  return productSpecValueFromKeys($order, ['note', 'customer_note', 'buyer_note', 'remark']);
}

function orderDetailProductNoteType(string $key, array $typesByKey = []): string
{
  $key = productSpecNormalizeKey($key);
  if (isset($typesByKey[$key])) {
    return $typesByKey[$key];
  }
  if (preg_match('/(?:^|-)(?:scrub-note|my-item-note|internal-note)$/', $key)) {
    return 'Scrub Note';
  }
  if (preg_match('/(?:^|-)(?:buyer-note|customer-note)$/', $key)
    || in_array($key, ['note', 'remark', 'graphics-note', 'plastics-note', 'seat-note', 'fitting-note'], true)) {
    return 'Buyer Note';
  }
  return '';
}

function orderDetailItemProductNotes(array $options, array $internalOptions, array $typesByKey): array
{
  $rawOptions = $options['_source_raw'] ?? [];
  if (is_string($rawOptions)) {
    $rawOptions = jsonDecodeAssocSafe($rawOptions);
  }

  $scrubNoteOverride = ordersItemScrubNoteOverride($options);
  $notes = $scrubNoteOverride === null ? [] : ['Scrub Note' => [$scrubNoteOverride]];
  // Use stored edits first, then the imported option values, then the raw import.
  foreach ([$internalOptions, $options, (array) $rawOptions] as $source) {
    $sourceNotes = [];
    foreach ($source as $key => $value) {
      $type = orderDetailProductNoteType((string) $key, $typesByKey);
      if ($type !== '' && !isset($notes[$type]) && productSpecValueIsFilled($value)) {
        $sourceNotes[$type][] = (string) $value;
      }
    }
    $notes += $sourceNotes;
  }
  return $notes;
}

function orderDetailAddProductNote(array &$notes, string $type, string $value): void
{
  $text = trim(str_replace(["\r\n", "\r"], "\n", $value));
  if ($text === '') {
    return;
  }
  $key = preg_replace('/\s+/u', ' ', $text) ?? $text;
  $notes[$key]['text'] ??= $text;
  $notes[$key]['types'][$type] = true;
}

function orderDetailProductNoteText(array $notes): string
{
  $blocks = [];
  foreach ($notes as $note) {
    $types = array_intersect(['Scrub Note', 'Buyer Note'], array_keys($note['types']));
    $blocks[] = implode(' / ', $types) . ":\n" . $note['text'];
  }
  return implode("\n\n", $blocks);
}

function productSpecFieldHasAnyValue(array $meta, array $extOptArr, array $internalOptArr): bool
{
  $internalKey = (string) ($meta['internal_key'] ?? '');
  if ($internalKey !== '' && array_key_exists($internalKey, $internalOptArr) && productSpecValueIsFilled($internalOptArr[$internalKey])) {
    return true;
  }

  $normalizedMap = productSpecNormalizedValueMap($extOptArr);
  foreach ((array) ($meta['source_keys'] ?? []) as $key) {
    if (array_key_exists($key, $extOptArr) && productSpecValueIsFilled($extOptArr[$key])) {
      return true;
    }

    $normalizedKey = productSpecNormalizeKey((string) $key);
    if ($normalizedKey !== '' && array_key_exists($normalizedKey, $normalizedMap) && productSpecValueIsFilled($normalizedMap[$normalizedKey])) {
      return true;
    }
  }

  return false;
}

function productSpecNormalizeGraphicsSubcategory(?string $subcat): string
{
  $subcat = strtoupper(trim((string) $subcat));
  return defined('GRAPHICS_SUBCAT_LABELS') && isset(GRAPHICS_SUBCAT_LABELS[$subcat]) ? $subcat : '';
}

function productSpecGraphicsSubcategoryFromSpecKey(string $specKey, string $department): string
{
  if (strtoupper(trim($department)) !== 'G') {
    return '';
  }

  static $slugMap = null;
  if ($slugMap === null) {
    $slugMap = [];
    if (defined('GRAPHICS_SUBCAT_LABELS')) {
      foreach (GRAPHICS_SUBCAT_LABELS as $subCategoryCode => $_label) {
        $slugMap[(string) $subCategoryCode] = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', (string) $subCategoryCode));
      }
    }
  }

  $normalizedSpecKey = strtolower(trim($specKey));
  foreach ($slugMap as $subCategoryCode => $subCategorySlug) {
    $prefix = 'graphics_' . $subCategorySlug . '_';
    if (strpos($normalizedSpecKey, $prefix) === 0) {
      return productSpecNormalizeGraphicsSubcategory((string) $subCategoryCode);
    }
  }

  return '';
}

function productSpecGraphicsSubcategoryFromItemData(?string $storedSubcat, ?string $customLabel, ?string $sku): string
{
  $storedSubcat = productSpecNormalizeGraphicsSubcategory($storedSubcat);
  if ($storedSubcat !== '') {
    return $storedSubcat;
  }

  if (!defined('GRAPHICS_SUBCAT_PREFIX_MAP')) {
    return '';
  }

  foreach ([$customLabel, $sku] as $candidate) {
    $candidate = strtoupper(trim((string) $candidate));
    if ($candidate === '') {
      continue;
    }

    $candidate = explode('|', $candidate)[0];
    foreach (GRAPHICS_SUBCAT_PREFIX_MAP as $prefix => $subCategoryCode) {
      $prefix = strtoupper((string) $prefix);
      if ($prefix === '') {
        continue;
      }

      // Prefixy ako G_RT, G_MF, G_MC... sú pevné a za nimi môže nasledovať
      // čokoľvek: čísla, pomlčky, lomítka, písmená atď.
      // Preto tu používame čistý startsWith match namiesto očakávania '_'.
      if (strpos($candidate, $prefix) === 0) {
        return productSpecNormalizeGraphicsSubcategory((string) $subCategoryCode);
      }
    }
  }

  return '';
}

function patchOptionsForModal(array $options): array
{
  $allowed = [
    'patch-style',
    'name',
    'name-color',
    'name-font',
    'number',
    'number-color',
    'number-font',
  ];

  $filtered = [];
  foreach ($allowed as $key) {
    if (!array_key_exists($key, $options)) {
      continue;
    }

    $value = $options[$key];
    if ($value === null || $value === '' || is_array($value) || is_object($value)) {
      continue;
    }

    $filtered[$key] = $value;
  }

  return $filtered;
}

function out(int $code, array $payload): void
{
  while (ob_get_level() > 0)
    ob_end_clean();  // ← zmaž oba buffery
  http_response_code($code);
  $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  echo $json !== false ? $json : '{"ok":false,"error":"JSON encode failed"}';
  exit;
}

function jsonEncodeForModal($data): string
{
  $json = json_encode(
    $data,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
  );

  return $json !== false ? $json : '{}';
}

function jsonDecodeAssocSafe(string $json): array
{
  if ($json === '') {
    return [];
  }

  $data = json_decode($json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
  return is_array($data) ? $data : [];
}

function orderDetailCustomItemFallbackKey(int $lineNo, string $itemTypeCode = ''): string
{
  return $lineNo . '|' . strtoupper(trim($itemTypeCode));
}

function orderDetailLoadCustomItemOptionFallbacks(mysqli $conn, array $sourceMeta): array
{
  $customOrderId = (int) ($sourceMeta['custom_order_id'] ?? 0);
  if ($customOrderId <= 0) {
    return [];
  }

  $stmt = $conn->prepare('
    SELECT line_no, item_type_code, options_json, internal_options_json
    FROM custom_order_items
    WHERE custom_order_id = ?
    ORDER BY COALESCE(line_no, 999999), id
  ');
  if (!$stmt) {
    return [];
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $res = $stmt->get_result();
  $fallbacks = [];
  while ($row = $res->fetch_assoc()) {
    $lineNo = (int) ($row['line_no'] ?? 0);
    if ($lineNo <= 0) {
      continue;
    }

    $fallback = [
      'options' => jsonDecodeAssocSafe((string) ($row['options_json'] ?? '{}')),
      'internal' => jsonDecodeAssocSafe((string) ($row['internal_options_json'] ?? '{}')),
    ];
    $fallbacks[orderDetailCustomItemFallbackKey($lineNo, (string) ($row['item_type_code'] ?? ''))] = $fallback;
    $fallbacks[orderDetailCustomItemFallbackKey($lineNo)] = $fallback;
  }
  $stmt->close();

  return $fallbacks;
}

function orderDetailCustomPaymentKindLabel(string $kind): string
{
  $kind = strtoupper(trim($kind));
  $labels = [
    'DEPOSIT' => 'Deposit',
    'EXTRA_DEPOSIT' => 'Extra Deposit',
    'BALANCE' => 'Balance',
    'ADVANCE_INVOICE' => 'Advance Invoice',
    'REFUND' => 'Refund',
  ];

  if (isset($labels[$kind])) {
    return $labels[$kind];
  }

  return $kind !== '' ? ucwords(strtolower(str_replace('_', ' ', $kind))) : 'Payment';
}

function orderDetailCustomPaymentKindAffectsBalance(string $kind): bool
{
  return strtoupper(trim($kind)) !== 'ADVANCE_INVOICE';
}

function orderDetailCustomPaymentDateLabel(?string $receivedAt): string
{
  $receivedAt = trim((string) $receivedAt);
  if ($receivedAt === '') {
    return '';
  }

  $timestamp = strtotime($receivedAt);
  return $timestamp !== false ? date('d.m.Y', $timestamp) : '';
}

function orderDetailNormalizeCustomPaymentLines(array $lines, bool $skipZeroAmounts = true, bool $includeNonFinancial = false): array
{
  $normalized = [];
  foreach ($lines as $line) {
    if (!is_array($line)) {
      continue;
    }

    $amount = orderDetailMoneyValue($line['amount'] ?? null);
    if ($amount === null) {
      continue;
    }
    if ($skipZeroAmounts && abs($amount) < 0.005) {
      continue;
    }

    $kind = strtoupper(trim((string) ($line['kind'] ?? $line['payment_kind'] ?? '')));
    if (!$includeNonFinancial && !orderDetailCustomPaymentKindAffectsBalance($kind)) {
      continue;
    }
    if ($kind === 'REFUND') {
      $amount = -abs($amount);
    }

    $receivedAt = trim((string) ($line['received_at'] ?? ''));
    $label = trim((string) ($line['label'] ?? ''));
    if ($label === '') {
      $label = orderDetailCustomPaymentKindLabel($kind);
      $dateLabel = orderDetailCustomPaymentDateLabel($receivedAt);
      if ($dateLabel !== '') {
        $label .= ' ' . $dateLabel;
      }
    }

    $normalized[] = [
      'id' => (int) ($line['id'] ?? 0),
      'kind' => $kind !== '' ? $kind : 'PAYMENT',
      'label' => $label,
      'amount' => $amount,
      'currency' => strtoupper(trim((string) ($line['currency'] ?? ''))),
      'received_at' => $receivedAt,
      'invoice_number' => trim((string) ($line['invoice_number'] ?? '')),
      'paypal_transaction_id' => trim((string) ($line['paypal_transaction_id'] ?? '')),
      'note' => trim((string) ($line['note'] ?? '')),
    ];
  }

  usort($normalized, static function (array $a, array $b): int {
    $timeA = trim((string) ($a['received_at'] ?? '')) !== '' ? strtotime((string) $a['received_at']) : false;
    $timeB = trim((string) ($b['received_at'] ?? '')) !== '' ? strtotime((string) $b['received_at']) : false;
    $sortA = $timeA !== false ? $timeA : PHP_INT_MAX;
    $sortB = $timeB !== false ? $timeB : PHP_INT_MAX;
    if ($sortA === $sortB) {
      return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
    }
    return $sortA <=> $sortB;
  });

  return $normalized;
}

function orderDetailLoadCustomPaymentRows(mysqli $conn, int $customOrderId): array
{
  if ($customOrderId <= 0) {
    return [];
  }

  $columns = orderDetailTableColumns($conn, 'custom_order_payments');
  if (!$columns || !in_array('custom_order_id', $columns, true)) {
    return [];
  }

  $invoiceSelect = in_array('invoice_number', $columns, true) ? 'invoice_number' : "'' AS invoice_number";
  $paypalSelect = in_array('paypal_transaction_id', $columns, true) ? 'paypal_transaction_id' : "'' AS paypal_transaction_id";
  $noteSelect = in_array('note', $columns, true) ? 'note' : "'' AS note";
  $stmt = $conn->prepare("
    SELECT id, payment_kind, amount, currency, received_at, $invoiceSelect, $paypalSelect, $noteSelect
    FROM custom_order_payments
    WHERE custom_order_id = ?
    ORDER BY received_at ASC, id ASC
  ");
  if (!$stmt) {
    return [];
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $res = $stmt->get_result();
  $rows = [];
  while ($row = $res->fetch_assoc()) {
    $rows[] = $row;
  }
  $stmt->close();

  return orderDetailNormalizeCustomPaymentLines($rows, false, true);
}

function orderDetailNormalizeCustomFinancialBreakdown(array $breakdown): array
{
  $keys = [
    'total',
    'graphics',
    'plastics',
    'seat_covers',
    'fitting',
    'accessories',
    'other',
    'shipping',
    'customs_ddp',
    'deposits',
    'paid_net',
    'balance_due',
  ];
  $normalized = [];
  foreach ($keys as $key) {
    $value = orderDetailMoneyValue($breakdown[$key] ?? null);
    if ($value !== null) {
      $normalized[$key] = $value;
    }
  }
  $currency = strtoupper(trim((string) ($breakdown['currency'] ?? '')));
  if ($currency !== '') {
    $normalized['currency'] = $currency;
  }
  $customsDdpNote = trim((string) ($breakdown['customs_ddp_note'] ?? ''));
  if ($customsDdpNote !== '') {
    $normalized['customs_ddp_note'] = $customsDdpNote;
  }
  if (is_array($breakdown['payment_lines'] ?? null)) {
    $paymentLines = orderDetailNormalizeCustomPaymentLines($breakdown['payment_lines']);
    if (!empty($paymentLines)) {
      $normalized['payment_lines'] = $paymentLines;
    }
  }

  return $normalized;
}

function orderDetailLoadCustomFinancialBreakdownFallback(mysqli $conn, array $sourceMeta): array
{
  $customOrderId = (int) ($sourceMeta['custom_order_id'] ?? 0);
  if ($customOrderId <= 0) {
    return [];
  }

  $customOrderColumns = orderDetailTableColumns($conn, 'custom_orders');
  $customsDdpSelect = in_array('customs_ddp_amount', $customOrderColumns, true)
    ? 'COALESCE(co.customs_ddp_amount, 0)'
    : '0';
  $customsDdpNoteSelect = in_array('customs_ddp_note', $customOrderColumns, true)
    ? 'COALESCE(co.customs_ddp_note, \'\')'
    : "''";

  $stmt = $conn->prepare("
    SELECT
      co.currency,
      COALESCE(co.shipping_price, 0) AS shipping,
      {$customsDdpSelect} AS customs_ddp,
      {$customsDdpNoteSelect} AS customs_ddp_note,
      COALESCE(item_stats.graphics, 0) AS graphics,
      COALESCE(item_stats.plastics, 0) AS plastics,
      COALESCE(item_stats.seat_covers, 0) AS seat_covers,
      COALESCE(item_stats.fitting, 0) AS fitting,
      COALESCE(item_stats.accessories, 0) AS accessories,
      COALESCE(item_stats.other_total, 0) AS other_total,
      COALESCE(payment_stats.deposits, 0) AS deposits,
      COALESCE(payment_stats.paid_net, 0) AS paid_net
    FROM custom_orders co
    LEFT JOIN (
      SELECT
        custom_order_id,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) = 'G' THEN qty * unit_price ELSE 0 END) AS graphics,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) = 'P' THEN qty * unit_price ELSE 0 END) AS plastics,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) = 'S' THEN qty * unit_price ELSE 0 END) AS seat_covers,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) = 'F' THEN qty * unit_price ELSE 0 END) AS fitting,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) = 'T' THEN qty * unit_price ELSE 0 END) AS accessories,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(item_type_code, 'M'))) NOT IN ('G', 'P', 'S', 'F', 'T') THEN qty * unit_price ELSE 0 END) AS other_total
      FROM custom_order_items
      WHERE custom_order_id = ?
      GROUP BY custom_order_id
    ) item_stats ON item_stats.custom_order_id = co.id
    LEFT JOIN (
      SELECT
        custom_order_id,
        SUM(CASE WHEN UPPER(TRIM(payment_kind)) IN ('DEPOSIT', 'EXTRA_DEPOSIT') THEN amount ELSE 0 END) AS deposits,
        SUM(CASE
          WHEN UPPER(TRIM(payment_kind)) = 'ADVANCE_INVOICE' THEN 0
          WHEN UPPER(TRIM(payment_kind)) = 'REFUND' THEN -amount
          ELSE amount
        END) AS paid_net
      FROM custom_order_payments
      WHERE custom_order_id = ?
      GROUP BY custom_order_id
    ) payment_stats ON payment_stats.custom_order_id = co.id
    WHERE co.id = ?
    LIMIT 1
  ");
  if (!$stmt) {
    return [];
  }

  $stmt->bind_param('iii', $customOrderId, $customOrderId, $customOrderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();
  if (!$row) {
    return [];
  }

  $total = (float) ($row['graphics'] ?? 0)
    + (float) ($row['plastics'] ?? 0)
    + (float) ($row['seat_covers'] ?? 0)
    + (float) ($row['fitting'] ?? 0)
    + (float) ($row['accessories'] ?? 0)
    + (float) ($row['other_total'] ?? 0)
    + (float) ($row['shipping'] ?? 0)
    + (float) ($row['customs_ddp'] ?? 0);
  $paidNet = (float) ($row['paid_net'] ?? 0);
  $paymentLines = [];
  $paymentStmt = $conn->prepare("
    SELECT id, payment_kind, amount, currency, received_at, invoice_number, paypal_transaction_id
    FROM custom_order_payments
    WHERE custom_order_id = ?
    ORDER BY received_at ASC, id ASC
  ");
  if ($paymentStmt) {
    $paymentStmt->bind_param('i', $customOrderId);
    $paymentStmt->execute();
    $paymentRes = $paymentStmt->get_result();
    $rawPaymentLines = [];
    while ($paymentRow = $paymentRes->fetch_assoc()) {
      $rawPaymentLines[] = $paymentRow;
    }
    $paymentStmt->close();
    $paymentLines = orderDetailNormalizeCustomPaymentLines($rawPaymentLines);
  }

  return [
    'currency' => strtoupper(trim((string) ($row['currency'] ?? ''))),
    'total' => $total,
    'graphics' => (float) ($row['graphics'] ?? 0),
    'plastics' => (float) ($row['plastics'] ?? 0),
    'seat_covers' => (float) ($row['seat_covers'] ?? 0),
    'fitting' => (float) ($row['fitting'] ?? 0),
    'accessories' => (float) ($row['accessories'] ?? 0),
    'other' => (float) ($row['other_total'] ?? 0),
    'shipping' => (float) ($row['shipping'] ?? 0),
    'customs_ddp' => (float) ($row['customs_ddp'] ?? 0),
    'customs_ddp_note' => trim((string) ($row['customs_ddp_note'] ?? '')),
    'deposits' => (float) ($row['deposits'] ?? 0),
    'paid_net' => $paidNet,
    'balance_due' => $total - $paidNet,
    'payment_lines' => $paymentLines,
  ];
}

function orderDetailFetchCustomOrderIdByInt(mysqli $conn, string $sql, int $value): int
{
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

function orderDetailFetchCustomOrderIdByString(mysqli $conn, string $sql, string $value): int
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

function orderDetailResolveCustomOrderId(mysqli $conn, array $order, int $productionOrderId, array $sourceMeta): int
{
  $columns = orderDetailTableColumns($conn, 'custom_orders');
  if (!$columns || !in_array('id', $columns, true)) {
    return 0;
  }

  $sourceCode = strtoupper(trim((string) ($order['source_code'] ?? '')));
  $sourceMetaCustomId = (int) ($sourceMeta['custom_order_id'] ?? 0);
  if ($sourceMetaCustomId > 0) {
    $customOrderId = orderDetailFetchCustomOrderIdByInt(
      $conn,
      'SELECT id FROM custom_orders WHERE id = ? LIMIT 1',
      $sourceMetaCustomId
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  if ($productionOrderId > 0 && in_array('production_order_id', $columns, true)) {
    $customOrderId = orderDetailFetchCustomOrderIdByInt(
      $conn,
      'SELECT id FROM custom_orders WHERE production_order_id = ? ORDER BY id DESC LIMIT 1',
      $productionOrderId
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  $orderNumber = trim((string) ($order['order_number'] ?? ''));
  if ($sourceCode === 'CUSTOM' && $orderNumber !== '' && in_array('official_order_number', $columns, true)) {
    $customOrderId = orderDetailFetchCustomOrderIdByString(
      $conn,
      'SELECT id FROM custom_orders WHERE UPPER(TRIM(official_order_number)) = UPPER(TRIM(?)) ORDER BY id DESC LIMIT 1',
      $orderNumber
    );
    if ($customOrderId > 0) {
      return $customOrderId;
    }
  }

  $externalOrderId = trim((string) ($order['external_order_id'] ?? ''));
  if ($sourceCode === 'CUSTOM' && $externalOrderId !== '' && in_array('internal_code', $columns, true)) {
    $customOrderId = orderDetailFetchCustomOrderIdByString(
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

function orderDetailAssignableEmployees(mysqli $conn, int $currentOwnerId = 0): array
{
  $employees = [];
  $sql = "
    SELECT id, firstname, lastname, photo, active
    FROM employees
    WHERE active = 'Active'" . ($currentOwnerId > 0 ? ' OR id = ?' : '') . "
    ORDER BY firstname ASC, lastname ASC
  ";

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return $employees;
  }

  if ($currentOwnerId > 0) {
    $stmt->bind_param('i', $currentOwnerId);
  }

  $stmt->execute();
  $res = $stmt->get_result();
  while ($row = $res->fetch_assoc()) {
    $employees[] = $row;
  }
  $stmt->close();

  return $employees;
}

function orderDetailLoadCustomOrderOwner(mysqli $conn, int $customOrderId): array
{
  $emptyOwner = [
    'owner_employee_id' => 0,
    'owner_name' => '',
    'owner_photo' => '',
    'owner_active' => '',
    'owner_assigned_by_name' => '',
    'owner_assigned_at' => '',
    'internal_code' => '',
    'official_order_number' => '',
  ];

  if ($customOrderId <= 0) {
    return $emptyOwner;
  }

  $stmt = $conn->prepare("
    SELECT co.owner_employee_id,
           co.owner_assigned_at,
           co.internal_code,
           co.official_order_number,
           TRIM(CONCAT_WS(' ', eo.firstname, eo.lastname)) AS owner_name,
           eo.photo AS owner_photo,
           eo.active AS owner_active,
           TRIM(CONCAT_WS(' ', eab.firstname, eab.lastname)) AS owner_assigned_by_name
    FROM custom_orders co
    LEFT JOIN employees eo ON eo.id = co.owner_employee_id
    LEFT JOIN employees eab ON eab.id = co.owner_assigned_by
    WHERE co.id = ?
    LIMIT 1
  ");
  if (!$stmt) {
    return $emptyOwner;
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $row ? array_merge($emptyOwner, $row) : $emptyOwner;
}

function orderDetailLoadCustomOrderNotes(mysqli $conn, int $customOrderId): array
{
  if ($customOrderId <= 0) {
    return [];
  }

  $columns = orderDetailTableColumns($conn, 'custom_order_notes');
  if (!$columns || !in_array('id', $columns, true) || !in_array('custom_order_id', $columns, true) || !in_array('note_body', $columns, true)) {
    return [];
  }

  $hasCreatedBy = in_array('created_by', $columns, true);
  $hasCreatedAt = in_array('created_at', $columns, true);
  $select = [
    'con.id',
    'con.custom_order_id',
    in_array('parent_note_id', $columns, true) ? 'con.parent_note_id' : 'NULL AS parent_note_id',
    in_array('note_type', $columns, true) ? 'con.note_type' : "'INTERNAL' AS note_type",
    'con.note_body',
    $hasCreatedBy ? 'con.created_by' : 'NULL AS created_by',
    $hasCreatedAt ? 'con.created_at' : 'NULL AS created_at',
    in_array('updated_by', $columns, true) ? 'con.updated_by' : 'NULL AS updated_by',
    in_array('updated_at', $columns, true) ? 'con.updated_at' : 'NULL AS updated_at',
    in_array('deleted_by', $columns, true) ? 'con.deleted_by' : 'NULL AS deleted_by',
    in_array('deleted_at', $columns, true) ? 'con.deleted_at' : 'NULL AS deleted_at',
    $hasCreatedBy ? "TRIM(CONCAT_WS(' ', e.firstname, e.lastname)) AS author_name" : "'' AS author_name",
    $hasCreatedBy ? 'e.photo AS author_photo' : "'' AS author_photo",
  ];

  $join = $hasCreatedBy ? 'LEFT JOIN employees e ON e.id = con.created_by' : '';
  $orderBy = $hasCreatedAt ? 'con.created_at ASC, con.id ASC' : 'con.id ASC';
  $sql = '
    SELECT ' . implode(",\n      ", $select) . "
    FROM custom_order_notes con
    {$join}
    WHERE con.custom_order_id = ?
    ORDER BY {$orderBy}
  ";

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return [];
  }

  $stmt->bind_param('i', $customOrderId);
  $stmt->execute();
  $res = $stmt->get_result();
  $notes = [];
  while ($row = $res->fetch_assoc()) {
    $notes[] = $row;
  }
  $stmt->close();

  return $notes;
}

function orderDetailNoteAuthorAvatar(array $note): string
{
  $authorName = trim((string) ($note['author_name'] ?? ''));
  if ($authorName === '') {
    $createdBy = (int) ($note['created_by'] ?? 0);
    $authorName = $createdBy > 0 ? ('Employee #' . $createdBy) : 'System';
  }

  $photo = trim((string) ($note['author_photo'] ?? $note['photo'] ?? ''));
  if ($photo !== '') {
    return '<img src="images/' . h($photo) . '" class="custom-note-author-avatar" alt="' . h($authorName) . '" title="' . h($authorName) . '">';
  }

  $initials = '';
  foreach (preg_split('/\\s+/u', $authorName) ?: [] as $namePart) {
    if ($namePart !== '') {
      $initials .= mb_strtoupper(mb_substr($namePart, 0, 1));
    }
    if (mb_strlen($initials) >= 2) {
      break;
    }
  }

  return '<span class="custom-note-author-avatar custom-note-author-fallback" title="' . h($authorName) . '">' . h($initials !== '' ? $initials : '?') . '</span>';
}

function orderDetailCustomItemFallbackForItem(array $fallbacks, array $item): array
{
  $lineNo = (int) ($item['line_no'] ?? 0);
  if ($lineNo <= 0) {
    return [];
  }

  $typedKey = orderDetailCustomItemFallbackKey($lineNo, (string) ($item['item_type_code'] ?? ''));
  if (isset($fallbacks[$typedKey]) && is_array($fallbacks[$typedKey])) {
    return $fallbacks[$typedKey];
  }

  $lineKey = orderDetailCustomItemFallbackKey($lineNo);
  return isset($fallbacks[$lineKey]) && is_array($fallbacks[$lineKey]) ? $fallbacks[$lineKey] : [];
}

function orderDetailMergeCustomPrintFallbackOptions(array $extOptArr, array $internalOptArr, array $fallback): array
{
  $fallbackOptions = is_array($fallback['options'] ?? null) ? $fallback['options'] : [];
  $fallbackInternal = is_array($fallback['internal'] ?? null) ? $fallback['internal'] : [];

  $material = productSpecValueFromKeys($internalOptArr, ['_print_material']);
  if ($material === '') {
    $material = productSpecValueFromKeys($extOptArr, ['base-material', 'base_material', 'material', 'graphics-material', 'graphics_material']);
  }
  if ($material === '') {
    $material = productSpecValueFromKeys($fallbackInternal, ['_print_material']);
  }
  if ($material === '') {
    $material = productSpecValueFromKeys($fallbackOptions, ['base-material', 'base_material', 'material', 'graphics-material', 'graphics_material']);
  }
  if ($material !== '') {
    $extOptArr['base-material'] = $material;
    $extOptArr['base_material'] = $material;
    $extOptArr['material'] = $material;
  }

  $finish = productSpecValueFromKeys($internalOptArr, ['_print_finish']);
  if ($finish === '') {
    $finish = productSpecValueFromKeys($extOptArr, ['graphics-finish', 'graphics_finish', 'finish']);
  }
  if ($finish === '') {
    $finish = productSpecValueFromKeys($fallbackInternal, ['_print_finish']);
  }
  if ($finish === '') {
    $finish = productSpecValueFromKeys($fallbackOptions, ['graphics-finish', 'graphics_finish', 'finish']);
  }
  if ($finish !== '') {
    $extOptArr['graphics-finish'] = $finish;
    $extOptArr['graphics_finish'] = $finish;
    $extOptArr['finish'] = $finish;
  }

  return $extOptArr;
}

if (!isset($_SESSION['permission'])) {
  out(403, ['ok' => false, 'error' => 'Not logged in']);
}

// robust path (works regardless of relative include quirks)
$base = dirname(__DIR__, 2); // /.../darkscrub
$connFile = $base . '/includes/conn.php';
if (!is_file($connFile)) {
  out(500, ['ok' => false, 'error' => 'conn.php not found: ' . $connFile]);
}
require_once $connFile;
require_once __DIR__ . '/access.php';
require_once $base . '/includes/orders_status_helpers.php';
require_once $base . '/includes/orders_workflow_helpers.php';
require_once $base . '/includes/orders_customs_helpers.php';
require_once $base . '/includes/orders_pending_contact_helpers.php';
require_once $base . '/includes/orders_address_helpers.php';
require_once $base . '/includes/orders_customer_email.php';
require_once $base . '/includes/orders_category_display_helpers.php';
require_once $base . '/includes/orders_multishipping_helpers.php';
require_once $base . '/includes/orders_quick_item_status.php';
require_once $base . '/includes/order_display_preferences.php';
require_once $base . '/includes/orders_product_scrub_note.php';
require_once $base . '/includes/get_order_detail_product_spec_selects.php';
require_once $base . '/includes/shipping_methods.php';
require_once __DIR__ . '/department_config.php';
require_once __DIR__ . '/manual_item_builder_helper.php';
require_once __DIR__ . '/financial_helpers.php';

$ordersCanManage = auth_can('orders.manage');
$ordersCanWork = auth_can('orders.work');
require_once __DIR__ . '/../product_builder/transfers.php';
$graphicsTransfersReady = pb_transfers_ready($pdo);
if (empty($_SESSION['orders_transfer_csrf'])) $_SESSION['orders_transfer_csrf'] = bin2hex(random_bytes(32));
$graphicsTransfers = [];
if ($graphicsTransfersReady) {
  $transferQuery = $pdo->prepare('SELECT order_item_id,id,status FROM product_builder_transfers WHERE order_id=?');
  $transferQuery->execute([(int)($_POST['order_id'] ?? 0)]);
  foreach ($transferQuery->fetchAll(PDO::FETCH_ASSOC) as $transferRow) $graphicsTransfers[(int)$transferRow['order_item_id']] = $transferRow;
}
$ordersCanManageFinancials = auth_can('orders.financial');
$ordersCanAdminister = auth_can('orders.admin');
$ordersCanManageCustomOrders = auth_can('custom_orders.manage') || auth_can('custom_orders.financial');
$ordersCanManageCustomOrderOwners = auth_can('custom_orders.manage');
$ordersCanAccessAccounting = auth_can('accounting.view') || auth_can('accounting.export');

$orderId = (int) ($_POST['order_id'] ?? 0);
if ($orderId <= 0)
  out(400, ['ok' => false, 'error' => 'Invalid order_id']);

$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$currentUserHasPersonalOrders = ((int) ($_SESSION['personal_orders'] ?? 0) === 1);

if ($currentUserId > 0) {
  $userAccessStmt = $conn->prepare("
    SELECT active, personal_orders
    FROM employees
    WHERE id = ?
    LIMIT 1
  ");

  if ($userAccessStmt) {
    $userAccessStmt->bind_param('i', $currentUserId);
    $userAccessStmt->execute();
    $userAccess = $userAccessStmt->get_result()->fetch_assoc();
    $userAccessStmt->close();

    $currentUserHasPersonalOrders = (
      $userAccess
      && (string) ($userAccess['active'] ?? '') === 'Active'
      && (int) ($userAccess['personal_orders'] ?? 0) === 1
    );
    $_SESSION['personal_orders'] = $currentUserHasPersonalOrders ? 1 : 0;
  }
}

$dpt = (int) ($_SESSION['dpt'] ?? 0);
$allAccess = in_array($dpt, [1, 3, 4, 5, 7], true);

// Funkcia na bezpečnú konverziu textu do HTML (ochrana proti XSS útokám)
function h($s): string
{
  return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function orderDetailIsFedexShipping(?string $shippingMethod): bool
{
  return stripos(trim((string) $shippingMethod), 'fedex') !== false;
}

function orderDetailFedexTrackingUrl(string $trackingNumber): string
{
  return 'https://www.fedex.com/fedextrack/?trknbr=' . rawurlencode($trackingNumber);
}

// Generuje HTML obrázok s vlajkou krajiny podľa kódu
function countryFlag($code): string
{
  // Normalizácia kódu krajiny na veľké písmená
  $code = strtoupper(trim((string) $code));
  if ($code === '')
    return '';

  // Zmeny niektorých kódov na štandardizované ISO kódy
  if ($code === 'UK')
    $code = 'GB';
  if ($code === 'UM')
    $code = 'US';
  if ($code === 'KX')
    $code = 'XK';

  // Konverzia na malé písmená pre URL
  $imgCode = strtolower($code);

  return '<img src="https://flagcdn.com/16x12/' . h($imgCode) . '.png" '
    . 'alt="' . h($code) . '" '
    . 'style="margin-right:5px; vertical-align:-1px;">';
}

function normalizeUsZipFromAddress(array $a): string
{
  return ordersNormalizeUsZip((string) ($a['zip'] ?? ''));
}

function orderDetailAddressState(array $address): string
{
  $country = (string) ($address['country'] ?? '');
  $zip = ordersAddressCountryCode($country) === 'US'
    ? normalizeUsZipFromAddress($address)
    : (string) ($address['zip'] ?? '');
  return ordersResolveAddressState($country, (string) ($address['state'] ?? ''), $zip);
}

// Pripraví textovú verziu adresy na kopírovanie
function addressCopyText(array $a, string $state = ''): string
{
  // Kombinuje adresné polia do formátu vhodného na kopírovanie
  return trim(
    ($a['name'] ?? '') . "\n" .
    ($a['company'] ?? '') . "\n" .
    ($a['street'] ?? '') . "\n" .
    trim(($a['city'] ?? '') . ' ' . ($a['zip'] ?? '')) .
    ($state !== '' ? "\nState: " . $state : '')
  );
}

// Vracia CSS triedu pre farebný badge statusu objednávky
// Používa sa v detailoch objednávky aj v zozname objednávok
function status_badge_class($status): string
{
  // Normalizácia statusu
  $s = strtoupper(trim((string) $status));
  // Mapovanie statusov na CSS farby
  switch ($s) {
    case 'NEW':
      return 'bg-info';
    case 'PENDING':
      return 'bg-pending';
    case 'IN_PROGRESS':
      return 'bg-warning';
    case 'HOLD':
      return 'bg-secondary';
    case 'DONE':
      return 'bg-success';
    case 'COMPLETED':
      return 'bg-success';
    case 'SHIPPED':
      return 'bg-success';
    case 'NEED_INFO':
      return 'bg-danger';
    case 'CANCELLED':
      return 'bg-secondary';
    default:
      return 'bg-secondary';
  }
}

function status_accent_color($status): string
{
  $s = strtoupper(trim((string) $status));

  switch ($s) {
    case 'NEW':
      return '#17a2b8';
    case 'PENDING':
      return '#7c3aed';
    case 'IN_PROGRESS':
      return '#ffc107';
    case 'NEED_INFO':
      return '#dc3545';
    case 'DRAFT_READY':
      return '#20c997';
    case 'READY_TO_INVOICE':
    case 'READY_TO_SHIP':
    case 'DONE':
    case 'COMPLETED':
    case 'SHIPPED':
      return '#28a745';
    case 'HOLD':
    case 'CANCELLED':
      return '#6c757d';
    default:
      return '#3f9eff';
  }
}

// ── Label script path (relative to the web root, adjust if needed) ───────────
define('LABEL_BASE_PATH', 'scripts/labels/');

function item_type_category_badge(array $item, array $order, array $addr, string $orderCountry, string $orderProductType = '', ?string $labelNote = null): string
{
  static $labelMap = [
  'G' => ['G', 'Graphics', 'label_rtp.php'],
  'P' => ['P', 'Plastics', 'label_index.php'],
  'F' => ['F', 'Fitting', 'label_index.php'],
  'T' => ['P', 'Plastics', 'label_index.php'],
  'M' => ['P', 'Plastics', 'label_index.php'],
  'S' => ['S', 'Seat Cover', 'label_seat.php'],
  ];

  $type = strtoupper(trim((string) ($item['item_type_code'] ?? '')));
  [$shortLabel, $fullLabel, $script] = $labelMap[$type] ?? ['?', 'Unknown', ''];

  if ($script === '') {
    return '<span class="badge badge-product-type">' . h($shortLabel) . '</span>';
  }

  // ── Zostavenie parametrov štítku ─────────────────────────────────────────
  $orderNum = (string) ($order['order_number'] ?? $order['external_order_id'] ?? '');
  $customer = trim((string) ($order['customer_name'] ?? $order['customer_email'] ?? ''));
  $ship = trim((string) ($order['shipping_method'] ?? $order['shipping_code'] ?? ''));
  $rawDate = trim((string) ($order['created_at'] ?? ''));
  $date = $rawDate !== '' ? date('d.m.Y', strtotime($rawDate)) : '';
  $rawImportDate = trim((string) ($order['imported_at'] ?? ''));
  $importDate = $rawImportDate !== '' ? date('d.m.Y', strtotime($rawImportDate)) : '';
  $prodNote = trim((string) ($order['production_note'] ?? ''));
  $labelNote = $labelNote === null ? $prodNote : trim($labelNote);
  $sourceCode = trim((string) ($order['source_code'] ?? ''));

  // options_json
  $opts = jsonDecodeAssocSafe((string) ($item['options_json'] ?? '{}'));
  $intOpts = jsonDecodeAssocSafe((string) ($item['internal_options_json'] ?? '{}'));

  $basematerial = productSpecValueFromKeys($intOpts, ['_print_material']);
  if ($basematerial === '') {
    $basematerial = productSpecValueFromKeys($opts, ['base-material', 'base_material', 'material', 'graphics-material', 'graphics_material']);
  }
  $finish = productSpecValueFromKeys($intOpts, ['_print_finish']);
  if ($finish === '') {
    $finish = productSpecValueFromKeys($opts, ['graphics-finish', 'graphics_finish', 'finish']);
  }
  $printer = (string) ($intOpts['_printer'] ?? '');
  $itemTitle = trim((string) ($item['custom_label'] ?? $item['title'] ?? ''));

  // Seat-specific
  $seatMaterial = (string) ($opts['material'] ?? $opts['seat-material'] ?? '');
  $bike = (string) ($opts['bike'] ?? $opts['bike-brand'] ?? $opts['brand'] ?? '');
  $version = (string) ($opts['version'] ?? $opts['seat-version'] ?? '');
  $extra = (string) ($opts['extra'] ?? '');

  // label_rtp.php si načíta všetko z DB podľa item_id
  if ($type === 'G') {
    $url = LABEL_BASE_PATH . $script . '?item_id=' . (int) ($item['id'] ?? 0);
  } else {
    $params = [
      'order'       => $orderNum,
      'name'        => $customer,
      'country'     => $orderCountry,
      'gfp'         => orderProductTypeLabel($orderProductType !== '' ? $orderProductType : $type),
      'item'        => $itemTitle,
      'ship'        => $ship,
      'date'        => $date,
      'importdate'  => $importDate,
      'note'        => $labelNote,
      'extra'       => $extra,
      'basematerial'=> $basematerial,
      'finish'      => $finish,
      'printer'     => $printer,
      'material'    => $seatMaterial,
      'bike'        => $bike,
      'version'     => $version,
    ];
    $url = LABEL_BASE_PATH . $script . '?' . http_build_query($params);
  }

  return '<a href="' . h($url) . '" target="_blank" rel="noopener"'
    . ' class="badge badge-product-type"'
    . ' style="cursor:pointer; text-decoration:none;"'
    . ' title="Vytlacit stitok - ' . h($fullLabel) . '">'
    . h($shortLabel)
    . '</a>';
}

function orderProductTypeLabel(string $type): string
{
  static $labels = [
    'GPF' => 'GFP',
    'GPSF' => 'GFPS',
  ];

  $type = strtoupper(trim($type));
  return $labels[$type] ?? $type;
}
function labelDecodeJsonAssoc($json): array
{
  $data = json_decode((string) $json, true);
  return is_array($data) ? $data : [];
}

function labelNoteValueFromKeys(array $data, array $keys): string
{
  $normalized = [];
  foreach ($data as $rawKey => $rawValue) {
    if (is_array($rawValue) || is_object($rawValue) || $rawValue === null) {
      continue;
    }

    $value = trim((string) $rawValue);
    if ($value === '') {
      continue;
    }

    $normalizedKey = strtolower(trim((string) $rawKey));
    $normalizedKey = preg_replace('/[^a-z0-9]+/', '-', $normalizedKey) ?? $normalizedKey;
    $normalizedKey = trim($normalizedKey, '-');
    if ($normalizedKey !== '' && !isset($normalized[$normalizedKey])) {
      $normalized[$normalizedKey] = $value;
    }
  }

  foreach ($keys as $key) {
    if (array_key_exists($key, $data) && !is_array($data[$key]) && !is_object($data[$key]) && $data[$key] !== null) {
      $value = trim((string) $data[$key]);
      if ($value !== '') {
        return $value;
      }
    }

    $normalizedKey = strtolower(trim((string) $key));
    $normalizedKey = preg_replace('/[^a-z0-9]+/', '-', $normalizedKey) ?? $normalizedKey;
    $normalizedKey = trim($normalizedKey, '-');
    if ($normalizedKey !== '' && isset($normalized[$normalizedKey])) {
      return $normalized[$normalizedKey];
    }
  }

  return '';
}

function fittingItemNoteFromItems(array $items): string
{
  foreach ($items as $item) {
    $type = strtoupper(trim((string) ($item['item_type_code'] ?? '')));
    if ($type !== 'F') {
      continue;
    }

    $opts = labelDecodeJsonAssoc($item['options_json'] ?? '');
    $intOpts = labelDecodeJsonAssoc($item['internal_options_json'] ?? '');

    $scrubNoteOverride = ordersItemScrubNoteOverride($opts);
    if ($scrubNoteOverride !== null) {
      if ($scrubNoteOverride !== '') {
        return $scrubNoteOverride;
      }
      continue;
    }

    $note = labelNoteValueFromKeys($intOpts, ['_fitting_my_item_note', '_my_item_note', '_fitting_note', '_note', '_graphics_my_item_note', '_graphics_note', '_scrub_note']);
    if ($note === '') {
      $note = labelNoteValueFromKeys($opts, ['my-item-note', 'my_item_note', 'My item note', 'My Item Note', 'internal_note', 'internal-note', 'note', 'Note', 'scrub-note', 'scrub_note', 'Scrub note']);
    }
    if ($note === '') {
      $note = orderDetailSourceRawValueFromKeys($opts['_source_raw'] ?? null, ['my-item-note', 'my_item_note', 'My item note', 'My Item Note', 'internal_note', 'internal-note', 'Internal note', 'Internal Note']);
    }
    if ($note === '') {
      $note = orderDetailEbayMyItemNoteFromTitle((string) ($item['title'] ?? ''), $opts);
    }

    if ($note !== '') {
      return $note;
    }
  }

  return '';
}
function trafficTypesStringFromOrder(array $order, array $items = []): string
{
  $summary = json_decode((string) ($order['traffic_summary_json'] ?? ''), true);

  $orderTypes = ['G', 'F', 'P', 'S'];
  $out = '';

  foreach ($items as $item) {
    $type = strtoupper(trim((string) ($item['item_type_code'] ?? '')));

    if ($type === 'T' || $type === 'M') {
      $type = 'P';
    }

    if (in_array($type, $orderTypes, true) && strpos($out, $type) === false) {
      $out .= $type;
    }
  }

  if ($out !== '') {
    return $out;
  }

  if (is_array($summary)) {
    foreach ($orderTypes as $type) {
      if (array_key_exists($type, $summary)) {
        $out .= $type;
      }
    }
  }

  return $out;
}

// --- order header ---
$stmt = $conn->prepare(" SELECT 
    o.*,
    os.code AS source_code,
    cu.name AS customer_name,
    cu.email AS customer_email,
    cu.phone AS customer_phone
  FROM orders o
  JOIN order_sources os ON os.id = o.source_id
  LEFT JOIN customers cu ON cu.id = o.customer_id
  WHERE o.id = ?
  LIMIT 1
");
if (!$stmt)
  out(500, ['ok' => false, 'error' => 'SQL prepare failed: ' . mysqli_error($conn)]);
$stmt->bind_param('i', $orderId);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();
$stmt->close();

// --- production note thread ---
$stmt = $conn->prepare("
  SELECT
    n.id,
    n.note,
    n.created_at,
    e.firstname,
    e.lastname,
    e.photo
  FROM order_production_notes n
  LEFT JOIN employees e ON e.id = n.user_id
  WHERE n.order_id = ?
  ORDER BY n.created_at ASC, n.id ASC
");
$stmt->bind_param('i', $orderId);
$stmt->execute();
$productionNotes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// item_type_category_badge() and the RTP label params below still read
// $order['production_note'] directly (they print the latest note on labels),
// so keep it pointed at the most recent thread entry instead of the stale
// orders.production_note column.
$order['production_note'] = !empty($productionNotes)
  ? (string) (end($productionNotes)['note'] ?? '')
  : '';

if (!$order)
  out(404, ['ok' => false, 'error' => 'Order not found']);

$sourceMeta = json_decode((string) ($order['source_meta'] ?? ''), true);
if (!is_array($sourceMeta)) {
  $sourceMeta = [];
}
$sourceMeta = orderDetailSanitizeFollowupSourceMeta($sourceMeta);
$orderBuyerNote = orderDetailBuyerNoteValue($order, $sourceMeta);
$storedProductScrubNote = ordersProductScrubNoteOverride($sourceMeta);
if ($ordersCanManage) {
  $_SESSION['orders_product_scrub_note_csrf'] ??= bin2hex(random_bytes(32));
}

$isCustomOrder = strtoupper(trim((string) ($order['source_code'] ?? ''))) === 'CUSTOM';
$isFollowupOrder = orderDetailSourceMetaIsFollowup($sourceMeta);
$linkedCustomOrderId = ($isCustomOrder && !$isFollowupOrder) ? orderDetailResolveCustomOrderId($conn, $order, $orderId, $sourceMeta) : 0;
if (!$isFollowupOrder && $linkedCustomOrderId > 0 && empty($sourceMeta['custom_order_id'])) {
  $sourceMeta['custom_order_id'] = $linkedCustomOrderId;
}
$customOrderOwner = orderDetailLoadCustomOrderOwner($conn, $linkedCustomOrderId);
$customOrderOwnerEmployeeId = (int) ($customOrderOwner['owner_employee_id'] ?? 0);
$customOrderOwnerName = trim((string) ($customOrderOwner['owner_name'] ?? ''));
if ($customOrderOwnerName === '' && $customOrderOwnerEmployeeId > 0) {
  $customOrderOwnerName = 'Employee #' . $customOrderOwnerEmployeeId;
}
$orderOwnerAssignableEmployees = ($ordersCanManage && $ordersCanManageCustomOrderOwners && $linkedCustomOrderId > 0)
  ? orderDetailAssignableEmployees($conn, $customOrderOwnerEmployeeId)
  : [];
$orderOwnerCanEdit = $ordersCanManage && $ordersCanManageCustomOrderOwners && $linkedCustomOrderId > 0 && !empty($orderOwnerAssignableEmployees);
$customOrderAppendOnlyNotes = orderDetailLoadCustomOrderNotes($conn, $linkedCustomOrderId);
$customOrderNoteAuditViewerEmployeeIds = [3, 5];
$canViewCustomOrderNoteAudit = $ordersCanAdminister
  || in_array((int) ($_SESSION['user_id'] ?? 0), $customOrderNoteAuditViewerEmployeeIds, true);
$visibleCustomOrderNotes = array_values(array_filter(
  $customOrderAppendOnlyNotes,
  static function (array $note) use ($canViewCustomOrderNoteAudit): bool {
    return $canViewCustomOrderNoteAudit || empty($note['deleted_at']);
  }
));
$appendOnlyNotesMessageCount = count($visibleCustomOrderNotes);
$customFinancialBreakdown = [];
$customFinancialBreakdownFallback = [];
if ($isCustomOrder && !$isFollowupOrder) {
  if (is_array($sourceMeta['financial_breakdown'] ?? null)) {
    $customFinancialBreakdown = orderDetailNormalizeCustomFinancialBreakdown($sourceMeta['financial_breakdown']);
  }
  // Payments remain editable after export. Always refresh their values, even
  // when the export snapshot already contains payments (or all were deleted).
  $customFinancialBreakdownFallback = orderDetailLoadCustomFinancialBreakdownFallback($conn, $sourceMeta);
  if (empty($customFinancialBreakdown)) {
    $customFinancialBreakdown = $customFinancialBreakdownFallback;
  } elseif (!empty($customFinancialBreakdownFallback)) {
    foreach (['deposits', 'paid_net', 'balance_due', 'payment_lines'] as $paymentSummaryKey) {
      if (array_key_exists($paymentSummaryKey, $customFinancialBreakdownFallback)) {
        $customFinancialBreakdown[$paymentSummaryKey] = $customFinancialBreakdownFallback[$paymentSummaryKey];
      }
    }
  }
  if (!isset($customFinancialBreakdown['customs_ddp']) && $linkedCustomOrderId > 0) {
    foreach (['shipping', 'customs_ddp', 'customs_ddp_note'] as $customsFallbackKey) {
      if (array_key_exists($customsFallbackKey, $customFinancialBreakdownFallback)) {
        $customFinancialBreakdown[$customsFallbackKey] = $customFinancialBreakdownFallback[$customsFallbackKey];
      }
    }
  }
  if (!isset($sourceMeta['shipping_price']) && isset($customFinancialBreakdown['shipping'])) {
    $sourceMeta['shipping_price'] = $customFinancialBreakdown['shipping'];
  }
  if (!isset($sourceMeta['customs_ddp_amount']) && isset($customFinancialBreakdown['customs_ddp'])) {
    $sourceMeta['customs_ddp_amount'] = $customFinancialBreakdown['customs_ddp'];
  }
  if (!isset($sourceMeta['customs_ddp_note']) && isset($customFinancialBreakdown['customs_ddp_note'])) {
    $sourceMeta['customs_ddp_note'] = $customFinancialBreakdown['customs_ddp_note'];
  }
}
$customsDdpAmount = orderDetailMoneyValue($sourceMeta['customs_ddp_amount'] ?? null);
if ($customsDdpAmount === null) {
  $customsDdpAmount = orderDetailMoneyValue($customFinancialBreakdown['customs_ddp'] ?? null) ?? 0.0;
}
$customsDdpAmount = max(0.0, round((float) $customsDdpAmount, 2));
$customsDdpNote = trim((string) ($sourceMeta['customs_ddp_note'] ?? ($customFinancialBreakdown['customs_ddp_note'] ?? '')));
$customsDdpHasExplicitFlag = array_key_exists('customs_ddp_enabled', $sourceMeta);
$customsDdpEnabled = $customsDdpHasExplicitFlag
  ? orderDetailBooleanValue($sourceMeta['customs_ddp_enabled'])
  : $customsDdpAmount > 0.0;
if (!$customsDdpHasExplicitFlag && !$customsDdpEnabled && isset($customFinancialBreakdown['customs_ddp'])) {
  $customsDdpEnabled = (float) $customFinancialBreakdown['customs_ddp'] > 0.0;
}
$customsDdpActive = $customsDdpEnabled || $customsDdpAmount > 0.0;
$customProductionPaymentLines = [];
if ($isCustomOrder && !$isFollowupOrder) {
  $customProductionPaymentLines = orderDetailLoadCustomPaymentRows($conn, $linkedCustomOrderId);
  if (empty($customProductionPaymentLines) && is_array($customFinancialBreakdown['payment_lines'] ?? null)) {
    $customProductionPaymentLines = orderDetailNormalizeCustomPaymentLines($customFinancialBreakdown['payment_lines'], false);
  }
}
$showCustomPaymentsPanel = $isCustomOrder && !empty($customProductionPaymentLines);
$customPaymentsPanelDefaultExpanded = false;
$showCustomPaymentsNoteColumn = false;
foreach ($customProductionPaymentLines as $customProductionPaymentLine) {
  if (trim((string) ($customProductionPaymentLine['note'] ?? '')) !== '') {
    $showCustomPaymentsNoteColumn = true;
    break;
  }
}

$financialInfo = order_financial_effective_totals($conn, $order, $sourceMeta);
$financialAppliedDiscounts = ordersLoadAppliedDiscounts($conn, $orderId);
$financialAdjustmentRows = order_financial_fetch_adjustments($conn, $orderId);
$financialAdjustmentEffectReady = order_financial_adjustments_effect_ready($conn);
$financialBaseTotal = (float) $financialInfo['base_total'];
$financialManualItemsTotal = (float) $financialInfo['manual_items_total'];
$financialAdjustmentsTotal = (float) $financialInfo['adjustments_total'];
$financialCalculatedTotal = (float) $financialInfo['calculated_total'];
$financialCustomDepositsTotal = (float) ($financialInfo['custom_deposits_total'] ?? 0.0);
$financialCustomsCalculatedTotal = (float) ($financialInfo['customs_calculated_total'] ?? $financialCalculatedTotal);
$financialTotalOverrideActive = (bool) $financialInfo['override_active'];
$financialEffectiveTotal = (float) $financialInfo['effective_total'];
$financialCustomsTotal = (float) ($financialInfo['customs_effective_total'] ?? $financialEffectiveTotal);
$financialBreakdownTotal = ($isCustomOrder && !$isFollowupOrder) ? $financialCalculatedTotal : $financialEffectiveTotal;
$financialSourceCurrency = (string) $financialInfo['source_currency'];
$financialEffectiveCurrency = (string) $financialInfo['effective_currency'];
$financialOverrideCurrency = (string) $financialInfo['override_currency'];
$financialCanEdit = $ordersCanManageFinancials;

$followupMeta = is_array($sourceMeta['_followup'] ?? null) ? $sourceMeta['_followup'] : [];
$followupTypeLabels = [
  'REPEAT' => 'Repeat Order',
  'WARRANTY' => 'Warranty Claim',
  'CRASH' => 'Crash Replacement',
  'SPLIT' => 'Order Split',
];
$followupTypeCode = strtoupper(trim((string) ($followupMeta['type'] ?? '')));
$followupLabel = $followupTypeLabels[$followupTypeCode] ?? trim((string) ($followupMeta['label'] ?? ''));
$followupParentOrderId = (int) ($followupMeta['parent_order_id'] ?? 0);
$followupParentOrderNumber = trim((string) ($followupMeta['parent_order_number'] ?? ''));
$followupReason = trim((string) ($followupMeta['reason'] ?? ''));
$followupDoNotInvoice = !empty($followupMeta['do_not_invoice']);
$followupInvoiceAmount = orderDetailMoneyValue($followupMeta['invoice_amount'] ?? null) ?? 0.0;

// --- categories ---
$stmt = $conn->prepare("SELECT c.code
  FROM order_categories oc
  JOIN categories c ON c.id=oc.category_id
  WHERE oc.order_id=?
  ORDER BY c.code
");
$stmt->bind_param('i', $orderId);
$stmt->execute();
$cats = [];
$r = $stmt->get_result();
while ($x = $r->fetch_assoc())
  $cats[] = $x['code'];
$stmt->close();
$orderHasPlasticsCategory = in_array('PLASTICS', array_map('strtoupper', $cats), true);

// --- addresses ---
$stmt = $conn->prepare("SELECT type, name, company, company_id, street, city, zip, country, state, email, phone
FROM order_addresses
WHERE order_id=?
ORDER BY id
");
$stmt->bind_param('i', $orderId);
$stmt->execute();
$addr = ['BILLING' => null, 'SHIPPING' => null];
$r = $stmt->get_result();
while ($a = $r->fetch_assoc()) {
  $addr[$a['type']] = $a;
}
$stmt->close();

$orderCountry = '';
if (!empty($addr['SHIPPING']['country'])) {
  $orderCountry = strtoupper((string) $addr['SHIPPING']['country']);
} elseif (!empty($addr['BILLING']['country'])) {
  $orderCountry = strtoupper((string) $addr['BILLING']['country']);
}
$orderIsEuShipping = ordersIsEuShipping($conn, $orderId);
$customsIdentifier = trim((string) ($order['customs_identifier'] ?? ''));
$customsIdentifierMissing = ordersIsCustomsIdentifierMissing($orderCountry, $customsIdentifier);
$customsIdentifierLabel = ordersCustomsIdentifierLabel($orderCountry);
$customsCountryLabels = ordersCustomsIdentifierCountryLabels();
$displayCustomerPhone = '';

if ($isCustomOrder && is_array($addr['SHIPPING'])) {
  // Custom orders carry their own contacts; an empty value is an intentional deletion.
  $displayCustomerPhone = (string) ($addr['SHIPPING']['phone'] ?? '');
} elseif (!empty($addr['SHIPPING']['phone'])) {
  $displayCustomerPhone = (string) $addr['SHIPPING']['phone'];
} elseif (!empty($addr['BILLING']['phone'])) {
  $displayCustomerPhone = (string) $addr['BILLING']['phone'];
} else {
  $displayCustomerPhone = (string) ($order['customer_phone'] ?? '');
}

$postProductionInvoiceMeta = $sourceMeta['_invoice_request'] ?? [];
if (!is_array($postProductionInvoiceMeta)) {
  $postProductionInvoiceMeta = [];
}
$postProductionInvoiceRequired = !empty($postProductionInvoiceMeta['required']);
$postProductionInvoiceDetectedTarget = (
  trim((string) ($addr['BILLING']['company'] ?? '')) !== ''
  || trim((string) ($addr['BILLING']['company_id'] ?? '')) !== ''
) ? 'company' : 'person';
$postProductionInvoiceTarget = strtolower(trim((string) ($postProductionInvoiceMeta['target'] ?? '')));
if (!in_array($postProductionInvoiceTarget, ['company', 'person'], true)) {
  $postProductionInvoiceTarget = $postProductionInvoiceDetectedTarget;
}
$postProductionInvoiceTargetLabel = $postProductionInvoiceTarget === 'company' ? 'firmu' : 'osobu';
$postProductionInvoiceDetectedLabel = $postProductionInvoiceDetectedTarget === 'company' ? 'firma' : 'osoba';
$canManagePostProductionInvoice = $isCustomOrder && !$isFollowupOrder && (
  $ordersCanManageCustomOrders
  || $ordersCanAccessAccounting
  || $ordersCanAdminister
);

$deliveryContactPhone = trim((string) ($addr['SHIPPING']['phone'] ?? ''));
if ($deliveryContactPhone === '') {
  $deliveryContactPhone = trim($displayCustomerPhone);
}
$deliveryEmail = ordersCustomerDeliveryEmail($order, $addr);
$canComposeCustomerEmail = $ordersCanWork && $currentUserId > 0 && filter_var($deliveryEmail, FILTER_VALIDATE_EMAIL);
if ($canComposeCustomerEmail) {
  $_SESSION['orders_customer_email_csrf'] ??= bin2hex(random_bytes(32));
}

// --- items (no fetch_all to avoid mysqlnd dependency issues) ---
$stmt = $conn->prepare("SELECT 
    id,
    line_no,
    sku,
    title,
    custom_label,
    item_type_code,
    qty,
    unit_price,
    options_json,
    internal_options_json,
    product_url,
    status AS item_status,
    waiting_note,
    expected_date,
    completed_by,
    completed_at,
    (
      SELECT GROUP_CONCAT(
        CONCAT(
          e.id, '|',
          e.firstname, ' ', e.lastname, '|',
          COALESCE(e.photo, ''), '|',
          COALESCE((
            SELECT oa.id
            FROM order_assignments oa
            WHERE oa.order_id = oia.order_id
              AND oa.employee_id = oia.employee_id
              AND oa.role IN (
                CONCAT('PRIMARY_', CASE
                  WHEN order_items.item_type_code = 'G' THEN 'GRAPHICS'
                  WHEN order_items.item_type_code IN ('P', 'T', 'M') THEN 'PLASTICS'
                  WHEN order_items.item_type_code = 'S' THEN 'SEATCOVER'
                  WHEN order_items.item_type_code = 'F' THEN 'FITTING'
                  ELSE ''
                END),
                CONCAT('COLLAB_', CASE
                  WHEN order_items.item_type_code = 'G' THEN 'GRAPHICS'
                  WHEN order_items.item_type_code IN ('P', 'T', 'M') THEN 'PLASTICS'
                  WHEN order_items.item_type_code = 'S' THEN 'SEATCOVER'
                  WHEN order_items.item_type_code = 'F' THEN 'FITTING'
                  ELSE ''
                END)
              )
              AND oa.removed_at IS NULL
            ORDER BY
              CASE
                WHEN oa.role LIKE 'PRIMARY_%' THEN 1
                ELSE 2
              END,
              oa.id
            LIMIT 1
          ), 0), '|',
          oia.id, '|',
          COALESCE(oia.assignment_role, 'WORKER')
        )
        ORDER BY
          CASE COALESCE(oia.assignment_role, 'WORKER')
            WHEN 'PREPARED' THEN 1
            WHEN 'CHECKED' THEN 2
            ELSE 3
          END,
          e.firstname,
          e.lastname
        SEPARATOR ';;'
      )
      FROM order_item_assignments oia
      JOIN employees e ON e.id = oia.employee_id
      WHERE oia.item_id = order_items.id
        AND oia.removed_at IS NULL
        AND (
          oia.assignment_role IN ('PREPARED', 'CHECKED')
          OR NOT EXISTS (
            SELECT 1
            FROM order_item_assignments oia_role
            WHERE oia_role.item_id = order_items.id
              AND oia_role.assignment_role IN ('PREPARED', 'CHECKED')
              AND oia_role.removed_at IS NULL
          )
        )
    ) AS item_assigned_users
FROM order_items
WHERE order_id=?
  AND deleted_at IS NULL
  AND item_type_code IS NOT NULL
  AND item_type_code <> ''
ORDER BY COALESCE(line_no, 999999), id
");
$stmt->bind_param('i', $orderId);
$stmt->execute();
$r = $stmt->get_result();
$items = [];
while ($it = $r->fetch_assoc()) {
  $it['item_assigned_users_raw'] = (string) ($it['item_assigned_users'] ?? '');
  $items[] = $it;
}
$stmt->close();
$customItemOptionFallbacks = orderDetailLoadCustomItemOptionFallbacks($conn, $sourceMeta);

$removedPreparedByItem = [];
if ($items) {
  $itemIdsForRemovedPrepared = [];
  foreach ($items as $itemForRemovedPrepared) {
    $itemIdForRemovedPrepared = (int) ($itemForRemovedPrepared['id'] ?? 0);
    if ($itemIdForRemovedPrepared > 0) {
      $itemIdsForRemovedPrepared[] = $itemIdForRemovedPrepared;
    }
  }
  $itemIdsForRemovedPrepared = array_values(array_unique($itemIdsForRemovedPrepared));

  if ($itemIdsForRemovedPrepared) {
    $removedPlaceholders = implode(',', array_fill(0, count($itemIdsForRemovedPrepared), '?'));
    $removedTypes = 'i' . str_repeat('i', count($itemIdsForRemovedPrepared));
    $removedParams = array_merge([$orderId], $itemIdsForRemovedPrepared);
    $removedPreparedStmt = $conn->prepare("
      SELECT item_id, employee_id, MAX(assigned_at) AS assigned_at
      FROM order_item_assignments
      WHERE order_id = ?
        AND item_id IN ($removedPlaceholders)
        AND assignment_role = 'PREPARED'
        AND removed_at IS NOT NULL
      GROUP BY item_id, employee_id
    ");

    if ($removedPreparedStmt) {
      $removedPreparedStmt->bind_param($removedTypes, ...$removedParams);
      $removedPreparedStmt->execute();
      $removedPreparedResult = $removedPreparedStmt->get_result();
      while ($removedPreparedRow = $removedPreparedResult->fetch_assoc()) {
        $removedItemId = (int) ($removedPreparedRow['item_id'] ?? 0);
        $removedEmployeeId = (int) ($removedPreparedRow['employee_id'] ?? 0);
        if ($removedItemId > 0 && $removedEmployeeId > 0) {
          $removedPreparedByItem[$removedItemId][$removedEmployeeId] = (string) ($removedPreparedRow['assigned_at'] ?? '');
        }
      }
      $removedPreparedStmt->close();
    }
  }
}

// Doplní avatar človeka, ktorý prevzal objednávku cez TAKE.
// TAKE zapisuje department-level assignment do order_assignments,
// zatiaľ čo pôvodná bunka Assigned čítala iba order_item_assignments.
$deptAssignmentRows = [];
$deptAssignmentStmt = $conn->prepare("
  SELECT
    oa.id AS assignment_id,
    oa.employee_id,
    oa.role,
    oa.assigned_at,
    TRIM(CONCAT(e.firstname, ' ', e.lastname)) AS employee_name,
    COALESCE(e.photo, '') AS photo
  FROM order_assignments oa
  JOIN employees e ON e.id = oa.employee_id
  WHERE oa.order_id = ?
    AND oa.removed_at IS NULL
    AND oa.role IN (
      'PRIMARY_GRAPHICS',
      'PRIMARY_PLASTICS',
      'PRIMARY_SEATCOVER',
      'PRIMARY_FITTING'
    )
  ORDER BY e.firstname, e.lastname
");

if ($deptAssignmentStmt) {
  $deptAssignmentStmt->bind_param('i', $orderId);
  $deptAssignmentStmt->execute();
  $deptAssignmentResult = $deptAssignmentStmt->get_result();
  while ($deptAssignment = $deptAssignmentResult->fetch_assoc()) {
    $deptAssignmentRows[] = $deptAssignment;
  }
  $deptAssignmentStmt->close();
}

if ($deptAssignmentRows) {
  $roleTypeMap = [
    'PRIMARY_GRAPHICS' => ['G'],
    'PRIMARY_PLASTICS' => ['P', 'T', 'M'],
    'PRIMARY_SEATCOVER' => ['S'],
    'PRIMARY_FITTING' => ['F'],
  ];

  foreach ($items as &$itemForDeptAssignment) {
    $itemIdForDeptAssignment = (int) ($itemForDeptAssignment['id'] ?? 0);
    $itemTypeForDeptAssignment = strtoupper(trim((string) ($itemForDeptAssignment['item_type_code'] ?? '')));
    $existingAssignedRaw = trim((string) ($itemForDeptAssignment['item_assigned_users'] ?? ''));
    $existingEmployeeIds = [];
    $hasPreparedAssignment = false;

    if ($existingAssignedRaw !== '') {
      foreach (explode(';;', $existingAssignedRaw) as $existingAssignmentPart) {
        $existingAssignmentBits = explode('|', $existingAssignmentPart);
        if (!empty($existingAssignmentBits[0])) {
          $existingEmployeeIds[(int) $existingAssignmentBits[0]] = true;
        }
        if (strtoupper((string) ($existingAssignmentBits[5] ?? '')) === 'PREPARED') {
          $hasPreparedAssignment = true;
        }
      }
    }

    $assignmentPartsToAdd = [];
    foreach ($deptAssignmentRows as $deptAssignment) {
      $role = (string) ($deptAssignment['role'] ?? '');
      if (!in_array($itemTypeForDeptAssignment, $roleTypeMap[$role] ?? [], true)) {
        continue;
      }
      if ($hasPreparedAssignment) {
        continue;
      }

      $employeeId = (int) ($deptAssignment['employee_id'] ?? 0);
      if ($employeeId <= 0 || isset($existingEmployeeIds[$employeeId])) {
        continue;
      }
      $removedPreparedAssignedAt = $removedPreparedByItem[$itemIdForDeptAssignment][$employeeId] ?? '';
      $orderAssignmentAssignedAt = (string) ($deptAssignment['assigned_at'] ?? '');
      if ($removedPreparedAssignedAt !== '' && ($orderAssignmentAssignedAt === '' || strcmp($removedPreparedAssignedAt, $orderAssignmentAssignedAt) >= 0)) {
        continue;
      }

      $assignmentPartsToAdd[] = implode('|', [
        $employeeId,
        (string) ($deptAssignment['employee_name'] ?? ''),
        (string) ($deptAssignment['photo'] ?? ''),
        (int) ($deptAssignment['assignment_id'] ?? 0),
        0,
        'PREPARED',
      ]);
      $existingEmployeeIds[$employeeId] = true;
    }

    if ($assignmentPartsToAdd) {
      $itemForDeptAssignment['item_assigned_users'] = trim(
        $existingAssignedRaw . ($existingAssignedRaw !== '' ? ';;' : '') . implode(';;', $assignmentPartsToAdd),
        ';'
      );
    }
  }
  unset($itemForDeptAssignment);
}

// Zoradiť položky podľa departmentu: G → P → F → ostatné
$deptOrder = ['G' => 1, 'P' => 2, 'T' => 2, 'M' => 2, 'S' => 2, 'F' => 3];
usort($items, function (array $a, array $b) use ($deptOrder): int {
  $ta = strtoupper(trim((string) ($a['item_type_code'] ?? '')));
  $tb = strtoupper(trim((string) ($b['item_type_code'] ?? '')));
  $wa = $deptOrder[$ta] ?? 99;
  $wb = $deptOrder[$tb] ?? 99;
  if ($wa !== $wb)
    return $wa <=> $wb;
  // V rámci rovnakého departmentu zachovaj pôvodné poradie (line_no, id)
  $la = (int) ($a['line_no'] ?? 999999);
  $lb = (int) ($b['line_no'] ?? 999999);
  if ($la !== $lb)
    return $la <=> $lb;
  return (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
});

// ── Zoskupenie Seat Cover položky s jej auto-generovaným Patch (aby boli v tabuľke hneď pri sebe) ──
// Nemáme priamy prepojovací kľúč medzi Patch položkou a jej Seat Cover položkou,
// preto párujeme podľa poradia výskytu (v praxi je v objednávke jeden Seat Cover a jeden Patch).
$seatCoverPatchGroups = []; // seatItemId => patchItemId
{
  $seatItemIdsForGrouping = [];
  $patchItemIdsForGrouping = [];
  foreach ($items as $groupCandidateItem) {
    $groupCandidateType = strtoupper(trim((string) ($groupCandidateItem['item_type_code'] ?? '')));
    if ($groupCandidateType === 'S') {
      $seatItemIdsForGrouping[] = (int) ($groupCandidateItem['id'] ?? 0);
      continue;
    }
    $groupCandidateOpts = jsonDecodeAssocSafe((string) ($groupCandidateItem['options_json'] ?? '{}'));
    if (($groupCandidateOpts['_auto_generated'] ?? '') === 'SEAT_PATCH_AUTO_GRAPHICS') {
      $patchItemIdsForGrouping[] = (int) ($groupCandidateItem['id'] ?? 0);
    }
  }

  $seatPatchPairCount = min(count($seatItemIdsForGrouping), count($patchItemIdsForGrouping));
  for ($seatPatchPairIndex = 0; $seatPatchPairIndex < $seatPatchPairCount; $seatPatchPairIndex++) {
    $seatCoverPatchGroups[$seatItemIdsForGrouping[$seatPatchPairIndex]] = $patchItemIdsForGrouping[$seatPatchPairIndex];
  }
}
$patchToSeatCoverGroup = array_flip($seatCoverPatchGroups); // patchItemId => seatItemId

if ($seatCoverPatchGroups) {
  $itemsReorderedForGrouping = [];
  $pendingPatchItemsById = [];

  foreach ($items as $orderedGroupItem) {
    $orderedGroupItemId = (int) ($orderedGroupItem['id'] ?? 0);

    // Patch položku odložíme nabok a vložíme ju hneď za jej párovú Seat Cover položku.
    if (isset($patchToSeatCoverGroup[$orderedGroupItemId])) {
      $pendingPatchItemsById[$orderedGroupItemId] = $orderedGroupItem;
      continue;
    }

    $itemsReorderedForGrouping[] = $orderedGroupItem;

    if (
      isset($seatCoverPatchGroups[$orderedGroupItemId])
      && isset($pendingPatchItemsById[$seatCoverPatchGroups[$orderedGroupItemId]])
    ) {
      $itemsReorderedForGrouping[] = $pendingPatchItemsById[$seatCoverPatchGroups[$orderedGroupItemId]];
      unset($pendingPatchItemsById[$seatCoverPatchGroups[$orderedGroupItemId]]);
    }
  }

  // Poistka: ak by Patch položka predsa len predbehla svoju Seat Cover položku
  // (za bežných okolností sa nestane, dept order dáva G pred S), doplníme na koniec.
  foreach ($pendingPatchItemsById as $leftoverPatchItem) {
    $itemsReorderedForGrouping[] = $leftoverPatchItem;
  }

  $items = $itemsReorderedForGrouping;
}

$orderValueBreakdown = [
  'graphics' => 0.0,
  'plastics' => 0.0,
  'seat_covers' => 0.0,
  'fitting' => 0.0,
  'accessories' => 0.0,
  'other' => 0.0,
  'customs_ddp' => 0.0,
];
foreach ($items as $breakdownItem) {
  $lineValue = (float) ($breakdownItem['unit_price'] ?? 0) * max(1, (int) ($breakdownItem['qty'] ?? 1));
  $rawItemType = strtoupper(trim((string) ($breakdownItem['item_type_code'] ?? '')));
  $itemDepartment = productSpecDepartmentForItemType($rawItemType);
  if ($isCustomOrder && $rawItemType === 'T') {
    $itemDepartment = 'T';
  } elseif ($isCustomOrder && $rawItemType === 'M') {
    $itemDepartment = 'M';
  }
  if ($itemDepartment === 'G') {
    $orderValueBreakdown['graphics'] += $lineValue;
  } elseif ($itemDepartment === 'P') {
    $orderValueBreakdown['plastics'] += $lineValue;
  } elseif ($itemDepartment === 'S') {
    $orderValueBreakdown['seat_covers'] += $lineValue;
  } elseif ($itemDepartment === 'F') {
    $orderValueBreakdown['fitting'] += $lineValue;
  } elseif ($itemDepartment === 'T') {
    $orderValueBreakdown['accessories'] += $lineValue;
  } else {
    $orderValueBreakdown['other'] += $lineValue;
  }
}
$orderValueBreakdown['shipping'] = orderDetailMoneyValue($sourceMeta['shipping_price'] ?? null) ?? 0.0;
$orderValueBreakdown['customs_ddp'] = $customsDdpAmount;
$orderValueBreakdown['total'] = $financialBreakdownTotal;

if (!empty($customFinancialBreakdown)) {
  foreach (['shipping', 'customs_ddp'] as $breakdownKey) {
    if (array_key_exists($breakdownKey, $customFinancialBreakdown)) {
      $orderValueBreakdown[$breakdownKey] = (float) $customFinancialBreakdown[$breakdownKey];
    }
  }
}

$percentageBreakdownConfig = orderDetailPercentageBreakdownBySource();
$breakdownSourceCode = strtoupper(trim((string) ($order['source_code'] ?? '')));

// ── SHOPTET: breakdown podľa skutočných položiek s podkategóriami grafiky ──
$isShoptetOrder = (strpos($breakdownSourceCode, 'SHOPTET') !== false);
$shoptetBreakdown = []; // [['label' => string, 'value' => float], ...]

if ($isShoptetOrder) {
  // Importovaný fitting bez vlastnej ceny je zahrnutý v hlavnej grafike.
  // Ručný alebo samostatne ocenený fitting má vlastnú cenu a grafiku neznižuje.
  $shoptetFittingFee = 39.90;

  $shoptetGraphicsSubcats = [];
  $shoptetEmbeddedFittingQty = 0;
  $shoptetFittingTotal    = 0.0;
  $shoptetPlastics        = 0.0;
  $shoptetSeatCovers      = 0.0;
  $shoptetOther           = 0.0;

  foreach ($items as $shoptetItem) {
    $lineValue   = (float) ($shoptetItem['unit_price'] ?? 0) * max(1, (int) ($shoptetItem['qty'] ?? 1));
    $rawTypeCode = strtoupper(trim((string) ($shoptetItem['item_type_code'] ?? '')));
    $itemDept    = productSpecDepartmentForItemType($rawTypeCode);

    if ($rawTypeCode === 'F') {
      $fittingOptions = json_decode((string) ($shoptetItem['options_json'] ?? ''), true);
      $isManualFitting = is_array($fittingOptions)
        && order_financial_bool_value($fittingOptions['_manual'] ?? false);
      if ($isManualFitting || orderDetailMoneyValue($shoptetItem['unit_price'] ?? null) !== null) {
        $shoptetFittingTotal += $lineValue;
      } else {
        $shoptetEmbeddedFittingQty += max(1, (int) ($shoptetItem['qty'] ?? 1));
      }
      continue;
    }

    if ($itemDept === 'G') {
      $subcat    = productSpecGraphicsSubcategoryFromItemData(
        $shoptetItem['graphics_subcat'] ?? null,
        $shoptetItem['custom_label']    ?? null,
        $shoptetItem['sku']             ?? null
      );

      if ($subcat === '') {
        // Hlavná G položka (nie podkategória) — fitting sa viaže práve k nej
        $subcatKey = 'G_MAIN';
      } else {
        $subcatKey = $subcat;
      }

      $shoptetGraphicsSubcats[$subcatKey] = ($shoptetGraphicsSubcats[$subcatKey] ?? 0.0) + $lineValue;
    } elseif ($itemDept === 'P') {
      $shoptetPlastics += $lineValue;
    } elseif ($itemDept === 'S') {
      $shoptetSeatCovers += $lineValue;
    } else {
      $shoptetOther += $lineValue;
    }
  }

  // Rozdelíme len cenu skutočne importovaných fittingov podľa ich množstva,
  // nie podľa počtu grafických riadkov. Súčet grafiky a fittingu sa nemení.
  if ($shoptetEmbeddedFittingQty > 0) {
    $embeddedFittingTotal = min(
      $shoptetFittingFee * $shoptetEmbeddedFittingQty,
      max(0.0, $shoptetGraphicsSubcats['G_MAIN'] ?? 0.0)
    );
    $shoptetFittingTotal += $embeddedFittingTotal;
    $shoptetGraphicsSubcats['G_MAIN'] = ($shoptetGraphicsSubcats['G_MAIN'] ?? 0.0) - $embeddedFittingTotal;
  }

  // Grafické položky — výpis (G_MAIN ako "Graphics", podkategórie s vlastným labelom)
  foreach ($shoptetGraphicsSubcats as $subcatCode => $subcatValue) {
    if ($subcatValue <= 0.0) continue;
    if ($subcatCode === 'G_MAIN') {
      $subcatLabel = 'Graphics';
    } elseif (defined('GRAPHICS_SUBCAT_LABELS') && isset(GRAPHICS_SUBCAT_LABELS[$subcatCode])) {
      $subcatLabel = GRAPHICS_SUBCAT_LABELS[$subcatCode];
    } else {
      $subcatLabel = $subcatCode;
    }
    $shoptetBreakdown[] = ['label' => $subcatLabel, 'value' => $subcatValue];
  }

  // Fitting — len ak existuje
  if ($shoptetFittingTotal > 0.0) {
    $shoptetBreakdown[] = ['label' => 'Fitting', 'value' => $shoptetFittingTotal];
  }

  // Ostatné departmenty — len ak nenulové
  if ($shoptetPlastics   > 0.0) $shoptetBreakdown[] = ['label' => 'Plastics',    'value' => $shoptetPlastics];
  if ($shoptetSeatCovers > 0.0) $shoptetBreakdown[] = ['label' => 'Seat Covers', 'value' => $shoptetSeatCovers];

  $shoptetShipping = orderDetailMoneyValue($sourceMeta['shipping_price'] ?? null) ?? 0.0;
  if ($shoptetShipping   > 0.0) $shoptetBreakdown[] = ['label' => 'Shipping',    'value' => $shoptetShipping];
  if ($customsDdpAmount > 0.0) $shoptetBreakdown[] = ['label' => 'Customs / DDP', 'value' => $customsDdpAmount];
  if ($shoptetOther      > 0.0) $shoptetBreakdown[] = ['label' => 'Other',        'value' => $shoptetOther];
}
// ── koniec SHOPTET breakdown ──

// Typ objednávky potrebujeme aj pre lookup percentuálneho breakdownu (EBAY/MX_LOCKER).
// trafficTypesStringFromOrder() vracia zoradený reťazec napr. "GFP", "GPS", "G"...
// Definujeme ho tu skôr, aby bol dostupný pre percentage lookup nižšie.
$orderTrafficTypes = trafficTypesStringFromOrder($order, $items);
$fittingLabelNote = fittingItemNoteFromItems($items);

// ── EBAY / MX_LOCKER: percentuálny breakdown podľa zdroja + kombinácie typov ──
// Lookup: $percentageBreakdownConfig['EBAY']['GFP'] = ['graphics' => 35, ...]
// Typy normalizujeme do kanonického poradia G→F→P→S (rovnako ako normalizeTypesOrder()
// v orders.php), pretože trafficTypesStringFromOrder() vracia poradie podľa položiek.
$activePercentageBreakdown = null;
if (!$isShoptetOrder && isset($percentageBreakdownConfig[$breakdownSourceCode])) {
  $sourceTypeMap = $percentageBreakdownConfig[$breakdownSourceCode];

  // Zoradíme znaky podľa kanonického poradia G=1, F=2, P=3, S=4
  $typeWeights  = ['G' => 1, 'F' => 2, 'P' => 3, 'S' => 4];
  $typeChars    = str_split(strtoupper($orderTrafficTypes));
  usort($typeChars, static fn($a, $b) => ($typeWeights[$a] ?? 99) <=> ($typeWeights[$b] ?? 99));
  $orderTypeKey = implode('', $typeChars); // napr. "GFPS", "GFP", "G"...

  if (isset($sourceTypeMap[$orderTypeKey])) {
    $activePercentageBreakdown = $sourceTypeMap[$orderTypeKey];
  }
}

if ($activePercentageBreakdown !== null) {
  $pricedItemsTotal = $orderValueBreakdown['graphics']
    + $orderValueBreakdown['plastics']
    + $orderValueBreakdown['seat_covers']
    + $orderValueBreakdown['fitting']
    + $orderValueBreakdown['accessories']
    + $orderValueBreakdown['other'];
  $percentageTotal = $financialBreakdownTotal > 0
    ? max(0.0, $financialBreakdownTotal - $customsDdpAmount)
    : ($pricedItemsTotal > 0 ? $pricedItemsTotal : $orderValueBreakdown['total']);
  $totalCents       = (int) round($percentageTotal * 100);
  $allocatedCents   = 0;

  $nonZeroPercentageKeys = array_keys(array_filter(
    $activePercentageBreakdown,
    static fn($pct) => (float) $pct > 0
  ));
  $lastPercentageKey = end($nonZeroPercentageKeys);

  // Vynulujeme všetky breakdown kľúče — zobrazíme len tie, čo sú v konfigu
  foreach (['graphics', 'plastics', 'seat_covers', 'fitting', 'accessories', 'shipping', 'customs_ddp', 'other'] as $resetKey) {
    $orderValueBreakdown[$resetKey] = 0.0;
  }
  $orderValueBreakdown['customs_ddp'] = $customsDdpAmount;

  foreach ($activePercentageBreakdown as $breakdownKey => $percentage) {
    $valueCents = $breakdownKey === $lastPercentageKey
      ? $totalCents - $allocatedCents
      : (int) round($totalCents * ((float) $percentage / 100));
    $orderValueBreakdown[$breakdownKey] = $valueCents / 100;
    $allocatedCents += $valueCents;
  }
  $orderValueBreakdown['total'] = $totalCents / 100;
}

$orderValueBreakdown['total'] = $financialBreakdownTotal;
$financialBreakdownAdjustment = 0.0;

if ($activePercentageBreakdown === null) {
  if ($isShoptetOrder && !empty($shoptetBreakdown)) {
    $listedBreakdownTotal = array_sum(array_map(
      static fn($row) => (float) ($row['value'] ?? 0.0),
      $shoptetBreakdown
    ));
  } else {
    $listedBreakdownTotal = $orderValueBreakdown['graphics']
      + $orderValueBreakdown['plastics']
      + $orderValueBreakdown['seat_covers']
      + $orderValueBreakdown['fitting']
      + $orderValueBreakdown['accessories']
      + $orderValueBreakdown['shipping']
      + $orderValueBreakdown['customs_ddp']
      + $orderValueBreakdown['other'];
  }

  $financialBreakdownAdjustment = round($financialBreakdownTotal - $listedBreakdownTotal, 2);
}

if ($isShoptetOrder && abs($financialBreakdownAdjustment) >= 0.005) {
  $shoptetBreakdown[] = [
    'label' => $financialBreakdownAdjustment >= 0 ? 'Financial adjustment' : 'Financial refund / adjustment',
    'value' => $financialBreakdownAdjustment,
  ];
  $financialBreakdownAdjustment = 0.0;
}

$paymentReceivedAmount = orderDetailMoneyValue($order['payment_received_amount'] ?? null);
$paymentDifference = $paymentReceivedAmount !== null
  ? round($paymentReceivedAmount - $orderValueBreakdown['total'], 2)
  : null;

$orderCurrency = $financialEffectiveCurrency;
$orderCurrencySuffix = order_financial_currency_suffix($orderCurrency);
$financialSourceCurrencySuffix = order_financial_currency_suffix($financialSourceCurrency);
$financialEffectiveCurrencySuffix = order_financial_currency_suffix($financialEffectiveCurrency);

$status = (string) ($order['status'] ?? '');
$detailAccentColor = status_accent_color($status);

$priorityOptions = [
  0 => 'Normal',
  10 => 'Deadline',
  20 => 'Priority',
];
$shippingMethodOptions = darkscrubShippingMethodOptionsWithCurrent((string) ($order['shipping_method'] ?? ''));
$currentPriority = (int) ($order['priority'] ?? 0);
if (!isset($priorityOptions[$currentPriority])) {
  $currentPriority = 0;
}

$statusLabels = ordersGetOrderStatusLabels($conn, true);
$statusOptions = array_keys($statusLabels);

$currentStatus = strtoupper(trim((string) ($order['status'] ?? 'NEW')));
if ($currentStatus === '') {
  $currentStatus = 'NEW';
}
if (!in_array($currentStatus, $statusOptions, true)) {
  $statusOptions[] = $currentStatus;
}

$manualTypes = strtoupper((string) ($order['manual_types_override'] ?? ''));
$hasManualTypes = $manualTypes !== '';
$typeOptions = [
  '' => 'AUTO',
  'G' => 'G',
  'P' => 'P',
  'S' => 'S',
  'F' => 'F',
  'GP' => 'GP',
  'GS' => 'GS',
  'GF' => 'GF',
  'PS' => 'PS',
  'PF' => 'PF',
  'SF' => 'SF',
  'GPS' => 'GPS',
  'GPF' => 'GFP',
  'GSF' => 'GSF',
  'PSF' => 'PSF',
  'GPSF' => 'GFPS',
];

// Čistí text aktivity od technických informácií o ID tvorcov
function formatActivityText(string $text): string
{
  // Odstráni hranaté zátvorky s created_by informáciami
  $text = preg_replace('/\[[^\]]*created_by\s*:\s*\d+[^\]]*\]/i', '', $text);
  // Odstráni created_by bez zátvoriek
  $text = preg_replace('/created_by\s*:\s*\d+/i', '', $text);
  return trim($text);
}

// Vráti meno zamestnanca podľa ID s cachovaním výsledkov
function employeeNameById(mysqli $conn, int $id): string
{
  // Statická cache na uchovávanie už načítaných mien
  static $cache = [];

  // Validácia, že ID je kladné číslo
  if ($id <= 0)
    return '';

  // Vráti meno z cache ak existuje
  if (isset($cache[$id])) {
    return $cache[$id];
  }

  // Dotaz do databázy na meno zamestnanca
  $stmt = $conn->prepare("SELECT TRIM(CONCAT(firstname, ' ', lastname)) AS name
    FROM employees
    WHERE id = ?
    LIMIT 1
  ");
  $stmt->bind_param('i', $id);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  // Uloženie mena do cache
  $cache[$id] = trim((string) ($row['name'] ?? ''));

  return $cache[$id];
}

// Pripraví JSON údaje o voľbách, nahradí ID tvorcov za ich mená
function prepareOptionsJsonForModal(mysqli $conn, string $json): string
{
  // Dekódovanie JSON na asociatívne pole
  $data = jsonDecodeAssocSafe($json ?: '{}');

  // Ak nie je pole, vráti pôvodný JSON
  if (!is_array($data)) {
    return $json;
  }

  // Nahradí ID tvorcov/aktualizátorov za ich mená
  foreach (['created_by', 'updated_by'] as $key) {
    if (isset($data[$key]) && is_numeric($data[$key])) {
      $name = employeeNameById($conn, (int) $data[$key]);
      if ($name !== '') {
        $data[$key] = $name;
      }
    }
  }

  return jsonEncodeForModal($data);
}

function prepareEditableOptionsJsonForModal(string $json): string
{
  $data = jsonDecodeAssocSafe($json ?: '{}');
  if (!is_array($data)) {
    return '{}';
  }

  $editable = [];
  foreach ($data as $key => $value) {
    $key = (string) $key;
    if ($key === '' || strpos($key, '_') === 0) {
      continue;
    }
    if ($value === null || $value === '' || is_array($value) || is_object($value)) {
      continue;
    }
    $editable[$key] = $value;
  }

  return jsonEncodeForModal($editable);
}

function optionLabelMapForModal(
  mysqli $conn,
  array $data,
  string $itemTypeCode = '',
  string $graphicsSubcategory = ''
): array
{
  $department = productSpecDepartmentForItemType($itemTypeCode);
  $labels = [];

  foreach ($data as $key => $value) {
    if ($value === null || $value === '' || is_array($value) || is_object($value)) {
      continue;
    }

    $stringKey = (string) $key;
    if ($stringKey === '' || strpos($stringKey, '_') === 0) {
      continue;
    }

    $labels[$stringKey] = productSpecDisplayLabelForOptionKey(
      $conn,
      $stringKey,
      $department,
      $graphicsSubcategory
    );
  }

  return $labels;
}

// Hľadá prvú existujúcu a neprázdnu hodnotu z poľa kľúčov
function optionValue(array $data, array $keys): string
{
  // Iteruje cez kľúče a vracia prvú nájdenú hodnotu
  foreach ($keys as $key) {
    if (isset($data[$key]) && trim((string) $data[$key]) !== '') {
      return trim((string) $data[$key]);
    }
  }
  return '';
}

function orderDetailCategoryFieldsFromOptions(array $data): array
{
  $categoryInfo = optionValue($data, ['category_info', 'Category Info', 'category-info', 'category info', 'category', 'Category']);
  $brand = optionValue($data, ['category_brand', 'brand', 'Brand', 'bike-brand', 'manufacturer', 'Manufacturer']);
  $model = optionValue($data, ['category_model', 'model', 'Model', 'bike-model', 'Bike', 'bike']);
  $year = optionValue($data, ['category_year_range', 'year', 'Year', 'bike-year', 'model-year', 'Year Range']);
  $modelCode = optionValue($data, ['category_modelcode', 'modelcode', 'design_code', 'design-code', 'category_code', 'model_code', 'sku-code']);

  if ($categoryInfo !== '') {
    $parts = array_values(array_filter(array_map('trim', explode('|', $categoryInfo)), static function (string $value): bool {
      return $value !== '';
    }));
    if ($brand === '' && isset($parts[0])) {
      $brand = $parts[0];
    }
    if ($model === '' && isset($parts[1])) {
      $model = $parts[1];
    }
    if ($year === '' && isset($parts[2])) {
      $year = $parts[2];
    }
    if ($modelCode === '' && isset($parts[3])) {
      $modelCode = $parts[3];
    }
  }

  if ($categoryInfo === '') {
    $parts = array_values(array_filter([$brand, $model, $year], static function (string $value): bool {
      return $value !== '';
    }));
    if ($parts) {
      $categoryInfo = implode(' | ', $parts);
      if ($modelCode !== '') {
        $categoryInfo .= ' | ' . $modelCode;
      }
    }
  }

  return [
    'category_info' => $categoryInfo,
    'category_brand' => $brand,
    'category_model' => $model,
    'category_year_range' => $year,
    'category_modelcode' => $modelCode,
  ];
}

function ebayItemNumberForItem(array $item): string
{
  $data = jsonDecodeAssocSafe((string) ($item['options_json'] ?? ''));

  $itemNumber = optionValue($data, [
    'item_number',
    'Item number',
    'item_id',
    'Item ID',
    'ebay_item_id',
    'legacy_item_id'
  ]);

  if ($itemNumber !== '') {
    return $itemNumber;
  }

  foreach (['sku', 'custom_label', 'title'] as $field) {
    if (preg_match('/\b([13][0-9]{8,15})\b/', (string) ($item[$field] ?? ''), $m)) {
      return $m[1];
    }
  }

  return '';
}

// Generuje URL produktu podľa zdroja objednávky (SHOPTET, EBAY, atď.)
function itemProductUrl(array $order, array $item, bool $forPlasticsDepartment = false): string
{
  // Extrahuje zdroj, SKU a manuálnu URL z údajov
  $source = strtoupper((string) ($order['source_code'] ?? ''));
  $sku = trim((string) ($item['sku'] ?? ''));
  $manualUrl = trim((string) ($item['product_url'] ?? ''));
  $isEbayOrder = strpos($source, 'EBAY') !== false;
  $itemNumber = '';

  if ($isEbayOrder) {
    $itemNumber = ebayItemNumberForItem($item);

    if ($forPlasticsDepartment && $itemNumber !== '') {
      $orderNumber = trim((string) ($order['order_number'] ?? $order['external_order_id'] ?? ''));

      if ($orderNumber !== '') {
        // Plastics need the seller order detail; everyone else keeps the item listing.
        if (strpos($itemNumber, '3') === 0) {
          return 'https://www.ebay.com/sh/ord/details?orderid=' . rawurlencode($orderNumber);
        }

        if (strpos($itemNumber, '1') === 0) {
          return 'https://www.ebay.de/mesh/ord/details?orderid=' . rawurlencode($orderNumber);
        }
      }
    }
  }

  // Ak je zadaná manuálna URL, použije sa
  if ($manualUrl !== '') {
    return $manualUrl;
  }

  // Pre SHOPTET objednávky vracia vyhľadávací link s SKU
  if (strpos($source, 'SHOPTET') !== false && $sku !== '') {
    return 'https://www.scrubdesignz.com/search/?string=' . rawurlencode($sku);
  }

  // Pre EBAY objednávky vytvorí link na základe čísla položky
  if ($isEbayOrder) {
    // Ak sa našlo číslo, vytvorí správny link podľa domény
    if ($itemNumber !== '') {
      // Položky začínajúce 3 = eBay UK
      if (strpos($itemNumber, '3') === 0) {
        return 'https://www.ebay.co.uk/itm/' . rawurlencode($itemNumber);
      }

      // Položky začínajúce 1 = eBay DE
      if (strpos($itemNumber, '1') === 0) {
        return 'https://www.ebay.de/itm/' . rawurlencode($itemNumber);
      }
    }
  }

  return '';
}
// --- order photos ---
$orderPhotos = [];
$photoTableExists = false;
$photoTableCheck = $conn->query("SHOW TABLES LIKE 'order_photos'");
if ($photoTableCheck && $photoTableCheck->num_rows > 0) {
  $photoTableExists = true;
  $photoStmt = $conn->prepare("
    SELECT id, file_name, original_name, file_path, mime_type, file_size, width, height, created_by, created_at
    FROM order_photos
    WHERE order_id = ? AND deleted_at IS NULL
    ORDER BY id DESC
  ");
  if ($photoStmt) {
    $photoStmt->bind_param('i', $orderId);
    $photoStmt->execute();
    $photoRes = $photoStmt->get_result();
    while ($photo = $photoRes->fetch_assoc()) {
      $orderPhotos[] = $photo;
    }
    $photoStmt->close();
  }
}

// --- build HTML ---
$quickItemStatusScope = ordersQuickItemStatusScope();
$quickItemCount = $quickItemStatusScope === '' ? 0 : count(array_filter($items,
  static fn(array $item): bool => ordersQuickItemStatusAllows($item, $quickItemStatusScope)));
$orderHeaderExpanded = orderHeaderExpandedByDefault($conn, $currentUserId) ? 'true' : 'false';
$orderHeaderCopyNumber = trim((string) ($order['order_number'] ?? $order['external_order_id'] ?? $orderId));
$orderPhotoCount = count($orderPhotos);
ob_start();
?>
<style>
  /* Detail objednávky – väčší komfort čítania */
  .order-detail-table {
    border-collapse: separate;
    border-spacing: 0 0;
  }

  .order-detail-table th,
  .order-detail-table td {
    padding: 0.6rem 0.75rem !important;
    vertical-align: middle !important;
  }

  .order-detail-table td {
    line-height: 1.4;
  }

  /* Trochu viac priestoru medzi riadkami */
  .order-detail-table tbody tr {
    height: 42px;
  }

  /* Jemnejší vzhľad v dark mode */
  .order-detail-table th {
    background-color: #343a40;
    font-weight: 600;
  }

  .order-detail-table tbody tr.item-repeat-header-row th {
    background-color: #343a40;
    color: #fff;
    font-weight: 600;
    position: sticky;
    top: 0;
    z-index: 1;
  }

  /* ── Item block separácia ───────────────────────────────────────
     AdminLTE používa border-collapse:collapse — border-radius na tr
     nefunguje. Riešenie: box-shadow na td simuluje outline celého bloku.
     Accent prúžok = inset left box-shadow.
  ─────────────────────────────────────────────────────────────── */

  /* Info riadok — horná časť bloku */
  tr.item-info-row>td {
    background: rgba(255, 255, 255, .028) !important;
    border-top: none !important;
    border-bottom: none !important;
    border-left: none !important;
    border-right: none !important;
    /* bez pravých vertikálnych borders — len top + accent vľavo */
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      /* top border */
      inset 3px 0 0 0 var(--item-accent, #555);
    /* accent prúžok vľavo */
  }

  tr.item-info-row>td:first-child {
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      inset 3px 0 0 0 var(--item-accent, #555),
      -2px 0 0 0 var(--item-accent, #555);
    /* ľavý border = accent farba */
  }

  tr.item-info-row>td:last-child {
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      inset 3px 0 0 0 var(--item-accent, #555),
      -2px 0 0 0 var(--item-accent, #555);
    /* ľavý border = accent farba */
  }

  /* Spodný riadok bloku — item bez options (P, S, F...) */
  tr.item-info-row.item-no-options>td {
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      0 3px 0 0 rgba(255, 255, 255, .15),
      /* bottom border */
      inset 3px 0 0 0 var(--item-accent, #555);
  }

  tr.item-info-row.item-no-options>td:first-child {
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      -2px 0 0 0 var(--item-accent, #555),
      0 3px 0 0 rgba(255, 255, 255, .15),
      inset 3px 0 0 0 var(--item-accent, #555);
  }

  tr.item-info-row.item-no-options>td:last-child {
    box-shadow:
      0 -2px 0 0 rgba(255, 255, 255, .15),
      0 3px 0 0 rgba(255, 255, 255, .15);
  }

  /* Options row (G-item) — spodná časť bloku */
  tr.g-item-options-row>td {
    border-top: none !important;
    border-bottom: none !important;
    border-left: none !important;
    border-right: none !important;
    box-shadow:
      -2px 0 0 0 var(--item-accent, #555),
      /* ľavý border = accent */
      0 3px 0 0 rgba(255, 255, 255, .15),
      /* bottom border */
      inset 3px 0 0 0 var(--item-accent, #555);
    /* accent prúžok vľavo — žiadny pravý border */
  }

  /* Opakujúca sa hlavička pred každou položkou */
  tr.item-group-header>th {
    background-color: #343a40 !important;
    font-weight: 600;
    font-size: 0.78rem;
    color: #adb5bd;
    padding: 0.35rem 0.75rem !important;
    border-top: 2px solid rgba(255, 255, 255, 0.15) !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
    border-left: none !important;
    border-right: none !important;
  }


  tr.item-spacer-row>td {
    height: 8px !important;
    padding: 0 !important;
    border: none !important;
    background: transparent !important;
    box-shadow: none !important;
  }

  /* Farebné akcenty podľa typu */
  tr.item-type-G {
    --item-accent: #28a745;
  }

  tr.item-type-P {
    --item-accent: #17a2b8;
  }

  tr.item-type-S {
    --item-accent: #ebd618;
  }

  tr.item-type-F {
    --item-accent: #fd7e14;
  }

  tr.item-type-T {
    --item-accent: #ffc107;
  }

  tr.item-type-M {
    --item-accent: #ffc107;
  }

  /* Jemný tónovaný background podľa typu — info riadok aj options riadok rovnaká farba */
  tr.item-type-G.item-info-row>td,
  tr.item-type-G.g-item-options-row>td {
    background: rgba(23, 163, 184, 0.2) !important;
  }

  tr.item-type-P.item-info-row>td,
  tr.item-type-P.g-item-options-row>td {
    background: rgba(76, 142, 247, .05) !important;
  }

  tr.item-type-S.item-info-row>td,
  tr.item-type-S.g-item-options-row>td {
    background: rgba(40, 167, 69, .05) !important;
  }

  tr.item-type-F.item-info-row>td,
  tr.item-type-F.g-item-options-row>td {
    background: rgba(253, 126, 20, .05) !important;
  }

  /* ── Seat Cover + auto-generovaný Patch — banner nad skupinou ── */
  .seat-patch-group-label>td {
    background: rgba(232, 62, 140, 0.14) !important;
    color: #e83e8c;
    font-weight: 700;
    font-size: 11px;
    letter-spacing: .02em;
    padding: 3px 8px !important;
    border: none !important;
  }

  .order-detail-table tbody tr.qty-warning-row>td {
    background: rgba(255, 193, 7, 0.22) !important;
    box-shadow: inset 4px 0 0 #ffc107;
  }

  .badge-product-type {
    min-width: 28px;
    padding: 0.35rem 0.5rem;
    background-color: #6c757d;
    color: #fff;
    font-weight: 700;
    text-align: center;
  }

  .badge-product-type:hover,
  .badge-product-type:focus {
    background-color: #5a6268;
    color: #fff;
  }

  .activity-log-row {
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    padding: 6px 0;
  }

  /* PENDING status — fialová hlavička karty */
  .bg-pending {
    background-color: #4a1d96 !important;
    color: #e9d5ff !important;
  }

  .bg-pending .badge-light {
    background-color: rgba(233, 213, 255, 0.18) !important;
    color: #e9d5ff !important;
  }

  .bg-pending select,
  .bg-pending .form-control {
    background-color: rgba(74, 29, 150, 0.6) !important;
    border-color: #7c3aed !important;
    color: #e9d5ff !important;
  }

  /* get_order_detail.php → <style> blok 
.badge {
    font-size: 1rem !important;
    padding: .55em .9em !important;
    border-radius: 10px;
    font-weight: 600;
}*/
  .order-detail-table td,
  .order-detail-table th {
    outline: none !important;
  }

  /* FINAL: outline/border na KAŽDOM riadku položky.
     Dôležité: nepoužívaj box-shadow reset na td, lebo zruší item outline.
     Každý item-info-row aj g-item-options-row má vlastný svetlý border,
     takže G grafika má jasne oddelený horný aj spodný riadok. */
  .order-detail-table tbody tr.item-info-row>td,
  .order-detail-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .24) !important;
    border-bottom: 1px solid rgba(255, 255, 255, .24) !important;
    background-clip: padding-box;
  }

  .order-detail-table tbody tr.item-info-row>td:first-child,
  .order-detail-table tbody tr.g-item-options-row>td:first-child {
    border-left: 3px solid var(--item-accent, #8a8f98) !important;
  }

  .order-detail-table tbody tr.item-info-row>td:last-child,
  .order-detail-table tbody tr.g-item-options-row>td:last-child {
    border-right: 1px solid rgba(255, 255, 255, .24) !important;
  }

  /* G options row je jeden colspan td, preto musí dostať aj pravý border na ten istý td. */
  .order-detail-table tbody tr.g-item-options-row>td[colspan] {
    border-left: 3px solid var(--item-accent, #17a2b8) !important;
    border-right: 1px solid rgba(255, 255, 255, .24) !important;
  }

  /* Viditeľný predel medzi 1. a 2. riadkom grafiky */
  .order-detail-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .32) !important;
    background: rgba(23, 162, 184, .045) !important;
  }

  /* Medzera medzi samostatnými položkami */
  .order-detail-table tbody tr.item-spacer-row>td {
    height: 8px !important;
    padding: 0 !important;
    border: none !important;
    background: transparent !important;
    box-shadow: none !important;
  }

  .order-detail-card {
    border: 1px solid rgba(255, 255, 255, 0.12) !important;
    border-left: 4px solid var(--order-detail-accent, #3f9eff) !important;
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.20);
  }

  .order-detail-header {
    position: relative;
    background: rgba(255, 255, 255, 0.025);
    border-bottom: 1px solid rgba(255, 255, 255, 0.10);
    padding: 12px 14px;
    cursor: pointer;
    transition: background-color 140ms ease;
  }

  @media (hover: hover) {
    .order-detail-header:hover {
      background-color: rgba(255, 255, 255, 0.075);
    }
  }

  .order-detail-header-trigger {
    position: absolute;
    inset: 0;
    width: 100%;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
  }

  .order-detail-header-trigger:focus-visible {
    outline: 2px solid #3f9eff;
    outline-offset: -2px;
  }

  .order-detail-header-title {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }

  .order-detail-header-bar {
    position: relative;
    gap: 8px;
  }

  .order-header-number {
    color: inherit;
    font-weight: 700;
    overflow-wrap: anywhere;
  }

  .order-header-number.copy-success {
    color: #5ee28a;
  }

  .order-detail-card[data-order-header-expanded="false"] > .order-detail-header {
    padding-block: 8px;
  }

  .order-detail-card[data-order-header-expanded="false"] .btn-edit-order-header,
  .order-detail-card[data-order-header-expanded="false"] .order-detail-header-actions,
  .order-detail-card[data-order-header-expanded="false"] > .order-detail-header-panel,
  .order-detail-card[data-order-header-expanded="true"] .order-header-gallery {
    display: none !important;
  }

  .order-detail-card[data-order-header-expanded="true"] > .order-detail-items {
    padding-top: 0;
  }

  .order-detail-header-actions {
    gap: 6px;
    max-width: 100%;
  }

  .order-detail-header-selects {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }

  .order-detail-header-selects .form-control {
    width: auto !important;
    min-width: 0 !important;
    flex: 0 0 auto;
  }

  .order-detail-header-selects .order-status-select {
    width: 180px !important;
  }

  .order-detail-header-selects .order-types-select {
    width: 86px !important;
  }

  .order-detail-header-selects .status-override-indicator {
    align-self: center;
    white-space: nowrap;
  }

  .order-detail-header-selects .btn-confirm-order-payment,
  .order-detail-header-selects .btn-resume-order-workflow {
    white-space: nowrap;
  }

  .order-detail-header .form-control {
    background-color: rgba(0, 0, 0, 0.18) !important;
    border-color: rgba(255, 255, 255, 0.18) !important;
    color: #f8f9fa !important;
  }

  .order-detail-header select.form-control,
  .order-detail-header-selects select.form-control,
  .order-detail-header .order-status-select,
  .order-detail-header .order-types-select {
    background-color: #2b3035 !important;
    color: #f8f9fa !important;
  }

  .order-detail-header select.form-control option,
  .order-detail-header-selects select.form-control option,
  .order-detail-header .order-status-select option,
  .order-detail-header .order-types-select option {
    background-color: #2b3035 !important;
    color: #f8f9fa !important;
  }

  .order-detail-header .btn-edit-order-header.btn-light {
    background: transparent !important;
    border-color: rgba(255, 255, 255, 0.22) !important;
    color: #f8f9fa !important;
  }

  .order-detail-header .btn-close-order-detail {
    border-color: var(--order-detail-accent, #3f9eff) !important;
    color: #f8f9fa !important;
  }

  .order-detail-header .btn-close-order-detail:hover {
    background: var(--order-detail-accent, #3f9eff) !important;
    border-color: var(--order-detail-accent, #3f9eff) !important;
    color: #0f1720 !important;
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
    flex-wrap: wrap;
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

  .custom-builder-order-shell[hidden],
  .custom-builder-placeholder[hidden],
  .custom-item-spec-group[hidden],
  [data-builder-body][hidden] {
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
    padding: 5px 8px 7px !important;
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

  .custom-existing-item-meta-edit {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 4px;
  }

  .manual-add-item-form .custom-builder-mini-btn,
  .manual-add-item-form .custom-builder-link-btn {
    white-space: nowrap;
  }

  .manual-add-item-form .custom-builder-order-table tbody tr.item-info-row>td {
    padding: 7px 8px !important;
  }

  .manual-add-item-form .custom-builder-order-table .form-control,
  .manual-add-item-form .custom-builder-order-table .custom-category-info-trigger {
    min-height: 32px;
    padding-top: .34rem;
    padding-bottom: .34rem;
  }

  .manual-add-item-form .manual-item-title {
    margin-bottom: 6px !important;
  }

  .manual-add-item-form .custom-existing-item-meta-edit {
    gap: 6px;
  }
  .manual-add-item-form .manual-item-category-info {
    min-width: 190px;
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

  .order-item-category-info-form {
    width: 150px;
    margin: 0 auto;
  }

  .order-item-category-info-form .custom-category-info-trigger {
    min-height: 28px;
    padding: .18rem .4rem;
    white-space: normal;
    line-height: 1.15;
  }

  .order-item-category-info-form .custom-category-info-trigger:not(.is-empty) {
    width: auto;
    min-width: 28px;
    justify-content: center;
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

  @media (max-width: 900px) {
    .custom-category-picker-steps {
      grid-template-columns: 1fr;
    }
  }
  .manual-add-item-form .custom-builder-subtitle {
    display: none;
  }

  .manual-add-item-form .custom-builder-order-shell {
    border-radius: 0;
  }
  .manual-add-item-form .manual-item-main-spec-row .g-options-bar {
    display: flex;
    flex-wrap: nowrap;
    align-items: stretch;
    gap: 6px;
    width: 100%;
  }

  .manual-add-item-form .manual-item-spec-group .product-spec-label {
    width: 100%;
    max-width: none;
    min-width: 0 !important;
    margin: 0 !important;
  }

  .manual-add-item-form .manual-item-main-spec-row .product-spec-label {
    flex: 1 1 0 !important;
  }

  .manual-add-item-form .manual-item-spec-group .product-spec-label-title {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .manual-add-item-form .manual-item-spec-group .form-control {
    width: 100%;
    min-width: 0;
    padding-left: .42rem;
    padding-right: .42rem;
  }

  .order-detail-table tbody tr.item-info-row:focus-within>td,
  .order-detail-table tbody tr.g-item-options-row:focus-within>td {
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.08);
    filter: brightness(1.05);
  }

  @media (max-width: 575.98px) {
    .order-detail-header-actions {
      justify-content: flex-start !important;
      margin-top: 8px;
      width: 100%;
    }
  }

  .assigned-avatar-wrap {
    position: relative;
    display: inline-flex;
    width: 28px;
    height: 28px;
  }

  .btn-remove-item-assignment {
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

  .assigned-avatar-wrap:hover .btn-remove-item-assignment {
    display: block;
  }

  /* ── Printing settings autocomplete ─────────────────────────── */
  .print-ac-dropdown {
    position: absolute;
    left: 0;
    right: 0;
    top: 100%;
    background: #1e2530;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 4px;
    z-index: 9999;
    max-height: 160px;
    overflow-y: auto;
    box-shadow: 0 4px 12px rgba(0, 0, 0, .45);
  }

  .print-ac-item {
    padding: 5px 10px;
    cursor: pointer;
    font-size: 12px;
    color: #e2e8f0;
    border-bottom: 1px solid rgba(255, 255, 255, .06);
  }

  .print-ac-item:hover,
  .print-ac-item.active {
    background: rgba(63, 158, 255, .22);
    color: #fff;
  }

  .print-settings-cell .form-control-sm {
    font-size: 11px;
    padding: 2px 6px;
    height: auto;
  }

  .print-settings-row {
    display: flex;
    align-items: stretch;
    gap: 6px;
    flex-wrap: nowrap;
  }

  .print-settings-row .print-setting-field {
    flex: 0 0 120px;
    min-width: 120px;
    margin: 0 !important;
  }

  .product-spec-label {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 120px;
    padding: 6px;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 6px;
    background: rgba(255, 255, 255, .025);
  }

  .product-spec-label-title {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    color: #d7dee7;
    line-height: 1.1;
  }


  .seat-op-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  .seat-op-field {
    flex: 0 0 120px;
    min-width: 120px;
    margin: 0 !important;
  }

  .seat-op-label {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    color: #d7dee7;
    line-height: 1.1;
  }

  .print-setting-field-grip.product-spec-state-yes {
    border-color: rgba(40, 167, 69, .42);
    background: linear-gradient(180deg, rgba(40, 167, 69, .18) 0%, rgba(40, 167, 69, .08) 100%);
    box-shadow: inset 0 0 0 1px rgba(40, 167, 69, .08);
  }

  .print-setting-field-grip.product-spec-state-yes .product-spec-label-title {
    color: #7ee2a8;
  }

  .print-setting-field-grip.product-spec-state-yes .item-print-grip {
    border-color: rgba(40, 167, 69, .55);
    background-color: rgba(33, 37, 41, .92);
    color: #dff7e8;
  }

  .print-setting-field-grip.product-spec-state-yes .item-print-grip:focus {
    border-color: #4fd38a;
    box-shadow: 0 0 0 .2rem rgba(40, 167, 69, .18);
  }

  .print-setting-field-grip.product-spec-state-no {
    border-color: rgba(220, 53, 69, .4);
    background: linear-gradient(180deg, rgba(220, 53, 69, .16) 0%, rgba(220, 53, 69, .07) 100%);
    box-shadow: inset 0 0 0 1px rgba(220, 53, 69, .08);
  }

  .print-setting-field-grip.product-spec-state-no .product-spec-label-title {
    color: #ff9aa5;
  }

  .print-setting-field-grip.product-spec-state-no .item-print-grip {
    border-color: rgba(220, 53, 69, .5);
    background-color: rgba(33, 37, 41, .92);
    color: #ffe3e6;
  }

  .print-setting-field-grip.product-spec-state-no .item-print-grip:focus {
    border-color: #ff7b88;
    box-shadow: 0 0 0 .2rem rgba(220, 53, 69, .16);
  }

  .print-setting-field-swingarms.product-spec-state-yes {
    border-color: rgba(40, 167, 69, .42);
    background: linear-gradient(180deg, rgba(40, 167, 69, .18) 0%, rgba(40, 167, 69, .08) 100%);
    box-shadow: inset 0 0 0 1px rgba(40, 167, 69, .08);
  }

  .print-setting-field-swingarms.product-spec-state-yes .product-spec-label-title {
    color: #7ee2a8;
  }

  .print-setting-field-swingarms.product-spec-state-yes .item-print-tr-swingarms {
    border-color: rgba(40, 167, 69, .55);
    background-color: rgba(33, 37, 41, .92);
    color: #dff7e8;
  }

  .print-setting-field-swingarms.product-spec-state-yes .item-print-tr-swingarms:focus {
    border-color: #4fd38a;
    box-shadow: 0 0 0 .2rem rgba(40, 167, 69, .18);
  }

  .print-setting-field-swingarms.product-spec-state-no {
    border-color: rgba(220, 53, 69, .4);
    background: linear-gradient(180deg, rgba(220, 53, 69, .16) 0%, rgba(220, 53, 69, .07) 100%);
    box-shadow: inset 0 0 0 1px rgba(220, 53, 69, .08);
  }

  .print-setting-field-swingarms.product-spec-state-no .product-spec-label-title {
    color: #ff9aa5;
  }

  .print-setting-field-swingarms.product-spec-state-no .item-print-tr-swingarms {
    border-color: rgba(220, 53, 69, .5);
    background-color: rgba(33, 37, 41, .92);
    color: #ffe3e6;
  }

  .print-setting-field-swingarms.product-spec-state-no .item-print-tr-swingarms:focus {
    border-color: #ff7b88;
    box-shadow: 0 0 0 .2rem rgba(220, 53, 69, .16);
  }

  .print-setting-field-grip.product-spec-state-attention,
  .print-setting-field-swingarms.product-spec-state-attention,
  .print-setting-field-seat-attention.product-spec-state-attention {
    border-color: #ff233d;
    background: linear-gradient(180deg, rgba(255, 35, 61, .88) 0%, rgba(190, 15, 34, .78) 100%);
    box-shadow:
      inset 0 0 0 1px rgba(255, 255, 255, .18),
      0 0 14px rgba(220, 53, 69, .55);
  }

  .print-setting-field-grip.product-spec-state-attention .product-spec-label-title,
  .print-setting-field-swingarms.product-spec-state-attention .product-spec-label-title,
  .print-setting-field-seat-attention.product-spec-state-attention .product-spec-label-title {
    color: #fff;
  }

  .print-setting-field-grip.product-spec-state-attention .item-print-grip,
  .print-setting-field-swingarms.product-spec-state-attention .item-print-tr-swingarms,
  .print-setting-field-seat-attention.product-spec-state-attention .item-print-seat-attention {
    border-color: rgba(255, 255, 255, .65);
    background-color: rgba(83, 8, 18, .96);
    color: #fff;
  }

  .print-setting-field-grip.product-spec-state-attention .item-print-grip:focus,
  .print-setting-field-swingarms.product-spec-state-attention .item-print-tr-swingarms:focus,
  .print-setting-field-seat-attention.product-spec-state-attention .item-print-seat-attention:focus {
    border-color: #fff;
    box-shadow: 0 0 0 .2rem rgba(255, 35, 61, .28);
  }

  .seat-op-code {
    line-height: 1;
  }

  /* ── Graphics item — dvojriadkový layout ────────────────────── */
  .g-item-options-row>td {
    background: rgba(23, 162, 184, 0.04) !important;
    border-top: none !important;
    padding: 5px 8px 7px !important;
  }

  .g-options-bar {
    display: flex;
    flex-wrap: nowrap;
    align-items: stretch;
    gap: 6px;
    width: 100%;
  }

  /* Každý formulárový riadok sa vždy roztiahne na celú šírku:
     1 prvok = 100 %, viac prvkov = rovnomerne rozdelená šírka. */
  .g-options-bar .print-setting-field,
  .g-options-bar .product-spec-label {
    flex: 1 1 0 !important;
    min-width: 0 !important;
    margin: 0 !important;
  }

  .g-options-bar .position-relative {
    width: 100%;
  }

  /* Note field — flex filler */
  .g-opt-note-field {
    flex: 1 1 auto !important;
    min-width: 130px !important;
  }

  .g-opt-note-textarea {
    resize: vertical !important;
    flex: 0 0 auto !important;
    align-self: stretch;
    min-height: 31px;
    height: auto;
    overflow: auto;
  }

  .g-opt-text-display,
  .g-opt-note-display {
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

  /* Note wrapper — rovnaká výška ako susedné labely (stretch) */
  .g-options-bar .g-opt-note-field {
    height: auto !important;
    align-self: stretch;
    display: flex;
    flex-direction: column;
    padding-top: 3px;
    padding-bottom: 3px;
  }

  /* product-spec-label vo vnútri g-options-bar — flex column, height: 100% */
  .g-options-bar .product-spec-label {
    display: flex;
    flex-direction: column;
    height: 100%;
    justify-content: flex-start;
  }

  .g-options-bar .product-spec-label select,
  .g-options-bar .product-spec-label input {
    flex: 1;
  }

  /* Category Info cell */
  .order-detail-table .g-cat-td {
    min-width: 120px;
    width: 180px;
    max-width: 220px;
    white-space: normal;
  }

  .g-cat-info {
    max-width: 220px;
    margin: 0 auto;
    font-size: 11px;
    line-height: 1.45;
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .g-cat-info .g-cat-main {
    color: #d4dde6;
    display: block;
  }

  .g-cat-info .g-cat-code a {
    font-size: 11px;
    font-weight: 700;
    color: #17a2b8;
    text-decoration: none;
    border-bottom: 1px dashed rgba(23, 162, 184, .4);
  }

  .g-cat-info .g-cat-code a:hover {
    color: #5bcfdf;
    border-bottom-color: #5bcfdf;
  }

  /* Number color preview dot */
  .g-numcolor-dot {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    border: 1px solid rgba(255, 255, 255, .25);
    margin-right: 3px;
    vertical-align: middle;
  }

  /* ── Printing Settings block in modal ───────────────────────── */
  .printing-settings-block {
    background: rgba(63, 158, 255, .08);
    border: 1px solid rgba(63, 158, 255, .25);
    border-radius: 8px;
    padding: 12px 16px;
    margin-bottom: 12px;
  }

  .printing-settings-block .ps-label {
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .5px;
    opacity: .7;
    margin-bottom: 2px;
  }

  .printing-settings-block .ps-value {
    font-size: 14px;
    font-weight: 600;
  }

  .seat-op-inactive {
    opacity: 0.38;
  }

  .seat-op-inactive select {
    pointer-events: none;
  }

  /* ── FINAL OVERRIDE: jednotné farbenie dvojriadkovej položky + iba jeden ľavý accent ── */
  .order-detail-table {
    border-collapse: separate !important;
    border-spacing: 0 !important;
  }

  .order-detail-table tbody tr.item-info-row>td,
  .order-detail-table tbody tr.g-item-options-row>td {
    box-shadow: none !important;
    border-top: 1px solid rgba(255, 255, 255, .18) !important;
    border-bottom: 1px solid rgba(255, 255, 255, .18) !important;
    border-left: 1px solid rgba(255, 255, 255, .18) !important;
    border-right: 0 !important;
    background: var(--item-bg, rgba(255, 255, 255, .035)) !important;
    background-clip: padding-box !important;
  }

  .order-detail-table tbody tr.item-info-row>td:last-child,
  .order-detail-table tbody tr.g-item-options-row>td:last-child,
  .order-detail-table tbody tr.g-item-options-row>td[colspan] {
    border-right: 1px solid rgba(255, 255, 255, .18) !important;
  }

  /* Jediný department pásik: iba úplne prvá bunka prvého riadku položky */
  .order-detail-table tbody tr.item-info-row>td:first-child {
    border-left: 10px solid var(--item-accent, #8a8f98) !important;
  }

  /* Druhý/dropdown riadok už nemá farebný pásik, iba sivé orámovanie */
  .order-detail-table tbody tr.g-item-options-row>td:first-child,
  .order-detail-table tbody tr.g-item-options-row>td[colspan] {
    border-left: 10px solid var(--item-accent, #555) !important;
  }

  /* Jemný predel medzi horným a spodným riadkom toho istého itemu */
  .order-detail-table tbody tr.g-item-options-row>td {
    border-top: 1px solid rgba(255, 255, 255, .26) !important;
  }

  /* Rovnaká farba horného aj spodného riadku podľa typu/depu */
  tr.item-type-G {
    --item-accent: #28a745;
    --item-bg: rgba(40, 167, 69, .16);
  }

  tr.item-type-P {
    --item-accent: #17a2b8;
    --item-bg: rgba(23, 162, 184, .14);
  }

  tr.item-type-S {
    --item-accent: #ebd618;
    --item-bg: rgba(235, 214, 24, .12);
  }

  tr.item-type-F {
    --item-accent: #fd7e14;
    --item-bg: rgba(253, 126, 20, .13);
  }

  tr.item-type-T,
  tr.item-type-M {
    --item-accent: #ffc107;
    --item-bg: rgba(255, 193, 7, .13);
  }

  /* Ak je qty warning, nech je vidieť silná žltá navyše nad department pozadím, ale nech nezabije ľavý department pásik */
  .order-detail-table tbody tr.qty-warning-row>td {
    background: linear-gradient(rgba(255, 193, 7, .28), rgba(255, 193, 7, .28)), var(--item-bg, rgba(255, 193, 7, .16)) !important;
    box-shadow: inset 4px 0 0 rgba(255, 193, 7, .9) !important;
  }

  .order-detail-table tbody tr.qty-warning-row>td:first-child {
    border-left: 6px solid var(--item-accent, #ffc107) !important;
  }

  .order-detail-table tbody tr.item-spacer-row>td {
    border: none !important;
    background: transparent !important;
    box-shadow: none !important;
  }



  /* ── Order photos block ───────────────────────────────────── */
  .order-photos-card {
    border: 1px dashed rgba(23, 162, 184, .45);
    border-radius: 10px;
    background: rgba(23, 162, 184, .06);
    padding: 10px;
  }

  .order-photo-dropzone {
    border: 2px dashed rgba(255, 255, 255, .25);
    border-radius: 10px;
    min-height: 82px;
    display: flex;
    align-items: center;
    justify-content: center;
    text-align: center;
    cursor: pointer;
    background: rgba(0, 0, 0, .16);
    transition: border-color .15s ease, background .15s ease;
  }

  .order-photo-dropzone.is-dragover {
    border-color: #17a2b8;
    background: rgba(23, 162, 184, .18);
  }

  .order-photo-thumb-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  .order-photo-thumb-wrap {
    position: relative;
    width: 72px;
    height: 72px;
    border-radius: 8px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, .18);
    background: rgba(0, 0, 0, .25);
  }

  .order-photo-thumb {
    width: 100%;
    height: 100%;
    object-fit: cover;
    cursor: zoom-in;
  }

  .btn-delete-order-photo {
    position: absolute;
    top: 3px;
    right: 3px;
    width: 20px;
    height: 20px;
    padding: 0;
    line-height: 18px;
    border-radius: 50%;
    font-size: 13px;
    font-weight: 700;
  }

  .order-photo-upload-progress {
    display: none;
    height: 4px;
    border-radius: 999px;
    background: rgba(255, 255, 255, .12);
    overflow: hidden;
  }

  .order-photo-upload-progress>span {
    display: block;
    height: 100%;
    width: 0;
    background: #17a2b8;
  }

  .order-photo-lightbox {
    position: fixed;
    inset: 0;
    z-index: 20000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(0, 0, 0, 0);
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
    transition:
      opacity .22s ease,
      background-color .22s ease,
      visibility 0s linear .22s;
  }

  .order-photo-lightbox.is-open {
    opacity: 1;
    visibility: visible;
    pointer-events: auto;
    background: rgba(0, 0, 0, .84);
    transition:
      opacity .22s ease,
      background-color .22s ease,
      visibility 0s;
  }

  .order-photo-lightbox img {
    max-width: 96vw;
    max-height: 92vh;
    border-radius: 10px;
    box-shadow: 0 16px 50px rgba(0, 0, 0, .65);
    opacity: 0;
    transform: scale(.86) translateY(14px);
    transition:
      transform .26s cubic-bezier(.2, .8, .2, 1),
      opacity .18s ease;
    will-change: transform, opacity;
  }

  .order-photo-lightbox.is-open img {
    opacity: 1;
    transform: scale(1) translateY(0);
  }

  .order-photo-lightbox-close {
    position: fixed;
    top: 14px;
    right: 18px;
    z-index: 20001;
    opacity: 0;
    transform: scale(.9);
    transition: opacity .18s ease .08s, transform .18s ease .08s;
  }

  .order-photo-lightbox-nav {
    position: fixed;
    top: 50%;
    transform: translateY(-50%);
    z-index: 20001;
    width: 46px;
    height: 64px;
    border-radius: 12px;
    border: 1px solid rgba(255, 255, 255, .25);
    background: rgba(0, 0, 0, .35);
    color: #fff;
    font-size: 34px;
    line-height: 58px;
    text-align: center;
    cursor: pointer;
    opacity: .75;
  }

  .order-photo-lightbox-nav:hover {
    opacity: 1;
    background: rgba(23, 162, 184, .45);
  }

  .order-photo-lightbox-prev {
    left: 22px;
  }

  .order-photo-lightbox-next {
    right: 22px;
  }

  .order-photo-lightbox-counter {
    position: fixed;
    bottom: 18px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 20001;
    color: #d7dee7;
    background: rgba(0, 0, 0, .45);
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 12px;
  }

  .order-photo-lightbox.is-open .order-photo-lightbox-close {
    opacity: 1;
    transform: scale(1);
  }

  .order-header-main-row {
    align-items: stretch;
  }

  .order-header-left-stack {
    min-width: 0;
  }

  .order-header-split-line {
    border-top-color: rgba(255, 255, 255, .10);
  }

  .order-header-extra-row {
    min-height: 0;
  }

  .order-header-summary {
    min-width: 0;
  }

  .order-summary-meta {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 10px;
  }

  .order-summary-meta-item,
  .order-summary-card,
  .order-header-operations-card {
    border: 1px solid rgba(255, 255, 255, .10);
    border-radius: 10px;
    background: rgba(255, 255, 255, .035);
  }

  .order-summary-meta-item {
    padding: 8px 10px;
    min-width: 0;
  }

  .order-summary-label {
    display: block;
    margin-bottom: 3px;
    color: rgba(255, 255, 255, .52);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
  }

  .order-summary-value {
    color: #f2f5f8;
    overflow-wrap: anywhere;
  }

  .order-summary-address-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }

  .order-summary-card {
    position: relative;
    min-width: 0;
    padding: 12px;
    overflow: hidden;
  }

  .order-summary-card::before {
    content: "";
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: 3px;
    background: rgba(23, 162, 184, .75);
  }

  .order-summary-card-title {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 9px;
    padding-left: 3px;
    color: #f8f9fa;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .025em;
  }

  .order-summary-card-title .btn-copy-inline {
    flex: 0 0 auto;
    color: #8fd7e6 !important;
    border: 1px solid rgba(23, 162, 184, .38);
    border-radius: 6px;
    background: rgba(23, 162, 184, .08);
    padding: 2px 7px;
  }

  .order-summary-primary {
    margin-bottom: 4px;
    color: #fff;
    font-weight: 700;
  }

  .order-summary-line {
    min-height: 18px;
    color: rgba(255, 255, 255, .70);
    overflow-wrap: anywhere;
  }

  .order-summary-line .btn-copy-inline {
    padding: 0 3px;
    color: rgba(255, 255, 255, .62) !important;
  }

  .order-header-copy-actions {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    margin-left: 4px;
  }

  .order-header-copy-btn {
    width: 22px;
    height: 20px;
    padding: 0 !important;
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    line-height: 1;
    border: 1px solid rgba(23, 162, 184, .55) !important;
    border-radius: 4px;
    background: rgba(23, 162, 184, .08) !important;
    color: #8fd7e6 !important;
  }

  .order-summary-country {
    display: flex;
    align-items: center;
    gap: 4px;
    margin-top: 5px;
    color: rgba(255, 255, 255, .82);
  }

  .order-header-edit .custom-country-state-row {
    display: flex;
    flex-wrap: nowrap;
    gap: 6px;
    width: 100%;
    margin-left: 0;
    margin-right: 0;
  }

  .order-header-edit .custom-country-state-row .custom-country-col,
  .order-header-edit .custom-country-state-row .custom-state-col {
    min-width: 0;
    padding-left: 0;
    padding-right: 0;
  }

  .order-header-edit .custom-country-state-row .custom-country-col {
    flex: 1 1 100%;
    max-width: 100%;
  }

  .order-header-edit .custom-country-state-row.has-state .custom-country-col {
    flex: 0 0 calc(58.333333% - 3px);
    max-width: calc(58.333333% - 3px);
  }

  .order-header-edit .custom-country-state-row.has-state .custom-state-col {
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

  .customs-identifier-alert {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
    padding: 11px 13px;
    border: 1px solid rgba(255, 79, 79, .82);
    border-left: 6px solid #ff3b3b;
    border-radius: 8px;
    background: linear-gradient(90deg, rgba(220, 53, 69, .25), rgba(255, 193, 7, .10));
    color: #fff;
    font-weight: 700;
  }

  .customs-identifier-field {
    margin-top: 7px;
    padding: 8px;
    border: 1px solid rgba(255, 193, 7, .62);
    border-radius: 7px;
    background: rgba(255, 193, 7, .09);
  }

  .customs-identifier-field.is-missing {
    border-color: rgba(255, 79, 79, .92);
    background: rgba(220, 53, 69, .15);
    box-shadow: 0 0 0 2px rgba(220, 53, 69, .08);
  }

  .customs-identifier-field label {
    margin-bottom: 4px;
    color: #ffe8a1;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: .035em;
    text-transform: uppercase;
  }

  .order-header-edit .card {
    border-radius: 10px;
    overflow: hidden;
  }

  .order-header-operations {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-top: 10px;
  }

          .order-header-operations-card {
            padding: 10px 12px;
  }

  .order-header-operations-title {
    margin-bottom: 8px;
    color: rgba(255, 255, 255, .62);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
  }

  .order-header-copy-row {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  .order-header-copy-value {
    min-width: 0;
    overflow-wrap: anywhere;
  }

  .tracking-copy-row {
    display: grid;
    grid-template-columns: minmax(108px, max-content) minmax(88px, 1fr) max-content max-content max-content;
    align-items: center;
    gap: 6px;
    white-space: nowrap;
  }

  .tracking-copy-main {
    display: inline-flex;
    align-items: center;
    min-width: 0;
    gap: 4px;
  }

  .tracking-copy-main .order-header-copy-value {
    white-space: nowrap;
    overflow-wrap: normal;
  }

  .tracking-number-link {
    color: #8fd3ff;
    text-decoration: none;
  }

  .tracking-number-link:hover {
    color: #bde6ff;
    text-decoration: underline;
  }

  .tracking-carrier-label {
    min-width: 0;
    overflow: hidden;
    color: rgba(255, 255, 255, .58);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .tracking-date-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    max-width: 130px;
    overflow: hidden;
    text-overflow: ellipsis;
    font-size: 10.5px;
    line-height: 1.1;
    white-space: nowrap;
  }

  .tracking-copy-row .btn-delete-tracking {
    justify-self: end;
  }

  .order-header-copy-empty {
    color: rgba(255, 255, 255, .48);
    font-size: 12px;
  }

  .custom-orders-panel {
    border: 1px solid #495057;
    border-radius: 8px;
    background: #20252b;
  }

  .custom-orders-panel .panel-body {
    padding: 14px;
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

  .order-production-notes-panel {
    margin: 14px 0 16px;
  }

  .order-production-payments-panel {
    margin: 14px 0 16px;
    border-color: rgba(23, 162, 184, .35);
  }

  .order-production-payments-panel .panel-body {
    background: linear-gradient(180deg, rgba(23, 162, 184, .045), rgba(0, 0, 0, .04));
  }

  .order-production-payments-list {
    display: grid;
    gap: 10px;
  }

  .order-production-payment-card {
    display: grid;
    gap: 10px;
    border: 1px solid rgba(255, 255, 255, .10);
    border-left: 4px solid rgba(40, 167, 69, .78);
    border-radius: 7px;
    background: rgba(255, 255, 255, .035);
    padding: 11px 12px;
  }

  .order-production-payment-card.is-refund {
    border-left-color: rgba(255, 193, 7, .82);
  }

  .order-production-payment-card.is-advance-invoice {
    border-left-color: rgba(23, 162, 184, .82);
  }

  .order-production-payment-main {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
  }

  .order-production-payment-kind {
    display: grid;
    gap: 2px;
    min-width: 0;
  }

  .order-production-payment-kind-title {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: #f8f9fa;
    font-size: 13px;
    font-weight: 700;
  }

  .order-production-payment-kind small {
    color: #9faab5;
    font-size: 11px;
  }

  .order-production-payment-amount {
    flex: 0 0 auto;
    min-width: 118px;
    border: 1px solid rgba(40, 167, 69, .34);
    border-radius: 7px;
    background: rgba(40, 167, 69, .10);
    padding: 5px 9px;
    text-align: right;
    font-size: 15px;
    font-weight: 800;
    line-height: 1.15;
  }

  .order-production-payment-card.is-refund .order-production-payment-amount {
    border-color: rgba(255, 193, 7, .36);
    background: rgba(255, 193, 7, .10);
  }

  .order-production-payment-card.is-advance-invoice .order-production-payment-amount {
    border-color: rgba(23, 162, 184, .36);
    background: rgba(23, 162, 184, .10);
  }

  .order-invoice-request-alert {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid rgba(255, 193, 7, .36);
    border-radius: 6px;
    background: rgba(255, 193, 7, .10);
    color: #ffe8a1;
    padding: 5px 8px;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.25;
  }

  .order-invoice-request-control {
    display: grid;
    gap: 4px;
    max-width: 260px;
  }

  .order-invoice-request-control label {
    margin: 0;
    color: #8f9ca8;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .05em;
    text-transform: uppercase;
  }

  .order-invoice-request-control small {
    color: #9aa6b2;
    line-height: 1.25;
  }

  .order-production-payment-amount span {
    display: block;
    margin-top: 2px;
    color: #aeb8c2;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .04em;
  }

  .order-production-payment-meta-grid {
    display: grid;
    grid-template-columns: minmax(260px, 1.5fr) minmax(150px, .8fr);
    gap: 8px;
  }

  .order-production-payment-meta-grid.has-note {
    grid-template-columns: minmax(260px, 1.35fr) minmax(150px, .7fr) minmax(180px, 1fr);
  }

  .order-production-payment-meta {
    min-width: 0;
    border: 1px solid rgba(255, 255, 255, .08);
    border-radius: 6px;
    background: rgba(0, 0, 0, .14);
    padding: 7px 9px;
  }

  .order-production-payment-meta-label {
    display: block;
    margin-bottom: 3px;
    color: #8f9ca8;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
  }

  .order-production-payment-meta-value {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
    min-width: 0;
    color: #eef3f8;
    font-size: 12px;
    line-height: 1.35;
    overflow-wrap: anywhere;
  }

  .order-production-payment-meta-value>span {
    min-width: 0;
    overflow-wrap: anywhere;
  }

  .order-production-payment-meta-value.is-empty {
    color: #75818d;
  }

  .order-production-payment-id {
    min-width: 0;
  }

  .order-production-payment-id code {
    display: inline-block;
    max-width: 100%;
    border-radius: 4px;
    background: rgba(23, 162, 184, .12);
    color: #d6f3ff;
    font-size: 11px;
    line-height: 1.35;
    padding: 2px 5px;
    overflow-wrap: anywhere;
  }

  .order-production-payment-copy {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    padding: 0;
  }

  @media (max-width: 900px) {
    .order-production-payment-main,
    .order-production-payment-meta-grid,
    .order-production-payment-meta-grid.has-note {
      grid-template-columns: 1fr;
    }

    .order-production-payment-main {
      display: grid;
    }

    .order-production-payment-amount {
      width: 100%;
      text-align: left;
    }
  }

  .order-production-notes-panel .production-note-box {
    border: 0;
    background: transparent;
  }

  .order-production-notes-panel .production-note-thread {
    display: grid;
    gap: 10px;
    max-height: 320px;
    overflow-y: auto;
    padding-right: 2px;
  }

  .order-production-notes-section-title {
    margin: 0 0 10px;
    color: #aeb8c2;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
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

  .custom-note-compose {
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid rgba(255, 255, 255, .10);
  }

  .custom-note-compose-actions {
    display: flex;
    justify-content: flex-end;
    gap: 7px;
    margin-top: 7px;
  }

  @media (max-width: 900px) {
    .custom-note-entry {
      width: 100%;
    }

    .custom-note-replies {
      margin-left: 24px;
    }
  }

  .order-photos-span-col {
    min-height: 0;
  }

  .order-photos-panel,
  .order-photos-card {
    min-height: 0;
  }

  .order-photos-panel {
    display: flex;
    flex-direction: column;
  }

  .order-detail-secondary-row>[class*="col-"] {
    display: flex;
    flex-direction: column;
  }

  .order-detail-secondary-row .production-note-box,
  .order-detail-secondary-row .order-followup-panel,
  .order-detail-secondary-row .order-followup-panel>.card,
  .order-detail-secondary-row .order-photos-panel,
  .order-detail-secondary-row .order-photos-card {
    flex: 1 1 auto;
  }

  .order-detail-secondary-row .order-followup-panel {
    display: flex;
    flex-direction: column;
  }

  .order-detail-secondary-row .production-note-box,
  .order-detail-secondary-row .order-followup-panel,
  .order-detail-secondary-row .order-photos-panel {
    width: 100%;
    height: 100%;
  }

  .order-detail-secondary-row .production-note-box,
  .order-detail-secondary-row .order-followup-panel>.card {
    margin-bottom: 0;
  }

  .order-photos-card {
    display: flex;
    flex-direction: column;
  }

  .order-photos-card-admin {
    flex: 1 1 auto;
    height: 100%;
  }

  .order-photos-card-user {
    min-height: 120px;
  }

  .order-photo-thumb-grid {
    align-content: flex-start;
    padding-right: 2px;
  }

  .order-value-breakdown-card {
    width: 100%;
    border: 1px solid rgba(23, 162, 184, .45);
    border-radius: 10px;
    background: rgba(23, 162, 184, .06);
    padding: 14px;
  }

  .order-value-breakdown-row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 4px 0;
  }

  .order-value-breakdown-total {
    margin-bottom: 6px;
    padding-bottom: 9px;
    border-bottom: 1px solid rgba(255, 255, 255, .14);
    font-weight: 700;
  }

  .order-value-breakdown-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 10px;
    font-weight: 700;
  }

  .order-financial-total-editor {
    margin-bottom: 10px;
    padding-bottom: 10px;
    border-bottom: 1px solid rgba(255, 255, 255, .14);
  }

  .order-financial-total-editor label {
    display: block;
    margin-bottom: 4px;
    font-size: .78rem;
    text-transform: uppercase;
    color: #9ecfe0;
  }

  .order-financial-total-input {
    text-align: right;
    font-weight: 700;
  }

  .order-financial-meta,
  .order-financial-adjustment-meta {
    font-size: .78rem;
    color: #b8c3ca;
  }

  .order-financial-discounts {
    margin-top: 14px;
    padding-top: 8px;
    border-top: 1px solid rgba(255, 255, 255, .14);
    overflow-wrap: anywhere;
  }

  .order-financial-discount + .order-financial-discount {
    margin-top: 8px;
  }

  .order-financial-adjustment-list {
    margin: 8px 0 10px;
    padding: 8px 0;
    border-top: 1px solid rgba(255, 255, 255, .1);
    border-bottom: 1px solid rgba(255, 255, 255, .1);
  }

  .order-financial-adjustment-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;
    padding: 3px 0;
  }

  .order-financial-adjustment-main {
    min-width: 0;
  }

  .order-financial-adjustment-purpose {
    font-weight: 600;
  }

  .order-financial-adjustment-amount {
    white-space: nowrap;
    font-weight: 700;
  }

  @media (max-width: 991.98px) {
    .order-summary-meta,
    .order-summary-address-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .order-detail-secondary-row>[class*="col-"]:not(:last-child) {
      margin-bottom: 1rem;
    }

    .order-photos-card-admin {
      min-height: 220px;
    }

    .order-photos-card-user {
      min-height: 120px;
    }
  }

  @media (max-width: 575.98px) {
    .order-summary-meta,
    .order-summary-address-grid,
    .order-header-operations {
      grid-template-columns: 1fr;
    }

  }

  /* Tracking number / carrier / add-button row: flexible inputs, button always one line */
  .tracking-add-row {
    display: flex;
    flex-wrap: wrap;
    align-items: stretch;
    gap: 6px;
  }

  .tracking-add-row .tracking-number,
  .tracking-add-row .tracking-carrier {
    flex: 1 1 80px;
    min-width: 60px;
    width: auto;
  }

  .tracking-add-row .tracking-carrier {
    flex: 0.7 1 60px;
  }

  .tracking-add-row .btn-add-tracking {
    flex: 0 0 auto;
    white-space: nowrap;
  }

  /* ── Seat Cover + Patch — spoločný ružový pásik (rovnaký mechanizmus ako
     department farebný pásik vyššie, len prepísaná farba). Selektor je
     zámerne plne kvalifikovaný, aby mal istú prioritu nad "FINAL OVERRIDE"
     blokom vyššie bez ohľadu na poradie. */
  .order-detail-table tbody tr.seat-patch-group-row {
    --item-accent: #e83e8c;
  }

  .order-detail-table tbody tr.item-repeat-header-row.seat-patch-group-row th:first-child {
    border-left: 10px solid #e83e8c !important;
  }
</style>
<div class="p-3">
  <div class="card card-dark order-detail-card mb-0"
    data-order-header-expanded="<?= $orderHeaderExpanded ?>"
    style="--order-detail-accent: <?php echo h($detailAccentColor); ?>; border-radius:14px; overflow:hidden;">
    <div class="order-detail-header">
      <button type="button" class="order-detail-header-trigger"
        id="order-header-toggle-<?= $orderId ?>"
        aria-controls="order-header-actions-<?= $orderId ?> order-header-panel-<?= $orderId ?><?= $ordersCanManage ? ' order-header-edit-' . $orderId : '' ?>"
        aria-expanded="<?= $orderHeaderExpanded ?>" aria-label="Order header"></button>
      <div class="order-detail-header-bar d-flex align-items-center flex-wrap">
        <div class="order-detail-header-title">
          <button type="button" class="btn btn-sm btn-copy-inline order-header-number"
            data-copy="<?= h($orderHeaderCopyNumber) ?>" title="Copy order number"
            aria-label="Copy order number <?= h($orderHeaderCopyNumber) ?>">
            #<?= h($orderHeaderCopyNumber) ?> <i class="far fa-copy ml-1" aria-hidden="true"></i>
          </button>
          <?php if ($ordersCanManage): ?>
            <button type="button" class="btn btn-sm btn-light btn-edit-order-header"
              id="order-header-edit-<?= $orderId ?>" data-order-id="<?= $orderId ?>" data-mode="edit">
              ✏️ Edit header
            </button>
          <?php endif; ?>
        </div>
        <button type="button" class="btn btn-sm btn-outline-info ml-auto order-header-gallery"<?= $orderPhotoCount === 0 ? ' hidden' : '' ?>>
          <i class="far fa-images mr-1" aria-hidden="true"></i> Photos <span class="order-header-photo-count"><?= $orderPhotoCount ?></span>
        </button>
        <div class="d-flex align-items-center justify-content-end flex-wrap ml-auto order-detail-header-actions" id="order-header-actions-<?= $orderId ?>">
          <?php
          $priorityOptions = [
            0 => 'Normal',
            10 => 'Deadline',
            20 => 'Priority',
          ];
          $currentPriority = (int) ($order['priority'] ?? 0);
          if (!isset($priorityOptions[$currentPriority])) {
            $currentPriority = 0;
          }

          $statusLabels = ordersGetOrderStatusLabels($conn, true);
          $statusOptions = array_keys($statusLabels);

          $currentStatus = strtoupper(trim((string) ($order['status'] ?? 'NEW')));
          if ($currentStatus === '') {
            $currentStatus = 'NEW';
          }
          // Ak je objednávka v stave ktorý nie je v zozname, pridaj ho
          if (!in_array($currentStatus, $statusOptions, true)) {
            $statusOptions[] = $currentStatus;
          }
          $isPendingStatus = $currentStatus === 'PENDING';
          $hasStatusOverride = (int) ($order['status_override'] ?? 0) === 1;
          $isFinalStatus = in_array($currentStatus, ['SHIPPED', 'CANCELLED', 'DELIVERED'], true);

          ?>



          <div class="order-detail-header-selects">
            <select class="form-control form-control-sm order-status-select"
              data-order-id="<?php echo (int) $orderId; ?>" data-original-status="<?php echo h($currentStatus); ?>">

              <?php foreach ($statusOptions as $st): ?>
                <?php $pendingOptionDisabled = $isPendingStatus && !in_array($st, ['PENDING', 'CANCELLED'], true); ?>
                <option value="<?php echo h($st); ?>"
                  <?php echo ($currentStatus === $st ? 'selected' : ''); ?>
                  <?php echo ($pendingOptionDisabled ? 'disabled' : ''); ?>>
                  <?php echo h($statusLabels[$st] ?? str_replace('_', ' ', $st)); ?>
                </option>
              <?php endforeach; ?>

            </select>

            <?php
            $detailPendingContactsReady = pendingContactsSchemaReady($conn);
            $detailHasPendingContacts = false;
            if ($detailPendingContactsReady && !$isPendingStatus) {
              $contactCheck = $conn->prepare('SELECT id FROM order_pending_contacts WHERE order_id = ? LIMIT 1');
              $contactCheck->bind_param('i', $orderId);
              $contactCheck->execute();
              $detailHasPendingContacts = (bool) $contactCheck->get_result()->fetch_assoc();
              $contactCheck->close();
            }
            ?>
            <?php if ($detailPendingContactsReady && ($isPendingStatus || $detailHasPendingContacts)): ?>
              <button type="button" class="btn btn-sm btn-outline-info js-pending-contact"
                data-order-id="<?php echo (int) $orderId; ?>">
                <i class="fas fa-comments mr-1"></i><?php echo $isPendingStatus && $ordersCanWork ? 'Record contact' : 'Contact history'; ?>
              </button>
            <?php endif; ?>

            <?php if ($isPendingStatus && $ordersCanManageFinancials): ?>
              <button type="button" class="btn btn-sm btn-success btn-confirm-order-payment"
                data-order-id="<?php echo (int) $orderId; ?>"
                data-expected-amount="<?php echo h(number_format($orderValueBreakdown['total'], 2, '.', '')); ?>"
                data-currency="<?php echo h((string) ($order['currency'] ?? '')); ?>">
                <i class="fas fa-money-check-alt mr-1"></i>Payment confirmed
              </button>
            <?php endif; ?>

            <?php if ($hasStatusOverride): ?>
              <span class="badge badge-warning status-override-indicator"
                title="Item status changes are still saved, but they cannot change the overall order status until automatic workflow is resumed.">
                <i class="fas fa-lock mr-1"></i>Manual status – workflow paused
              </span>
              <?php if (!$isFinalStatus && !$isPendingStatus && $ordersCanManageFinancials): ?>
                <button type="button" class="btn btn-sm btn-outline-warning btn-resume-order-workflow"
                  data-order-id="<?php echo (int) $orderId; ?>">
                  <i class="fas fa-unlock-alt mr-1"></i>Resume automatic workflow
                </button>
              <?php endif; ?>
            <?php endif; ?>
            <?php
            $manualTypes = strtoupper((string) ($order['manual_types_override'] ?? ''));
            $hasManualTypes = $manualTypes !== '';
            $typeOptions = [
              '' => 'AUTO',
              'G' => 'G',
              'P' => 'P',
              'S' => 'S',
              'F' => 'F',
              'GP' => 'GP',
              'GS' => 'GS',
              'GF' => 'GF',
              'PS' => 'PS',
              'PF' => 'PF',
              'SF' => 'SF',
              'GPS' => 'GPS',
              'GPF' => 'GFP',
              'GSF' => 'GSF',
              'PSF' => 'PSF',
              'GPSF' => 'GFPS',
            ];
            ?>

            <?php if ($ordersCanAdminister): ?>
              <select class="form-control form-control-sm order-types-select"
                data-order-id="<?php echo (int) $orderId; ?>">
                <?php foreach ($typeOptions as $val => $label): ?>
                  <option value="<?php echo h($val); ?>" <?php echo ($manualTypes === $val ? 'selected' : ''); ?>>
                    <?php echo h($label); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            <?php endif; ?>
          </div>

        </div>
      </div>
    </div>



    <div class="card-body pb-0 order-detail-header-panel" id="order-header-panel-<?= $orderId ?>">

      <div class="row order-header-main-row align-items-stretch">
        <div class="col-lg-8 order-header-left-stack d-flex flex-column">

          <div class="order-header-summary order-summary-meta">
            <?php
            $customerDisplayName = $order['customer_name'] ?: $order['customer_email'] ?: '-';
            $orderCustomerNameCopy = trim($orderHeaderCopyNumber . ($customerDisplayName !== '' && $customerDisplayName !== '-' ? ' ' . $customerDisplayName : ''));
            ?>
            <div class="order-summary-meta-item">
              <span class="order-summary-label">Shipping</span>
              <div class="order-summary-value"><?php echo h($order['shipping_method'] ?? '-'); ?></div>
            </div>

            <div class="order-summary-meta-item">
              <span class="order-summary-label">Order timeline</span>
              <div class="order-summary-line small">
                <i class="fas fa-calendar-alt mr-1 text-muted"></i><b>Order:</b> <?php echo h($order['order_date'] ?? '-'); ?>
              </div>
              <div class="order-summary-line small">
                <i class="fas fa-upload mr-1 text-muted"></i><b>Import:</b> <?php echo h($order['imported_at'] ?? '-'); ?>
              </div>
              <div class="order-summary-line small">
                <i class="fas fa-check-circle mr-1 <?php echo !empty($order['delivered_at']) ? 'text-success' : 'text-muted'; ?>"></i><b>Delivered:</b> <?php echo h($order['delivered_at'] ?? '-'); ?>
              </div>
              <?php if (!empty($order['production_started_at'])): ?>
                <div class="order-summary-line small">
                  <i class="fas fa-cogs mr-1 text-muted"></i><b>Production:</b> <?php echo h($order['production_started_at']); ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="order-summary-meta-item">
              <span class="order-summary-label">Customer</span>
              <div class="order-summary-value font-weight-bold">
                <?php echo h($customerDisplayName); ?>
                <span class="order-header-copy-actions">
                  <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline order-header-copy-btn" data-copy="<?php echo h($customerDisplayName); ?>" title="Copy customer name" aria-label="Copy customer name">
                    <i class="fas fa-copy" aria-hidden="true"></i>
                  </button>
                  <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline order-header-copy-btn" data-copy="<?php echo h($orderCustomerNameCopy); ?>" title="Copy order number and customer name" aria-label="Copy order number and customer name">
                    <i class="fas fa-copy" aria-hidden="true"></i>
                  </button>
                </span>
              </div>
              <?php if ($deliveryEmail !== ''): ?>
                <div class="order-summary-line mt-1">
                  <i class="fas fa-envelope mr-1"></i><?php echo h($deliveryEmail); ?>
                  <button class="btn btn-xs btn-copy-inline ml-1" data-copy="<?php echo h($deliveryEmail); ?>"
                    title="Copy customer email">📋</button>
                  <?php if ($canComposeCustomerEmail): ?>
                    <button type="button" class="btn btn-xs btn-outline-info ml-1 js-order-customer-email"
                      data-order-id="<?= $orderId ?>" data-csrf-token="<?= h($_SESSION['orders_customer_email_csrf']) ?>"
                      title="Compose customer email" aria-label="Compose customer email">
                      <i class="fas fa-envelope" aria-hidden="true"></i> Email
                    </button>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if ($deliveryContactPhone !== ''): ?>
                <div class="order-summary-line">
                  <i class="fas fa-phone-alt mr-1"></i><?php echo h($deliveryContactPhone); ?>
                  <button class="btn btn-xs btn-copy-inline ml-1" data-copy="<?php echo h($deliveryContactPhone); ?>"
                    title="Copy customer phone">📋</button>
                </div>
              <?php endif; ?>
              <?php if ($linkedCustomOrderId > 0): ?>
                <div class="order-summary-line mt-1">
                  <i class="fas fa-user-tag mr-1"></i><b>Owner:</b>
                  <?php echo h($customOrderOwnerName !== '' ? $customOrderOwnerName : 'Unassigned'); ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="order-summary-meta-item">
              <span class="order-summary-label">Payment</span>
              <div class="order-summary-value"><?php echo h($order['payment_method'] ?? '-'); ?></div>
              <?php if ($customsDdpActive): ?>
                <div class="order-summary-line mt-1 text-info">
                  <i class="fas fa-file-invoice-dollar mr-1"></i><b>Customs / DDP:</b>
                  <?php if ($customsDdpAmount > 0.0): ?>
                    <?php echo number_format($customsDdpAmount, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?>
                  <?php else: ?>
                    DDP enabled
                  <?php endif; ?>
                </div>
                <?php if ($customsDdpNote !== ''): ?>
                  <div class="order-summary-line small text-muted"><?php echo h($customsDdpNote); ?></div>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($postProductionInvoiceRequired): ?>
                <div class="order-invoice-request-alert mt-2">
                  <i class="fas fa-file-invoice-dollar" aria-hidden="true"></i>
                  Faktúru vystaviť na <?php echo h($postProductionInvoiceTargetLabel); ?>
                </div>
              <?php endif; ?>
              <?php if ($canManagePostProductionInvoice): ?>
                <div class="order-invoice-request-control mt-2">
                  <label for="postProductionInvoice-<?php echo (int) $orderId; ?>">Invoice after production</label>
                  <select id="postProductionInvoice-<?php echo (int) $orderId; ?>"
                    class="form-control form-control-sm order-invoice-request-select"
                    data-order-id="<?php echo (int) $orderId; ?>"
                    data-current-target="<?php echo h($postProductionInvoiceRequired ? $postProductionInvoiceTarget : ''); ?>">
                    <option value="" <?php echo !$postProductionInvoiceRequired ? 'selected' : ''; ?>>No invoice request</option>
                    <option value="company" <?php echo $postProductionInvoiceRequired && $postProductionInvoiceTarget === 'company' ? 'selected' : ''; ?>>Invoice to company</option>
                    <option value="person" <?php echo $postProductionInvoiceRequired && $postProductionInvoiceTarget === 'person' ? 'selected' : ''; ?>>Invoice to person</option>
                  </select>
                  <small>Detected: <?php echo h($postProductionInvoiceDetectedLabel); ?></small>
                </div>
              <?php endif; ?>
              <?php if ($followupLabel !== ''): ?>
                <div class="mt-1">
                  <span class="badge badge-info"><?php echo h($followupLabel); ?></span>
                  <?php if ($followupDoNotInvoice): ?>
                    <span class="badge badge-danger">Do not invoice</span>
                  <?php elseif ($followupTypeCode === 'WARRANTY' && $customsDdpEnabled): ?>
                    <span class="badge badge-info">DDP <?php echo number_format($customsDdpAmount, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                  <?php elseif ($followupTypeCode === 'SPLIT' && $followupInvoiceAmount > 0.0): ?>
                    <span class="badge badge-info">Invoice <?php echo number_format($followupInvoiceAmount, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($followupLabel !== ''): ?>
            <div class="order-header-summary small text-muted mb-2">
              Parent:
              <?php echo h($followupParentOrderNumber !== '' ? $followupParentOrderNumber : ('#' . $followupParentOrderId)); ?>
              <?php if ($followupReason !== ''): ?>
                <span class="ml-2">Reason: <?php echo h($followupReason); ?></span>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <?php if ($customsIdentifierMissing): ?>
            <div class="customs-identifier-alert" role="alert">
              <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
              <span>Customs clearance data missing: enter the customer's <?php echo h($customsIdentifierLabel); ?> in Edit order header.</span>
            </div>
          <?php endif; ?>

          <?php if ($ordersCanManage): ?>
            <div class="order-header-edit mt-3" style="display:none;"
              data-state-options="<?php echo h((string) json_encode(ordersAddressStateOptions(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>"
              data-customs-country-labels="<?php echo h((string) json_encode($customsCountryLabels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
              <div class="card bg-dark border-warning">
                <div class="card-header">
                  <b>Edit order header</b>
                </div>

                <div class="card-body">
                  <input type="hidden" class="edit-order-id" value="<?php echo (int) $orderId; ?>">

                  <div class="form-row">
                    <div class="form-group <?php echo $orderOwnerCanEdit ? 'col-md-8' : 'col-md-12'; ?>">
                      <label>Customer name</label>
                      <input class="form-control form-control-sm edit-customer-name"
                        value="<?php echo h($order['customer_name'] ?? ''); ?>">
                    </div>
                    <?php if ($orderOwnerCanEdit): ?>
                      <div class="form-group col-md-4">
                        <label>Owner</label>
                        <select class="form-control form-control-sm edit-owner-employee-id"
                          data-current-owner-employee-id="<?php echo (int) $customOrderOwnerEmployeeId; ?>">
                          <?php if ($customOrderOwnerEmployeeId <= 0): ?>
                            <option value="0" selected disabled>Unassigned</option>
                          <?php endif; ?>
                          <?php foreach ($orderOwnerAssignableEmployees as $employee): ?>
                            <?php
                            $employeeId = (int) ($employee['id'] ?? 0);
                            $employeeName = trim(((string) ($employee['firstname'] ?? '')) . ' ' . ((string) ($employee['lastname'] ?? '')));
                            if ($employeeName === '') {
                              $employeeName = 'Employee #' . $employeeId;
                            }
                            $employeeLabel = $employeeName . ((string) ($employee['active'] ?? '') === 'Active' ? '' : ' (inactive)');
                            ?>
                            <option value="<?php echo $employeeId; ?>" <?php echo $customOrderOwnerEmployeeId === $employeeId ? 'selected' : ''; ?>>
                              <?php echo h($employeeLabel); ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                    <?php endif; ?>
                  </div>

                  <div class="form-row">
                    <div class="form-group col-md-6">
                      <label>Payment</label>
                      <input class="form-control form-control-sm edit-payment"
                        value="<?php echo h($order['payment_method'] ?? ''); ?>">
                    </div>

                    <div class="form-group col-md-6">
                      <label>Shipping</label>
                      <select class="form-control form-control-sm edit-delivery">
                        <option value="">Select shipping...</option>
                        <?php foreach ($shippingMethodOptions as $shippingMethod): ?>
                          <option value="<?php echo h($shippingMethod); ?>" <?php echo (string) ($order['shipping_method'] ?? '') === $shippingMethod ? 'selected' : ''; ?>>
                            <?php echo h($shippingMethod); ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div class="form-row align-items-end">
                    <div class="form-group col-md-3">
                      <label class="d-block">Customs / DDP</label>
                      <div class="custom-control custom-checkbox mt-1">
                        <input type="checkbox" class="custom-control-input edit-customs-ddp-enabled"
                          id="customsDdpEnabled-<?php echo (int) $orderId; ?>" value="1" <?php echo $customsDdpActive ? 'checked' : ''; ?>>
                        <label class="custom-control-label" for="customsDdpEnabled-<?php echo (int) $orderId; ?>">We pay customs</label>
                      </div>
                    </div>
                    <div class="form-group col-md-3">
                      <label>DDP amount</label>
                      <input type="number" min="0" step="0.01" class="form-control form-control-sm edit-customs-ddp-amount"
                        value="<?php echo h(number_format($customsDdpAmount, 2, '.', '')); ?>">
                    </div>
                    <div class="form-group col-md-6">
                      <label>DDP note</label>
                      <input type="text" maxlength="255" class="form-control form-control-sm edit-customs-ddp-note"
                        value="<?php echo h($customsDdpNote); ?>" placeholder="UK DDP / customs handling">
                    </div>
                  </div>

                  <?php $b = $addr['BILLING'] ?? []; ?>
                  <?php $s = $addr['SHIPPING'] ?? []; ?>

                  <div class="row">
                    <!-- LEFT: Shipping -->
                    <div class="col-md-6">
                      <h6>Shipping</h6>
                      <input class="form-control form-control-sm mb-1 edit-shipping-name" placeholder="Name"
                        value="<?php echo h($s['name'] ?? ''); ?>">
                      <div class="form-row mb-1">
                        <div class="col-md-8">
                          <input class="form-control form-control-sm edit-shipping-company" placeholder="Company"
                            value="<?php echo h($s['company'] ?? ''); ?>">
                        </div>
                        <div class="col-md-4">
                          <input class="form-control form-control-sm edit-shipping-company-id" placeholder="Company ID"
                            value="<?php echo h($s['company_id'] ?? ''); ?>">
                        </div>
                      </div>
                      <input class="form-control form-control-sm mb-1 edit-shipping-street" placeholder="Street"
                        value="<?php echo h($s['street'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-shipping-city" placeholder="City"
                        value="<?php echo h($s['city'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-shipping-zip" placeholder="ZIP"
                        value="<?php echo h($s['zip'] ?? ''); ?>">
                      <?php
                      $savedState = trim((string) ($s['state'] ?? ''));
                      $editState = $savedState !== ''
                        ? (ordersAddressStateCode((string) ($s['country'] ?? ''), $savedState) ?: $savedState)
                        : orderDetailAddressState($s);
                      ?>
                      <div class="mb-1 custom-country-state-row">
                        <div class="custom-country-col">
                          <div class="custom-country-select-wrap no-flag">
                            <span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span>
                            <select class="form-control form-control-sm edit-shipping-country custom-country-select"
                              data-order-detail-country-select data-country-placeholder="Country">
                              <option value="<?php echo h((string) ($s['country'] ?? '')); ?>" selected><?php echo h((string) ($s['country'] ?? '')); ?></option>
                            </select>
                          </div>
                        </div>
                        <div class="custom-state-col" data-order-detail-state-field="shipping" hidden>
                          <select id="edit-shipping-state-<?php echo (int) $orderId; ?>"
                            class="form-control form-control-sm edit-shipping-state" aria-label="State / Province" disabled>
                            <option value="<?php echo h($editState); ?>" selected><?php echo h($editState); ?></option>
                          </select>
                        </div>
                      </div>
                      <div class="customs-identifier-field<?php echo $customsIdentifierMissing ? ' is-missing' : ''; ?>"
                        data-customs-identifier-field<?php echo ordersRequiresCustomsIdentifier($orderCountry) ? '' : ' hidden'; ?>>
                        <label><i class="fas fa-passport mr-1" aria-hidden="true"></i><span data-customs-identifier-label><?php echo h($customsIdentifierLabel); ?></span></label>
                        <input class="form-control form-control-sm edit-customs-identifier" maxlength="128"
                          placeholder="Enter customer customs / tax ID"
                          value="<?php echo h($customsIdentifier); ?>">
                        <small class="text-muted">Required for customs clearance in the selected destination country.</small>
                      </div>
                      <input class="form-control form-control-sm mb-1 edit-shipping-email" placeholder="Email"
                        value="<?php echo h($s['email'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-shipping-phone" placeholder="Phone"
                        value="<?php echo h($s['phone'] ?? ''); ?>">
                    </div>

                    <!-- RIGHT: Billing -->
                    <div class="col-md-6">
                      <h6>Billing</h6>
                      <input class="form-control form-control-sm mb-1 edit-billing-name" placeholder="Name"
                        value="<?php echo h($b['name'] ?? ''); ?>">
                      <div class="form-row mb-1">
                        <div class="col-md-8">
                          <input class="form-control form-control-sm edit-billing-company" placeholder="Company"
                            value="<?php echo h($b['company'] ?? ''); ?>">
                        </div>
                        <div class="col-md-4">
                          <input class="form-control form-control-sm edit-billing-company-id" placeholder="Company ID"
                            value="<?php echo h($b['company_id'] ?? ''); ?>">
                        </div>
                      </div>
                      <input class="form-control form-control-sm mb-1 edit-billing-street" placeholder="Street"
                        value="<?php echo h($b['street'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-billing-city" placeholder="City"
                        value="<?php echo h($b['city'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-billing-zip" placeholder="ZIP"
                        value="<?php echo h($b['zip'] ?? ''); ?>">
                      <?php
                      $savedState = trim((string) ($b['state'] ?? ''));
                      $editState = $savedState !== ''
                        ? (ordersAddressStateCode((string) ($b['country'] ?? ''), $savedState) ?: $savedState)
                        : orderDetailAddressState($b);
                      ?>
                      <div class="mb-1 custom-country-state-row">
                        <div class="custom-country-col">
                          <div class="custom-country-select-wrap no-flag">
                            <span class="custom-country-flag is-empty" data-country-flag aria-hidden="true"></span>
                            <select class="form-control form-control-sm edit-billing-country custom-country-select"
                              data-order-detail-country-select data-country-placeholder="Country">
                              <option value="<?php echo h((string) ($b['country'] ?? '')); ?>" selected><?php echo h((string) ($b['country'] ?? '')); ?></option>
                            </select>
                          </div>
                        </div>
                        <div class="custom-state-col" data-order-detail-state-field="billing" hidden>
                          <select id="edit-billing-state-<?php echo (int) $orderId; ?>"
                            class="form-control form-control-sm edit-billing-state" aria-label="State / Province" disabled>
                            <option value="<?php echo h($editState); ?>" selected><?php echo h($editState); ?></option>
                          </select>
                        </div>
                      </div>
                      <input class="form-control form-control-sm mb-1 edit-billing-email" placeholder="Email"
                        value="<?php echo h($b['email'] ?? ''); ?>">
                      <input class="form-control form-control-sm mb-1 edit-billing-phone" placeholder="Phone"
                        value="<?php echo h($b['phone'] ?? ''); ?>">
                    </div>
                  </div>


                  <button type="button" class="btn btn-warning btn-sm mt-2 btn-save-order-header" style="display:none;">
                    Save changes
                  </button>

                  <button type="button" class="btn btn-secondary btn-sm mt-2 btn-cancel-order-header">
                    Cancel
                  </button>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <?php
          $b = $addr['BILLING'] ?? [];
          $s = $addr['SHIPPING'] ?? [];
          $billingState = orderDetailAddressState($b);
          $shippingState = orderDetailAddressState($s);
          $fullBilling = $b ? addressCopyText($b, $billingState) . (!empty($b['country']) ? "\n" . strtoupper((string) $b['country']) : '') : '';
          $fullShipping = $s ? trim(
            addressCopyText($s, $shippingState) .
            (!empty($s['country']) ? "\n" . strtoupper((string) $s['country']) : '') .
            ($customsIdentifier !== '' ? "\n" . $customsIdentifierLabel . ': ' . $customsIdentifier : '') .
            ($deliveryEmail !== '' ? "\nEmail: " . $deliveryEmail : '') .
            ($deliveryContactPhone !== '' ? "\nPhone: " . $deliveryContactPhone : '')
          ) : '';
          $billingPhone = trim((string) ($b['phone'] ?? ''));
          ?>

          <div class="order-header-summary order-summary-address-grid">
            <section class="order-summary-card">
              <div class="order-summary-card-title">
                <span><i class="fas fa-shipping-fast mr-1"></i>Delivery address</span>
                <?php if ($fullShipping !== ''): ?>
                  <button class="btn btn-xs btn-copy-inline" data-copy="<?php echo h($fullShipping); ?>">📋 Copy</button>
                <?php endif; ?>
              </div>
              <?php if ($s): ?>
                <div class="order-summary-primary"><?php echo h($s['name'] ?? '-'); ?></div>
                <?php if (!empty($s['company'])): ?>
                  <div class="order-summary-line"><?php echo h($s['company']); ?><?php echo !empty($s['company_id']) ? ' [' . h($s['company_id']) . ']' : ''; ?></div>
                <?php elseif (!empty($s['company_id'])): ?>
                  <div class="order-summary-line">Company ID: <?php echo h($s['company_id']); ?></div>
                <?php endif; ?>
                <div class="order-summary-line"><?php echo h($s['street'] ?? ''); ?></div>
                <div class="order-summary-line"><?php echo h(trim(($s['city'] ?? '') . ' ' . ($s['zip'] ?? ''))); ?></div>
                <?php if ($shippingState !== ''): ?><div class="order-summary-line">State: <b><?php echo h($shippingState); ?></b></div><?php endif; ?>
                <div class="order-summary-country">
                  <?php if (!empty($s['country'])): ?><?php echo countryFlag($s['country']); ?><?php endif; ?>
                  <span class="order-country-display"><?php echo h($orderCountry ?: '-'); ?></span>
                  <?php if ($ordersCanManage): ?>
                    <button type="button" class="btn btn-xs btn-outline-warning btn-edit-country ml-1"
                      data-order-id="<?php echo (int) $orderId; ?>" data-country="<?php echo h($orderCountry); ?>">Edit</button>
                  <?php endif; ?>
                </div>
                <?php if ($customsIdentifier !== ''): ?>
                  <div class="order-summary-line mt-2">
                    <i class="fas fa-passport mr-1" aria-hidden="true"></i><b><?php echo h($customsIdentifierLabel); ?>:</b>
                    <?php echo h($customsIdentifier); ?>
                    <button class="btn btn-xs btn-copy-inline ml-1" data-copy="<?php echo h($customsIdentifier); ?>">📋</button>
                  </div>
                <?php endif; ?>
              <?php else: ?>
                <div class="text-muted">No delivery address</div>
              <?php endif; ?>
            </section>

            <section class="order-summary-card">
              <div class="order-summary-card-title">
                <span><i class="fas fa-file-invoice mr-1"></i>Billing address</span>
                <?php if ($fullBilling !== ''): ?>
                  <button class="btn btn-xs btn-copy-inline" data-copy="<?php echo h($fullBilling); ?>">📋 Copy</button>
                <?php endif; ?>
              </div>
              <?php if ($b): ?>
                <div class="order-summary-primary"><?php echo h($b['name'] ?? '-'); ?></div>
                <?php if (!empty($b['company'])): ?>
                  <div class="order-summary-line"><?php echo h($b['company']); ?><?php echo !empty($b['company_id']) ? ' [' . h($b['company_id']) . ']' : ''; ?></div>
                <?php elseif (!empty($b['company_id'])): ?>
                  <div class="order-summary-line">Company ID: <?php echo h($b['company_id']); ?></div>
                <?php endif; ?>
                <div class="order-summary-line"><?php echo h($b['street'] ?? ''); ?></div>
                <div class="order-summary-line"><?php echo h(trim(($b['city'] ?? '') . ' ' . ($b['zip'] ?? ''))); ?></div>
                <?php if ($billingState !== ''): ?><div class="order-summary-line">State: <b><?php echo h($billingState); ?></b></div><?php endif; ?>
                <?php if (!empty($b['country'])): ?>
                  <div class="order-summary-country"><?php echo countryFlag($b['country']); ?> <?php echo h(strtoupper((string) $b['country'])); ?></div>
                <?php endif; ?>
                <?php if ($billingPhone !== '' && $billingPhone !== $deliveryContactPhone): ?>
                  <div class="order-summary-line mt-1"><i class="fas fa-phone-alt mr-1"></i><?php echo h($billingPhone); ?><button class="btn btn-xs btn-copy-inline ml-1" data-copy="<?php echo h($billingPhone); ?>">📋</button></div>
                <?php endif; ?>
              <?php else: ?>
                <div class="text-muted">No billing address</div>
              <?php endif; ?>
            </section>

          </div>

          <?php $orderOperationsCanEdit = $ordersCanManage; ?>
          <div class="order-header-summary order-header-operations">
            <div class="order-header-operations-card">
              <div class="order-header-operations-title">Tracking</div>
              <?php $detailMultishipping = ordersMultishippingGroupForOrder($conn, $orderId); ?>
              <?php if ($detailMultishipping): ?>
                <button type="button" class="btn btn-sm btn-outline-info mb-2 js-open-multishipping"
                  data-order-id="<?php echo (int) $orderId; ?>">
                  <i class="fas fa-box mr-1"></i>Multishipping · <?php echo h($detailMultishipping['status']); ?>
                </button>
              <?php endif; ?>
              <?php
              $trackingRows = [];
              $trackingColumns = orderDetailTableColumns($conn, 'order_tracking_numbers');
              $trackingDeliveredSelect = in_array('delivered_at', $trackingColumns, true) ? 'delivered_at' : 'NULL AS delivered_at';
              $trackingFedexStatusSelect = in_array('fedex_status_detail', $trackingColumns, true) ? 'fedex_status_detail' : 'NULL AS fedex_status_detail';
              $trackingStmt = $conn->prepare("SELECT id, tracking_number, carrier, created_at, $trackingDeliveredSelect, $trackingFedexStatusSelect FROM order_tracking_numbers WHERE order_id = ? AND deleted_at IS NULL ORDER BY id DESC");
              if ($trackingStmt) {
                $trackingStmt->bind_param('i', $orderId);
                $trackingStmt->execute();
                $trackingRes = $trackingStmt->get_result();
                while ($t = $trackingRes->fetch_assoc()) {
                  $trackingRows[] = $t;
                }
                $trackingStmt->close();
              }
              ?>
              <?php if ($trackingRows): ?>
                <?php foreach ($trackingRows as $t): ?>
                  <?php
                  $trackingNumber = trim((string) ($t['tracking_number'] ?? ''));
                  $trackingCarrier = trim((string) ($t['carrier'] ?? ''));
                  $trackingFedexUrl = orderDetailIsFedexShipping((string) ($order['shipping_method'] ?? '')) && $trackingNumber !== ''
                    ? orderDetailFedexTrackingUrl($trackingNumber)
                    : '';
                  $trackingShippedTs = !empty($t['created_at']) ? strtotime((string) $t['created_at']) : false;
                  $trackingDeliveredTs = !empty($t['delivered_at']) ? strtotime((string) $t['delivered_at']) : false;
                  ?>
                  <div class="small mb-1 tracking-copy-row">
                    <span class="tracking-copy-main">
                      <?php if ($trackingFedexUrl !== ''): ?>
                        <a class="order-header-copy-value tracking-number-link" href="<?php echo h($trackingFedexUrl); ?>" target="_blank" rel="noopener noreferrer" title="Open FedEx tracking">
                          <b><?php echo h($trackingNumber); ?></b>
                        </a>
                      <?php else: ?>
                        <b class="order-header-copy-value"><?php echo h($trackingNumber); ?></b>
                      <?php endif; ?>
                      <button type="button" class="btn btn-xs btn-copy-inline" data-copy="<?php echo h($trackingNumber); ?>" title="Copy tracking number">📋</button>
                    </span>
                    <span class="tracking-carrier-label" title="<?php echo h($trackingCarrier); ?>"><?php echo h($trackingCarrier !== '' ? $trackingCarrier : '-'); ?></span>
                    <?php if ($trackingShippedTs !== false): ?>
                      <span class="tracking-date-chip text-muted" title="Shipped: <?php echo h(date('d.m.Y H:i', $trackingShippedTs)); ?>">
                        <i class="fas fa-truck"></i><?php echo h(date('d.m.y H:i', $trackingShippedTs)); ?>
                      </span>
                    <?php else: ?>
                      <span></span>
                    <?php endif; ?>
                    <?php if ($trackingDeliveredTs !== false): ?>
                      <span class="tracking-date-chip text-success" title="Delivered: <?php echo h(date('d.m.Y H:i', $trackingDeliveredTs)); ?>">
                        <i class="fas fa-check-circle"></i><?php echo h(date('d.m.y H:i', $trackingDeliveredTs)); ?>
                      </span>
                    <?php elseif (!empty($t['fedex_status_detail'])): ?>
                      <span class="tracking-date-chip text-muted" title="FedEx: <?php echo h((string) $t['fedex_status_detail']); ?>">
                        <i class="fas fa-info-circle"></i><?php echo h((string) $t['fedex_status_detail']); ?>
                      </span>
                    <?php else: ?>
                      <span></span>
                    <?php endif; ?>
                    <?php if ($orderOperationsCanEdit): ?>
                      <button type="button" class="btn btn-xs btn-outline-danger ml-1 py-0 px-2 btn-delete-tracking" data-id="<?php echo (int) $t['id']; ?>" data-order-id="<?php echo (int) $orderId; ?>">×</button>
                    <?php else: ?>
                      <span></span>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="order-header-copy-empty">No tracking yet.</div>
              <?php endif; ?>
              <?php if ($orderOperationsCanEdit): ?>
                <div class="form-row tracking-add-row mt-2">
                  <input class="form-control form-control-sm tracking-number" placeholder="Tracking number">
                  <input class="form-control form-control-sm tracking-carrier" placeholder="Carrier">
                  <button type="button" class="btn btn-sm btn-info btn-add-tracking" data-order-id="<?php echo (int) $orderId; ?>">Add Tracking</button>
                </div>
              <?php endif; ?>
            </div>

            <div class="order-header-operations-card">
              <div class="order-header-operations-title">Invoices</div>
              <?php
              $invoiceRows = [];
              $invStmt = $conn->prepare("SELECT id, invoice_number FROM order_invoices WHERE order_id = ? AND deleted_at IS NULL ORDER BY id DESC");
              if ($invStmt) {
                $invStmt->bind_param('i', $orderId);
                $invStmt->execute();
                $invRes = $invStmt->get_result();
                while ($inv = $invRes->fetch_assoc()) {
                  $invoiceRows[] = $inv;
                }
                $invStmt->close();
              }
              ?>
              <?php if ($invoiceRows): ?>
                <?php foreach ($invoiceRows as $inv): ?>
                  <?php $invoiceNumber = trim((string) ($inv['invoice_number'] ?? '')); ?>
                  <div class="small mb-1 order-header-copy-row">
                    <b class="order-header-copy-value"><?php echo h($invoiceNumber); ?></b>
                    <button type="button" class="btn btn-xs btn-copy-inline" data-copy="<?php echo h($invoiceNumber); ?>" title="Copy invoice number">📋</button>
                    <?php if ($orderOperationsCanEdit): ?>
                      <button type="button" class="btn btn-xs btn-outline-danger ml-1 py-0 px-2 btn-delete-invoice" data-id="<?php echo (int) $inv['id']; ?>" data-order-id="<?php echo (int) $orderId; ?>">×</button>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="order-header-copy-empty">No invoice yet.</div>
              <?php endif; ?>
              <?php if ($orderOperationsCanEdit): ?>
                <div class="form-row mt-2 invoice-add-row">
                  <div class="col-md-8"><input class="form-control form-control-sm invoice-number" placeholder="Invoice number"></div>
                  <div class="col-md-4"><button type="button" class="btn btn-sm btn-info btn-block btn-add-invoice" data-order-id="<?php echo (int) $orderId; ?>">Add Invoice</button></div>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="col-lg-4 mt-3 mt-lg-0 d-flex">
          <div class="order-value-breakdown-card" data-order-financial-card data-order-id="<?php echo (int) $orderId; ?>">
            <div class="order-value-breakdown-heading">
              <span>Financial breakdown</span>
              <?php if ($financialCanEdit): ?>
                <button type="button" class="btn btn-xs btn-outline-info btn-add-financial-adjustment"
                  data-order-id="<?php echo (int) $orderId; ?>">
                  <i class="fas fa-plus mr-1"></i>Payment / refund
                </button>
              <?php endif; ?>
            </div>

            <div class="order-financial-total-editor">
              <label>Invoice/customs value (deposits deducted)</label>
              <?php if ($financialCanEdit): ?>
                <div class="input-group input-group-sm">
                  <input type="text" class="form-control bg-dark text-light border-info order-financial-total-input"
                    value="<?php echo h(number_format($financialCustomsTotal, 2, '.', '')); ?>"
                    data-original-value="<?php echo h(number_format($financialCustomsTotal, 2, '.', '')); ?>">
                  <div class="input-group-append">
                    <span class="input-group-text bg-info border-info text-white">EUR</span>
                    <button type="button" class="btn btn-info btn-save-financial-total"
                      data-order-id="<?php echo (int) $orderId; ?>">
                      Save
                    </button>
                    <?php if ($financialTotalOverrideActive): ?>
                      <button type="button" class="btn btn-outline-secondary btn-reset-financial-total"
                        data-order-id="<?php echo (int) $orderId; ?>">
                        Reset
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              <?php else: ?>
                <div class="order-value-breakdown-row order-value-breakdown-total mb-1">
                  <span>Invoice/customs value:</span>
                  <span><?php echo number_format($financialCustomsTotal, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
              <?php endif; ?>
              <div class="order-financial-meta mt-1">
                Imported: <?php echo number_format($financialBaseTotal, 2, '.', ''); ?><?php echo h($financialSourceCurrencySuffix); ?>
                <?php if (abs($financialManualItemsTotal) >= 0.005): ?>
                  · Added items: <?php echo ($financialManualItemsTotal > 0 ? '+' : ''); ?><?php echo number_format($financialManualItemsTotal, 2, '.', ''); ?><?php echo h($financialSourceCurrencySuffix); ?>
                <?php endif; ?>
                <?php if (abs($financialAdjustmentsTotal) >= 0.005): ?>
                  · Value changes: <?php echo ($financialAdjustmentsTotal > 0 ? '+' : ''); ?><?php echo number_format($financialAdjustmentsTotal, 2, '.', ''); ?> €
                <?php endif; ?>
                <?php if (abs($financialManualItemsTotal) >= 0.005 || abs($financialAdjustmentsTotal) >= 0.005): ?>
                  · Calculated: <?php echo number_format($financialCalculatedTotal, 2, '.', ''); ?><?php echo h($financialEffectiveCurrencySuffix); ?>
                <?php endif; ?>
                <?php if ($financialCustomDepositsTotal > 0.0): ?>
                  · Deposits deducted: -<?php echo number_format($financialCustomDepositsTotal, 2, '.', ''); ?> €
                  · Customs: <?php echo number_format($financialCustomsCalculatedTotal, 2, '.', ''); ?> €
                <?php endif; ?>
                <?php if ($financialTotalOverrideActive): ?>
                  · Manual invoice/customs value
                <?php endif; ?>
              </div>
            </div>

            <?php if (!empty($financialAdjustmentRows)): ?>
              <div class="order-financial-adjustment-list">
                <?php foreach ($financialAdjustmentRows as $financialAdjustment): ?>
                  <?php
                  $financialAdjustmentAmount = (float) ($financialAdjustment['amount'] ?? 0);
                  $financialAdjustmentAffectsTotal = (int) ($financialAdjustment['affects_order_total'] ?? 1) === 1;
                  $financialAdjustmentClass = $financialAdjustmentAmount < 0 ? 'text-warning' : 'text-info';
                  $financialAdjustmentGateway = trim((string) ($financialAdjustment['gateway'] ?? ''));
                  $financialAdjustmentReference = trim((string) ($financialAdjustment['reference'] ?? ''));
                  $financialAdjustmentPurpose = trim((string) ($financialAdjustment['purpose'] ?? ''));
                  $financialAdjustmentMetaParts = [];
                  if ($financialAdjustmentGateway !== '') {
                    $financialAdjustmentMetaParts[] = $financialAdjustmentGateway;
                  }
                  $financialAdjustmentMetaParts[] = $financialAdjustmentReference !== '' ? $financialAdjustmentReference : 'No reference';
                  if (!empty($financialAdjustment['created_at'])) {
                    $financialAdjustmentMetaParts[] = date('d.m.Y H:i', strtotime((string) $financialAdjustment['created_at']));
                  }
                  ?>
                  <div class="order-financial-adjustment-row">
                    <div class="order-financial-adjustment-main">
                      <div class="order-financial-adjustment-purpose <?php echo h($financialAdjustmentClass); ?>">
                        <?php echo h($financialAdjustmentPurpose !== '' ? $financialAdjustmentPurpose : ($financialAdjustmentAmount < 0 ? 'Refund' : 'Payment')); ?>
                      </div>
                      <div class="order-financial-adjustment-meta">
                        <?php echo h(implode(' · ', $financialAdjustmentMetaParts)); ?>
                      </div>
                      <?php if ($financialCanEdit && $financialAdjustmentEffectReady): ?>
                        <select class="form-control form-control-sm bg-dark text-light border-secondary mt-1 order-financial-adjustment-effect-edit"
                          aria-label="Order value effect for <?php echo h($financialAdjustmentPurpose); ?>"
                          data-id="<?php echo (int) $financialAdjustment['id']; ?>"
                          data-original-value="<?php echo $financialAdjustmentAffectsTotal ? '1' : '0'; ?>">
                          <option value="0" <?php echo !$financialAdjustmentAffectsTotal ? 'selected' : ''; ?>>Payment/refund only — value unchanged</option>
                          <option value="1" <?php echo $financialAdjustmentAffectsTotal ? 'selected' : ''; ?>>Extra charge/refund — changes order value</option>
                        </select>
                      <?php else: ?>
                        <div class="order-financial-adjustment-meta"><?php echo $financialAdjustmentAffectsTotal ? 'Changes order value' : 'Payment/refund only — value unchanged'; ?></div>
                      <?php endif; ?>
                    </div>
                    <div class="d-flex align-items-center">
                      <span class="order-financial-adjustment-amount <?php echo h($financialAdjustmentClass); ?>">
                        <?php echo ($financialAdjustmentAmount > 0 ? '+' : ''); ?><?php echo number_format($financialAdjustmentAmount, 2, '.', ''); ?> €
                      </span>
                      <?php if ($financialCanEdit): ?>
                        <button type="button" class="btn btn-xs btn-outline-danger ml-2 btn-delete-financial-adjustment"
                          data-id="<?php echo (int) ($financialAdjustment['id'] ?? 0); ?>"
                          data-order-id="<?php echo (int) $orderId; ?>"
                          title="Delete payment/refund" aria-label="Delete payment/refund">
                          <i class="fas fa-times" aria-hidden="true"></i>
                        </button>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <?php if ($paymentReceivedAmount !== null && empty($customFinancialBreakdown)): ?>
              <div class="order-value-breakdown-row text-success">
                <span>Payment received:</span>
                <span><?php echo number_format($paymentReceivedAmount, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
              </div>
              <div class="order-value-breakdown-row <?php echo abs((float) $paymentDifference) < 0.005 ? 'text-muted' : ((float) $paymentDifference > 0 ? 'text-info' : 'text-warning'); ?>">
                <span>Payment difference:</span>
                <span><?php echo ((float) $paymentDifference > 0 ? '+' : ''); ?><?php echo number_format((float) $paymentDifference, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
              </div>
            <?php endif; ?>
            <?php if ($isShoptetOrder && !empty($shoptetBreakdown)): ?>
              <?php foreach ($shoptetBreakdown as $shoptetRow): ?>
                <div class="order-value-breakdown-row">
                  <span><?php echo h($shoptetRow['label']); ?>:</span>
                  <span><?php echo number_format((float) $shoptetRow['value'], 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
              <?php endforeach; ?>
            <?php elseif ($activePercentageBreakdown !== null): ?>
              <?php foreach ([
                'graphics'    => 'Graphics',
                'plastics'    => 'Plastics',
                'seat_covers' => 'Seat Covers',
                'fitting'     => 'Fitting',
                'accessories' => 'Accessories',
                'shipping'    => 'Shipping',
                'customs_ddp' => 'Customs / DDP',
                'other'       => 'Other',
              ] as $breakdownKey => $breakdownLabel): ?>
                <?php if (($orderValueBreakdown[$breakdownKey] ?? 0.0) > 0.0): ?>
                  <div class="order-value-breakdown-row">
                    <span><?php echo h($breakdownLabel); ?>:</span>
                    <span><?php echo number_format($orderValueBreakdown[$breakdownKey], 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                  </div>
                <?php endif; ?>
              <?php endforeach; ?>
            <?php else: ?>
              <?php foreach ([
                'graphics'    => 'Graphics',
                'plastics'    => 'Plastics',
                'seat_covers' => 'Seat Covers',
                'fitting'     => 'Fitting',
                'accessories' => 'Accessories',
                'shipping'    => 'Shipping',
                'customs_ddp' => 'Customs / DDP',
                'other'       => 'Other',
              ] as $breakdownKey => $breakdownLabel): ?>
                <?php
                $breakdownValue = (float) ($orderValueBreakdown[$breakdownKey] ?? 0.0);
                if (!empty($customFinancialBreakdown) && $breakdownKey !== 'shipping' && $breakdownValue <= 0.0) {
                  continue;
                }
                ?>
                <div class="order-value-breakdown-row">
                  <span><?php echo h($breakdownLabel); ?>:</span>
                  <span><?php echo number_format($breakdownValue, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
              <?php endforeach; ?>
              <?php if (abs($financialBreakdownAdjustment) >= 0.005): ?>
                <div class="order-value-breakdown-row <?php echo $financialBreakdownAdjustment < 0 ? 'text-warning' : 'text-info'; ?>">
                  <span><?php echo $financialBreakdownAdjustment < 0 ? 'Financial refund / adjustment' : 'Financial adjustment'; ?>:</span>
                  <span><?php echo ($financialBreakdownAdjustment > 0 ? '+' : ''); ?><?php echo number_format($financialBreakdownAdjustment, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($customFinancialBreakdown)): ?>
              <?php
              $customPaidNet = (float) ($customFinancialBreakdown['paid_net'] ?? 0.0);
              $customPaymentLines = is_array($customFinancialBreakdown['payment_lines'] ?? null)
                ? orderDetailNormalizeCustomPaymentLines($customFinancialBreakdown['payment_lines'])
                : [];
              ?>
              <hr style="border-color:rgba(255,255,255,.14);">
              <?php if (!empty($customPaymentLines)): ?>
                <?php foreach ($customPaymentLines as $customPaymentLine): ?>
                  <?php
                  if (!is_array($customPaymentLine)) {
                    continue;
                  }
                  $customPaymentLineLabel = trim((string) ($customPaymentLine['label'] ?? 'Payment'));
                  $customPaymentLineCurrency = strtoupper(trim((string) ($customPaymentLine['currency'] ?? '')));
                  $customPaymentLineCurrencySuffix = $customPaymentLineCurrency !== ''
                    ? order_financial_currency_suffix($customPaymentLineCurrency)
                    : $orderCurrencySuffix;
                  ?>
                  <div class="order-value-breakdown-row">
                    <span><?php echo h($customPaymentLineLabel !== '' ? $customPaymentLineLabel : 'Payment'); ?>:</span>
                    <span><?php echo number_format((float) ($customPaymentLine['amount'] ?? 0.0), 2, '.', ''); ?><?php echo h($customPaymentLineCurrencySuffix); ?></span>
                  </div>
                <?php endforeach; ?>
                <?php if (count($customPaymentLines) > 1): ?>
                  <div class="order-value-breakdown-row">
                    <span>Paid total:</span>
                    <span><?php echo number_format($customPaidNet, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                  </div>
                <?php endif; ?>
              <?php else: ?>
                <div class="order-value-breakdown-row">
                  <span>Deposits:</span>
                  <span><?php echo number_format((float) ($customFinancialBreakdown['deposits'] ?? 0.0), 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
                <div class="order-value-breakdown-row">
                  <span>Paid net:</span>
                  <span><?php echo number_format($customPaidNet, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
                </div>
              <?php endif; ?>
              <div class="order-value-breakdown-row font-weight-bold">
                <span>Balance due:</span>
                <span><?php echo number_format((float) $orderValueBreakdown['total'] - $customPaidNet, 2, '.', ''); ?><?php echo h($orderCurrencySuffix); ?></span>
              </div>
            <?php endif; ?>
            <?php if (!empty($financialAppliedDiscounts)): ?>
              <div class="order-financial-discounts" aria-label="Applied discounts">
                <?php foreach ($financialAppliedDiscounts as $appliedDiscount): ?>
                  <div class="order-financial-discount">
                    <div class="order-value-breakdown-row text-info">
                      <span><i class="fas fa-tag mr-1" aria-hidden="true"></i>Discount applied</span>
                      <?php if ($appliedDiscount['percentage'] !== ''): ?>
                        <span class="font-weight-bold"><?php echo h($appliedDiscount['percentage']); ?></span>
                      <?php endif; ?>
                    </div>
                    <?php if ($appliedDiscount['code'] !== ''): ?>
                      <div class="order-financial-meta">Discount code: <strong><?php echo h($appliedDiscount['code']); ?></strong></div>
                    <?php elseif ($appliedDiscount['description'] !== ''): ?>
                      <div class="order-financial-meta"><?php echo h($appliedDiscount['description']); ?></div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <?php if ($showCustomPaymentsPanel): ?>
        <div id="order-production-payments-panel"
          data-order-production-payments-panel
          data-custom-collapsible-panel
          data-section-key="production-payments"
          data-order-id="<?php echo (int) $orderId; ?>"
          data-default-expanded="<?php echo $customPaymentsPanelDefaultExpanded ? '1' : '0'; ?>"
          class="custom-orders-panel custom-collapsible-panel order-production-payments-panel<?php echo $customPaymentsPanelDefaultExpanded ? ' is-expanded' : ''; ?>">
          <button type="button" class="custom-collapsible-toggle" data-custom-collapsible-toggle aria-expanded="<?php echo $customPaymentsPanelDefaultExpanded ? 'true' : 'false'; ?>">
            <span class="custom-collapsible-toggle-title"><i class="fas fa-wallet" aria-hidden="true"></i>Payments, Deposits And Advance Invoices</span>
            <span class="custom-collapsible-toggle-meta">
              <span class="badge badge-info"><?php echo count($customProductionPaymentLines); ?></span>
              <span>records</span>
              <i class="fas fa-chevron-down custom-collapsible-toggle-chevron" aria-hidden="true"></i>
            </span>
          </button>
          <div class="panel-body custom-collapsible-body" data-custom-collapsible-body <?php echo $customPaymentsPanelDefaultExpanded ? '' : 'hidden'; ?>>
            <div class="order-production-payments-list">
              <?php foreach ($customProductionPaymentLines as $customProductionPaymentLine): ?>
                <?php
                $paymentKind = (string) ($customProductionPaymentLine['kind'] ?? $customProductionPaymentLine['payment_kind'] ?? '');
                $paymentKindLabel = orderDetailCustomPaymentKindLabel($paymentKind);
                $paymentKindCode = strtoupper(trim($paymentKind));
                $paymentIsAdvanceInvoice = $paymentKindCode === 'ADVANCE_INVOICE';
                $paymentAmount = (float) ($customProductionPaymentLine['amount'] ?? 0);
                $paymentAmountClass = $paymentIsAdvanceInvoice ? 'text-info' : ($paymentAmount < 0 ? 'text-warning' : 'text-success');
                $paymentCardClass = $paymentIsAdvanceInvoice ? ' is-advance-invoice' : ($paymentAmount < 0 ? ' is-refund' : '');
                $paymentCurrency = strtoupper(trim((string) ($customProductionPaymentLine['currency'] ?? '')));
                $paymentCurrencyDisplay = $paymentCurrency !== '' ? $paymentCurrency : $orderCurrency;
                $paymentTransactionId = trim((string) ($customProductionPaymentLine['paypal_transaction_id'] ?? ''));
                $paymentInvoice = trim((string) ($customProductionPaymentLine['invoice_number'] ?? ''));
                $paymentNote = trim((string) ($customProductionPaymentLine['note'] ?? ''));
                $paymentReceivedAt = trim((string) ($customProductionPaymentLine['received_at'] ?? ''));
                $paymentReceivedAtDisplay = $paymentReceivedAt;
                if ($paymentReceivedAt !== '') {
                  $paymentReceivedTs = strtotime($paymentReceivedAt);
                  if ($paymentReceivedTs !== false) {
                    $paymentReceivedAtDisplay = date('d.m.Y H:i', $paymentReceivedTs);
                  }
                }
                ?>
                <article class="order-production-payment-card<?php echo h($paymentCardClass); ?>">
                  <div class="order-production-payment-main">
                    <div class="order-production-payment-kind">
                      <span class="order-production-payment-kind-title">
                        <i class="fas <?php echo $paymentIsAdvanceInvoice ? 'fa-file-invoice-dollar text-info' : ($paymentAmount < 0 ? 'fa-undo-alt text-warning' : 'fa-money-check-alt text-success'); ?>" aria-hidden="true"></i>
                        <?php echo h($paymentKindLabel); ?>
                      </span>
                      <small><?php echo $paymentReceivedAtDisplay !== '' ? ($paymentIsAdvanceInvoice ? 'Issued ' : 'Received ') . h($paymentReceivedAtDisplay) : ($paymentIsAdvanceInvoice ? 'Issue date missing' : 'Received date missing'); ?></small>
                    </div>
                    <div class="order-production-payment-amount <?php echo h($paymentAmountClass); ?>">
                      <?php echo (!$paymentIsAdvanceInvoice && $paymentAmount > 0 ? '+' : ''); ?><?php echo number_format($paymentAmount, 2, '.', ''); ?>
                      <span><?php echo h($paymentCurrencyDisplay); ?></span>
                    </div>
                  </div>

                  <div class="order-production-payment-meta-grid<?php echo $showCustomPaymentsNoteColumn ? ' has-note' : ''; ?>">
                    <div class="order-production-payment-meta">
                      <span class="order-production-payment-meta-label">Payment ID</span>
                      <?php if ($paymentTransactionId !== ''): ?>
                        <span class="order-production-payment-meta-value order-production-payment-id">
                          <code><?php echo h($paymentTransactionId); ?></code>
                          <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline order-production-payment-copy" data-copy="<?php echo h($paymentTransactionId); ?>" title="Copy payment ID" aria-label="Copy payment ID">
                            <i class="fas fa-copy" aria-hidden="true"></i>
                          </button>
                        </span>
                      <?php else: ?>
                        <span class="order-production-payment-meta-value is-empty">No payment ID</span>
                      <?php endif; ?>
                    </div>

                    <div class="order-production-payment-meta">
                      <span class="order-production-payment-meta-label">Invoice</span>
                      <?php if ($paymentInvoice !== ''): ?>
                        <span class="order-production-payment-meta-value">
                          <span><?php echo h($paymentInvoice); ?></span>
                          <button type="button" class="btn btn-xs btn-outline-info btn-copy-inline order-production-payment-copy" data-copy="<?php echo h($paymentInvoice); ?>" title="Copy invoice number" aria-label="Copy invoice number">
                            <i class="fas fa-copy" aria-hidden="true"></i>
                          </button>
                        </span>
                      <?php else: ?>
                        <span class="order-production-payment-meta-value is-empty">No invoice</span>
                      <?php endif; ?>
                    </div>

                    <?php if ($showCustomPaymentsNoteColumn): ?>
                      <div class="order-production-payment-meta">
                        <span class="order-production-payment-meta-label">Note</span>
                        <span class="order-production-payment-meta-value<?php echo $paymentNote === '' ? ' is-empty' : ''; ?>"><?php echo $paymentNote !== '' ? h($paymentNote) : 'No note'; ?></span>
                      </div>
                    <?php endif; ?>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <hr />
      <?php
      $showFollowupPanel = $ordersCanManage && !empty($items);
      $productionNoteColClass = $showFollowupPanel ? 'col-lg-4' : 'col-lg-8';
      $productionNotePanelDefaultExpanded = false;
      $rootCustomNotes = [];
      $customNoteReplies = [];
      foreach ($visibleCustomOrderNotes as $customNote) {
        $customNoteId = (int) ($customNote['id'] ?? 0);
        $customParentId = (int) ($customNote['parent_note_id'] ?? 0);
        if ($customParentId > 0) {
          $customNoteReplies[$customParentId][] = $customNote;
        } else {
          $rootCustomNotes[$customNoteId] = $customNote;
        }
      }
      foreach ($customNoteReplies as $customParentId => $orphanReplies) {
        if (!isset($rootCustomNotes[$customParentId])) {
          foreach ($orphanReplies as $orphanReply) {
            $rootCustomNotes[(int) ($orphanReply['id'] ?? 0)] = $orphanReply;
          }
          unset($customNoteReplies[$customParentId]);
        }
      }
      $showCustomAppendOnlyNotesPanel = $isCustomOrder && !empty($rootCustomNotes);
      ?>

      <div class="row order-detail-secondary-row align-items-stretch mb-3">
        <div class="<?php echo $productionNoteColClass; ?>">
          <div class="card bg-dark border-info production-note-box">
            <div class="card-header d-flex align-items-start justify-content-between">
              <b>Administrations Notes</b>
              <button type="button" class="btn btn-sm btn-outline-info ml-auto btn-edit-production-note">
                Add note
              </button>
            </div>

            <div class="card-body">
              <div class="production-note-thread" style="max-height:260px; overflow-y:auto;">
                <?php if (empty($productionNotes)): ?>
                  <span class="text-muted production-note-empty">No notes yet.</span>
                <?php else: ?>
                  <?php foreach ($productionNotes as $noteRow): ?>
                    <?php
                    $noteAuthor = trim((string) ($noteRow['firstname'] ?? '') . ' ' . (string) ($noteRow['lastname'] ?? ''));
                    $notePhoto = trim((string) ($noteRow['photo'] ?? ''));
                    $noteAt = trim((string) ($noteRow['created_at'] ?? ''));
                    ?>
                    <div class="production-note-entry mb-2 pb-2 border-bottom border-secondary">
                      <div class="d-flex align-items-center mb-1 text-muted">
                        <?php if ($notePhoto !== ''): ?>
                          <img src="images/<?= h($notePhoto) ?>" class="img-circle mr-2"
                            style="width:20px; height:20px; object-fit:cover;" alt="<?= h($noteAuthor) ?>">
                        <?php else: ?>
                          <i class="fas fa-user-circle mr-2"></i>
                        <?php endif; ?>

                        <small>
                          <b><?= h($noteAuthor !== '' ? $noteAuthor : 'Unknown') ?></b>
                          <?php if ($noteAt !== ''): ?>
                            · <?= h($noteAt) ?>
                          <?php endif; ?>
                        </small>
                      </div>
                      <div class="production-note-display text-light" style="white-space:pre-wrap;"><?php echo h($noteRow['note'] ?? ''); ?></div>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>

              <div class="production-note-editor mt-2" style="display:none;"><textarea
                  class="form-control form-control-sm production-note-input production-note-textarea" rows="2"
                  placeholder="Customer changes / production instructions..."></textarea>

                <div class="mt-2">
                  <button class="btn btn-sm btn-info btn-save-production-note" data-order-id="<?php echo (int) $orderId; ?>">
                    Save
                  </button>

                  <button type="button" class="btn btn-sm btn-secondary btn-cancel-production-note">
                    Cancel
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <?php
        $followupSplitTotalQty = 0;
        foreach ($items as $followupSplitCandidate) {
          $followupSplitTotalQty += max(0, (int) ($followupSplitCandidate['qty'] ?? 0));
        }
        $followupCanSplit = $followupSplitTotalQty > 1;
        $followupSplitGuardMessage = 'Order Split needs at least two total active units on the source order.';
        ?>
        <?php if ($showFollowupPanel): ?>
        <div class="col-lg-4">
            <div class="order-followup-panel"
              data-followup-eu-shipping="<?php echo $orderIsEuShipping ? '1' : '0'; ?>"
              data-followup-split-allowed="<?php echo $followupCanSplit ? '1' : '0'; ?>"
              data-followup-split-message="<?php echo h($followupSplitGuardMessage); ?>">
              <div class="card bg-dark border-info">
            <div class="card-header d-flex align-items-start justify-content-between">
              <div>
                <b>Create Follow-up Order</b>
                <div class="small text-muted">Repeat, warranty claim, crash replacement or split from selected items.</div>
              </div>
              <button type="button" class="btn btn-sm btn-outline-info ml-auto btn-toggle-followup-panel">
                Open
              </button>
            </div>
            <div class="card-body order-followup-form" style="display:none;">
              <input type="hidden" class="followup-order-id" value="<?php echo (int) $orderId; ?>">

              <div class="form-row">
                <div class="form-group col-md-4">
                  <label>Type</label>
                  <select class="form-control form-control-sm followup-type-select">
                    <option value="REPEAT">Repeat Order</option>
                    <option value="WARRANTY">Warranty Claim</option>
                    <option value="CRASH">Crash Replacement</option>
                    <option value="SPLIT" <?php echo $followupCanSplit ? '' : 'disabled'; ?>>Order Split<?php echo $followupCanSplit ? '' : ' (2+ units required)'; ?></option>
                  </select>
                </div>
                <div class="form-group col-md-4">
                  <label>Billing</label>
                  <div class="form-control form-control-sm bg-secondary followup-invoice-state">Standard invoicing</div>
                </div>
                <div class="form-group col-md-4">
                  <label>&nbsp;</label>
                  <div class="form-check mt-1 followup-do-not-invoice-wrap">
                    <input class="form-check-input followup-do-not-invoice" type="checkbox" value="1" id="followup-do-not-invoice-<?php echo (int) $orderId; ?>">
                    <label class="form-check-label" for="followup-do-not-invoice-<?php echo (int) $orderId; ?>">
                      Do not invoice
                    </label>
                  </div>
                  <div class="followup-ddp-state small text-info mt-1" style="display:none;">
                    <i class="fas fa-file-invoice-dollar mr-1" aria-hidden="true"></i>
                    DDP enabled, default 5.00 EUR
                  </div>
                  <div class="followup-split-invoice-state small text-info mt-1" style="display:none;">
                    <i class="fas fa-file-invoice-dollar mr-1" aria-hidden="true"></i>
                    Non-EU split invoice, default 5.00 EUR
                  </div>
                </div>
              </div>

              <div class="form-group">
                <label>Reason / note</label>
                <textarea class="form-control form-control-sm followup-reason" rows="2" placeholder="Why are we creating this follow-up order?"></textarea>
              </div>

              <div class="d-flex align-items-center justify-content-between mb-2">
                <div class="small text-muted">Select items and quantities for the new order.</div>
                <button type="button" class="btn btn-xs btn-outline-light btn-followup-select-all">Select all</button>
              </div>

              <div class="table-responsive">
                <table class="table table-sm table-bordered table-dark mb-0">
                  <thead>
                    <tr>
                      <th style="width:50px;">Use</th>
                      <th style="width:70px;">Type</th>
                      <th>Item</th>
                      <th style="width:90px;">Orig. Qty</th>
                      <th style="width:90px;">New Qty</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($items as $followupItem): ?>
                      <?php
                      $followupItemQty = (int) ($followupItem['qty'] ?? 0);
                      $followupItemSplitEligible = $followupItemQty > 0;
                      ?>
                      <tr data-split-eligible="<?php echo $followupItemSplitEligible ? '1' : '0'; ?>">
                        <td class="text-center">
                          <input type="checkbox" class="followup-item-check" data-item-id="<?php echo (int) $followupItem['id']; ?>" data-source-qty="<?php echo $followupItemQty; ?>" data-split-eligible="<?php echo $followupItemSplitEligible ? '1' : '0'; ?>" checked>
                        </td>
                        <td><?php echo h((string) ($followupItem['item_type_code'] ?? '')); ?></td>
                        <td>
                          <?php echo h((string) ($followupItem['title'] ?? '')); ?>
                          <?php if (!empty($followupItem['sku']) || !empty($followupItem['custom_label'])): ?>
                            <div class="small text-muted">
                              <?php echo h(trim((string) ($followupItem['sku'] ?? ''))); ?>
                              <?php if (!empty($followupItem['custom_label'])): ?>
                                <span class="ml-1"><?php echo h((string) $followupItem['custom_label']); ?></span>
                              <?php endif; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td><?php echo $followupItemQty; ?></td>
                        <td>
                          <input type="number" min="1" max="<?php echo max(1, $followupItemQty); ?>"
                            value="<?php echo max(1, $followupItemQty); ?>"
                            class="form-control form-control-sm followup-item-qty"
                            data-item-id="<?php echo (int) $followupItem['id']; ?>"
                            data-source-qty="<?php echo $followupItemQty; ?>"
                            data-split-eligible="<?php echo $followupItemSplitEligible ? '1' : '0'; ?>">
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>

              <div class="mt-3 d-flex align-items-center justify-content-between">
                <div class="small text-muted followup-hint">Repeat order will copy selected items into a new production order.</div>
                <button type="button" class="btn btn-success btn-sm btn-create-followup-order">Create Follow-up</button>
              </div>
            </div>
              </div>
          </div>
        </div>
        <?php endif; ?>

        <div class="col-lg-4">
          <div class="order-photos-panel w-100">
            <div
              class="order-photos-card <?php echo $ordersCanManage ? 'order-photos-card-admin' : 'order-photos-card-user'; ?>"
              data-order-id="<?php echo (int) $orderId; ?>">
          <?php if ($ordersCanWork): ?>
            <div class="order-photo-dropzone" data-order-id="<?php echo (int) $orderId; ?>">
              <input type="file" class="order-photo-input d-none" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
              <div>
                <i class="fas fa-cloud-upload-alt d-block mb-1"></i>
                <b>Drag & drop photos</b>
                <div class="small text-muted">or click to select · resize to max 1500 px</div>
              </div>
            </div>
            <div class="order-photo-upload-progress mt-2"><span></span></div>
          <?php endif; ?>

              <div class="order-photo-thumb-grid mt-2">
            <?php if (!empty($orderPhotos)): ?>
              <?php foreach ($orderPhotos as $photo): ?>
                <?php
                $photoUrl = (string) ($photo['file_path'] ?? '');
                $canDeletePhoto = $ordersCanManage || ($ordersCanWork && (int) ($photo['created_by'] ?? 0) === $currentUserId);
                ?>
                <div class="order-photo-thumb-wrap" data-photo-id="<?php echo (int) $photo['id']; ?>">
                  <img src="<?php echo h($photoUrl); ?>" class="order-photo-thumb"
                    data-full-src="<?php echo h($photoUrl); ?>"
                    alt="<?php echo h($photo['original_name'] ?? 'Order photo'); ?>">
                  <?php if ($canDeletePhoto): ?>
                    <button type="button" class="btn btn-xs btn-danger btn-delete-order-photo"
                      data-photo-id="<?php echo (int) $photo['id']; ?>" title="Delete photo">×</button>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="text-muted small order-photo-empty">No photos yet.</div>
            <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </div>

    </div>

    <div class="card-body order-detail-items">
      <div class="table-responsive">
        <table class="table table-sm table-bordered mb-0 order-detail-table">
          <tbody>

            <?php
            $productNotes = [];
            $productNoteBlocks = [];
            if ($storedProductScrubNote !== null) {
              orderDetailAddProductNote($productNotes, 'Scrub Note', $storedProductScrubNote);
            }
            $hasGraphicsTransferColumn = count(array_filter($items,static fn($row)=>strtoupper(trim((string)($row['item_type_code'] ?? '')))==='G')) > 0;
            ?>
            <?php foreach ($items as $it): ?>
              <?php
              $seatPatchGroupItemId = (int) ($it['id'] ?? 0);
              $isSeatPatchGroupStart = isset($seatCoverPatchGroups[$seatPatchGroupItemId]);
              $isSeatPatchGroupEnd = isset($patchToSeatCoverGroup[$seatPatchGroupItemId]);
              $seatPatchGroupClass = ($isSeatPatchGroupStart || $isSeatPatchGroupEnd) ? 'seat-patch-group-row' : '';
              if ($isSeatPatchGroupStart)
                $seatPatchGroupClass .= ' seat-patch-group-first';
              if ($isSeatPatchGroupEnd)
                $seatPatchGroupClass .= ' seat-patch-group-last';
              ?>
              <?php if ($isSeatPatchGroupStart || $isSeatPatchGroupEnd): ?>
                <tr class="seat-patch-group-label" aria-hidden="true">
                  <td colspan="99">🪑📎 Seat Cover + Patch</td>
                </tr>
              <?php endif; ?>
              <tr class="item-repeat-header-row <?= $seatPatchGroupClass ?>">
                <th class="text-center">Assigned</th>
                <th>Type</th>
                <th class="text-center">Názov</th>
                <th>Qty</th>
                <?php if ($ordersCanManage): ?>
                  <th>Price</th>
                <?php endif; ?>

                <th title="Category / model info">Category Info</th>
                <th title="Product specification" style="display:none;">📋 Product Specification</th>
                <th>Link</th>
                <th class="text-center">Detail</th>
                <th>Action</th>
                <th>Waiting</th>
                <?php if ($hasGraphicsTransferColumn): ?><th class="text-center"><?= strtoupper(trim((string)($it['item_type_code'] ?? ''))) === 'G' ? 'Transfer' : '' ?></th><?php endif; ?>
                <?php if ($ordersCanManage): ?>
                  <th class="text-center">Save</th>
                  <th class="text-center">Delete</th>
                <?php endif; ?>
              </tr>
              <?php
              $t = strtoupper((string) ($it['item_type_code'] ?? 'NULL'));
              $badge = 'badge-secondary';

              if ($t === 'T' || $t === 'M')
                $badge = 'badge-warning';
              elseif ($t === 'G')
                $badge = 'badge-info';
              elseif ($t === 'P')
                $badge = 'badge-primary';
              elseif ($t === 'S')
                $badge = 'badge-success';
              elseif ($t === 'F')
                $badge = 'badge-danger';
              $qty = (int) ($it['qty'] ?? 1);
              $rowClass = $qty > 1 ? 'qty-warning-row' : '';
              $optPreview = '';
              if (!empty($it['options_json'])) {
                $decoded = json_decode((string) $it['options_json'], true);
                if (is_array($decoded)) {
                  $pairs = [];
                  foreach ($decoded as $k => $v) {
                    if ($k === '_item')
                      continue;
                    if (is_array($v))
                      continue;
                    $pairs[] = $k . ': ' . (string) $v;
                    if (count($pairs) >= 4)
                      break;
                  }
                  $optPreview = implode(' | ', $pairs);
                } else {
                  $optPreview = substr((string) $it['options_json'], 0, 120);
                }
              }
              ?>
              <?php
              $itemTypeClass = 'item-type-' . strtoupper(trim((string) ($it['item_type_code'] ?? 'X')));
              $noOptionsClass = (strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'G') ? '' : 'item-no-options';
              ?>
              <tr
                class="<?php echo ((int) $it['qty'] > 1 ? 'qty-warning-row' : ''); ?> item-info-row <?= $itemTypeClass ?> <?= $noOptionsClass ?> <?= $seatPatchGroupClass ?>"
                data-item-type="<?php echo h($it['item_type_code'] ?? ''); ?>">
                <td class="text-center" style="width:50px;">
                  <?php
                  $assignedRaw = trim((string) ($it['item_assigned_users'] ?? ''));
                  $itemAssignedRaw = trim((string) ($it['item_assigned_users_raw'] ?? ''));
                  $itemAssigned = [];
                  $realItemAssigned = [];

                  if ($assignedRaw !== '') {
                    foreach (explode(';;', $assignedRaw) as $part) {
                      $bits = explode('|', $part);
                      if (count($bits) >= 3) {
                        $itemAssigned[] = [
                          'id' => (int) $bits[0],
                          'name' => $bits[1],
                          'photo' => $bits[2],
                          'assignment_id' => (int) ($bits[3] ?? 0),
                          'item_assignment_id' => (int) ($bits[4] ?? 0),
                          'assignment_role' => strtoupper((string) ($bits[5] ?? 'WORKER')),
                        ];
                      }
                    }
                  }

                  if ($itemAssignedRaw !== '') {
                    foreach (explode(';;', $itemAssignedRaw) as $part) {
                      $bits = explode('|', $part);
                      if (count($bits) >= 3) {
                        $realItemAssigned[] = [
                          'id' => (int) $bits[0],
                          'name' => $bits[1],
                          'photo' => $bits[2],
                          'assignment_id' => (int) ($bits[3] ?? 0),
                          'item_assignment_id' => (int) ($bits[4] ?? 0),
                          'assignment_role' => strtoupper((string) ($bits[5] ?? 'WORKER')),
                        ];
                      }
                    }
                  }

                  $currentUserId = (int) ($_SESSION['user_id'] ?? 0);
                  $currentUserAssignedToItem = false;

                  foreach ($itemAssigned as $a) {
                    if ((int) $a['id'] === $currentUserId) {
                      $currentUserAssignedToItem = true;
                      break;
                    }
                  }

                  $itemType = strtoupper((string) ($it['item_type_code'] ?? ''));
                  $userDpt = (int) ($_SESSION['dpt'] ?? 0);

                  $dptItemMap = [
                    2 => 'G',
                    6 => 'P',
                    8 => 'S',
                    9 => 'F',
                  ];

                  $canAssignThisItem = false;

                  if (isset($dptItemMap[$userDpt]) && $dptItemMap[$userDpt] === $itemType) {
                    if ($ordersCanManage) {
                      $canAssignThisItem = true;
                    } else {
                      $deptRoleMap = [
                        2 => ['PRIMARY_GRAPHICS', 'COLLAB_GRAPHICS'],
                        6 => ['PRIMARY_PLASTICS', 'COLLAB_PLASTICS'],
                        8 => ['PRIMARY_SEATCOVER', 'COLLAB_SEATCOVER'],
                        9 => ['PRIMARY_FITTING', 'COLLAB_FITTING'],
                      ];

                      $allowedRoles = $deptRoleMap[$userDpt] ?? [];

                      if ($allowedRoles) {
                        $stmtPerm = $conn->prepare("
                        SELECT 1
                        FROM order_assignments
                        WHERE order_id = ?
                          AND employee_id = ?
                          AND role IN ('" . implode("','", array_map([$conn, 'real_escape_string'], $allowedRoles)) . "')
                          AND removed_at IS NULL
                        LIMIT 1
                      ");
                        $stmtPerm->bind_param('ii', $orderId, $currentUserId);
                        $stmtPerm->execute();
                        $canAssignThisItem = (bool) $stmtPerm->get_result()->fetch_row();
                        $stmtPerm->close();
                      }
                    }
                  }
                  $itemTypePrimaryRoleMap = [
                    'G' => 'PRIMARY_GRAPHICS',
                    'P' => 'PRIMARY_PLASTICS',
                    'T' => 'PRIMARY_PLASTICS',
                    'M' => 'PRIMARY_PLASTICS',
                    'S' => 'PRIMARY_SEATCOVER',
                    'F' => 'PRIMARY_FITTING',
                  ];
                  $itemTypeDeptCodeMap = [
                    'G' => 'GRAPHICS',
                    'P' => 'PLASTICS',
                    'T' => 'PLASTICS',
                    'M' => 'PLASTICS',
                    'S' => 'SEATCOVER',
                    'F' => 'FITTING',
                  ];

                  $currentDeptPrimaryRole = $itemTypePrimaryRoleMap[$itemType] ?? '';
                  $currentDeptCode = $itemTypeDeptCodeMap[$itemType] ?? '';
                  $currentUserCanPersonalOrders = $currentUserHasPersonalOrders;

                  $canTakeOrderFromDetail = (
                    $currentDeptPrimaryRole !== ''
                    && (
                      $ordersCanManageFinancials
                      || ($itemType === 'F' && $currentUserCanPersonalOrders)
                      || (isset($dptItemMap[$userDpt]) && $dptItemMap[$userDpt] === $itemType)
                    )
                  );
                  ?>

                  <div class="d-flex justify-content-center align-items-center flex-wrap" style="gap:4px;">
                    <?php foreach ($itemAssigned as $a): ?>
                      <?php
                      $name = trim((string) $a['name']);
                      $photo = trim((string) $a['photo']);
                      $assignmentRole = strtoupper((string) ($a['assignment_role'] ?? 'WORKER'));
                      $assignmentRoleLabel = $assignmentRole === 'PREPARED'
                        ? 'Scanned Out / Prepared'
                        : ($assignmentRole === 'CHECKED' ? 'Ready / Checked' : 'Assigned');
                      $assignmentRoleMark = $assignmentRole === 'PREPARED'
                        ? 'S'
                        : ($assignmentRole === 'CHECKED' ? 'R' : '');

                      $initials = '';
                      foreach (preg_split('/\s+/', $name) as $p) {
                        if ($p !== '') {
                          $initials .= mb_strtoupper(mb_substr($p, 0, 1));
                        }
                      }
                      $initials = mb_substr($initials, 0, 2);

                      $removeAssignmentKind = 'item';
                      $removeAssignmentId = (int) ($a['item_assignment_id'] ?? 0);
                      $removeOrderAssignmentId = $removeAssignmentId > 0 ? 0 : (int) ($a['assignment_id'] ?? 0);
                      $canRemoveThisAssignment = (
                        ($removeAssignmentId > 0 || $removeOrderAssignmentId > 0)
                        && (
                          $ordersCanManage
                          || (int) $a['id'] === $currentUserId
                        )
                      );
                      ?>

                      <span class="assigned-avatar-wrap">

                        <?php if ($photo !== ''): ?>
                          <img src="images/<?= h($photo) ?>" class="img-circle elevation-2"
                            style="width:28px; height:28px; object-fit:cover;" title="<?= h($name . ' — ' . $assignmentRoleLabel) ?>">
                        <?php else: ?>
                          <span class="badge badge-secondary"
                            style="width:28px; height:28px; line-height:28px; border-radius:50%;" title="<?= h($name . ' — ' . $assignmentRoleLabel) ?>">
                            <?= h($initials ?: '?') ?>
                          </span>
                        <?php endif; ?>

                        <?php if ($assignmentRoleMark !== ''): ?>
                          <span title="<?= h($assignmentRoleLabel) ?>"
                            style="position:absolute; right:-4px; bottom:-5px; min-width:14px; height:14px; padding:0 3px; border-radius:7px; background:<?= $assignmentRole === 'CHECKED' ? '#28a745' : '#17a2b8' ?>; color:#fff; border:1px solid #25313d; font-size:8px; font-weight:800; line-height:12px; text-align:center;">
                            <?= h($assignmentRoleMark) ?>
                          </span>
                        <?php endif; ?>

                        <?php if ($canRemoveThisAssignment): ?>
                          <button type="button" class="btn-remove-assignment btn-remove-item-assignment"
                            data-assignment-id="<?= $removeAssignmentId ?>"
                            data-assignment-kind="<?= h($removeAssignmentKind) ?>"
                            data-order-assignment-id="<?= $removeOrderAssignmentId ?>"
                            data-item-id="<?= (int) $it['id'] ?>"
                            title="<?= ((int) $a['id'] === $currentUserId ? 'Remove my assignment' : 'Remove assignment') ?>">
                            ×
                          </button>
                        <?php endif; ?>

                      </span>
                    <?php endforeach; ?>

                    <?php if ($canTakeOrderFromDetail && empty($realItemAssigned)): ?>
                      <button type="button" class="btn btn-sm btn-warning btn-take-order px-2 py-1"
                        style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:8px; letter-spacing:.3px;"
                        data-order-id="<?= (int) $orderId ?>" data-dept-code="<?= h($currentDeptCode) ?>"
                        data-item-id="<?= (int) $it['id'] ?>"
                        title="Take this item for my department">
                        TAKE
                      </button>
                    <?php endif; ?>
                  </div>
                </td>

                <td class="text-center" style="width:40px;">
                  <?php echo item_type_category_badge($it, $order, $addr, $orderCountry, $manualTypes ?: $orderTrafficTypes, $fittingLabelNote); ?>
                </td>

                <td style="min-width:180px;">
                  <?php if ($ordersCanManage): ?>
                    <input class="form-control form-control-sm item-title mb-1"
                      value="<?php echo h($it['title'] ?? ''); ?>">
                  <?php else: ?>
                    <?php echo h($it['title'] ?? ''); ?>
                  <?php endif; ?>
                  <input type="hidden" class="item-label" value="<?php echo h($it['custom_label'] ?? ''); ?>">
                  <?php
                  $displaySku = trim((string) ($it['sku'] ?? ''));
                  $displayLabel = trim((string) ($it['custom_label'] ?? ''));
                  $displayMetaParts = [];
                  if (!$ordersCanManage && $displaySku !== '') {
                    $displayMetaParts[] = $displaySku;
                  }
                  if ($displayLabel !== '' && ($displaySku === '' || strcasecmp($displaySku, $displayLabel) !== 0)) {
                    $displayMetaParts[] = $displayLabel;
                  }
                  ?>
                  <?php if ($ordersCanManage): ?>
                    <div class="input-group input-group-sm mt-1">
                      <div class="input-group-prepend">
                        <span class="input-group-text bg-secondary border-secondary text-light">SKU</span>
                      </div>
                      <input type="text" class="form-control form-control-sm item-sku"
                        value="<?php echo h($displaySku); ?>" placeholder="SKU">
                    </div>
                  <?php else: ?>
                    <input type="hidden" class="item-sku" value="<?php echo h($displaySku); ?>">
                  <?php endif; ?>
                  <?php if (!empty($displayMetaParts)): ?>
                    <div class="small text-muted">
                      <?= h(implode(' | ', $displayMetaParts)); ?>
                    </div>
                  <?php endif; ?>
                </td>


                <td style="width:80px;">
                  <?php if ($ordersCanManage): ?>
                    <input type="number" class="form-control form-control-sm item-qty"
                      value="<?php echo (int) $it['qty']; ?>" min="1">
                  <?php else: ?>
                    <?php echo (int) $it['qty']; ?>
                  <?php endif; ?>
                </td>

                <?php if ($ordersCanManage): ?>
                  <td style="width:90px;<?= $ordersCanManage ? '' : ' display:none;' ?>">
                    <?php if ($ordersCanManage): ?>
                      <div class="input-group input-group-sm">
                        <input type="number" class="form-control form-control-sm item-unit-price"
                          value="<?php echo $it['unit_price'] !== null ? number_format((float) $it['unit_price'], 2, '.', '') : ''; ?>"
                          min="0" step="0.01" placeholder="0.00">
                      </div>
                    <?php else: ?>
                      <?php echo $it['unit_price'] !== null ? number_format((float) $it['unit_price'], 2, '.', '') : '—'; ?>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>

                <td style="min-width:220px; display:none;">
                  <input type="text" class="form-control form-control-sm item-waiting-note"
                    data-item-id="<?= (int) $it['id'] ?>" value="<?= h($it['waiting_note'] ?? '') ?>"
                    placeholder="Na čo čakáme?">


                  <input type="date" class="form-control form-control-sm mt-1 item-expected-date"
                    data-item-id="<?= (int) $it['id'] ?>" value="<?= h($it['expected_date'] ?? '') ?>">
                </td>

                <td style="display:none;">
                  <?php
                  $type = strtoupper((string) ($it['item_type_code'] ?? ''));

                  $statusLabels = ordersGetItemStatusLabelsForItem($conn, $it, true);
                  $statuses = array_keys($statusLabels);

                  // Prazdny/legacy 'NEW' status uz nie je definovany v controlls.php.
                  // Namiesto pevneho stringu 'NEW' pouzijeme prvy (najnizsi sort_order)
                  // aktivny status pre dany department ako default.
                  $defaultStatus = $statuses[0] ?? 'NEW';
                  $rawStatus = strtoupper(trim((string) ($it['item_status'] ?? '')));
                  $currentStatus = ($rawStatus !== '' && $rawStatus !== 'NEW') ? $rawStatus : $defaultStatus;

                  if (!in_array($currentStatus, $statuses, true)) {
                    $statuses[] = $currentStatus;
                  }
                  ?>

                  <select class="form-control form-control-sm item-status-select" data-item-id="<?= (int) $it['id'] ?>">
                    <?php foreach ($statuses as $s): ?>
                      <option value="<?= h($s) ?>" <?= ($currentStatus === $s ? 'selected' : '') ?>>
                        <?= h($statusLabels[$s] ?? str_replace('_', ' ', $s)) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <?php
                $productUrl = itemProductUrl($order, $it, $dpt === 6 && $orderHasPlasticsCategory);
                // --- Printing settings (stored in internal_options_json) ---
                $internalOptRaw = (string) ($it['internal_options_json'] ?? '{}');
                if (trim($internalOptRaw) === '')
                  $internalOptRaw = '{}';
                $internalOptArr = json_decode($internalOptRaw, true);
                if (!is_array($internalOptArr))
                  $internalOptArr = [];
                // Also read base-material / graphics-finish from options_json
                $extOptArr = jsonDecodeAssocSafe((string) ($it['options_json'] ?? '{}'));
                $customItemFallback = orderDetailCustomItemFallbackForItem($customItemOptionFallbacks, $it);
                if ($customItemFallback) {
                  $extOptArr = orderDetailMergeCustomPrintFallbackOptions($extOptArr, $internalOptArr, $customItemFallback);
                }
                $orderSourceCodeUpper = strtoupper(trim((string) ($order['source_code'] ?? '')));
                $canSetMissingCategoryInfo = in_array($orderSourceCodeUpper, ['CUSTOM', 'EBAY', 'MX_LOCKER', 'MXLOCKER'], true)
                  || strpos($orderSourceCodeUpper, 'EBAY') !== false;

                $printPrinter = (string) ($internalOptArr['_printer'] ?? '');
                $printMaterial = productSpecValueFromKeys($internalOptArr, ['_print_material']);
                if ($printMaterial === '') {
                  $printMaterial = productSpecValueFromKeys($extOptArr, ['base-material', 'base_material', 'material', 'graphics-material', 'graphics_material']);
                }
                $printFinish = productSpecValueFromKeys($internalOptArr, ['_print_finish']);
                if ($printFinish === '') {
                  $printFinish = productSpecValueFromKeys($extOptArr, ['graphics-finish', 'graphics_finish', 'finish']);
                }
                $printGrip = (string) ($internalOptArr['_print_grip'] ?? ($extOptArr['grip'] ?? ''));
                $printTrSwingarms = (string) ($internalOptArr['_print_tr_swingarms'] ?? ($extOptArr['tr-swingarms'] ?? $extOptArr['tr_swingarms'] ?? ''));
                $isGraphicsItem = (strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'G');
                $isSeatCoverItem = (strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'S');
                $isPatchItem = (($extOptArr['_auto_generated'] ?? '') === 'SEAT_PATCH_AUTO_GRAPHICS');
                // Upsellové auto-generated položky nemajú options formulár
                $hasOptionsForm = dept_has_options_form($it['options_json'] ?? null);
                // Subcategory z internal_options_json (nastavená pri importe)
                $itemSubcat = productSpecGraphicsSubcategoryFromItemData(
                  (string) ($internalOptArr['_subcat'] ?? ''),
                  (string) ($it['custom_label'] ?? ''),
                  (string) ($it['sku'] ?? '')
                );
                if ($itemSubcat === '' && strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'M') {
                  $itemSubcat = 'MOTO_CARPET';
                }
                // Patch je auto-generated grafika zo Seat Cover — nedá sa poznať
                // podľa custom_label prefixu, preto sa priraďuje natvrdo podľa tagu.
                if ($isPatchItem) {
                  $itemSubcat = 'SEAT_PATCH';
                }
                // editaciu môže urobiť ktokoľvek z grafiky alebo admin, aby sa dali nastaviť tlačiarne aj pre iné oddelenia.
                $canEditPrint = auth_can('orders.work');
                $itemSpecDepartment = productSpecDepartmentForItem($it);
                $itemProductSpecFields = [];
                $showItemProductSpecRow = false;
                $itemProductNoteFields = [];
                $itemProductNoteTypesByKey = [];
                $descriptionJob = $itemSpecDepartment === 'G' && isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$itemSubcat]);
                $shouldRenderProductSpecFields = $hasOptionsForm || $itemSpecDepartment === 'F';
                if ($itemSpecDepartment !== '') {
                  $productSpecDefinitions = productSpecFieldDefinitions($conn, $itemSpecDepartment);
                  if ($descriptionJob) {
                    $productSpecDefinitions = productSpecGraphicsDescriptionFields($productSpecDefinitions);
                  }
                  foreach ($productSpecDefinitions as $productSpecDefinition) {
                    $fieldMeta = productSpecFieldMeta($productSpecDefinition);

                    // Žiadne source-specific filtrovanie.
                    // Zobraz iba to, čo je aktívne v controlls.php / product_spec_options.

                    $fieldSubcategory = productSpecGraphicsSubcategoryFromSpecKey(
                      (string) ($fieldMeta['spec_key'] ?? ''),
                      (string) ($fieldMeta['department'] ?? $itemSpecDepartment)
                    );
                    $fieldAppliesToSubcategories = (int) ($fieldMeta['apply_to_subcategories'] ?? 0) === 1;

                    if ($itemSpecDepartment === 'G' && $itemSubcat !== '' && !$descriptionJob) {
                      if ($fieldSubcategory === '' && !$fieldAppliesToSubcategories) {
                        continue;
                      }
                    }

                    if ($fieldSubcategory !== '' && $fieldSubcategory !== $itemSubcat) {
                      continue;
                    }

                    $noteType = orderDetailProductNoteType($fieldMeta['spec_key'])
                      ?: orderDetailProductNoteType($fieldMeta['source_key'])
                      ?: orderDetailProductNoteType($fieldMeta['label']);
                    if ($noteType !== '') {
                      $itemProductNoteFields[$noteType][] = $fieldMeta;
                      foreach (array_merge($fieldMeta['source_keys'], [$fieldMeta['internal_key']]) as $noteKey) {
                        $itemProductNoteTypesByKey[productSpecNormalizeKey($noteKey)] = $noteType;
                      }
                      continue;
                    }
                    if (!$shouldRenderProductSpecFields) {
                      continue;
                    }

                    $fieldMeta['current_value'] = productSpecFieldCurrentValue($fieldMeta, $extOptArr, $internalOptArr, (string) ($order['source_code'] ?? ''), $orderBuyerNote, $sourceMeta, (string) ($it['title'] ?? ''));
                    $fieldMeta['has_any_value'] = productSpecFieldHasAnyValue($fieldMeta, $extOptArr, $internalOptArr);

                    $fieldRole = productSpecFieldRole($fieldMeta);
                    if ($fieldMeta['current_value'] !== '') {
                      if ($fieldRole === 'material') {
                        $printMaterial = $fieldMeta['current_value'];
                      } elseif ($fieldRole === 'finish') {
                        $printFinish = $fieldMeta['current_value'];
                      } elseif ($fieldRole === 'grip') {
                        $printGrip = $fieldMeta['current_value'];
                      } elseif ($fieldRole === 'tr_swingarms') {
                        $printTrSwingarms = $fieldMeta['current_value'];
                      } elseif ($fieldRole === 'printer') {
                        $printPrinter = $fieldMeta['current_value'];
                      }
                    }

                    if ($fieldMeta['has_any_value']) {
                      $showItemProductSpecRow = true;
                    }

                    $itemProductSpecFields[] = $fieldMeta;
                  }
                  usort($itemProductSpecFields, function (array $a, array $b): int {
                    $ao = (int) ($a['field_sort_order'] ?? 999);
                    $bo = (int) ($b['field_sort_order'] ?? 999);

                    if ($ao !== $bo) {
                      return $ao <=> $bo;
                    }

                    return strcmp((string) ($a['spec_key'] ?? ''), (string) ($b['spec_key'] ?? ''));
                  });
                  // Druhý riadok zobraz vždy, keď pre department existuje aspoň
                  // jeden definovaný formulárový prvok — aj keď ešte nemá hodnotu.
                  if (!empty($itemProductSpecFields)) {
                    $showItemProductSpecRow = true;
                  }
                }

                if (!ordersIsDiscountItem($it)) {
                  $productionDescription = $descriptionJob
                    ? productSpecValueFromKeys($extOptArr, [PRODUCT_SPEC_PRODUCTION_DESCRIPTION_KEY])
                    : '';
                  if ($productionDescription !== '') {
                    $itemTitle = trim((string) ($it['title'] ?? ''));
                    if ($itemTitle === '') {
                      $itemTitle = 'Item #' . (int) $it['id'];
                    }
                    $subcategoryLabel = GRAPHICS_DESCRIPTION_SUBCATEGORIES[$itemSubcat];
                    // Keep the description tied to the item when the order's Scrub Note is edited.
                    $productNoteBlocks[] = "$itemTitle · $subcategoryLabel\n$productionDescription";
                  }
                  $itemProductNotes = orderDetailItemProductNotes($extOptArr, $internalOptArr, $itemProductNoteTypesByKey);
                  if ($shouldRenderProductSpecFields) {
                    foreach ($itemProductNoteFields as $noteType => $noteFields) {
                      if (isset($itemProductNotes[$noteType])) {
                        continue;
                      }
                      foreach ($noteFields as $noteField) {
                        $itemProductNotes[$noteType][] = productSpecFieldCurrentValue($noteField, $extOptArr, $internalOptArr,
                          (string) ($order['source_code'] ?? ''), $orderBuyerNote, $sourceMeta, (string) ($it['title'] ?? ''));
                      }
                    }
                  }
                  foreach ($itemProductNotes as $noteType => $noteValues) {
                    if ($noteType === 'Scrub Note' && $storedProductScrubNote !== null) {
                      continue;
                    }
                    foreach ($noteValues as $noteValue) {
                      if ($noteType === 'Scrub Note' && $productionDescription !== '' && trim($noteValue) === $productionDescription) {
                        continue;
                      }
                      orderDetailAddProductNote($productNotes, $noteType, $noteValue);
                    }
                  }
                }

                // ── Category Info (Shoptet) ─────────────────
                // options_json môže mať kľúč "category" vo formáte "Suzuki | DR-Z400 | 1999-2024 | CPM8"
                // alebo kombináciu polí brand/model/year + design_code
                // Platí pre všetky departmenty/typy položiek, nielen Graphics (G).
                $gCategoryRaw = '';
                $gCategoryBrand = '';
                $gCategoryModelYear = '';
                $gCategoryCode = '';
                $gCategoryEditBrand = trim((string) optionValue($extOptArr, ['category_brand', 'brand', 'Brand', 'bike-brand', 'manufacturer', 'Manufacturer']));
                $gCategoryEditModel = trim((string) optionValue($extOptArr, ['category_model', 'model', 'Model', 'bike-model', 'Bike', 'bike']));
                $gCategoryEditYear = trim((string) optionValue($extOptArr, ['category_year_range', 'year', 'Year', 'bike-year', 'model-year', 'Year Range']));
                $gCategoryEditCode = trim((string) optionValue($extOptArr, ['category_modelcode', 'modelcode', 'design_code', 'design-code', 'category_code', 'model_code', 'sku-code']));
                $gCategoryEditInfo = ''; {
                  // Hľadáme category v rôznych kľúčoch options_json — Shoptet používa rôzne konvencie
                  $catCandidates = [
                    'Category Info',
                    'category_info',
                    'category-info',
                    'category info',
                    'category',
                    'Category',
                    'bike-category',
                    'bike_category',
                    'model-category',
                    'model_category',
                    'product-category',
                    'variant',
                    'Variant',
                    'Varianta',
                    'varianta',
                    'bike',
                    'Bike',
                    'model',
                    'Model',
                  ];
                  foreach ($catCandidates as $ck) {
                    if (isset($extOptArr[$ck]) && is_string($extOptArr[$ck]) && trim($extOptArr[$ck]) !== '') {
                      $val = trim($extOptArr[$ck]);
                      // Chceme hodnoty ktoré obsahujú | separátor alebo vyzerajú ako kategória
                      if (strpos($val, '|') !== false) {
                        $gCategoryRaw = $val;
                        break;
                      }
                      // Inak ako fallback (ak nenájdeme s |, použijeme prvý neprázdny)
                      if ($gCategoryRaw === '') {
                        $gCategoryRaw = $val;
                      }
                    }
                  }

                  // Ak stále nič, skúsime poskladať z brand + model + year
                  if ($gCategoryRaw === '' || strpos($gCategoryRaw, '|') === false) {
                    $brandVal = $gCategoryEditBrand;
                    $modelVal = $gCategoryEditModel;
                    $yearVal = $gCategoryEditYear;
                    $codeVal = $gCategoryEditCode;
                    $parts = array_filter([$brandVal, $modelVal, $yearVal]);
                    if ($parts) {
                      $gCategoryRaw = implode(' | ', $parts) . ($codeVal !== '' ? ' | ' . $codeVal : '');
                    }
                  }

                  $gCategoryEditInfo = $gCategoryRaw;
                  if ($gCategoryRaw !== '') {
                    $editParts = array_values(array_filter(array_map('trim', explode('|', $gCategoryRaw)), function ($p) {
                      return $p !== '';
                    }));
                    if ($gCategoryEditBrand === '' && isset($editParts[0])) {
                      $gCategoryEditBrand = $editParts[0];
                    }
                    if ($gCategoryEditModel === '' && isset($editParts[1])) {
                      $gCategoryEditModel = $editParts[1];
                    }
                    if ($gCategoryEditYear === '' && isset($editParts[2])) {
                      $gCategoryEditYear = $editParts[2];
                    }
                    if ($gCategoryEditCode === '' && isset($editParts[3])) {
                      $gCategoryEditCode = $editParts[3];
                    }
                  }

                  $gCategoryDisplay = ordersCategoryDisplay($gCategoryRaw);
                  $gCategoryBrand = $gCategoryDisplay['brand'];
                  $gCategoryModelYear = $gCategoryDisplay['model_year'];
                  $gCategoryCode = $gCategoryDisplay['code'];
                }
                ?>

                <?php
                // ── Category Info stĺpec (Shoptet) ─────────────
                // Pre všetky typy položiek: zobraz dáta ak existujú, inak prázdnu bunku.
                ?>
                <td class="text-center g-cat-td">
                  <?php if (!$descriptionJob): ?>
                  <?php $hasCategoryDisplay = ($gCategoryBrand !== '' || $gCategoryModelYear !== '' || $gCategoryCode !== ''); ?>
                  <form class="order-item-category-info-form mb-0" data-order-id="<?= (int) $orderId ?>" data-item-id="<?= (int) $it['id'] ?>">
                    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
                    <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                    <input type="hidden" name="category_info" value="<?= h($gCategoryEditInfo) ?>">
                    <input type="hidden" name="category_brand" value="<?= h($gCategoryEditBrand) ?>">
                    <input type="hidden" name="category_model" value="<?= h($gCategoryEditModel) ?>">
                    <input type="hidden" name="category_year_range" value="<?= h($gCategoryEditYear) ?>">
                    <input type="hidden" name="category_modelcode" value="<?= h($gCategoryEditCode) ?>">
                    <?php if ($hasCategoryDisplay): ?>
                      <div class="g-cat-info" title="<?= h($gCategoryRaw) ?>">
                        <?php if ($gCategoryBrand !== ''): ?>
                          <span class="g-cat-main"><?= h($gCategoryBrand) ?></span>
                        <?php endif; ?>
                        <?php if ($gCategoryModelYear !== ''): ?>
                          <span class="g-cat-main"><?= h($gCategoryModelYear) ?></span>
                        <?php endif; ?>
                        <?php if ($gCategoryCode !== ''): ?>
                          <span class="g-cat-code"><a href="#"
                              title="Model kód: <?= h($gCategoryCode) ?>"><?= h($gCategoryCode) ?></a></span>
                        <?php endif; ?>
                      </div>
                      <button type="button" class="btn btn-xs btn-outline-info custom-category-info-trigger order-item-category-info-trigger mt-1" title="Change Brand, Model, Year range and Model Code">
                        <i class="fas fa-pencil-alt" aria-hidden="true"></i>
                      </button>
                    <?php else: ?>
                      <button type="button" class="btn btn-xs btn-outline-info custom-category-info-trigger order-item-category-info-trigger is-empty" title="Select Brand, Model, Year range and Model Code">
                        <span class="custom-category-info-text">Set Category</span>
                        <i class="fas fa-chevron-right ml-1" aria-hidden="true"></i>
                      </button>
                    <?php endif; ?>
                    <span class="small text-muted d-block mt-1 order-item-category-save-state" hidden></span>
                  </form>
                  <?php endif; ?>
                </td>

                <td style="display:none;"></td>

                <td class="text-center">
                  <?php if ($productUrl !== ''): ?>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Product URL actions">
                      <a href="<?= h($productUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info"
                        title="<?= h($productUrl) ?>">
                        <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                      </a>
                      <?php if ($ordersCanManage): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary btn-edit-product-url"
                          data-item-id="<?= (int) $it['id'] ?>" data-order-id="<?= (int) $orderId ?>"
                          data-current-url="<?= h($productUrl) ?>"
                          title="Edit product URL. Leave empty to use auto-generated SKU link."
                          aria-label="Edit product URL">
                          <i class="fas fa-pencil-alt" aria-hidden="true"></i>
                        </button>
                      <?php endif; ?>
                    </div>
                  <?php elseif ($ordersCanManage): ?>
                    <button type="button" class="btn btn-sm btn-outline-warning btn-set-product-url"
                      data-item-id="<?= (int) $it['id'] ?>" data-order-id="<?= (int) $orderId ?>"
                      data-current-url=""
                      title="Set product URL">
                      Set URL
                    </button>
                  <?php else: ?>
                    <span class="text-muted" style="font-size:11px;">-</span>
                  <?php endif; ?>
                </td>

                <?php
                $rawOptions = (string) ($it['options_json'] ?? '{}');
                $modalOptionsRaw = $extOptArr;
                if ($isPatchItem) {
                  $modalOptionsRaw = patchOptionsForModal($extOptArr);
                }
                $formattedOptions = jsonEncodeForModal($modalOptionsRaw);
                $formattedOptions = prepareOptionsJsonForModal($conn, $formattedOptions);
                $editableOptions = prepareEditableOptionsJsonForModal(jsonEncodeForModal($modalOptionsRaw));
                $productNoteOptionKeys = array_values(array_filter(array_keys($modalOptionsRaw),
                  static fn($key): bool => orderDetailProductNoteType((string) $key, $itemProductNoteTypesByKey) !== ''));
                $optionLabels = jsonEncodeForModal(optionLabelMapForModal(
                  $conn,
                  $modalOptionsRaw,
                  (string) ($it['item_type_code'] ?? ''),
                  $itemSubcat
                ));
                // Strip _printer/_print_material/_print_finish from modal display — they are shown separately
                $internalOptForModal = $internalOptArr;
                unset($internalOptForModal['_printer'], $internalOptForModal['_print_material'], $internalOptForModal['_print_finish'], $internalOptForModal['_print_grip'], $internalOptForModal['_print_tr_swingarms'], $internalOptForModal['_seat_cover_ops_confirmed']);
                $internalOptions = jsonEncodeForModal($internalOptForModal);
                $isManualItem = !empty($extOptArr['_manual']);
                $manualItemReason = $isManualItem ? trim((string) ($extOptArr['reason'] ?? '')) : '';
                ?>
                <td class="text-center">
                  <button type="button" class="btn btn-xs btn-outline-info btn-view-options"
                    data-item-id="<?= (int) $it['id'] ?>" data-options="<?= h($formattedOptions) ?>"
                    data-options-raw="<?= h($editableOptions) ?>"
                    data-product-note-option-keys="<?= h(jsonEncodeForModal($productNoteOptionKeys)) ?>"
                    data-option-labels="<?= h($optionLabels) ?>"
                    data-can-edit-options="<?= ($ordersCanManage ? '1' : '0') ?>"
                    data-internal-options="<?= h($internalOptions) ?>"
                    data-detail-title="<?= h($isPatchItem ? 'Patch Detail' : 'Product Detail') ?>"
                    data-description-job="<?= $descriptionJob ? '1' : '0' ?>"
                    data-source-code="<?= h((string) ($order['source_code'] ?? '')) ?>"
                    data-is-manual-item="<?= $isManualItem ? '1' : '0' ?>"
                    data-manual-reason="<?= h($manualItemReason) ?>"
                    data-is-graphics="<?= $isGraphicsItem ? '1' : '0' ?>" data-print-printer="<?= h($printPrinter) ?>"
                    data-print-material="<?= h($printMaterial) ?>" data-print-finish="<?= h($printFinish) ?>"
                    data-print-grip="<?= h($printGrip) ?>" data-print-tr-swingarms="<?= h($printTrSwingarms) ?>">
                    Detail
                  </button>
                </td>

                <td>
                  <?php
                  $type = strtoupper((string) ($it['item_type_code'] ?? ''));

                  $statusLabels = ordersGetItemStatusLabelsForItem($conn, $it, true);
                  $statuses = array_keys($statusLabels);

                  // Prazdny/legacy 'NEW' status uz nie je definovany v controlls.php.
                  // Namiesto pevneho stringu 'NEW' pouzijeme prvy (najnizsi sort_order)
                  // aktivny status pre dany department ako default.
                  $defaultStatus = $statuses[0] ?? 'NEW';
                  $rawStatus = strtoupper(trim((string) ($it['item_status'] ?? '')));
                  $currentStatus = ($rawStatus !== '' && $rawStatus !== 'NEW') ? $rawStatus : $defaultStatus;

                  if (!in_array($currentStatus, $statuses, true)) {
                    $statuses[] = $currentStatus;
                  }
                  ?>

                  <select class="form-control form-control-sm item-status-select" data-item-id="<?= (int) $it['id'] ?>">
                    <?php foreach ($statuses as $s): ?>
                      <option value="<?= h($s) ?>" <?= ($currentStatus === $s ? 'selected' : '') ?>>
                        <?= h($statusLabels[$s] ?? str_replace('_', ' ', $s)) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </td>

                <td style="min-width:120px;">
                  <div class="input-group input-group-sm mb-1">
                    <input type="text" class="form-control form-control-sm item-waiting-note"
                      data-item-id="<?= (int) $it['id'] ?>" value="<?= h($it['waiting_note'] ?? '') ?>"
                      placeholder="Na čo čakáme?">

                    <div class="input-group-append">
                      <button type="button" class="btn btn-outline-success btn-save-waiting"
                        data-item-id="<?= (int) $it['id'] ?>" title="Uložiť waiting">
                        <i class="fas fa-save"></i>
                      </button>
                    </div>
                  </div>

                  <input type="date" class="form-control form-control-sm item-expected-date"
                    data-item-id="<?= (int) $it['id'] ?>" value="<?= h($it['expected_date'] ?? '') ?>">
                </td>

                <?php if ($hasGraphicsTransferColumn): ?>
                  <td class="text-center" style="width:105px;">
                  <?php if ($isGraphicsItem): $transfer = $graphicsTransfers[(int)$it['id']] ?? null; ?>
                    <button type="button" class="btn btn-xs <?= $transfer ? 'btn-success' : 'btn-outline-info' ?> btn-transfer-graphics"
                      data-can-open="<?= auth_can('products.view') ? '1' : '0' ?>" data-item-id="<?= (int)$it['id'] ?>" data-order-id="<?= (int)$orderId ?>" data-csrf="<?= h($_SESSION['orders_transfer_csrf']) ?>"
                      <?= (!$ordersCanWork || !$graphicsTransfersReady || $transfer) ? 'disabled' : '' ?>
                      title="<?= $graphicsTransfersReady ? 'Send saved Graphics details to Transfer D-base' : 'Import product_builder_update_013.sql first' ?>">
                      <i class="fas <?= $transfer ? 'fa-check' : 'fa-share-square' ?>"></i> <?= $transfer ? 'Transferred' : 'Transfer' ?>
                    </button>
                    <small class="d-block text-muted graphics-transfer-state" role="status"><?= $transfer ? h(ucfirst($transfer['status'])) : '' ?></small>
                    <?php if ($transfer && auth_can('products.view')): ?><a href="index.php?page=product_transfers&amp;transfer=<?= (int)$transfer['id'] ?>" target="_blank" rel="noopener" class="small">Transfer D-base <i class="fas fa-external-link-alt"></i></a><?php endif; ?>
                  <?php endif; ?>
                  </td>
                <?php endif; ?>
                <td class="text-center" style="display:none;">
                  <?php
                  $itTypeRtp = strtoupper(trim((string) ($it['item_type_code'] ?? '')));
                  if ($itTypeRtp === 'G'):
                    // label_rtp.php načíta všetko z DB — stačí item_id
                    $rtpUrl = LABEL_BASE_PATH . 'label_rtp.php?item_id=' . (int) $it['id'];
                    ?>
                    <a href="<?= h($rtpUrl) ?>" target="_blank" rel="noopener" class="btn btn-xs btn-outline-warning"
                      title="RTP info prúžok pre grafika">RTP</a>
                  <?php else: ?>
                    <span class="text-muted" style="font-size:11px;">—</span>
                  <?php endif; ?>
                </td>

                <?php if ($ordersCanManage): ?>
                  <td class="text-center" style="width:40px;">
                    <button type="button" class="btn btn-xs btn-outline-success btn-save-item"
                      data-id="<?php echo (int) $it['id']; ?>" data-order-id="<?php echo (int) $orderId; ?>">
                      Save
                    </button>
                  </td>

                  <td class="text-center" style="width:40px;">
                    <button type="button" class="btn btn-xs btn-outline-danger btn-delete-order-item"
                      data-item-id="<?php echo (int) $it['id']; ?>" data-order-id="<?php echo (int) $orderId; ?>">
                      Delete
                    </button>
                  </td>
                <?php endif; ?>
              </tr>

              <?php if ($showItemProductSpecRow && !empty($itemProductSpecFields)): ?>
                <?php
                $itemProductSpecMainFields = [];
                $itemProductSpecTextFields = [];

                foreach ($itemProductSpecFields as $itemSpecField) {

                  $isTextareaField = (
                      (string) ($itemSpecField['render'] ?? '') === 'textarea'
                  );

                  if ($isTextareaField) {
                      $itemProductSpecTextFields[] = $itemSpecField;
                  } else {
                      $itemProductSpecMainFields[] = $itemSpecField;
                  }
                }

                $renderProductSpecFieldsRow = function (array $fieldsForRow) use ($conn, $it, $ordersCanManage): void {
                  foreach ($fieldsForRow as $itemSpecField): ?>
                    <?php
                    $fieldWrapperClass = (string) ($itemSpecField['wrapper_class'] ?? '');
                    $fieldRole = productSpecFieldRole($itemSpecField);
                    $isGraphicsItem = strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'G';
                    $isSeatCoverItem = strtoupper(trim((string) ($it['item_type_code'] ?? ''))) === 'S';
                    $fieldCurrentValue = strtolower(trim((string) ($itemSpecField['current_value'] ?? '')));
                    if (
                      (
                        ($isGraphicsItem && in_array($fieldRole, ['grip', 'tr_swingarms'], true))
                        || ($isSeatCoverItem && in_array($fieldRole, ['waterproof_seams', 'printed_ribs'], true))
                      )
                      && $fieldCurrentValue !== ''
                      && !in_array($fieldCurrentValue, ['select', 'select...'], true)
                    ) {
                      $fieldWrapperClass .= ' product-spec-state-attention';
                    }
                    ?>
                    <label class="<?= h($fieldWrapperClass) ?>">
                      <span class="product-spec-label-title"><?= h($itemSpecField['label']) ?></span>
                      <?php
                      $fieldSourceKeyNormalized = productSpecNormalizeKey((string) ($itemSpecField['source_key'] ?? ''));

                      $isUserEditableTextField = (
                        $itemSpecField['field_type'] === 'text'
                        && in_array($fieldSourceKeyNormalized, ['note'], true)
                      );

                      $isAdminTextEditor = (
                        $itemSpecField['field_type'] === 'text'
                        && ($ordersCanManage || $isUserEditableTextField)
                      );

                      $isUserTextBlock = (
                        $itemSpecField['field_type'] === 'text'
                        && !$isAdminTextEditor
                      );

                      $sharedFieldAttrs = ' data-item-id="' . (int) $it['id'] . '"'
                        . (!empty($itemSpecField['write_source_key']) && $itemSpecField['source_key'] !== '' ? ' data-source-key="' . h($itemSpecField['source_key']) . '"' : '')
                        . ' data-field-type="' . h($itemSpecField['field_type']) . '"'
                        . ($itemSpecField['internal_key'] !== '' ? ' data-internal-key="' . h($itemSpecField['internal_key']) . '"' : '');
                      ?>
                      <?php if ($itemSpecField['render'] === 'autocomplete'): ?>
                        <div class="position-relative">
                          <input type="text" class="form-control form-control-sm print-ac-input item-product-spec-field"
                            <?= $sharedFieldAttrs ?> data-ac-key="<?= h($itemSpecField['autocomplete_key']) ?>"
                            value="<?= h($itemSpecField['current_value']) ?>"
                            placeholder="<?= h($itemSpecField['placeholder']) ?>">
                          <div class="print-ac-dropdown" style="display:none;"></div>
                        </div>
                      <?php elseif ($isUserTextBlock): ?>
                        <?php $userTextValue = trim((string) ($itemSpecField['current_value'] ?? '')); ?>
                        <div class="g-opt-note-display"><?= $userTextValue !== '' ? h($userTextValue) : '<span class="text-muted">&mdash;</span>' ?></div>
                      <?php elseif ($itemSpecField['render'] === 'textarea' || $isAdminTextEditor): ?>          <?php $textareaValue = trim((string) ($itemSpecField['current_value'] ?? '')); ?><textarea
                          class="form-control form-control-sm <?= h($itemSpecField['control_class']) ?>" <?= $sharedFieldAttrs ?>
                          placeholder="<?= h($itemSpecField['placeholder']) ?>"
                          rows="1"><?= h($textareaValue) ?></textarea><?php else: ?>
                        <?=
                          renderProductSpecField(
                            $conn,
                            $itemSpecField['spec_key'],
                            (string) $itemSpecField['current_value'],
                            $itemSpecField['fallback_options'],
                            $itemSpecField['control_class'],
                            $sharedFieldAttrs,
                            (string) $itemSpecField['empty_label']
                          );
                        ?>
                      <?php endif; ?>
                    </label>
                  <?php endforeach;
                };
                ?>

                <?php if (!empty($itemProductSpecMainFields)): ?>
                  <tr class="g-item-options-row <?= $itemTypeClass ?> <?= $seatPatchGroupClass ?>" data-item-id="<?= (int) $it['id'] ?>">
                    <td colspan="99" style="padding:5px 8px 7px; border-top:none !important;">
                      <div class="g-options-bar">
                        <?php $renderProductSpecFieldsRow($itemProductSpecMainFields); ?>
                      </div>
                    </td>
                  </tr>
                <?php endif; ?>

                <?php if (!empty($itemProductSpecTextFields)): ?>
                  <tr class="g-item-options-row g-item-text-options-row <?= $itemTypeClass ?> <?= $seatPatchGroupClass ?>"
                    data-item-id="<?= (int) $it['id'] ?>">
                    <td colspan="99" style="padding:5px 8px 7px; border-top:none !important;">
                      <div class="g-options-bar g-text-options-bar">
                        <?php $renderProductSpecFieldsRow($itemProductSpecTextFields); ?>
                      </div>
                    </td>
                  </tr>
                <?php endif; ?>
              <?php endif; ?>
              <tr class="item-spacer-row" aria-hidden="true">
                <td colspan="99"
                  style="height:6px; padding:0 !important; border:none !important; background:transparent !important;">
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php
        orderDetailAddProductNote($productNotes, 'Buyer Note', $orderBuyerNote);
        $generalProductNoteText = orderDetailProductNoteText($productNotes);
        if ($generalProductNoteText !== '') {
          $productNoteBlocks[] = $generalProductNoteText;
        }
        $productNoteText = implode("\n\n", $productNoteBlocks);
        $productScrubNoteText = $storedProductScrubNote ?? implode("\n\n", array_column(
          array_filter($productNotes, static fn(array $note): bool => isset($note['types']['Scrub Note'])), 'text'
        ));
        ?>
        <div class="form-group mt-3" data-product-note data-order-id="<?= $orderId ?>"<?php if ($ordersCanManage): ?>
          data-csrf-token="<?= h($_SESSION['orders_product_scrub_note_csrf']) ?>"
          data-scrub-note-value="<?= h($productScrubNoteText) ?>"<?php endif; ?>>
          <div class="d-flex align-items-center flex-wrap mb-2" style="gap:.5rem;">
            <label for="order-product-note-<?= $orderId ?>" class="mb-0" data-product-note-label>Product Note</label>
            <?php if ($ordersCanManage): ?>
              <button type="button" class="btn btn-sm btn-outline-info" data-edit-scrub-note>Edit Scrub Note</button>
              <div data-scrub-note-actions hidden>
                <button type="button" class="btn btn-sm btn-success" data-save-scrub-note>Save Scrub Note</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-cancel-scrub-note>Cancel</button>
              </div>
            <?php endif; ?>
          </div>
          <textarea id="order-product-note-<?= $orderId ?>" class="form-control" rows="<?= max(3, min(10, substr_count($productNoteText, "\n") + 1)) ?>"
            data-product-note-text readonly placeholder="No product notes."><?= h($productNoteText) ?></textarea>
          <?php if ($ordersCanManage): ?>
            <div class="small mt-1" data-scrub-note-feedback role="status" aria-live="polite" hidden></div>
          <?php endif; ?>
        </div>
        <?php if ($ordersCanManage): ?>
          <h6 class="text-muted mb-2 mt-3">Items</h6>
          <?php
          $manualAllowedTypes = [
            'G' => 'Graphics',
            'P' => 'Plastics',
            'S' => 'Seat Cover',
            'F' => 'Fitting',
            'T' => 'Accessories',
            'M' => 'Misc / Upsell',
          ];
          $manualGraphicsSubcategoryLabels = manualItemGraphicsSubcategoryLabels();
          $manualBuilderStatusMap = [];
          foreach ($manualAllowedTypes as $manualTypeCode => $manualTypeLabel) {
            $manualStatusScopes = $manualTypeCode === 'G' ? array_merge([''], array_keys($manualGraphicsSubcategoryLabels)) : [''];
            foreach ($manualStatusScopes as $manualStatusSubcategory) {
              $manualStatusItem = [
                'item_type_code' => $manualTypeCode,
                'sku' => 'MANUAL',
                'custom_label' => '',
                'options_json' => '{}',
                'internal_options_json' => json_encode(['_subcat' => (string) $manualStatusSubcategory], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
              ];
              $manualStatusMapKey = $manualTypeCode . '|' . strtoupper((string) $manualStatusSubcategory);
              foreach (ordersGetItemStatusDefinitionsForItem($conn, $manualStatusItem, true) as $manualStatusCode => $manualStatusMeta) {
                $manualBuilderStatusMap[$manualStatusMapKey][$manualStatusCode] = [
                  'label' => (string) ($manualStatusMeta['label'] ?? $manualStatusCode),
                  'color' => (string) ($manualStatusMeta['color'] ?? ''),
                ];
              }
            }
          }
          $manualBuilderDepartments = ['G' => 'G', 'P' => 'P', 'S' => 'S', 'F' => 'F'];
          $manualCategoryDefaults = [
            'category_info' => '',
            'category_brand' => '',
            'category_model' => '',
            'category_year_range' => '',
            'category_modelcode' => '',
          ];
          foreach ($items as $manualCategorySourceItem) {
            $candidateCategory = orderDetailCategoryFieldsFromOptions(jsonDecodeAssocSafe((string) ($manualCategorySourceItem['options_json'] ?? '{}')));
            if (trim((string) ($candidateCategory['category_info'] ?? '')) !== '') {
              $manualCategoryDefaults = $candidateCategory;
              break;
            }
          }
          $manualCategoryDefaultInfo = trim((string) ($manualCategoryDefaults['category_info'] ?? ''));
          ?>
          <form class="manual-add-item-form mb-3" data-order-id="<?php echo (int) $orderId; ?>">
            <input type="hidden" name="order_id" value="<?php echo (int) $orderId; ?>">
            <script type="application/json" class="manual-builder-status-map"><?php echo json_encode($manualBuilderStatusMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?></script>
            <div class="custom-item-builder-shell manual-item-box manual-item-type-neutral">
              <div class="custom-builder-picker">
                <div class="custom-builder-picker-label">
                  <label>Product Type</label>
                  <select name="item_type_code" class="form-control form-control-sm custom-item-type-select manual-item-type">
                    <option value="">Select product type...</option>
                    <?php foreach ($manualAllowedTypes as $manualTypeCode => $manualTypeLabel): ?><option value="<?= h($manualTypeCode) ?>"><?= h($manualTypeLabel) ?></option><?php endforeach; ?>
                  </select>
                </div>
                <div class="custom-builder-picker-label" data-graphics-subcategory-wrap hidden>
                  <label>Graphics subcategory</label>
                  <select name="graphics_subcategory" class="form-control form-control-sm custom-graphics-subcategory-select manual-graphics-subcategory-select">
                    <option value="">Graphics Kit</option>
                    <?php foreach ($manualGraphicsSubcategoryLabels as $manualSubcatCode => $manualSubcatLabel): ?>
                      <option value="<?= h((string) $manualSubcatCode) ?>" <?= isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$manualSubcatCode]) ? 'data-description-job' : '' ?>><?= h((string) $manualSubcatLabel) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>

              <div class="custom-builder-order-shell" data-builder-body hidden>
                <div class="custom-builder-subtitle">Core Item Row</div>
                <div class="table-responsive">
                  <table class="table table-sm table-bordered mb-0 custom-builder-order-table">
                    <tbody>
                      <tr class="item-repeat-header-row">
                        <th class="text-center">Assigned</th>
                        <th>Type</th>
                        <th class="text-center">Nazov</th>
                        <th>Qty</th>
                        <th>Price</th>
                        <th>Category Info</th>
                        <th>Link</th>
                        <th class="text-center">Detail</th>
                        <th>Action</th>
                        <th>Waiting</th>
                        <th class="text-center">Save</th>
                        <th class="text-center">Delete</th>
                      </tr>
                      <tr class="item-info-row" data-builder-row>
                        <td class="text-center" style="width:56px;">
                          <span class="custom-builder-assigned-placeholder" title="Manual item">+</span>
                        </td>
                        <td class="text-center" style="width:46px;">
                          <span class="custom-builder-type-badge" data-builder-type-badge>?</span>
                        </td>
                        <td style="min-width:280px;">
                          <input type="text" name="title" class="form-control form-control-sm mb-1 manual-item-title" placeholder="Product name" required>
                          <div class="custom-existing-item-meta-edit">
                            <input type="text" name="sku" class="form-control form-control-sm manual-item-sku" value="MANUAL" placeholder="SKU / MANUAL">
                            <input type="text" name="custom_label" class="form-control form-control-sm manual-item-custom-label" placeholder="Custom label">
                          </div>
                        </td>
                        <td style="width:72px;">
                          <input type="number" min="1" name="qty" class="form-control form-control-sm manual-item-qty" value="1">
                        </td>
                        <td style="width:92px;">
                          <input type="number" step="0.01" name="unit_price" class="form-control form-control-sm manual-item-unit-price" value="0">
                        </td>
                        <td style="min-width:220px;">
                          <div data-bike-category-picker>
                          <input type="hidden" name="category_info" value="<?= h($manualCategoryDefaultInfo) ?>">
                          <input type="hidden" name="category_brand" value="<?= h($manualCategoryDefaults['category_brand'] ?? '') ?>">
                          <input type="hidden" name="category_model" value="<?= h($manualCategoryDefaults['category_model'] ?? '') ?>">
                          <input type="hidden" name="category_year_range" value="<?= h($manualCategoryDefaults['category_year_range'] ?? '') ?>">
                          <input type="hidden" name="category_modelcode" value="<?= h($manualCategoryDefaults['category_modelcode'] ?? '') ?>">
                          <button type="button" class="btn btn-sm btn-outline-info custom-category-info-trigger manual-item-category-info<?= $manualCategoryDefaultInfo === '' ? ' is-empty' : '' ?>" title="Select Brand, Model, Year range and Model Code">
                            <span class="custom-category-info-text"><?= h($manualCategoryDefaultInfo !== '' ? $manualCategoryDefaultInfo : 'Select Brand / Model / Year / Model Code') ?></span>
                            <i class="fas fa-chevron-right" aria-hidden="true"></i>
                          </button>
                          </div>
                        </td>
                        <td class="text-center" style="width:76px;">
                          <button type="button" class="btn btn-sm btn-outline-info custom-builder-link-btn" disabled><i class="fas fa-external-link-alt"></i></button>
                        </td>
                        <td class="text-center" style="width:92px;">
                          <button type="button" class="btn btn-xs btn-outline-info custom-builder-mini-btn" disabled>Detail</button>
                        </td>
                        <td style="min-width:140px;">
                          <select name="item_status" class="form-control form-control-sm custom-item-status-select manual-item-status-select" data-status-dynamic="1"></select>
                        </td>
                        <td style="min-width:170px;">
                          <div class="input-group input-group-sm mb-1">
                            <input type="text" class="form-control form-control-sm" placeholder="Na co cakame?" disabled>
                            <div class="input-group-append">
                              <button type="button" class="btn btn-outline-success" disabled><i class="fas fa-save"></i></button>
                            </div>
                          </div>
                          <input type="date" class="form-control form-control-sm" disabled>
                        </td>
                        <td class="text-center" style="width:52px;">
                          <button type="submit" class="btn btn-xs btn-outline-success custom-builder-mini-btn btn-add-manual-item" data-order-id="<?php echo (int) $orderId; ?>">Save</button>
                        </td>
                        <td class="text-center" style="width:58px;">
                          <button type="button" class="btn btn-xs btn-outline-danger custom-builder-mini-btn" disabled>Delete</button>
                        </td>
                      </tr>

                      <?php foreach ($manualBuilderDepartments as $manualDepartmentCode => $manualDefinitionType): ?>
                        <?php
                        $manualSubcatScopes = [''];
                        if ($manualDepartmentCode === 'G') {
                          $manualSubcatScopes = array_merge($manualSubcatScopes, array_keys($manualGraphicsSubcategoryLabels));
                        }
                        ?>
                        <?php foreach ($manualSubcatScopes as $manualSubcatScope): ?>
                          <?php $manualDefinitions = manualItemFieldDefinitions($conn, $manualDefinitionType, (string) $manualSubcatScope); ?>

                          <?php if ($manualDefinitions): ?>
                            <tr class="g-item-options-row custom-item-spec-group manual-item-spec-group manual-item-main-spec-row" data-builder-row data-department="<?= h($manualDepartmentCode) ?>" data-subcategory="<?= h((string) $manualSubcatScope) ?>" hidden>
                              <td colspan="99">
                                <div class="g-options-bar">
                                  <?php foreach ($manualDefinitions as $manualDefinition): ?>
                                    <label class="product-spec-label">
                                      <span class="product-spec-label-title"><?= h($manualDefinition['label']) ?></span>
                                      <?= manualItemRenderSpecFieldInput($conn, $manualDefinition) ?>
                                    </label>
                                  <?php endforeach; ?>
                                </div>
                              </td>
                            </tr>
                          <?php endif; ?>

                          <?php if (isset(GRAPHICS_DESCRIPTION_SUBCATEGORIES[$manualSubcatScope])): ?>
                            <tr class="g-item-options-row custom-item-spec-group manual-item-spec-group" data-builder-row data-department="<?= h($manualDepartmentCode) ?>" data-subcategory="<?= h((string) $manualSubcatScope) ?>" hidden>
                              <td colspan="99">
                                <?= renderProductSpecProductionDescription() ?>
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

          <div class="modal fade custom-category-picker-modal" tabindex="-1" role="dialog" aria-hidden="true" data-category-picker-modal>
            <div class="modal-dialog modal-lg" role="document">
              <div class="modal-content">
                <div class="modal-header">
                  <div>
                    <h5 class="modal-title mb-1">Select Category Info</h5>
                    <div class="small text-muted">Choose compatibility in the same order as in Product Chart.</div>
                  </div>
                  <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                  <div class="custom-category-picker-steps">
                    <div class="custom-category-picker-step">
                      <label><span class="custom-category-picker-step-number">1</span> Brand</label>
                      <select class="form-control form-control-sm" data-category-brand>
                        <option value="">Loading brands...</option>
                      </select>
                    </div>
                    <div class="custom-category-picker-step">
                      <label><span class="custom-category-picker-step-number">2</span> Model</label>
                      <select class="form-control form-control-sm" data-category-model disabled>
                        <option value="">Select brand first</option>
                      </select>
                    </div>
                    <div class="custom-category-picker-step">
                      <label><span class="custom-category-picker-step-number">3</span> Year range / Model Code</label>
                      <select class="form-control form-control-sm" data-category-year disabled>
                        <option value="">Select model first</option>
                      </select>
                    </div>
                  </div>
                  <div class="custom-category-picker-preview" data-category-preview>Select Brand, Model and Year range to load Model Code.</div>
                  <div class="small text-danger mt-2" data-category-error hidden></div>
                </div>
                <div class="modal-footer">
                  <button type="button" class="btn btn-sm btn-outline-danger mr-auto" data-category-clear>Clear Category Info</button>
                  <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                  <button type="button" class="btn btn-sm btn-success" data-category-apply disabled>Apply</button>
                </div>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($showCustomAppendOnlyNotesPanel): ?>
          <div id="order-production-notes-panel"
            data-order-production-notes-panel
            data-custom-collapsible-panel
            data-section-key="production-notes"
            data-order-id="<?php echo (int) $orderId; ?>"
            data-default-expanded="<?php echo $productionNotePanelDefaultExpanded ? '1' : '0'; ?>"
            class="custom-orders-panel custom-collapsible-panel order-production-notes-panel<?php echo $productionNotePanelDefaultExpanded ? ' is-expanded' : ''; ?>">
            <button type="button" class="custom-collapsible-toggle" data-custom-collapsible-toggle aria-expanded="<?php echo $productionNotePanelDefaultExpanded ? 'true' : 'false'; ?>">
              <span class="custom-collapsible-toggle-title"><i class="fas fa-comment-alt" aria-hidden="true"></i>Custom Notes</span>
              <span class="custom-collapsible-toggle-meta">
                <span class="badge badge-info"><?php echo (int) $appendOnlyNotesMessageCount; ?></span>
                <span>messages</span>
                <i class="fas fa-chevron-down custom-collapsible-toggle-chevron" aria-hidden="true"></i>
              </span>
            </button>
            <div class="panel-body custom-collapsible-body" data-custom-collapsible-body <?php echo $productionNotePanelDefaultExpanded ? '' : 'hidden'; ?>>
              <div class="order-production-notes-section-title">Append-Only Notes</div>
              <div class="custom-notes-timeline">
                <?php foreach ($rootCustomNotes as $customNoteId => $customNote): ?>
                  <?php
                  $customNoteDeleted = !empty($customNote['deleted_at']);
                  $customNoteHasReply = !empty($customNoteReplies[$customNoteId]);
                  ?>
                  <div class="custom-note-thread">
                    <article id="order-custom-note-<?php echo (int) $customNoteId; ?>" class="custom-note-entry<?php echo $customNoteDeleted ? ' is-deleted' : ''; ?>">
                      <div><?php echo orderDetailNoteAuthorAvatar($customNote); ?></div>
                      <div class="custom-note-entry-content">
                        <div class="custom-note-entry-meta">
                          <span><?php echo h((string) ($customNote['created_at'] ?? '')); ?></span>
                          <span class="custom-note-entry-actions">
                            <?php if (!empty($customNote['updated_at'])): ?><span class="custom-note-audit-badge">Edited</span><?php endif; ?>
                            <?php if ($customNoteDeleted): ?><span class="custom-note-audit-badge is-deleted">Deleted</span><?php endif; ?>
                          </span>
                        </div>
                        <div class="custom-note-entry-body"><?php echo h($customNoteDeleted && !$canViewCustomOrderNoteAudit ? 'This note was deleted.' : (string) ($customNote['note_body'] ?? '')); ?></div>
                      </div>
                    </article>

                    <?php if ($customNoteHasReply): ?>
                      <div class="custom-note-replies">
                        <?php foreach ($customNoteReplies[$customNoteId] as $customReply): ?>
                          <?php
                          $customReplyId = (int) ($customReply['id'] ?? 0);
                          $customReplyDeleted = !empty($customReply['deleted_at']);
                          ?>
                          <div class="custom-note-reply-wrap">
                            <article id="order-custom-note-<?php echo (int) $customReplyId; ?>" class="custom-note-entry is-reply<?php echo $customReplyDeleted ? ' is-deleted' : ''; ?>">
                              <div><?php echo orderDetailNoteAuthorAvatar($customReply); ?></div>
                              <div class="custom-note-entry-content">
                                <div class="custom-note-entry-meta">
                                  <span><?php echo h((string) ($customReply['created_at'] ?? '')); ?></span>
                                  <span class="custom-note-entry-actions">
                                    <?php if (!empty($customReply['updated_at'])): ?><span class="custom-note-audit-badge">Edited</span><?php endif; ?>
                                    <?php if ($customReplyDeleted): ?><span class="custom-note-audit-badge is-deleted">Deleted</span><?php endif; ?>
                                  </span>
                                </div>
                                <div class="custom-note-entry-body"><?php echo h($customReplyDeleted && !$canViewCustomOrderNoteAudit ? 'This reply was deleted.' : (string) ($customReply['note_body'] ?? '')); ?></div>
                              </div>
                            </article>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <hr />
          <button type="button" class="btn btn-sm btn-outline-info btn-toggle-activity"
            data-order-id="<?php echo (int) $orderId; ?>">
            Activity log
          </button>

          <div class="activity-log-panel mt-2" style="display:none;">
            <?php
            $actStmt = $conn->prepare("SELECT
        oa.id,
        oa.action,
        oa.entity_type,
        oa.entity_id,
        oa.payload,
        oa.note,
        oa.created_at,
        CASE
          WHEN oa.action = 'fedex_delivered' THEN 'FedEx Tracking API'
          ELSE COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', e.firstname, e.lastname)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', ec.firstname, ec.lastname)), ''),
            CONCAT('Employee #', COALESCE(oa.actor_employee_id, JSON_UNQUOTE(JSON_EXTRACT(oa.payload, '$.created_by'))))
          )
        END AS actor_name
      FROM order_activity oa
      LEFT JOIN employees e ON e.id = oa.actor_employee_id
      LEFT JOIN employees ec ON ec.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(oa.payload, '$.created_by')) AS UNSIGNED)
      WHERE oa.order_id = ?
      ORDER BY oa.id DESC
      LIMIT 30
    ");
            $actStmt->bind_param('i', $orderId);
            $actStmt->execute();
            $actRes = $actStmt->get_result();
            ?>

            <div class="small activity-log-list">
              <?php while ($a = $actRes->fetch_assoc()): ?>
                <div class="py-1 activity-log-row" style="border-bottom: 1px solid rgba(255,255,255,0.08);">
                  <span class="text-muted"><?php echo h($a['created_at']); ?></span>
                  —
                  <b><?php echo h($a['actor_name'] ?? 'System'); ?></b>
                  :
                  <?php
                  $actorName = (string) ($a['actor_name'] ?? 'System');
                  $rawActivity = trim((string) ($a['note'] ?? ''));

                  if ($rawActivity === '') {
                    $rawActivity = trim((string) ($a['action'] ?? ''));
                  }

                  $activityText = preg_replace('/\s*\[created_by\s*:\s*\d+\]\s*/i', ' ', $rawActivity);
                  $activityText = trim((string) $activityText);
                  ?>
                  <span><?php echo h($activityText); ?></span>
                </div>
              <?php endwhile; ?>
            </div>

            <?php $actStmt->close(); ?>

            <button type="button" class="btn btn-xs btn-outline-secondary mt-2 btn-load-older-activity"
              data-order-id="<?php echo (int) $orderId; ?>" data-offset="30">
              Load older
            </button>
          </div>
      </div>

    </div>
  </div>
</div>

<script>
  if (typeof updateOrderQuickItemCount === 'function') {
    updateOrderQuickItemCount(<?= $orderId ?>, <?= $quickItemCount ?>);
  }

  (function () {
    var $toggle = $('#order-header-toggle-<?= $orderId ?>');
    var $header = $toggle.closest('.order-detail-header');
    var $card = $header.closest('.order-detail-card');
    var $row = $card.closest('.order-detail-row');

    function setExpanded(expanded) {
      $card.attr('data-order-header-expanded', String(expanded));
      $toggle.attr('aria-expanded', String(expanded));
    }

    // Keep a manual toggle when an action replaces the detail HTML.
    var currentState = $row.data('orderHeaderExpanded');
    if (typeof currentState === 'boolean') setExpanded(currentState);

    $header.off('click.orderHeader').on('click.orderHeader', function (event) {
      var $control = $(event.target).closest('button, a, select, input, textarea, label, [role="button"]');
      if ($control.length && !$control.is($toggle)) return;

      var expanded = $toggle.attr('aria-expanded') !== 'true';
      $row.data('orderHeaderExpanded', expanded);
      setExpanded(expanded);
    });
  })();

  (function () {
    function initializeOrderCustomCollapsiblePanels(root) {
      root.querySelectorAll('[data-order-production-notes-panel], [data-order-production-payments-panel]').forEach(function (panel) {
        var toggle = panel.querySelector('[data-custom-collapsible-toggle]');
        var body = panel.querySelector('[data-custom-collapsible-body]');
        if (!toggle || !body) return;

        var orderId = panel.getAttribute('data-order-id') || '0';
        var sectionKey = panel.getAttribute('data-section-key') || 'production-notes';
        var storageKey = 'order-' + sectionKey + '-expanded:' + orderId;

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

        if (toggle.dataset.orderCustomCollapsibleBound === '1') return;
        toggle.dataset.orderCustomCollapsibleBound = '1';
        toggle.addEventListener('click', function () {
          setExpanded(toggle.getAttribute('aria-expanded') !== 'true', true);
        });
      });
    }

    initializeOrderCustomCollapsiblePanels(document);
  })();

  /* ── Printing Settings: Autocomplete + Save-on-Enter ─────────────────────── */
  (function () {
    'use strict';

    // Cache for suggestions per key (printer / material / finish)
    var acCache = {};
    // Zruš staré handlery pri opätovnom otvorení detailu
    $(document).off('.printSettings');

    function fetchSuggestions(key, query, cb) {
      var cacheKey = key + ':' + query;
      if (acCache[cacheKey] !== undefined) { cb(acCache[cacheKey]); return; }
      $.post('scripts/orders/get_print_suggestions.php', { key: key, q: query }, function (res) {
        if (res && res.ok && Array.isArray(res.items)) {
          acCache[cacheKey] = res.items;
          cb(res.items);
        } else {
          cb([]);
        }
      }, 'json').fail(function () { cb([]); });
    }

    function showDropdown($input, items) {
      var $drop = $input.siblings('.print-ac-dropdown');
      if (!items.length) { $drop.hide().empty(); return; }
      $drop.empty();
      items.forEach(function (val) {
        $('<div class="print-ac-item">').text(val).on('mousedown', function (e) {
          e.preventDefault();
          $input.val(val).trigger('change');
          $drop.hide().empty();
        }).appendTo($drop);
      });
      $drop.show();
    }

    function hideAllDropdowns() {
      $('.print-ac-dropdown').hide().empty();
    }

    function findProductSpecContext($tr, itemId) {
      itemId = parseInt(itemId, 10) || parseInt($tr.data('item-id'), 10) || parseInt($tr.find('.btn-view-options').data('item-id'), 10) || 0;

      var $infoRow = $tr.hasClass('item-info-row') ? $tr : $tr.prevAll('tr.item-info-row').filter(function () {
        var rowItemId = parseInt($(this).find('.btn-view-options').data('item-id'), 10) || 0;
        return !itemId || rowItemId === itemId;
      }).first();

      if (!$infoRow.length) {
        $infoRow = $tr.prevAll('tr.item-info-row').first();
      }

      var $detailBtn = $infoRow.find('.btn-view-options').first();
      if (!itemId) {
        itemId = parseInt($detailBtn.data('item-id'), 10) || 0;
      }

      var $specRows = $();
      if ($infoRow.length) {
        $specRows = $infoRow.nextUntil('tr.item-info-row, tr.item-repeat-header-row').filter('tr.g-item-options-row').filter(function () {
          var rowItemId = parseInt($(this).data('item-id'), 10) || 0;
          return !itemId || !rowItemId || rowItemId === itemId;
        });
      }

      if (!$specRows.length && $tr.hasClass('g-item-options-row')) {
        $specRows = $tr;
      }

      return {
        itemId: itemId,
        infoRow: $infoRow,
        detailBtn: $detailBtn,
        specRows: $specRows,
        searchScope: $specRows.length ? $specRows : $tr
      };
    }

    function savePrintSettings($tr, itemId, orderId) {
      var deferred = $.Deferred();
      var context = findProductSpecContext($tr, itemId);
      var $infoRow = context.infoRow;
      var $detailBtn = context.detailBtn;
      var $searchScope = context.searchScope;
      itemId = context.itemId;

      if (!itemId || !$detailBtn.length) {
        deferred.resolve({ skipped: true });
        return deferred.promise();
      }

      function scopedValue(selector) {
        var $field = $searchScope.find(selector).first();
        if (!$field.length) {
          $field = $infoRow.find(selector).first();
        }
        return $field.length ? ($field.val() || '') : '';
      }

      var printer = scopedValue('.item-print-printer');
      var material = scopedValue('.item-print-material');
      var finish = scopedValue('.item-print-finish');
      var grip = scopedValue('.item-print-grip');
      var trSwingarms = scopedValue('.item-print-tr-swingarms');

      var existing = {};
      try {
        existing = JSON.parse($detailBtn.attr('data-internal-options') || '{}');
      } catch (e) {
        existing = {};
      }

      if (!existing || Array.isArray(existing) || typeof existing !== 'object') {
        existing = {};
      }

      var existingOptions = {};
      try {
        existingOptions = JSON.parse($detailBtn.attr('data-options-raw') || '{}');
      } catch (e) {
        existingOptions = {};
      }
      if (!existingOptions || Array.isArray(existingOptions) || typeof existingOptions !== 'object') {
        existingOptions = {};
      }

      existing['_printer'] = printer;
      existing['_print_material'] = material;
      existing['_print_finish'] = finish;
      existing['_print_grip'] = grip;
      existing['_print_tr_swingarms'] = trSwingarms;

      $searchScope.find('.item-print-generic[data-internal-key], .print-ac-input[data-internal-key], textarea[data-internal-key]').each(function () {
        var key = $(this).data('internal-key');
        if (key) existing[key] = $(this).val() || '';
      });

      $searchScope.find('.item-product-spec-field[data-source-key]').each(function () {
        var $field = $(this);
        var sourceKey = String($field.data('source-key') || '');
        if (!sourceKey) {
          return;
        }
        existingOptions[sourceKey] = $field.val() || '';
      });

      var newJson = JSON.stringify(existing);
      var newOptionsJson = JSON.stringify(existingOptions);

      function finishSave() {
        $detailBtn.attr('data-internal-options', newJson);
        $detailBtn.attr('data-options-raw', newOptionsJson);
        $detailBtn.attr('data-options', newOptionsJson);
        $detailBtn.attr('data-print-printer', printer);
        $detailBtn.attr('data-print-material', material);
        $detailBtn.attr('data-print-finish', finish);
        $detailBtn.attr('data-print-grip', grip);
        $detailBtn.attr('data-print-tr-swingarms', trSwingarms);

        var $flashTargets = $searchScope.find('select, input, textarea').add($infoRow.find('.print-settings-cell input, .print-settings-cell select'));
        $flashTargets.css('border-color', '#28a745');
        setTimeout(function () {
          $flashTargets.css('border-color', '');
        }, 1000);

        deferred.resolve({ ok: true });
      }

      function failSave(message, xhr) {
        alert(message);
        deferred.reject(xhr || message);
      }

      function saveInternalOptions() {
        $.post('scripts/orders/update_item_internal_options.php', {
          item_id: itemId,
          internal_options_json: newJson
        }, function (res) {
          if (!res || !res.ok) {
            failSave(res && res.error ? res.error : 'Save failed', res);
            return;
          }
          finishSave();
        }, 'json').fail(function (xhr) {
          failSave('Update request failed:\n' + xhr.status + '\n' + xhr.responseText, xhr);
        });
      }

      $.post('scripts/orders/update_item_options.php', {
        item_id: itemId,
        options_json: newOptionsJson
      }, function (res) {
        if (!res || !res.ok) {
          failSave(res && res.error ? res.error : 'Save failed', res);
          return;
        }
        saveInternalOptions();
      }, 'json').fail(function (xhr) {
        failSave('Update request failed:\n' + xhr.status + '\n' + xhr.responseText, xhr);
      });

      return deferred.promise();
    }

    function reloadAfterUnifiedItemSave(orderId) {
      orderId = parseInt(orderId, 10) || 0;
      if (orderId && typeof reloadOrderDetail === 'function') {
        reloadOrderDetail(orderId);
        return;
      }
      window.location.reload();
    }

    $('.order-detail-card .btn-save-item').off('click.productSpecUnifiedSave').on('click.productSpecUnifiedSave', function (e) {
      var $btn = $(this);
      var $infoRow = $btn.closest('tr.item-info-row');
      var itemId = parseInt($btn.data('id'), 10) || 0;
      var context = findProductSpecContext($infoRow, itemId);

      if (!context.specRows.length) {
        return;
      }

      e.preventDefault();
      e.stopImmediatePropagation();

      var orderId = parseInt($btn.data('order-id'), 10) || parseInt($btn.closest('.order-detail-card').data('order-id'), 10) || 0;
      var originalHtml = $btn.html();
      var title = $infoRow.find('.item-title').val() || $.trim($infoRow.find('.item-title').text()) || '';
      var type = $infoRow.find('.item-type').val() || $infoRow.data('item-type') || '';
      var qty = $infoRow.find('.item-qty').val() || 1;
      var sku = $infoRow.find('.item-sku').val() || '';
      var label = $infoRow.find('.item-label').val() || '';
      var unitPrice = $infoRow.find('.item-unit-price').val();

      if (!itemId || !title || !type) {
        alert('Invalid item data');
        return;
      }

      $btn.prop('disabled', true).text('Saving...');

      savePrintSettings($infoRow, itemId, orderId).done(function () {
        var payload = {
          item_id: itemId,
          title: title,
          type: type,
          qty: qty,
          sku: sku,
          custom_label: label
        };

        if (unitPrice !== undefined) {
          payload.unit_price = unitPrice;
        }

        $.post('scripts/orders/update_order_item.php', payload, function (res) {
          if (!res || !res.ok) {
            alert(res && res.error ? res.error : 'Update failed');
            $btn.prop('disabled', false).html(originalHtml);
            return;
          }

          reloadAfterUnifiedItemSave(orderId);
        }, 'json').fail(function () {
          alert('Update request failed');
          $btn.prop('disabled', false).html(originalHtml);
        });
      }).fail(function () {
        $btn.prop('disabled', false).html(originalHtml);
      });
    });
    // Input events — autocomplete
    function hasSelectedProductSpecValue($select) {
      var value = $.trim(String($select.val() || '')).toLowerCase();

      return value !== '' && value !== 'select' && value !== 'select...';
    }

    function applyProductSpecAttentionState($select, labelSelector, itemTypeClass) {
      var $label = $select.closest(labelSelector);
      itemTypeClass = itemTypeClass || 'item-type-G';

      if (!$label.length) {
        return;
      }

      var $row = $select.closest('tr.g-item-options-row');
      $label.removeClass('product-spec-state-yes product-spec-state-no product-spec-state-attention');

      if ($row.length && itemTypeClass && !$row.hasClass(itemTypeClass)) {
        return;
      }

      if (hasSelectedProductSpecValue($select)) {
        $label.addClass('product-spec-state-attention');
      }
    }

    function applyGripState($select) {
      applyProductSpecAttentionState($select, '.print-setting-field-grip');
    }

    function applySwingarmsState($select) {
      applyProductSpecAttentionState($select, '.print-setting-field-swingarms');
    }

    function applySeatSpecAttentionState($select) {
      applyProductSpecAttentionState($select, '.print-setting-field-seat-attention', 'item-type-S');
    }

    $(document).on('input.printSettings', '.print-ac-input', function () {
      var $inp = $(this);
      var key = $inp.data('ac-key');
      var query = $inp.val().trim();
      if (query.length === 0) { hideAllDropdowns(); return; }
      fetchSuggestions(key, query, function (items) { showDropdown($inp, items); });
    });

    // Keyboard navigation + Enter to save
    $(document).on('keydown.printSettings', '.print-ac-input', function (e) {
      var $inp = $(this);
      var $drop = $inp.siblings('.print-ac-dropdown');
      var $items = $drop.find('.print-ac-item');

      if (e.key === 'ArrowDown') {
        e.preventDefault();
        var $active = $items.filter('.active');
        if ($active.length) { $active.removeClass('active').next().addClass('active'); }
        else { $items.first().addClass('active'); }
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        var $active2 = $items.filter('.active');
        if ($active2.length) { $active2.removeClass('active').prev().addClass('active'); }
      } else if (e.key === 'Enter') {
        e.preventDefault();
        var $active3 = $items.filter('.active');
        if ($active3.length) {
          $inp.val($active3.text());
          $drop.hide().empty();
        }
        // Always save on Enter regardless of dropdown state
        var $tr = $inp.closest('tr');
        var itemId = $inp.data('item-id');
        var orderId = $tr.closest('.order-detail-card').find('[data-order-id]').first().data('order-id');
        savePrintSettings($tr, itemId, orderId);
      } else if (e.key === 'Escape') {
        $drop.hide().empty();
      }
    });

    $(document).on('change.printSettings', '.item-print-printer, .item-print-material, .item-print-finish, .item-print-grip, .item-print-tr-swingarms, .item-print-generic', function () {
      var $field = $(this);
      var $tr = $field.closest('tr');
      var itemId = parseInt($field.data('item-id'), 10) || parseInt($tr.find('.btn-view-options').data('item-id'), 10) || 0;
      var orderId = $tr.closest('.order-detail-card').find('[data-order-id]').first().data('order-id');
      if (!itemId) {
        // g-item-options-row — hľadaj cez data-item-id na samotnom tr
        itemId = parseInt($tr.data('item-id'), 10) || 0;
        if (!itemId) return;
        orderId = $tr.closest('.order-detail-card').find('[data-order-id]').first().data('order-id');
      }
      if ($field.is('.item-print-grip')) {
        applyGripState($field);
      }
      if ($field.is('.item-print-tr-swingarms')) {
        applySwingarmsState($field);
      }
      if ($field.is('.item-print-seat-attention')) {
        applySeatSpecAttentionState($field);
      }
      savePrintSettings($tr, itemId, orderId);
    });

    // Ukladanie dynamických product-spec textarea polí (debounce 600ms)
    var gNoteTimer = null;
    $(document).on('input.printSettings', 'textarea.item-print-generic[data-internal-key]', function () {
      var $ta = $(this);
      clearTimeout(gNoteTimer);
      gNoteTimer = setTimeout(function () {
        var $tr = $ta.closest('tr');
        var itemId = parseInt($ta.data('item-id'), 10) || parseInt($tr.data('item-id'), 10) || 0;
        if (!itemId) return;
        var orderId = $tr.closest('.order-detail-card').find('[data-order-id]').first().data('order-id');
        savePrintSettings($tr, itemId, orderId);
      }, 600);
    });

    // Close dropdown on outside click
    $(document).on('click', function (e) {
      if (!$(e.target).closest('.print-setting-field').length) {
        hideAllDropdowns();
      }
    });

    $('.item-print-grip').each(function () {
      applyGripState($(this));
    });

    $('.item-print-tr-swingarms').each(function () {
      applySwingarmsState($(this));
    });

    $('.item-print-seat-attention').each(function () {
      applySeatSpecAttentionState($(this));
    });

    // ── Modal: show Printing Settings block ─────────────────────────────────
    $(document).on('click.printSettings', '.btn-view-options', function () {
      var $btn = $(this);
      var isGraphics = $btn.data('is-graphics') === 1 || $btn.data('is-graphics') === '1';
      var printer = $.trim($btn.data('print-printer') || '');
      var material = $.trim($btn.data('print-material') || '');
      var finish = $.trim($btn.data('print-finish') || '');
      var grip = $.trim($btn.data('print-grip') || '');
      var trSwingarms = $.trim($btn.data('print-tr-swingarms') || '');

      // Remove any previous block
      $('#printingSettingsModalBlock').remove();

      var $modal = $('#optionsModal');

      if (isGraphics) {
        var hasSomething = printer !== '' || material !== '' || finish !== '' || grip !== '' || trSwingarms !== '';
        var $block = $('<div id="printingSettingsModalBlock" class="printing-settings-block mb-3">');
        $block.append('<h6 class="text-info mb-3"><i class="fas fa-print mr-2"></i>Printing Settings</h6>');

        var $row = $('<div class="row">');

        function psCol(label, val) {
          var $col = $('<div class="col-sm-6 col-lg-4 mb-2">');
          $col.append('<div class="ps-label">' + label + '</div>');
          $col.append('<div class="ps-value">' + (val !== '' ? $('<span>').text(val).html() : '<span class="text-muted">—</span>') + '</div>');
          return $col;
        }

        $row.append(psCol('🧱 Material', material));
        $row.append(psCol('✨ Finish', finish));
        $row.append(psCol('Grip', grip));
        $row.append(psCol('Tr. Swingarms', trSwingarms));
        $row.append(psCol('🖨️ Printer', printer));
        $block.append($row);

        if (!hasSomething) {
          $block.append('<p class="text-muted small mb-0">Žiadne print nastavenia ešte neboli vyplnené.</p>');
        }

        // Prepend before the imported options section inside modal body
        $modal.find('.modal-body').prepend($block);
      }
    });

  })();


  /* ── Order photos: drag/drop upload + smooth lightbox + navigation ───────── */
  (function () {
    'use strict';

    $(document).off('.orderPhotos');

    var orderPhotoLightboxItems = [];
    var orderPhotoLightboxIndex = 0;
    var orderPhotoLightboxTrigger = null;

    function ensureLightbox() {
      var $box = $('#orderPhotoLightbox');
      if ($box.length) return $box;

      $box = $('<div id="orderPhotoLightbox" class="order-photo-lightbox">' +
        '<button type="button" class="btn btn-sm btn-light order-photo-lightbox-close" aria-label="Close photo gallery">×</button>' +
        '<button type="button" class="order-photo-lightbox-nav order-photo-lightbox-prev" title="Previous">‹</button>' +
        '<button type="button" class="order-photo-lightbox-nav order-photo-lightbox-next" title="Next">›</button>' +
        '<img src="" alt="Order photo">' +
        '<div class="order-photo-lightbox-counter"></div>' +
        '</div>');

      $('body').append($box);
      return $box;
    }

    function reloadDetail($card) {
      var orderId = parseInt($card.data('order-id'), 10) || 0;
      if (!orderId) return;

      $.post('scripts/orders/get_order_detail.php', {
        order_id: orderId
      }, function (res) {
        if (!res || !res.ok) {
          alert(res && res.error ? res.error : 'Detail reload failed');
          return;
        }

        var $wrap = $('#detail-' + orderId);

        if ($wrap.length) {
          $wrap.html(res.html)
            .data('loaded', true)
            .stop(true, true)
            .show();

          $('#ordersTable .order-row').removeClass('order-row-open');
          $('.order-row[data-order-id="' + orderId + '"]').addClass('order-row-open');
          $('#ordersTable').addClass('table-has-open');
          return;
        }

        location.reload();
      }, 'json');
    }

    function uploadPhotos($dropzone, files) {
      files = Array.prototype.slice.call(files || []).filter(function (file) {
        return file && /^image\//i.test(file.type || '');
      });
      if (!files.length) return;

      var orderId = parseInt($dropzone.data('order-id'), 10) || 0;
      if (!orderId) return;

      var $card = $dropzone.closest('.order-photos-card');
      var $progress = $card.find('.order-photo-upload-progress');
      var $bar = $progress.find('span');
      var fd = new FormData();

      fd.append('order_id', orderId);
      files.forEach(function (file) { fd.append('photos[]', file); });

      $progress.show();
      $bar.css('width', '0%');

      $.ajax({
        url: 'scripts/orders/upload_order_photos.php',
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
        xhr: function () {
          var xhr = $.ajaxSettings.xhr();
          if (xhr.upload) {
            xhr.upload.addEventListener('progress', function (e) {
              if (e.lengthComputable) {
                $bar.css('width', Math.round((e.loaded / e.total) * 100) + '%');
              }
            });
          }
          return xhr;
        }
      }).done(function (res) {
        if (!res || !res.ok) {
          alert(res && res.error ? res.error : 'Upload failed');
          return;
        }
        reloadDetail($card);
      }).fail(function (xhr) {
        alert('Upload failed:\n' + xhr.status + '\n' + xhr.responseText);
      }).always(function () {
        setTimeout(function () { $progress.hide(); $bar.css('width', '0%'); }, 400);
      });
    }

    function collectLightboxItems($clickedThumb) {
      orderPhotoLightboxItems = [];

      var $grid = $clickedThumb.closest('.order-photo-thumb-grid');
      $grid.find('.order-photo-thumb').each(function () {
        var $thumb = $(this);
        orderPhotoLightboxItems.push({
          src: $thumb.data('full-src') || $thumb.attr('src'),
          alt: $thumb.attr('alt') || 'Order photo'
        });
      });

      orderPhotoLightboxIndex = $grid.find('.order-photo-thumb').index($clickedThumb);
      if (orderPhotoLightboxIndex < 0) orderPhotoLightboxIndex = 0;
    }

    function showLightboxPhoto(index) {
      if (!orderPhotoLightboxItems.length) return;

      if (index < 0) index = orderPhotoLightboxItems.length - 1;
      if (index >= orderPhotoLightboxItems.length) index = 0;
      orderPhotoLightboxIndex = index;

      var item = orderPhotoLightboxItems[orderPhotoLightboxIndex];
      var $box = ensureLightbox();
      var $img = $box.find('img');

      $img.css({ opacity: 0, transform: 'scale(.94) translateY(8px)' });

      setTimeout(function () {
        $img.attr('src', item.src).attr('alt', item.alt);
        $box.find('.order-photo-lightbox-counter').text(
          (orderPhotoLightboxIndex + 1) + ' / ' + orderPhotoLightboxItems.length
        );
        $box.find('.order-photo-lightbox-nav, .order-photo-lightbox-counter')
          .toggle(orderPhotoLightboxItems.length > 1);

        window.requestAnimationFrame(function () {
          $img.css({ opacity: 1, transform: 'scale(1) translateY(0)' });
        });
      }, 90);
    }

    function openLightbox($thumb, trigger) {
      if (!$thumb.length) return;
      collectLightboxItems($thumb);
      orderPhotoLightboxTrigger = trigger;

      var $box = ensureLightbox();
      $box.addClass('is-open');
      if (trigger) $box.find('.order-photo-lightbox-close').trigger('focus');

      window.requestAnimationFrame(function () {
        showLightboxPhoto(orderPhotoLightboxIndex);
      });
    }

    function closeLightbox() {
      var $box = $('#orderPhotoLightbox');
      if (!$box.hasClass('is-open')) return;

      $box.removeClass('is-open');
      if (orderPhotoLightboxTrigger && orderPhotoLightboxTrigger.isConnected) {
        orderPhotoLightboxTrigger.focus();
      }
      orderPhotoLightboxTrigger = null;
      window.setTimeout(function () {
        if (!$box.hasClass('is-open')) {
          $box.find('img').attr('src', '').removeAttr('style');
        }
      }, 260);
    }

    $(document).on('click.orderPhotos', '.order-photo-dropzone', function (e) {
      if ($(e.target).is('input')) return;
      $(this).find('.order-photo-input').trigger('click');
    });

    $(document).on('change.orderPhotos', '.order-photo-input', function () {
      uploadPhotos($(this).closest('.order-photo-dropzone'), this.files);
      this.value = '';
    });

    $(document).on('dragenter.orderPhotos dragover.orderPhotos', '.order-photo-dropzone', function (e) {
      e.preventDefault();
      e.stopPropagation();
      $(this).addClass('is-dragover');
    });

    $(document).on('dragleave.orderPhotos drop.orderPhotos', '.order-photo-dropzone', function (e) {
      e.preventDefault();
      e.stopPropagation();
      $(this).removeClass('is-dragover');
      if (e.type === 'drop') {
        uploadPhotos($(this), e.originalEvent.dataTransfer.files);
      }
    });

    $(document).on('click.orderPhotos', '.order-photo-thumb', function () {
      openLightbox($(this));
    });

    $(document).on('click.orderPhotos', '.order-header-gallery', function () {
      openLightbox($(this).closest('.order-detail-card').find('.order-photo-thumb').first(), this);
    });

    $(document).on('click.orderPhotos', '.order-photo-lightbox-prev', function (e) {
      e.preventDefault();
      e.stopPropagation();
      showLightboxPhoto(orderPhotoLightboxIndex - 1);
    });

    $(document).on('click.orderPhotos', '.order-photo-lightbox-next', function (e) {
      e.preventDefault();
      e.stopPropagation();
      showLightboxPhoto(orderPhotoLightboxIndex + 1);
    });

    $(document).on('click.orderPhotos', '#orderPhotoLightbox, .order-photo-lightbox-close', function (e) {
      if ($(e.target).is('img, .order-photo-lightbox-nav')) return;
      closeLightbox();
    });

    $(document).on('keydown.orderPhotos', function (e) {
      var $box = $('#orderPhotoLightbox');
      if (!$box.hasClass('is-open')) return;

      if (e.key === 'ArrowLeft') {
        e.preventDefault();
        showLightboxPhoto(orderPhotoLightboxIndex - 1);
      } else if (e.key === 'ArrowRight') {
        e.preventDefault();
        showLightboxPhoto(orderPhotoLightboxIndex + 1);
      } else if (e.key === 'Escape') {
        e.preventDefault();
        closeLightbox();
      }
    });

    $(document).on('click.orderPhotos', '.btn-delete-order-photo', function () {
      if (!confirm('Delete this photo from the order?')) return;

      var $btn = $(this);
      var $card = $btn.closest('.order-photos-card');

      $.post('scripts/orders/delete_order_photo.php', {
        photo_id: $btn.data('photo-id'),
        order_id: $card.data('order-id')
      }, function (res) {
        if (!res || !res.ok) {
          alert(res && res.error ? res.error : 'Delete failed');
          return;
        }

        $btn.closest('.order-photo-thumb-wrap').remove();
        var photoCount = $card.find('.order-photo-thumb').length;
        var $gallery = $card.closest('.order-detail-card').find('.order-header-gallery');
        $gallery.prop('hidden', photoCount === 0).find('.order-header-photo-count').text(photoCount);
        if (photoCount === 0) {
          $card.find('.order-photo-thumb-grid').html('<div class="text-muted small order-photo-empty">No photos yet.</div>');
        }
      }, 'json').fail(function (xhr) {
        alert('Delete failed:\n' + xhr.status + '\n' + xhr.responseText);
      });
    });
  })();

  (function () {
    'use strict';

    function reloadInvoiceRequestDetail(orderId) {
      orderId = parseInt(orderId, 10) || 0;
      if (orderId && typeof window.reloadOrderDetail === 'function') {
        window.reloadOrderDetail(orderId);
        return;
      }
      window.location.reload();
    }

    $(document)
      .off('change.invoiceRequest', '.order-invoice-request-select')
      .on('change.invoiceRequest', '.order-invoice-request-select', function () {
        var $select = $(this);
        var orderId = parseInt($select.data('order-id'), 10) || 0;
        var target = String($select.val() || '');
        var previousTarget = String($select.data('current-target') || '');

        if (!orderId) {
          alert('Missing order ID');
          return;
        }

        $select.prop('disabled', true);

        $.post('scripts/orders/update_order_invoice_request.php', {
          order_id: orderId,
          invoice_target: target
        }, function (res) {
          if (!res || !res.ok) {
            alert(res && res.error ? res.error : 'Invoice request update failed');
            $select.val(previousTarget).prop('disabled', false);
            return;
          }

          $select.data('current-target', target);
          reloadInvoiceRequestDetail(orderId);
        }, 'json').fail(function (xhr) {
          alert('Invoice request update failed:\n' + xhr.status + '\n' + xhr.responseText);
          $select.val(previousTarget).prop('disabled', false);
        });
      });
  })();

</script>
<?php
$html = ob_get_clean();
out(200, ['ok' => true, 'html' => $html]);
?>
