CREATE TABLE `xvideos_videos` (
    `id` VARCHAR(64) NOT NULL,
    `video_id` VARCHAR(64) NOT NULL,
    `url` TEXT NOT NULL,
    `title` TEXT NOT NULL,
    `duration_seconds` INT UNSIGNED NULL,
    `thumbnail_url` TEXT NULL,
    `embed_html` TEXT NULL,
    `tags` JSON NOT NULL,
    `performers` JSON NOT NULL,
    `category` VARCHAR(255) NULL,
    `quality` VARCHAR(100) NULL,
    `channel` VARCHAR(255) NULL,
    `date` VARCHAR(32) NULL,
    `preview_thumbnail_url` TEXT NULL,
    `export_value` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_xvideos_video_id` (`video_id`),
    KEY `idx_xvideos_category` (`category`),
    KEY `idx_xvideos_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
