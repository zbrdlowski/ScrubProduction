-- Run in the application database before deploying the fiscal rollover page.
-- Access can be assigned through employee overrides or role permissions after installation.
SET NAMES utf8mb4;

INSERT INTO auth_permissions (permission_key, module_key, label, description, risk_level, sort_order, is_active)
VALUES ('administration.warehouse_fiscal_rollover', 'Administration', 'Uzávierka fiškálneho obdobia skladu',
        'Uzavrie ročný archív skladových pohybov a otvorí nové fiškálne obdobie.', 'critical', 60, 1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key), label=VALUES(label), description=VALUES(description),
    risk_level=VALUES(risk_level), sort_order=VALUES(sort_order);
