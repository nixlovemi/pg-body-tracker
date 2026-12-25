-- PGBT-001. Execute no banco selecionado após os backups e a inspeção do runbook.
-- MariaDB 10.6. DDL faz commit implícito.
ALTER TABLE `user_engagements`
    ADD COLUMN IF NOT EXISTS `pending_digest_token` CHAR(36) NULL,
    ADD COLUMN IF NOT EXISTS `pending_digest_at` DATETIME NULL;

CREATE TABLE IF NOT EXISTS `failed_jobs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uuid` VARCHAR(255) NOT NULL,
    `connection` TEXT NOT NULL,
    `queue` TEXT NOT NULL,
    `payload` LONGTEXT NOT NULL,
    `exception` LONGTEXT NOT NULL,
    `failed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
