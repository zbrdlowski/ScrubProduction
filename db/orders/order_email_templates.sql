CREATE TABLE IF NOT EXISTS order_email_templates (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_employee_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    visibility ENUM('private', 'public') NOT NULL DEFAULT 'private',
    body MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_order_email_template_owner_name (owner_employee_id, name),
    KEY idx_order_email_template_visibility (visibility, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
