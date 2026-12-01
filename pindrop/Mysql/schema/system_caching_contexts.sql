CREATE TABLE
    IF NOT EXISTS `system_caching_contexts` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `tag_name` VARCHAR(998) NOT NULL,
        `max_age`  INT NOT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `data` LONGBLOB NULL,
        PRIMARY KEY (`id`)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;