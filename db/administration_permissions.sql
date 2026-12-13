-- Run once during deployment, before uploading the PHP files.
-- Re-running preserves later role changes and employee allow/deny/inherit choices.
SET NAMES utf8mb4;
START TRANSACTION;
SET @admin_controls_new = NOT EXISTS (SELECT 1 FROM auth_permissions WHERE permission_key = 'administration.controls');
SET @admin_policies_new = NOT EXISTS (SELECT 1 FROM auth_permissions WHERE permission_key = 'administration.status_policies');
SET @admin_maintenance_new = NOT EXISTS (SELECT 1 FROM auth_permissions WHERE permission_key = 'administration.warehouse_maintenance');

INSERT INTO auth_permissions (permission_key, module_key, label, description, risk_level, sort_order, is_active)
VALUES
('administration.controls', 'Administration', 'System Controls', 'Manage departments, schedules, product specifications and status definitions.', 'critical', 30, 1),
('administration.status_policies', 'Administration', 'Status Policies', 'Manage order workflow rules and recalculate order statuses.', 'critical', 40, 1),
('administration.warehouse_maintenance', 'Administration', 'Warehouse Maintenance', 'Archive inventory movements and remove stock entries with zero quantity.', 'critical', 50, 1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key), label=VALUES(label), description=VALUES(description), risk_level=VALUES(risk_level), sort_order=VALUES(sort_order);

-- Preserve the former numeric access to controls and policies on first install.
INSERT IGNORE INTO auth_employee_overrides (employee_id, permission_id, effect)
SELECT e.id, p.id, 'allow'
FROM employees e CROSS JOIN auth_permissions p
WHERE e.permission > 300 AND e.permission <> 900
  AND ((p.permission_key = 'administration.controls' AND @admin_controls_new)
    OR (p.permission_key = 'administration.status_policies' AND @admin_policies_new));

-- Separate maintenance from warehouse management, retaining its current grants and denials.
INSERT IGNORE INTO auth_role_permissions (role_id, permission_id)
SELECT rp.role_id, new_permission.id
FROM auth_role_permissions rp
JOIN auth_permissions old_permission ON old_permission.id = rp.permission_id
JOIN auth_permissions new_permission ON new_permission.permission_key = 'administration.warehouse_maintenance'
WHERE old_permission.permission_key = 'plastics.manage' AND old_permission.is_active = 1 AND @admin_maintenance_new;

INSERT IGNORE INTO auth_employee_overrides (employee_id, permission_id, effect, set_by)
SELECT o.employee_id, new_permission.id, o.effect, o.set_by
FROM auth_employee_overrides o
JOIN auth_permissions old_permission ON old_permission.id = o.permission_id
JOIN auth_permissions new_permission ON new_permission.permission_key = 'administration.warehouse_maintenance'
WHERE old_permission.permission_key = 'plastics.manage' AND old_permission.is_active = 1 AND @admin_maintenance_new;

-- Existing Administrator roles receive the newly registered administration permissions.
INSERT IGNORE INTO auth_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM auth_roles r CROSS JOIN auth_permissions p
WHERE (r.role_key IN ('admin', 'administrator', 'super_admin') OR r.label = 'Administrator')
  AND ((p.permission_key = 'administration.controls' AND @admin_controls_new)
    OR (p.permission_key = 'administration.status_policies' AND @admin_policies_new)
    OR (p.permission_key = 'administration.warehouse_maintenance' AND @admin_maintenance_new));
COMMIT;
