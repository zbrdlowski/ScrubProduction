CREATE TABLE IF NOT EXISTS cron_run_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    environment VARCHAR(24) NOT NULL,
    job_key VARCHAR(64) NOT NULL,
    run_mode VARCHAR(12) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'running',
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    counters_json TEXT NULL,
    details_json TEXT NULL,
    message VARCHAR(255) NULL,
    PRIMARY KEY (id),
    KEY idx_cron_history_environment (environment, id),
    KEY idx_cron_history_job (environment, job_key, run_mode, status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
