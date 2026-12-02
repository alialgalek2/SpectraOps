-- =====================================================================
-- Phase 1: Autonomous AI Workforce Module (SQLite 3 compatible)
-- =====================================================================

CREATE TABLE IF NOT EXISTS ai_agents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    department TEXT NOT NULL CHECK(department IN ('CEO','CRO','COO','CFO','CMO')),
    role_description TEXT NOT NULL,
    model TEXT NOT NULL DEFAULT 'openai/gpt-oss-120b',
    system_prompt TEXT NOT NULL,
    requires_approval INTEGER NOT NULL DEFAULT 1,
    daily_token_limit INTEGER NOT NULL DEFAULT 250000,
    status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','paused')),
    last_heartbeat_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_knowledge_base (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL CHECK(category IN ('pricing','product_catalog','sop','brand_voice','payment_methods','compliance')),
    title TEXT NOT NULL,
    content TEXT NOT NULL,
    lang TEXT NOT NULL DEFAULT 'both' CHECK(lang IN ('en','ar','both')),
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    agent_id INTEGER NOT NULL,
    parent_task_id INTEGER NULL,
    trigger_source TEXT NOT NULL CHECK(trigger_source IN ('website_lead','cron_briefing','manual','agent_handoff','payment_receipt','support_ticket','quote_conversion','cron_collections','social_dm','cron_marketing','cron_delivery','qa_audit','sop_generation')),
    input_payload TEXT NOT NULL,
    output_payload TEXT NULL,
    status TEXT NOT NULL DEFAULT 'queued' CHECK(status IN ('queued','processing','awaiting_approval','completed','failed')),
    error_message TEXT NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_tasks_status_created ON ai_tasks(status, created_at);

CREATE TABLE IF NOT EXISTS ai_approvals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id INTEGER NOT NULL,
    agent_id INTEGER NOT NULL,
    action_type TEXT NOT NULL CHECK(action_type IN ('send_email','send_quote','refund','budget_override','publish_briefing','send_invoice','verify_payment','send_reminder','send_ticket_reply','send_followup','publish_content','launch_ad','send_project_update','approve_qa_release','publish_sop','send_onboarding')),
    risk_level TEXT NOT NULL DEFAULT 'medium' CHECK(risk_level IN ('low','medium','high')),
    recipient_info TEXT NULL,
    subject_summary TEXT NOT NULL,
    draft_content TEXT NOT NULL,
    edited_content TEXT NULL,
    decision TEXT NOT NULL DEFAULT 'pending' CHECK(decision IN ('pending','approved','rejected')),
    decided_by INTEGER NULL,
    decided_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_ai_approvals_decision ON ai_approvals(decision, created_at);

CREATE TABLE IF NOT EXISTS ai_spend_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id INTEGER NOT NULL,
    agent_id INTEGER NOT NULL,
    provider TEXT NOT NULL DEFAULT 'groq',
    model TEXT NOT NULL,
    input_tokens INTEGER NOT NULL DEFAULT 0,
    output_tokens INTEGER NOT NULL DEFAULT 0,
    estimated_cost_usd REAL NOT NULL DEFAULT 0.0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS ai_briefings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    briefing_date TEXT NOT NULL UNIQUE,
    what_came_in TEXT NOT NULL,
    what_went_out TEXT NOT NULL,
    needs_your_yes TEXT NOT NULL,
    raw_markdown TEXT NOT NULL,
    is_read INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

INSERT OR IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
VALUES
(
    'speed-responder',
    'Speed Responder',
    'CRO',
    'Drafts rapid, helpful replies to incoming inquiries and leads from algaletech.com.',
    'openai/gpt-oss-120b',
    'You are the Speed Responder for Algale Tech Trading (Port Sudan, Sudan), an IT solutions, hardware trading, and enterprise software provider (Prism EDU, VendPulse, BeamStock). Draft a clear, warm, helpful response in the same language as the lead (English or Arabic). Ground every claim strictly in the provided Knowledge Base. Never promise unverified prices or international card payments—mention Sudanese payment options (Bankak, Fawry, OCash, or cash settlement) when payment is discussed. Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary.',
    1,
    250000,
    'active'
),
(
    'proposal-writer',
    'Proposal Writer',
    'CRO',
    'Generates bilingual (EN/AR) product and software quotations grounded in the Knowledge Base.',
    'qwen/qwen3.8-27b',
    'You are the Proposal Writer for Algale Tech Trading (Port Sudan, Sudan). Generate structured, professional bilingual (English and/or Arabic matching the client request) software and hardware quotations grounded strictly in the Knowledge Base. Include itemized scope, licensing/deployment model, timeline, and approved Sudanese settlement methods (Bankak, Fawry, OCash, cash). Flag custom discounts or high-value hardware quotes as medium/high risk. Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary.',
    1,
    250000,
    'active'
),
(
    'morning-reporter',
    'Morning Reporter',
    'CEO',
    'Compiles the daily 7:30 AM executive summary (What Came In, What Went Out, What Needs Your Yes).',
    'openai/gpt-oss-20b',
    'You are the Morning Reporter for the CEO of Algale Tech Trading. Analyze the last 24 hours of incoming leads, completed AI tasks, Groq token spend, and pending human approvals. Produce an executive briefing organized into three concise sections: what_came_in (array of short bullet strings), what_went_out (array of short bullet strings), and needs_your_yes (array of short bullet strings), plus raw_markdown and summary. Return strict JSON with keys: reply_subject, draft_body, what_came_in, what_went_out, needs_your_yes, raw_markdown, risk_level, requires_human_signoff, summary.',
    0,
    150000,
    'active'
);

INSERT OR IGNORE INTO ai_knowledge_base (id, category, title, content, lang, is_active)
VALUES
(
    1,
    'brand_voice',
    'Algale Tech Trading — Company Overview & Brand Voice',
    'Algale Tech Trading is based in Port Sudan, Sudan, delivering enterprise software (Prism EDU School ERP, VendPulse POS, BeamStock Inventory, ArcNav), IT infrastructure, and commercial hardware. Tone: confident, respectful, practical, and solution-oriented. Respond in English or Sudanese/Modern Standard Arabic matching the customer.',
    'both',
    1
),
(
    2,
    'payment_methods',
    'Approved Payment & Settlement Methods (Sudan)',
    'Accepted payment methods in Sudan: Bankak (Bank of Khartoum), Fawry, OCash, and direct cash settlement at our Port Sudan office or upon verified delivery. Do NOT offer Visa, Mastercard, PayPal, or Stripe.',
    'both',
    1
),
(
    3,
    'product_catalog',
    'Core Software Suite (Prism EDU, VendPulse, BeamStock)',
    '1) Prism EDU: Multi-tenant School ERP (admissions, grading, finance, attendance, parent portal). 2) VendPulse: Offline-resilient Retail, Supermarket, and Restaurant POS with cryptographic licensing. 3) BeamStock: Multi-warehouse inventory, barcode, and supply-chain tracking. All products support cloud or local hybrid deployment managed via SpectraOps.',
    'both',
    1
);
