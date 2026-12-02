-- Phases 3 & 4: AI CMO (Growth & Content) + AI COO (Delivery & SOPs) (SQLite)

CREATE TABLE IF NOT EXISTS ai_content_calendar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id INTEGER NULL,
    approval_id INTEGER NULL,
    campaign_name TEXT NOT NULL,
    channel TEXT NOT NULL CHECK(channel IN ('blog_wp','facebook','instagram','linkedin','whatsapp_broadcast','google_ads')),
    content_type TEXT NOT NULL CHECK(content_type IN ('blog_post','social_post','ad_copy','trend_brief')),
    language TEXT NOT NULL DEFAULT 'both' CHECK(language IN ('en','ar','both')),
    topic_title TEXT NOT NULL,
    seo_keywords TEXT NULL,
    body_draft TEXT NULL,
    scheduled_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'planned' CHECK(status IN ('planned','drafted','awaiting_approval','approved','published','rejected')),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL,
    FOREIGN KEY (approval_id) REFERENCES ai_approvals(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_content_status_date ON ai_content_calendar(status, scheduled_date);

CREATE TABLE IF NOT EXISTS ai_marketing_leads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_channel TEXT NOT NULL CHECK(source_channel IN ('facebook_dm','instagram_dm','whatsapp','website_landing','referral')),
    external_handle TEXT NULL,
    lead_name TEXT NOT NULL,
    phone TEXT NULL,
    email TEXT NULL,
    language TEXT NOT NULL DEFAULT 'ar' CHECK(language IN ('en','ar')),
    raw_message TEXT NOT NULL,
    interested_product TEXT NULL,
    intent_score TEXT NOT NULL DEFAULT 'medium' CHECK(intent_score IN ('low','medium','high')),
    handed_off_task_id INTEGER NULL,
    status TEXT NOT NULL DEFAULT 'new' CHECK(status IN ('new','qualified','handed_off','archived')),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (handed_off_task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_mkt_leads_status ON ai_marketing_leads(status, intent_score, created_at);

CREATE TABLE IF NOT EXISTS ai_delivery_projects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_code TEXT NOT NULL UNIQUE,
    invoice_id INTEGER NULL,
    client_name TEXT NOT NULL,
    client_email TEXT NULL,
    client_phone TEXT NULL,
    product_name TEXT NOT NULL,
    language TEXT NOT NULL DEFAULT 'ar' CHECK(language IN ('en','ar')),
    stage TEXT NOT NULL DEFAULT 'onboarding' CHECK(stage IN ('onboarding','configuration','qa_audit','training','live','stalled')),
    milestones_json TEXT NOT NULL,
    qa_status TEXT NOT NULL DEFAULT 'pending' CHECK(qa_status IN ('pending','passed','failed')),
    qa_notes TEXT NULL,
    target_golive_date TEXT NOT NULL,
    last_checkin_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES ai_invoices(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_projects_stage ON ai_delivery_projects(stage, target_golive_date);

INSERT OR IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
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
