-- Step 8: Dynamic Commander Model Registry & Auto Smart Router (MySQL)
-- Providers: Groq, OpenAI, Gemini only (OpenRouter removed)

CREATE TABLE IF NOT EXISTS `ai_commander_models` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `model_key` VARCHAR(160) NOT NULL UNIQUE,
    `display_name` VARCHAR(160) NOT NULL,
    `provider` VARCHAR(64) NOT NULL DEFAULT 'groq',
    `tier` ENUM('fast','balanced','reasoning','coding') NOT NULL DEFAULT 'balanced',
    `base_url` VARCHAR(500) NULL,
    `api_key_enc` TEXT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `is_builtin` TINYINT(1) NOT NULL DEFAULT 0,
    `priority` INT NOT NULL DEFAULT 100,
    `notes` VARCHAR(255) NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_cmd_models_tier` (`is_enabled`, `tier`, `priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Groq models
INSERT IGNORE INTO `ai_commander_models` (`model_key`, `display_name`, `provider`, `tier`, `is_enabled`, `is_builtin`, `priority`, `notes`)
VALUES
('openai/gpt-oss-20b', 'Groq · GPT-OSS 20B', 'groq', 'fast', 1, 1, 90, 'Low-latency fast status & voice replies'),
('qwen/qwen3.8-27b', 'Groq · Qwen 3.8 27B', 'groq', 'balanced', 1, 1, 95, 'Balanced tool orchestration & bilingual chat'),
('openai/gpt-oss-120b', 'Groq · GPT-OSS 120B', 'groq', 'reasoning', 1, 1, 100, 'Deep reasoning, planning & diagnostics');

-- OpenAI models
INSERT IGNORE INTO `ai_commander_models` (`model_key`, `display_name`, `provider`, `tier`, `is_enabled`, `is_builtin`, `priority`, `notes`)
VALUES
('gpt-4o', 'OpenAI · GPT-4o', 'openai', 'reasoning', 1, 1, 100, 'Flagship reasoning & tool use'),
('gpt-4o-mini', 'OpenAI · GPT-4o Mini', 'openai', 'balanced', 1, 1, 95, 'Fast, cost-effective reasoning'),
('o1-preview', 'OpenAI · o1 Preview', 'openai', 'reasoning', 1, 1, 98, 'Advanced reasoning for complex tasks'),
('o1-mini', 'OpenAI · o1 Mini', 'openai', 'reasoning', 1, 1, 97, 'Faster advanced reasoning');

-- Gemini models
INSERT IGNORE INTO `ai_commander_models` (`model_key`, `display_name`, `provider`, `tier`, `is_enabled`, `is_builtin`, `priority`, `notes`)
VALUES
('gemini-3.8-flash', 'Gemini · 3.8 Flash', 'gemini', 'fast', 1, 1, 92, 'Ultra-fast multimodal with 1M context'),
('gemini-3.8-pro', 'Gemini · 3.8 Pro', 'gemini', 'balanced', 1, 1, 96, 'Balanced multimodal reasoning'),
('gemini-3.8-ultra', 'Gemini · 3.8 Ultra', 'gemini', 'reasoning', 1, 1, 99, 'Most capable multimodal model');

-- Ensure Executive Commander uses auto (smart router) default
UPDATE `ai_agents` SET `model` = 'auto' WHERE `slug` = 'executive-commander' AND (`model` = 'openai/gpt-oss-120b' OR `model` = '');