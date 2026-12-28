<?php
declare(strict_types=1);

require_once __DIR__ . '/orders_status_helpers.php';
require_once __DIR__ . '/orders_discount_helpers.php';
require_once __DIR__ . '/auth.php';

const ORDERS_QUICK_ITEM_STATUS_ALL = 'ALL';

function ordersQuickItemStatusScope(): string
{
    if (empty($_SESSION['user_id']) || !auth_can('orders.view') || !auth_can('orders.work')) {
        return '';
    }

    $department = (int) ($_SESSION['dpt'] ?? 0);
    if ($department === 2 || $department === 4) {
        return 'G'; // Graphics Designer, Production
    }
    if ($department === 6) {
        return 'P'; // Plastics
    }
    return auth_can('orders.admin') ? ORDERS_QUICK_ITEM_STATUS_ALL : '';
}

function ordersQuickItemStatusAllows(array $item, string $scope): bool
{
    $department = ordersNormalizeDepartmentCode((string) ($item['item_type_code'] ?? ''));
    return $department !== ''
        && ($scope === ORDERS_QUICK_ITEM_STATUS_ALL || $scope === $department)
        && !ordersIsDiscountItem($item);
}
