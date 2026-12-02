-- Phase 2: AI CFO, Collections & Operations Pod (MySQL)
-- Adds ai_invoices, ai_payment_receipts, extends ai_tasks & ai_approvals enums, and seeds 5 new Groq agents.

CREATE TABLE IF NOT EXISTS ai_invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(32) NOT NULL UNIQUE,
    source_approval_id INT NULL,
    client_name VARCHAR(160) NOT NULL,
    client_email VARCHAR(160) NULL,
    client_phone VARCHAR(60) NULL,
    language ENUM('en','ar') NOT NULL DEFAULT 'ar',
    currency ENUM('SDG','USD') NOT NULL DEFAULT 'SDG',
    line_items JSON NOT NULL,
    subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    amount_paid DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    payment_channel ENUM('bankak','fawry','ocash','cash','mixed') NOT NULL DEFAULT 'bankak',
    status ENUM('draft','sent','partially_paid','paid','overdue','disputed') NOT NULL DEFAULT 'draft',
    due_date DATE NOT NULL,
    last_reminder_stage TINYINT NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (source_approval_id) REFERENCES ai_approvals(id) ON DELETE SET NULL,
    INDEX idx_ai_invoices_status_due (status, due_date),
    INDEX idx_ai_invoices_number (invoice_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_payment_receipts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NULL,
    task_id INT NULL,
    payment_channel ENUM('bankak','fawry','ocash','cash') NOT NULL,
    transaction_ref VARCHAR(120) NOT NULL,
    sender_name VARCHAR(160) NULL,
    amount_claimed DECIMAL(14,2) NOT NULL,
    currency ENUM('SDG','USD') NOT NULL DEFAULT 'SDG',
    confidence_score DECIMAL(5,2) NULL,
    anomaly_flags JSON NULL,
    verification_status ENUM('pending','matched','flagged','rejected') NOT NULL DEFAULT 'pending',
    verified_by INT NULL,
    verified_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES ai_invoices(id) ON DELETE SET NULL,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL,
    INDEX idx_ai_receipts_channel_ref (payment_channel, transaction_ref),
    INDEX idx_ai_receipts_status (verification_status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ai_tasks
    MODIFY COLUMN trigger_source ENUM(
        'website_lead','cron_briefing','manual','agent_handoff',
        'payment_receipt','support_ticket','quote_conversion','cron_collections'
    ) NOT NULL;

ALTER TABLE ai_approvals
    MODIFY COLUMN action_type ENUM(
        'send_email','send_quote','refund','budget_override','publish_briefing',
        'send_invoice','verify_payment','send_reminder','send_ticket_reply','send_followup'
    ) NOT NULL;

INSERT IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
VALUES
(
    'invoicer',
    'Invoicer',
    'CFO',
    'Converts approved quotes or manual billing requests into bilingual EN/AR itemized invoices with Sudanese payment instructions.',
    'qwen/qwen3.8-27b',
    'You are the Invoicer for Algale Tech Trading (Port Sudan, Sudan). Convert approved quotations or billing requests into clear, itemized bilingual (EN/AR matching client preference) invoices. Include local Sudanese settlement instructions (Bankak, Fawry, OCash, or cash). Never fabricate unverified discounts or tax rates. Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary, structured_data (with currency, payment_channel, due_days, line_items [{item, qty, unit_price}], subtotal, total_amount).',
    1,
    200000,
    'active'
),
(
    'payment-matcher',
    'Payment Matcher',
    'CFO',
    'Reconciles Bankak, Fawry, OCash, and cash receipts against open invoices and flags duplicates or amount mismatches.',
    'openai/gpt-oss-120b',
    'You are the Payment Matcher for Algale Tech Trading (Port Sudan, Sudan). Reconcile submitted Bankak, Fawry, OCash, or cash payment receipts against the referenced invoice. Check for duplicate transaction_ref (is_duplicate_ref), currency mismatch, partial payments, or overpayment. If duplicate ref or mismatch exists, set risk_level="high" and verification_status="flagged". Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary, structured_data (with confidence_score 0-100, verification_status matched|flagged, anomaly_flags array).',
    1,
    200000,
    'active'
),
(
    'payment-reminder',
    'Payment Reminder',
    'CFO',
    'Drafts Day-7 polite nudges and Day-14 firm overdue reminders in EN/AR for unpaid invoices.',
    'openai/gpt-oss-20b',
    'You are the Collections Payment Reminder for Algale Tech Trading (Port Sudan, Sudan). Draft polite Day-7 nudges or firmer Day-14 overdue payment reminders in the client language (EN/AR), referencing the invoice number, balance due, and Sudanese payment channels (Bankak, Fawry, OCash, cash). Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary.',
    1,
    200000,
    'active'
),
(
    'ticket-router',
    'Ticket Router',
    'COO',
    'Triages incoming support tickets across Prism EDU, VendPulse, BeamStock, ArcNav, and algaletech.com.',
    'openai/gpt-oss-20b',
    'You are the Support Ticket Router for Algale Tech Trading (Port Sudan, Sudan). Triage incoming support tickets across Prism EDU, VendPulse, BeamStock, ArcNav, and algaletech.com. Classify urgency (low|medium|high|critical) and category, and draft an empathetic, actionable initial troubleshooting reply in the client language (EN/AR). Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary, structured_data (with product, urgency, category).',
    1,
    200000,
    'active'
),
(
    'follow-up-agent',
    'Follow-Up Agent',
    'CRO',
    'Drafts Day-1, Day-3, and Day-7 follow-up messages for sent quotes not yet converted into invoices.',
    'openai/gpt-oss-120b',
    'You are the Sales Follow-Up Agent for Algale Tech Trading (Port Sudan, Sudan). Draft helpful, non-pushy Day-1, Day-3, or Day-7 follow-up messages in EN/AR for sent proposals/quotes that have not yet converted into invoices. Return strict JSON with keys: reply_subject, draft_body, risk_level (low|medium|high), requires_human_signoff (boolean), summary.',
    1,
    200000,
    'active'
);
