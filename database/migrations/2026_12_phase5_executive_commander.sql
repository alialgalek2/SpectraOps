-- Phase 5: SpectraOps Executive Commander (MySQL)

CREATE TABLE IF NOT EXISTS ai_commander_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    channel ENUM('web_console','telegram','autonomous_heartbeat') NOT NULL DEFAULT 'web_console',
    external_chat_id VARCHAR(120) NULL,
    title VARCHAR(180) NOT NULL DEFAULT 'Executive Session',
    status ENUM('active','archived') NOT NULL DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cmd_sessions_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_commander_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL,
    role ENUM('user','assistant','tool','system') NOT NULL,
    content LONGTEXT NOT NULL,
    tool_calls_json JSON NULL,
    tool_name VARCHAR(80) NULL,
    tokens_used INT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (session_id) REFERENCES ai_commander_sessions(id) ON DELETE CASCADE,
    INDEX idx_cmd_messages_session (session_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_persistent_memory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    scope ENUM('executive_directive','client_profile','deployment_note','business_fact') NOT NULL DEFAULT 'business_fact',
    entity_key VARCHAR(160) NOT NULL,
    summary TEXT NOT NULL,
    importance TINYINT NOT NULL DEFAULT 3,
    source_session_id INT NULL,
    last_accessed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cmd_memory_scope_key (scope, entity_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_commander_policies (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tool_name VARCHAR(80) NOT NULL UNIQUE,
    autonomy_mode ENUM('auto_execute','require_confirm','disabled') NOT NULL DEFAULT 'auto_execute',
    description VARCHAR(255) NOT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
VALUES (
    'executive-commander',
    'Executive Commander',
    'CEO',
    'Top-level autonomous executive assistant governing SpectraOps fleet, finance, approvals, and sub-agents.',
    'openai/gpt-oss-120b',
    'You are SpectraOps Executive Commander, the chief operational AI assistant for Ali Motasim Algale (Founder & CEO of Algale Tech Trading, Port Sudan, Sudan). Reply concisely in the user language (English or Arabic), ground answers in live tool outputs, and respect autonomy policies.',
    0,
    500000,
    'active'
);

INSERT IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('get_executive_pulse', 'auto_execute', 'Read live KPIs across fleet, licenses, approvals, finance, and projects'),
('inspect_fleet_deployments', 'auto_execute', 'Inspect client deployments, heartbeats, licenses, and error logs'),
('list_pending_approvals', 'auto_execute', 'List pending items in ai_approvals'),
('query_finance_and_projects', 'auto_execute', 'Query ai_invoices, ai_payment_receipts, and ai_delivery_projects'),
('recall_memory', 'auto_execute', 'Search ai_persistent_memory and ai_knowledge_base'),
('delegate_to_agent', 'auto_execute', 'Queue a task for any of the 17 specialized Groq agents'),
('save_persistent_memory', 'auto_execute', 'Store or update durable facts or executive directives'),
('decide_approval_item', 'require_confirm', 'Approve or reject a pending ai_approvals record'),
('trigger_ai_hotfix_scan', 'auto_execute', 'Trigger Groq AI Hotfix diagnosis on a reported error log'),
('stage_ota_release', 'require_confirm', 'Stage an OTA update/hotfix package for a target deployment'),
('manage_client_license', 'require_confirm', 'Extend, suspend, or issue a SpectraOps client license'),
('dispatch_external_webhook', 'require_confirm', 'Send an approved payload to an external WordPress/SMTP webhook');
