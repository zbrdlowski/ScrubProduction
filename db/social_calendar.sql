-- Run after the central authorization migration. Safe to run again.
CREATE TABLE IF NOT EXISTS social_calendar_posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    platform VARCHAR(24) NOT NULL,
    content_type VARCHAR(24) NOT NULL,
    publish_date DATE NULL DEFAULT NULL,
    publish_time TIME NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'idea',
    caption TEXT NOT NULL,
    notes TEXT NOT NULL,
    asset_url VARCHAR(2000) NOT NULL DEFAULT '',
    published_url VARCHAR(2000) NOT NULL DEFAULT '',
    thumbnail_url VARCHAR(2000) NOT NULL DEFAULT '',
    created_by INT NOT NULL,
    updated_by INT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_social_calendar_date (publish_date, publish_time, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions (permission_key, module_key, label, description, risk_level, sort_order, is_active)
VALUES ('social_calendar.manage', 'Social Media', 'Access and manage the social media calendar',
    'View, create, edit and delete posts in the shared social media calendar.', 'normal', 700, 1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key), label=VALUES(label), description=VALUES(description), is_active=1;

-- Administrator roles receive access. The dedicated access_manager role does not.
INSERT IGNORE INTO auth_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM auth_roles r CROSS JOIN auth_permissions p
WHERE p.permission_key = 'social_calendar.manage'
  AND (r.role_key IN ('admin', 'administrator', 'super_admin') OR r.label = 'Administrator');
