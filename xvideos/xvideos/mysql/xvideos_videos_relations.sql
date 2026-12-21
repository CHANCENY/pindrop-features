CREATE TABLE `xvideos_tags` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_xvideos_tags_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_performers` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_xvideos_performers_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_categories` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_xvideos_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_channels` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_xvideos_channels_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_video_tags` (
    `video_id` VARCHAR(64) NOT NULL,
    `tag_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`video_id`, `tag_id`),
    KEY `idx_xvideos_video_tags_tag` (`tag_id`),
    CONSTRAINT `fk_xvideos_video_tags_video`
        FOREIGN KEY (`video_id`) REFERENCES `xvideos_videos` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_xvideos_video_tags_tag`
        FOREIGN KEY (`tag_id`) REFERENCES `xvideos_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_video_performers` (
    `video_id` VARCHAR(64) NOT NULL,
    `performer_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`video_id`, `performer_id`),
    KEY `idx_xvideos_video_performers_performer` (`performer_id`),
    CONSTRAINT `fk_xvideos_video_performers_video`
        FOREIGN KEY (`video_id`) REFERENCES `xvideos_videos` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_xvideos_video_performers_performer`
        FOREIGN KEY (`performer_id`) REFERENCES `xvideos_performers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_video_categories` (
    `video_id` VARCHAR(64) NOT NULL,
    `category_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`video_id`),
    KEY `idx_xvideos_video_categories_category` (`category_id`),
    CONSTRAINT `fk_xvideos_video_categories_video`
        FOREIGN KEY (`video_id`) REFERENCES `xvideos_videos` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_xvideos_video_categories_category`
        FOREIGN KEY (`category_id`) REFERENCES `xvideos_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `xvideos_video_channels` (
    `video_id` VARCHAR(64) NOT NULL,
    `channel_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`video_id`),
    KEY `idx_xvideos_video_channels_channel` (`channel_id`),
    CONSTRAINT `fk_xvideos_video_channels_video`
        FOREIGN KEY (`video_id`) REFERENCES `xvideos_videos` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_xvideos_video_channels_channel`
        FOREIGN KEY (`channel_id`) REFERENCES `xvideos_channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
