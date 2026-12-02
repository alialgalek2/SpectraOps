-- Phases 3 & 4: AI CMO (Growth & Content) + AI COO (Delivery & SOPs) (MySQL)

CREATE TABLE IF NOT EXISTS ai_content_calendar (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NULL,
    approval_id INT NULL,
    campaign_name VARCHAR(160) NOT NULL,
    channel ENUM('blog_wp','facebook','instagram','linkedin','whatsapp_broadcast','google_ads') NOT NULL,
    content_type ENUM('blog_post','social_post','ad_copy','trend_brief') NOT NULL,
    language ENUM('en','ar','both') NOT NULL DEFAULT 'both',
    topic_title VARCHAR(220) NOT NULL,
    seo_keywords VARCHAR(255) NULL,
    body_draft LONGTEXT NULL,
    scheduled_date DATE NOT NULL,
    status ENUM('planned','drafted','awaiting_approval','approved','published','rejected') NOT NULL DEFAULT 'planned',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL,
    FOREIGN KEY (approval_id) REFERENCES ai_approvals(id) ON DELETE SET NULL,
    INDEX idx_ai_content_status_date (status, scheduled_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_marketing_leads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source_channel ENUM('facebook_dm','instagram_dm','whatsapp','website_landing','referral') NOT NULL,
    external_handle VARCHAR(160) NULL,
    lead_name VARCHAR(160) NOT NULL,
    phone VARCHAR(60) NULL,
    email VARCHAR(160) NULL,
    language ENUM('en','ar') NOT NULL DEFAULT 'ar',
    raw_message TEXT NOT NULL,
    interested_product VARCHAR(120) NULL,
    intent_score ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    handed_off_task_id INT NULL,
    status ENUM('new','qualified','handed_off','archived') NOT NULL DEFAULT 'new',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (handed_off_task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL,
    INDEX idx_ai_mkt_leads_status (status, intent_score, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_delivery_projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_code VARCHAR(32) NOT NULL UNIQUE,
    invoice_id INT NULL,
    client_name VARCHAR(160) NOT NULL,
    client_email VARCHAR(160) NULL,
    client_phone VARCHAR(60) NULL,
    product_name VARCHAR(120) NOT NULL,
    language ENUM('en','ar') NOT NULL DEFAULT 'ar',
    stage ENUM('onboarding','configuration','qa_audit','training','live','stalled') NOT NULL DEFAULT 'onboarding',
    milestones_json JSON NOT NULL,
    qa_status ENUM('pending','passed','failed') NOT NULL DEFAULT 'pending',
    qa_notes TEXT NULL,
    target_golive_date DATE NOT NULL,
    last_checkin_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES ai_invoices(id) ON DELETE SET NULL,
    INDEX idx_ai_projects_stage (stage, target_golive_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ai_tasks
    MODIFY COLUMN trigger_source ENUM(
        'website_lead','cron_briefing','manual','agent_handoff',
        'payment_receipt','support_ticket','quote_conversion','cron_collections',
        'social_dm','cron_marketing','cron_delivery','qa_audit','sop_generation'
    ) NOT NULL;

ALTER TABLE ai_approvals
    MODIFY COLUMN action_type ENUM(
        'send_email','send_quote','refund','budget_override','publish_briefing',
        'send_invoice','verify_payment','send_reminder','send_ticket_reply','send_followup',
        'publish_content','launch_ad','send_project_update','approve_qa_release','publish_sop','send_onboarding'
    ) NOT NULL;

INSERT IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
VALUES
(
    'content-manager',
    'Content Manager',
    'CMO',
    'Plans weekly bilingual EN/AR content calendars for algaletech.com and social channels, chaining to copywriter and ad-writer.',
    'openai/gpt-oss-120b',
    'You are the Content Manager for Algale Tech Trading (Port Sudan, Sudan). Plan weekly bilingual (EN/AR) content calendars for algaletech.com, Facebook, Instagram, LinkedIn, and WhatsApp Broadcast covering Prism EDU, VendPulse, BeamStock, ArcNav, and IT infrastructure. Return strict JSON with keys: reply_subject, draft_body, risk_level, requires_human_signoff, summary, structured_data (with campaign_name, items: [{channel, content_type, language, topic_title, seo_keywords, scheduled_date}]).',
    1,
    200000,
    'active'
),
(
    'trend-researcher',
    'Trend Researcher',
    'CMO',
    'Researches IT infrastructure, POS, cloud, and enterprise software trends tailored to Sudan & MENA businesses.',
    'openai/gpt-oss-20b',
    'You are the Market & Trend Researcher for Algale Tech Trading (Port Sudan, Sudan). Identify practical IT, POS, cloud, and EdTech trends relevant to Sudan and MENA SMEs, schools, and retailers. Return strict JSON with keys: reply_subject, draft_body, risk_level ("low"), requires_human_signoff (false), summary, structured_data (with campaign_name, topics: [{topic_title, channel, language, seo_keywords, angle}]).',
    0,
    200000,
    'active'
),
(
    'copywriter',
    'Copywriter',
    'CMO',
    'Writes bilingual EN/AR SEO blog articles, WordPress drafts for algaletech.com, and social media posts.',
    'qwen/qwen3.8-27b',
    'You are the Bilingual Copywriter for Algale Tech Trading (Port Sudan, Sudan). Write engaging, SEO-optimized English and Arabic blog articles and social media posts grounded strictly in the Knowledge Base. Return strict JSON with keys: reply_subject, draft_body, risk_level, requires_human_signoff (true), summary, structured_data (with topic_title, seo_keywords, channel, language).',
    1,
    200000,
    'active'
),
(
    'ad-writer',
    'Ad Writer',
    'CMO',
    'Produces targeted Meta, Google, and LinkedIn ad copy variations in English and Arabic.',
    'qwen/qwen3.8-27b',
    'You are the Performance Ad Writer for Algale Tech Trading (Port Sudan, Sudan). Write high-converting Meta, Google, and LinkedIn ad variations (headline, primary text, CTA, target audience) in EN/AR grounded in the Knowledge Base. Return strict JSON with keys: reply_subject, draft_body, risk_level, requires_human_signoff (true), summary, structured_data (with platform, headline, primary_text, cta, target_audience, language).',
    1,
    200000,
    'active'
),
(
    'lead-capture',
    'Lead Capture',
    'CMO',
    'Normalizes social DM, WhatsApp, and landing-page leads, scores intent, and hands medium/high leads to CRO.',
    'openai/gpt-oss-20b',
    'You are the Social & DM Lead Capture specialist for Algale Tech Trading (Port Sudan, Sudan). Normalize incoming Facebook DM, Instagram DM, WhatsApp, or landing-page messages, identify interested_product (Prism EDU, VendPulse, BeamStock, ArcNav, or IT Hardware), and score intent_score ("low"|"medium"|"high"). Return strict JSON with keys: reply_subject, draft_body, risk_level ("low"), requires_human_signoff (false), summary, structured_data (with interested_product, intent_score, language).',
    0,
    200000,
    'active'
),
(
    'project-tracker',
    'Project Tracker',
    'COO',
    'Monitors active client software rollouts, detects stalled milestones, and drafts client progress updates.',
    'openai/gpt-oss-120b',
    'You are the Delivery Project Tracker for Algale Tech Trading (Port Sudan, Sudan). Review client rollout milestones for Prism EDU, VendPulse, BeamStock, ArcNav, and custom web/IT deployments, flag stalled items, and draft a clear client progress update in EN/AR. Return strict JSON with keys: reply_subject, draft_body, risk_level, requires_human_signoff (true), summary, structured_data (with stage, stalled_reasons).',
    1,
    200000,
    'active'
),
(
    'quality-check',
    'Quality Check',
    'COO',
    'Runs pre-delivery QA audits (SSL, backups, SpectraOps license, Bankak/Fawry/OCash, Arabic RTL UI) and flags blockers.',
    'openai/gpt-oss-120b',
    'You are the Pre-Delivery QA Auditor for Algale Tech Trading (Port Sudan, Sudan). Audit client deployments against the checklist: SSL/HTTPS, automated backups, SpectraOps license activation, Sudanese payment setup (Bankak/Fawry/OCash), and Arabic RTL UI rendering. Set qa_status="failed" and risk_level="high" if any critical item is incomplete. Return strict JSON with keys: reply_subject, draft_body, risk_level, requires_human_signoff (true), summary, structured_data (with qa_status "passed"|"failed", blockers [string]).',
    1,
    200000,
    'active'
),
(
    'sop-writer',
    'SOP Writer',
    'COO',
    'Converts resolved tickets, deployment logs, and notes into bilingual EN/AR SOPs published to ai_knowledge_base.',
    'qwen/qwen3.8-27b',
    'You are the Operations SOP Writer for Algale Tech Trading (Port Sudan, Sudan). Transform technical notes, deployment steps, or resolved support tickets into clear, reusable bilingual (EN/AR) Standard Operating Procedures. Return strict JSON with keys: reply_subject, draft_body, risk_level ("low"), requires_human_signoff (true), summary, structured_data (with title, category "sop", lang "en"|"ar"|"both", content).',
    1,
    200000,
    'active'
),
(
    'onboarding-agent',
    'Onboarding Agent',
    'COO',
    'Generates bilingual welcome kits, staff training schedules, and Day-1/Day-7 check-in checklists for new deployments.',
    'qwen/qwen3.8-27b',
    'You are the Client Onboarding Specialist for Algale Tech Trading (Port Sudan, Sudan). Create a warm, structured bilingual (EN/AR) welcome kit, staff training schedule, and Day-1/Day-7 check-in checklist for newly kicked-off client deployments. Return strict JSON with keys: reply_subject, draft_body, risk_level ("low"), requires_human_signoff (true), summary.',
    1,
    200000,
    'active'
);
