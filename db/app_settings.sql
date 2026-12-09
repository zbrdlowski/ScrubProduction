CREATE TABLE IF NOT EXISTS app_settings (
    environment VARCHAR(24) NOT NULL,
    section VARCHAR(32) NOT NULL,
    settings_json MEDIUMTEXT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (environment, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    environment VARCHAR(24) NOT NULL,
    section VARCHAR(32) NOT NULL,
    action VARCHAR(32) NOT NULL,
    changed_keys TEXT NOT NULL,
    actor_employee_id INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_app_settings_audit (environment, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions (permission_key, module_key, label, description, risk_level, sort_order, is_active)
VALUES ('settings.manage', 'Administration', 'Manage application settings',
    'Manage application preferences and encrypted integration credentials.', 'critical', 20, 1)
ON DUPLICATE KEY UPDATE label=VALUES(label), description=VALUES(description);

INSERT IGNORE INTO auth_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM auth_roles r CROSS JOIN auth_permissions p
WHERE p.permission_key = 'settings.manage'
  AND (r.role_key IN ('admin', 'administrator', 'super_admin') OR r.label = 'Administrator');
