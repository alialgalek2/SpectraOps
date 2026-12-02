-- =====================================================================
-- Phase 1: Autonomous AI Workforce Module (Powered by Google Gemini)
-- Engine: MySQL 8.0+ / MariaDB 10.5+
-- =====================================================================

CREATE TABLE IF NOT EXISTS ai_agents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    department ENUM('CEO','CRO','COO','CFO','CMO') NOT NULL,
    role_description VARCHAR(255) NOT NULL,
    model VARCHAR(80) NOT NULL DEFAULT 'openai/gpt-oss-120b',
    system_prompt TEXT NOT NULL,
    requires_approval TINYINT(1) NOT NULL DEFAULT 1,
    daily_token_limit INT NOT NULL DEFAULT 250000,
    status ENUM('active','paused') NOT NULL DEFAULT 'active',
    last_heartbeat_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ai_agents_status (status),
    INDEX idx_ai_agents_dept (department)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_knowledge_base (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category ENUM('pricing','product_catalog','sop','brand_voice','payment_methods','compliance') NOT NULL,
    title VARCHAR(180) NOT NULL,
    content LONGTEXT NOT NULL,
    lang ENUM('en','ar','both') NOT NULL DEFAULT 'both',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ai_kb_cat_active (category, is_active),
    INDEX idx_ai_kb_lang (lang)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    agent_id INT NOT NULL,
    parent_task_id INT NULL,
    trigger_source ENUM('website_lead','cron_briefing','manual','agent_handoff') NOT NULL,
    input_payload JSON NOT NULL,
    output_payload JSON NULL,
    status ENUM('queued','processing','awaiting_approval','completed','failed') NOT NULL DEFAULT 'queued',
    error_message TEXT NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL,
    INDEX idx_ai_tasks_status_created (status, created_at),
    INDEX idx_ai_tasks_agent_status (agent_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_approvals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NOT NULL,
    agent_id INT NOT NULL,
    action_type ENUM('send_email','send_quote','refund','budget_override','publish_briefing') NOT NULL,
    risk_level ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    recipient_info VARCHAR(255) NULL,
    subject_summary VARCHAR(255) NOT NULL,
    draft_content LONGTEXT NOT NULL,
    edited_content LONGTEXT NULL,
    decision ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    decided_by INT NULL,
    decided_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE,
    INDEX idx_ai_approvals_decision (decision, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_spend_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NOT NULL,
    agent_id INT NOT NULL,
    provider VARCHAR(50) NOT NULL DEFAULT 'groq',
    model VARCHAR(80) NOT NULL,
    input_tokens INT NOT NULL DEFAULT 0,
    output_tokens INT NOT NULL DEFAULT 0,
    estimated_cost_usd DECIMAL(10,5) NOT NULL DEFAULT 0.00000,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE,
    INDEX idx_ai_spend_agent_date (agent_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_briefings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    briefing_date DATE NOT NULL UNIQUE,
    what_came_in JSON NOT NULL,
    what_went_out JSON NOT NULL,
    needs_your_yes JSON NOT NULL,
    raw_markdown LONGTEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ai_briefings_date (briefing_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Seed Data: First 3 Gemini Agents & Algale Tech Knowledge Base
-- =====================================================================

INSERT IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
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

INSERT IGNORE INTO ai_knowledge_base (id, category, title, content, lang, is_active)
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
