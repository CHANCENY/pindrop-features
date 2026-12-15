-- API tokens. Only a SHA-256 hash of each token is stored; the plain token is shown once at creation.
-- No FOREIGN KEY on purpose: plugin schemas are created before core `users`, so the constraint would fail.
-- Orphans are removed by the user.deleted subscriber and ignored by the authenticator.
CREATE TABLE IF NOT EXISTS `api_tokens` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      BIGINT UNSIGNED NOT NULL,
    `name`         VARCHAR(100)    NOT NULL,
    `token_prefix` VARCHAR(16)     NOT NULL,
    `token_hash`   CHAR(64)        NOT NULL,
    `created_at`   DATETIME        NOT NULL,
    `expires_at`   DATETIME        NULL DEFAULT NULL,
    `last_used_at` DATETIME        NULL DEFAULT NULL,
    `last_used_ip` VARCHAR(45)     NULL DEFAULT NULL,
    `revoked_at`   DATETIME        NULL DEFAULT NULL,
    `revoked_by`   BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_token_hash` (`token_hash`),
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
