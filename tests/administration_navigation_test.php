<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/includes/administration_navigation.php';

// Exercise the legacy permission fallback without connecting to any database.
$pdo = null;
$cases = [
    'anonymous' => [[], []],
    'missing user ID' => [['permission' => 900], []],
    'administrator' => [['user_id' => 42, 'permission' => 900], array_keys(administrationPages())],
    'ordinary employee' => [['user_id' => 42, 'permission' => 100, 'dpt' => 2], []],
    'restricted employee at threshold' => [['user_id' => 3, 'permission' => 300, 'dpt' => 1], ['employee', 'calendar']],
    'restricted manager in eligible department' => [['user_id' => 5, 'permission' => 400, 'dpt' => 1],
        ['employee', 'calendar', 'attendance_databases', 'vykaz_prace', 'controlls', 'status_policies', 'shoptet_order_download']],
    'restricted manager in other department' => [['user_id' => 37, 'permission' => 400, 'dpt' => 2],
        ['employee', 'calendar', 'attendance_databases', 'controlls', 'status_policies', 'shoptet_order_download']],
    'ordinary manager' => [['user_id' => 42, 'permission' => 400, 'dpt' => 1],
        ['controlls', 'status_policies', 'shoptet_order_download']],
    'import threshold' => [['user_id' => 42, 'permission' => 500, 'dpt' => 2],
        ['controlls', 'status_policies', 'shoptet_order_download', 'import_orders', 'cleanup']],
    'attendance exception' => [['user_id' => 21, 'permission' => 100, 'dpt' => 2], ['staff_attendance']],
    'export reset exception' => [['user_id' => 1, 'permission' => 100, 'dpt' => 2], ['order_export_reset']],
    'warehouse department cannot manage' => [['user_id' => 42, 'permission' => 100, 'dpt' => 6], []],
];

$checks = 0;
foreach ($cases as $label => [$session, $expected]) {
    $_SESSION = $session;
    $actual = array_keys(administrationLinks());
    sort($actual);
    sort($expected);
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': unexpected administration links: ' . implode(', ', $actual));
    }
    $checks++;
    foreach (array_keys(administrationPages()) as $page) {
        if (administrationPageAllowed($page) !== in_array($page, $expected, true)) {
            throw new RuntimeException($label . ': page access differs from navigation: ' . $page);
        }
        $checks++;
    }
    if (administrationPageAllowed('unknown_page')) {
        throw new RuntimeException($label . ': unknown page was allowed');
    }
    $checks++;
}
echo "Administration navigation: $checks checks passed (no database).\n";
