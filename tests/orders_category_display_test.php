<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/orders_category_display_helpers.php';

// Imported SEO paths from the reported examples, plus legacy and mixed exports.
$cases = [
  ['Beta Graphics Decals & Accessories | Beta RR Enduro 4T 125 LC | Beta RR Enduro 4T 125 LC 2021-2027 | C57F', 'Beta', 'RR Enduro 4T 125 LC 2021-2027', 'C57F'],
  ['GasGas Graphics & Accessories | Gasgas EC / EC-F | GASGAS EC EC F 2021-2023 | TWDC', 'GasGas', 'EC / EC-F 2021-2023', 'TWDC'],
  ['Honda Graphics & Accessories | Honda CRF250X | Honda CRF250X 2005-2018 | CLGR', 'Honda', 'CRF250X 2005-2018', 'CLGR'],
  ['Aprilia Graphics Kit & Accessories | Aprilia SXV | Aprilia SXV 2006-2013 | F43R', 'Aprilia', 'SXV 2006-2013', 'F43R'],
  ['Suzuki | DR-Z400 | 1999-2024 | CPM8', 'Suzuki', 'DR-Z400 1999-2024', 'CPM8'],
  ['Honda Graphics & Accessories | CRF250X | 2005-2018 | CLGR', 'Honda', 'CRF250X 2005-2018', 'CLGR'],
  ['Honda | Honda CRF250X | CRF250X 2005-2018 | CLGR', 'Honda', 'CRF250X 2005-2018', 'CLGR'],
  ['Honda | CRF250X | Honda CRF250X 2005-2018 | CLGR', 'Honda', 'CRF250X 2005-2018', 'CLGR'],
  ['Honda Graphics &amp; Accessories | Honda CRF250X | Honda CRF250X 2005-2018 | clgr', 'Honda', 'CRF250X 2005-2018', 'CLGR'],
  ["  Honda Graphics & Accessories | Honda\u{00A0}CRF250X | Honda CRF250X 2005–2018 | CLGR  ", 'Honda', 'CRF250X 2005–2018', 'CLGR'],
  ['Honda | CRF250X | 2021', 'Honda', 'CRF250X 2021', ''],
  ['Honda | CRF250X', 'Honda', 'CRF250X', ''],
  ['Honda | CRF250X | CLGR', 'Honda', 'CRF250X', 'CLGR'],
  ['Honda | CRF250X | 2021 | 1234', 'Honda', 'CRF250X 2021', '1234'],
  ['Honda | CRF250X | 2021 |', 'Honda', 'CRF250X 2021', ''],
  ['Honda | | 2005-2018 | CLGR', 'Honda', '2005-2018', 'CLGR'],
  [' | CRF250X | 2005-2018 | CLGR', '', 'CRF250X 2005-2018', 'CLGR'],
  ['KTM | SX 125 | 2023 | Restyle plastics', 'KTM', 'SX 125 2023 Restyle plastics', ''],
  // A similar prefix must not discard a distinct model variant or custom information.
  ['Honda | CRF250 | Honda CRF250X 2005-2018 | CLGR', 'Honda', 'CRF250 CRF250X 2005-2018', 'CLGR'],
  ['Beta | RR | Beta RR Racing 2021-2027 | C57F', 'Beta', 'RR Racing 2021-2027', 'C57F'],
  ['Honda Special Accessories | CRF250X | 2005-2018 | CLGR', 'Honda Special Accessories', 'CRF250X 2005-2018', 'CLGR'],
  ['Custom bike / customer supplied plastics', 'Custom bike / customer supplied plastics', '', ''],
  ['Honda Graphics & Accessories', 'Honda Graphics & Accessories', '', ''],
  ['', '', '', ''],
];

foreach ($cases as [$raw, $brand, $modelYear, $code]) {
  $original = $raw;
  $expected = ['brand' => $brand, 'model_year' => $modelYear, 'code' => $code];
  $actual = ordersCategoryDisplay($raw);
  if ($actual !== $expected) {
    throw new RuntimeException($raw . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
  }
  if ($raw !== $original) {
    throw new RuntimeException('Display formatting must not modify the source category.');
  }
}

echo 'orders_category_display_test: ' . count($cases) . " cases OK\n";
