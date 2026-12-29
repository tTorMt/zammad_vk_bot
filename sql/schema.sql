-- Схема БД zammad_vk_bot (MySQL 8, InnoDB, utf8mb4).
-- Применяется скриптом scripts/init.php, повторный запуск безопасен.

CREATE TABLE IF NOT EXISTS vk_event (
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    processed TINYINT NOT NULL DEFAULT 0,
    retries_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    PRIMARY KEY (message_id),
    KEY idx_vk_event_user_id (user_id),
    KEY idx_vk_event_processed (processed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vk_message (
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    zammad_message_id BIGINT NULL,
    body MEDIUMTEXT NULL,
    retries_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    PRIMARY KEY (message_id),
    KEY idx_vk_message_user_id (user_id, message_id),
    KEY idx_vk_message_zammad_message_id (zammad_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS zammad_message (
    zammad_message_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    vk_message_id BIGINT NULL,
    random_id INT NULL,
    body MEDIUMTEXT NOT NULL,
    content_type ENUM('html', 'plain') NOT NULL DEFAULT 'plain',
    retries_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    PRIMARY KEY (zammad_message_id),
    KEY idx_zammad_message_ticket_id (ticket_id, zammad_message_id),
    KEY idx_zammad_message_vk_message_id (vk_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    user_id BIGINT UNSIGNED NOT NULL,
    zammad_ticket_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_customers_zammad_ticket_id (zammad_ticket_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
