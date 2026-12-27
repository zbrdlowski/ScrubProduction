CREATE TABLE IF NOT EXISTS order_display_preferences (
    user_id INT NOT NULL PRIMARY KEY,
    header_expanded TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
