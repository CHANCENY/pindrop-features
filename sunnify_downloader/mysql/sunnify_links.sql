CREATE TABLE sunnify_links (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    link             VARCHAR(500) NOT NULL,
    local_path       VARCHAR(500) NOT NULL,
    name             VARCHAR(500) NOT NULL,
    status           ENUM('pending', 'downloading', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
    files_count      INT UNSIGNED NOT NULL DEFAULT 0,
    last_error       TEXT NULL,
    started_at       DATETIME NULL,
    finished_at      DATETIME NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_sunnify_link (link),
    INDEX idx_sunnify_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
