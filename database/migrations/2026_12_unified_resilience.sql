-- Unified SpectraOps Resilience Migration (MySQL/MariaDB) - Idempotent

CREATE TABLE IF NOT EXISTS `ai_api_keys` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `provider` VARCHAR(32) NOT NULL,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `api_key_enc` TEXT NOT NULL,
    `key_preview` VARCHAR(32) NOT NULL,
    `base_url` VARCHAR(255) DEFAULT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `priority` INT NOT NULL DEFAULT 10,
    `last_used_at` DATETIME DEFAULT NULL,
    `failure_count` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_vault_provider` (`provider`, `is_enabled`, `priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_provider_settings` (
    `provider` VARCHAR(32) PRIMARY KEY,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `priority_order` INT NOT NULL DEFAULT 10,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ai_provider_settings` (`provider`, `is_enabled`, `priority_order`) VALUES
('gemini',   1, 10),
('groq',     1, 20),
('cerebras', 1, 30),
('openai',   1, 40);

CREATE TABLE IF NOT EXISTS `ai_provider_health` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `provider` VARCHAR(32) NOT NULL,
    `key_id` INT NOT NULL DEFAULT 0,
    `model_key` VARCHAR(160) NOT NULL DEFAULT '',
    `state` ENUM('CLOSED','OPEN','HALF_OPEN') NOT NULL DEFAULT 'CLOSED',
    `failure_count` INT NOT NULL DEFAULT 0,
    `cooldown_until` DATETIME DEFAULT NULL,
    `last_status_code` INT DEFAULT NULL,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `last_latency_ms` INT DEFAULT NULL,
    `last_used_at` DATETIME DEFAULT NULL,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_provider_key_model` (`provider`, `key_id`, `model_key`),
    INDEX `idx_health_state` (`state`, `cooldown_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_router_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `provider` VARCHAR(32) NOT NULL,
    `key_id` INT NOT NULL DEFAULT 0,
    `key_preview` VARCHAR(32) DEFAULT NULL,
    `model_key` VARCHAR(160) NOT NULL,
    `tier` VARCHAR(32) NOT NULL DEFAULT 'primary',
    `status` VARCHAR(24) NOT NULL DEFAULT 'ok',
    `http_code` INT DEFAULT NULL,
    `latency_ms` INT DEFAULT NULL,
    `failover_reason` VARCHAR(255) DEFAULT NULL,
    `caller` VARCHAR(64) DEFAULT 'unknown',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_router_logs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `friday_notifications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `fingerprint` VARCHAR(128) NOT NULL,
    `severity` ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
    `title` VARCHAR(200) NOT NULL,
    `message` TEXT NOT NULL,
    `pillar` ENUM('core','hotfix','workforce','router','friday') NOT NULL DEFAULT 'core',
    `deep_link` VARCHAR(255) DEFAULT NULL,
    `target_type` VARCHAR(64) DEFAULT NULL,
    `target_id` INT DEFAULT NULL,
    `status` ENUM('unread','read','acknowledged','dismissed') NOT NULL DEFAULT 'unread',
    `channels` VARCHAR(64) NOT NULL DEFAULT 'browser,android',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `acknowledged_at` DATETIME DEFAULT NULL,
    INDEX `idx_fn_status` (`status`, `severity`, `created_at`),
    INDEX `idx_fn_fp` (`fingerprint`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
