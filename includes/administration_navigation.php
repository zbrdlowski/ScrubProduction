<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function administrationPages(): array
{
    return [
        'app_settings' => ['Settings', 'Application Settings', 'Configure integrations and review cron run history.', 'sliders-h'],
        'controlls' => ['Settings', 'System Controls', 'Manage departments, reference data and production settings.', 'cogs'],
        'status_policies' => ['Settings', 'Status Policies', 'Define when orders advance to another status.', 'project-diagram'],
        'access_admin' => ['Settings', 'User Permissions', 'Assign roles and set individual permission overrides.', 'user-shield'],
        'employee' => ['Employees and Attendance', 'Employees', 'Manage employee accounts.', 'users'],
        'calendar' => ['Employees and Attendance', 'Attendance Calendar', 'Review attendance by date.', 'calendar'],
        'staff_attendance' => ['Employees and Attendance', 'Staff Attendance', 'Review attendance by employee.', 'calendar-check'],
        'attendance_databases' => ['Employees and Attendance', 'Attendance Databases', 'Check and manage yearly attendance tables.', 'database'],
        'vykaz_prace' => ['Employees and Attendance', 'Work Reports', 'Review completed production work.', 'file-invoice'],
        'import_orders' => ['Operations', 'Order Import', 'Import orders from the unified CSV file.', 'file-upload'],
        'shoptet_order_download' => ['Operations', 'Shoptet Order Download', 'Generate a download link for Shoptet orders.', 'file-download'],
        'order_export_reset' => ['Operations', 'Order Export Reset', 'Clear the export state for selected orders.', 'undo-alt'],
        'cleanup' => ['Operations', 'Warehouse Maintenance', 'Archive stock movements and remove zero-quantity stock entries.', 'tools'],
        'warehouse_fiscal_rollover' => ['Operations', 'Fiškálna uzávierka skladu', 'Uzavrite ročný archív pohybov a otvorte nové fiškálne obdobie.', 'calendar-check'],
    ];
}

function administrationPageAllowed(string $page): bool
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }

    $level = (int) ($_SESSION['permission'] ?? 0);
    $restricted = $level === 900 || in_array($userId, [3, 5, 37], true);
    $department = (int) ($_SESSION['dpt'] ?? 0);

    switch ($page) {
        case 'employee':
        case 'calendar':
            return $restricted;
        case 'attendance_databases':
            return $restricted && $level > 300;
        case 'vykaz_prace':
            return $restricted && ($level === 900 || ($level >= 400 && in_array($department, [1, 3], true)));
        case 'shoptet_order_download':
            return $level > 300;
        case 'import_orders':
            return $level >= 500;
        default:
            $permission = auth_page_permission($page);
            return $permission !== null && auth_can($permission);
    }
}

function administrationLinks(): array
{
    return array_filter(administrationPages(), 'administrationPageAllowed', ARRAY_FILTER_USE_KEY);
}
