-- ===================================================
-- فوروارد، نظرسنجی، پیش‌نویس، بی‌صدا کردن، در حال نوشتن،
-- اطلاعیه، سهمیه فضای ذخیره و ورود دومرحله‌ای ادمین
-- ===================================================

ALTER TABLE `messages`
    MODIFY `message_type` ENUM('text', 'image', 'file', 'voice', 'system', 'poll') DEFAULT 'text',
    ADD COLUMN `forwarded_from_user_id` INT UNSIGNED DEFAULT NULL,
    ADD COLUMN `forwarded_from_name` VARCHAR(100) DEFAULT NULL,
    ADD INDEX `idx_user_file_size` (`user_id`, `file_size`),
    ADD CONSTRAINT `fk_messages_forwarded_from` FOREIGN KEY (`forwarded_from_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL;

ALTER TABLE `users_rooms`
    ADD COLUMN `notify_muted_until` TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN `draft_text` TEXT DEFAULT NULL,
    ADD COLUMN `draft_reply_to` INT UNSIGNED DEFAULT NULL,
    ADD COLUMN `draft_updated_at` TIMESTAMP NULL DEFAULT NULL;

-- NULL یعنی سهمیه پیش‌فرض config و 0 یعنی بدون محدودیت
ALTER TABLE `users`
    ADD COLUMN `storage_quota_mb` INT UNSIGNED DEFAULT NULL;

ALTER TABLE `admins`
    ADD COLUMN `totp_secret` VARCHAR(64) DEFAULT NULL,
    ADD COLUMN `totp_enabled_at` TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN `totp_last_step` BIGINT UNSIGNED DEFAULT NULL;

CREATE TABLE `admin_recovery_codes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `admin_id` INT UNSIGNED NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `used_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_admin_id` (`admin_id`),
    FOREIGN KEY (`admin_id`) REFERENCES `admins`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `typing_status` (
    `room_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`room_id`, `user_id`),
    INDEX `idx_updated_at` (`updated_at`),
    FOREIGN KEY (`room_id`) REFERENCES `rooms`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `polls` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `message_id` INT UNSIGNED NOT NULL,
    `question` VARCHAR(300) NOT NULL,
    `is_anonymous` TINYINT(1) NOT NULL DEFAULT 1,
    `allows_multiple` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED DEFAULT NULL,
    `closed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_message_id` (`message_id`),
    FOREIGN KEY (`message_id`) REFERENCES `messages`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `poll_options` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `poll_id` INT UNSIGNED NOT NULL,
    `position` TINYINT UNSIGNED NOT NULL,
    `text` VARCHAR(100) NOT NULL,
    UNIQUE KEY `uq_poll_position` (`poll_id`, `position`),
    FOREIGN KEY (`poll_id`) REFERENCES `polls`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `poll_votes` (
    `poll_id` INT UNSIGNED NOT NULL,
    `option_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`option_id`, `user_id`),
    INDEX `idx_poll_user` (`poll_id`, `user_id`),
    FOREIGN KEY (`poll_id`) REFERENCES `polls`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`option_id`) REFERENCES `poll_options`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `announcements` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(150) NOT NULL,
    `body` TEXT NOT NULL,
    `level` ENUM('info', 'warning') NOT NULL DEFAULT 'info',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `expires_at` TIMESTAMP NULL DEFAULT NULL,
    `created_by` INT UNSIGNED DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_active` (`is_active`, `expires_at`),
    FOREIGN KEY (`created_by`) REFERENCES `admins`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `announcement_dismissals` (
    `announcement_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `dismissed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`announcement_id`, `user_id`),
    FOREIGN KEY (`announcement_id`) REFERENCES `announcements`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
