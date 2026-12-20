-- Step 1: 24/7 Cloud PHP Worker, Natural-Language Workflows, Named Routines & App Connectors (SQLite)

CREATE TABLE IF NOT EXISTS ai_cloud_worker_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    run_source TEXT NOT NULL DEFAULT 'cpanel_cli' CHECK(run_source IN ('cpanel_cli','http_cron','instant_webhook','manual_ui')),
    tasks_claimed INTEGER NOT NULL DEFAULT 0,
    tasks_completed INTEGER NOT NULL DEFAULT 0,
    tasks_failed INTEGER NOT NULL DEFAULT 0,
    sweeps_triggered TEXT NULL,
    duration_ms INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'completed' CHECK(status IN ('running','completed','failed')),
    error_message TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cloud_runs_created ON ai_cloud_worker_runs(created_at);

CREATE TABLE IF NOT EXISTS ai_cron_state (
    job_key TEXT PRIMARY KEY,
    last_run_at DATETIME NULL,
    last_status TEXT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_commander_workflows (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    instruction_prompt TEXT NOT NULL,
    schedule_type TEXT NOT NULL DEFAULT 'daily' CHECK(schedule_type IN ('hourly','daily','weekly','interval_hours')),
    run_time_cat TEXT NOT NULL DEFAULT '09:00',
    day_of_week INTEGER NULL,
    interval_hours INTEGER NULL,
    requires_approval INTEGER NOT NULL DEFAULT 1,
    is_active INTEGER NOT NULL DEFAULT 1,
    last_run_at DATETIME NULL,
    last_result_summary TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cmd_wf_active ON ai_commander_workflows(is_active, schedule_type);

CREATE TABLE IF NOT EXISTS ai_commander_routines (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    trigger_phrases TEXT NOT NULL,
    steps_json TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_app_connections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    config_json TEXT NULL,
    is_enabled INTEGER NOT NULL DEFAULT 0,
    last_checked_at DATETIME NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

INSERT OR IGNORE INTO ai_commander_routines (slug, title, trigger_phrases, steps_json, is_active)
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

INSERT OR IGNORE INTO ai_app_connections (provider, display_name, config_json, is_enabled)
VALUES
('corporate_email_imap_smtp', 'Corporate Email (info@algaletech.com)', '{"account":"info@algaletech.com","imap_port":993,"smtp_port":587}', 0),
('composio_bridge', 'Composio / External MCP Bridge', '{"base_url":"https://backend.composio.dev/api/v2","entity_id":"default"}', 0),
('wordpress_wpvibe', 'WordPress (algaletech.com WPVibe)', '{"site_url":"https://www.algaletech.com"}', 1);

-- Commander policies (Groq + OpenAI + Gemini only, no OpenRouter)
INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('switch_commander_brain', 'auto_execute', 'Switch Executive Commander active LLM brain across Groq, OpenAI, and Gemini'),
('run_security_audit', 'auto_execute', 'Run defensive SSL, header, and sensitive-path exposure audit on company domains'),
('create_scheduled_workflow', 'auto_execute', 'Create or toggle a 24/7 recurring natural-language workflow'),
('run_named_routine', 'auto_execute', 'Execute or save a multi-step named Commander routine'),
('check_corporate_inbox', 'auto_execute', 'Fetch and summarize recent unread emails from info@algaletech.com'),
('draft_corporate_email', 'require_confirm', 'Queue an outbound email draft from info@algaletech.com for approval'),
('call_external_connector', 'require_confirm', 'Dispatch an action via Composio or WordPress WPVibe connector');