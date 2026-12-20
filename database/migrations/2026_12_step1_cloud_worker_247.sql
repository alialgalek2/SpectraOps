-- Step 1: 24/7 Cloud PHP Worker, Natural-Language Workflows, Named Routines & App Connectors (MySQL)

CREATE TABLE IF NOT EXISTS `ai_cloud_worker_runs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `run_source` VARCHAR(32) NOT NULL DEFAULT 'cpanel_cli' CHECK(`run_source` IN ('cpanel_cli','http_cron','instant_webhook','manual_ui')),
    `tasks_claimed` INT NOT NULL DEFAULT 0,
    `tasks_completed` INT NOT NULL DEFAULT 0,
    `tasks_failed` INT NOT NULL DEFAULT 0,
    `sweeps_triggered` TEXT NULL,
    `duration_ms` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(16) NOT NULL DEFAULT 'completed' CHECK(`status` IN ('running','completed','failed')),
    `error_message` TEXT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_cloud_runs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_cron_state` (
    `job_key` VARCHAR(128) PRIMARY KEY,
    `last_run_at` DATETIME NULL,
    `last_status` VARCHAR(32) NULL,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_commander_workflows` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(160) NOT NULL,
    `instruction_prompt` TEXT NOT NULL,
    `schedule_type` VARCHAR(32) NOT NULL DEFAULT 'daily' CHECK(`schedule_type` IN ('hourly','daily','weekly','interval_hours')),
    `run_time_cat` VARCHAR(8) NOT NULL DEFAULT '09:00',
    `day_of_week` TINYINT NULL,
    `interval_hours` SMALLINT NULL,
    `requires_approval` TINYINT(1) NOT NULL DEFAULT 1,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_run_at` DATETIME NULL,
    `last_result_summary` TEXT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_cmd_wf_active` (`is_active`, `schedule_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_commander_routines` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `slug` VARCHAR(80) NOT NULL UNIQUE,
    `title` VARCHAR(160) NOT NULL,
    `trigger_phrases` TEXT NOT NULL,
    `steps_json` TEXT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_app_connections` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `provider` VARCHAR(64) NOT NULL UNIQUE,
    `display_name` VARCHAR(120) NOT NULL,
    `config_json` TEXT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `last_checked_at` DATETIME NULL,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ai_commander_routines` (`slug`, `title`, `trigger_phrases`, `steps_json`, `is_active`)
VALUES
(
    'morning-command',
    'Morning Command Briefing',
    'morning command,run morning command,روتين الصباح,تقرير الصباح',
    '[{"tool":"get_executive_pulse","args":{}},{"tool":"inspect_fleet_deployments","args":{"limit":15}},{"tool":"list_pending_approvals","args":{"limit":15}},{"tool":"query_finance_and_projects","args":{}}]',
    1
),
(
    'full-security-patrol',
    'Full Infrastructure Security Patrol',
    'security patrol,run security patrol,فحص الأمان,دورية الأمان',
    '[{"tool":"run_security_audit","args":{"targets":["algaletech.com","spectraops.algaletech.com","prismedu.algaletech.com"]}}]',
    1
);

INSERT IGNORE INTO `ai_app_connections` (`provider`, `display_name`, `config_json`, `is_enabled`)
VALUES
('corporate_email_imap_smtp', 'Corporate Email (info@algaletech.com)', '{"account":"info@algaletech.com","imap_port":993,"smtp_port":587}', 0),
('composio_bridge', 'Composio / External MCP Bridge', '{"base_url":"https://backend.composio.dev/api/v2","entity_id":"default"}', 0),
('wordpress_wpvibe', 'WordPress (algaletech.com WPVibe)', '{"site_url":"https://www.algaletech.com"}', 1);

-- Commander policies (Groq + OpenAI + Gemini only, no OpenRouter)
INSERT IGNORE INTO `ai_commander_policies` (`tool_name`, `autonomy_mode`, `description`)
VALUES
('switch_commander_brain', 'auto_execute', 'Switch Executive Commander active LLM brain across Groq, OpenAI, and Gemini'),
('run_security_audit', 'auto_execute', 'Run defensive SSL, header, and sensitive-path exposure audit on company domains'),
('create_scheduled_workflow', 'auto_execute', 'Create or toggle a 24/7 recurring natural-language workflow'),
('run_named_routine', 'auto_execute', 'Execute or save a multi-step named Commander routine'),
('check_corporate_inbox', 'auto_execute', 'Fetch and summarize recent unread emails from info@algaletech.com'),
('draft_corporate_email', 'require_confirm', 'Queue an outbound email draft from info@algaletech.com for approval'),
('call_external_connector', 'require_confirm', 'Dispatch an action via Composio or WordPress WPVibe connector');