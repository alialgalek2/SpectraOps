-- Phase 5: SpectraOps Executive Commander (SQLite)

CREATE TABLE IF NOT EXISTS ai_commander_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    channel TEXT NOT NULL DEFAULT 'web_console' CHECK(channel IN ('web_console','telegram','autonomous_heartbeat')),
    external_chat_id TEXT NULL,
    title TEXT NOT NULL DEFAULT 'Executive Session',
    status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cmd_sessions_status ON ai_commander_sessions(status, updated_at);

CREATE TABLE IF NOT EXISTS ai_commander_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    role TEXT NOT NULL CHECK(role IN ('user','assistant','tool','system')),
    content TEXT NOT NULL,
    tool_calls_json TEXT NULL,
    tool_name TEXT NULL,
    tokens_used INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (session_id) REFERENCES ai_commander_sessions(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_cmd_messages_session ON ai_commander_messages(session_id, id);

CREATE TABLE IF NOT EXISTS ai_persistent_memory (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scope TEXT NOT NULL DEFAULT 'business_fact' CHECK(scope IN ('executive_directive','client_profile','deployment_note','business_fact')),
    entity_key TEXT NOT NULL,
    summary TEXT NOT NULL,
    importance INTEGER NOT NULL DEFAULT 3,
    source_session_id INTEGER NULL,
    last_accessed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cmd_memory_scope_key ON ai_persistent_memory(scope, entity_key);

CREATE TABLE IF NOT EXISTS ai_commander_policies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tool_name TEXT NOT NULL UNIQUE,
    autonomy_mode TEXT NOT NULL DEFAULT 'auto_execute' CHECK(autonomy_mode IN ('auto_execute','require_confirm','disabled')),
    description TEXT NOT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

INSERT OR IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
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

INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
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
