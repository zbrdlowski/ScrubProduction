<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Exercise the real legacy authorization fallback without a database connection.
$pdo = null;
require_once dirname(__DIR__) . '/includes/orders_quick_item_status.php';
$cases = [
    ['anonymous', [], ''],
    ['denied', ['user_id' => 1, 'permission' => 0, 'dpt' => 2], ''],
    ['designer', ['user_id' => 1, 'permission' => 100, 'dpt' => 2], 'G'],
    ['production', ['user_id' => 1, 'permission' => 100, 'dpt' => 4], 'G'],
    ['string department', ['user_id' => 1, 'permission' => 100, 'dpt' => '4'], 'G'],
    ['plastics', ['user_id' => 1, 'permission' => 100, 'dpt' => 6], 'P'],
    ['other worker', ['user_id' => 1, 'permission' => 100, 'dpt' => 1], ''],
    ['administrator', ['user_id' => 1, 'permission' => 900, 'dpt' => 1], 'ALL'],
    ['administrator designer', ['user_id' => 1, 'permission' => 900, 'dpt' => 2], 'G'],
    ['administrator plastics', ['user_id' => 1, 'permission' => 900, 'dpt' => 6], 'P'],
    ['missing department', ['user_id' => 1, 'permission' => 100], ''],
];
foreach ($cases as [$name, $session, $expected]) {
    $_SESSION = $session;
    if (ordersQuickItemStatusScope() !== $expected) {
        throw new RuntimeException('Unexpected scope: ' . $name);
    }
}
$items = [
    [['item_type_code' => 'G', 'sku' => 'G_TEST'], 'G', true],
    [['item_type_code' => 'P', 'sku' => 'P_TEST'], 'G', false],
    [['item_type_code' => 'T', 'sku' => 'T_TEST'], 'P', true],
    [['item_type_code' => 'S', 'sku' => 'S_TEST'], 'ALL', true],
    [['item_type_code' => 'G', 'sku' => 'COUPON_123'], 'ALL', false],
    [['item_type_code' => 'G', 'sku' => 'G_TEST'], '', false],
    [[], 'ALL', false],
];
foreach ($items as [$item, $scope, $expected]) {
    if (ordersQuickItemStatusAllows($item, $scope) !== $expected) {
        throw new RuntimeException('Unexpected item access: ' . json_encode([$item, $scope]));
    }
}
echo 'Quick status: ', count($cases) + count($items), " access cases passed on PHP ", PHP_VERSION, ".\n";
