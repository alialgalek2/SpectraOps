-- Phase 2: AI CFO, Collections & Operations Pod (SQLite)

CREATE TABLE IF NOT EXISTS ai_invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_number TEXT NOT NULL UNIQUE,
    source_approval_id INTEGER NULL,
    client_name TEXT NOT NULL,
    client_email TEXT NULL,
    client_phone TEXT NULL,
    language TEXT NOT NULL DEFAULT 'ar' CHECK(language IN ('en','ar')),
    currency TEXT NOT NULL DEFAULT 'SDG' CHECK(currency IN ('SDG','USD')),
    line_items TEXT NOT NULL,
    subtotal REAL NOT NULL DEFAULT 0.00,
    total_amount REAL NOT NULL DEFAULT 0.00,
    amount_paid REAL NOT NULL DEFAULT 0.00,
    payment_channel TEXT NOT NULL DEFAULT 'bankak' CHECK(payment_channel IN ('bankak','fawry','ocash','cash','mixed')),
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','sent','partially_paid','paid','overdue','disputed')),
    due_date TEXT NOT NULL,
    last_reminder_stage INTEGER NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (source_approval_id) REFERENCES ai_approvals(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_invoices_status_due ON ai_invoices(status, due_date);
CREATE INDEX IF NOT EXISTS idx_ai_invoices_number ON ai_invoices(invoice_number);

CREATE TABLE IF NOT EXISTS ai_payment_receipts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NULL,
    task_id INTEGER NULL,
    payment_channel TEXT NOT NULL CHECK(payment_channel IN ('bankak','fawry','ocash','cash')),
    transaction_ref TEXT NOT NULL,
    sender_name TEXT NULL,
    amount_claimed REAL NOT NULL,
    currency TEXT NOT NULL DEFAULT 'SDG' CHECK(currency IN ('SDG','USD')),
    confidence_score REAL NULL,
    anomaly_flags TEXT NULL,
    verification_status TEXT NOT NULL DEFAULT 'pending' CHECK(verification_status IN ('pending','matched','flagged','rejected')),
    verified_by INTEGER NULL,
    verified_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES ai_invoices(id) ON DELETE SET NULL,
    FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_receipts_channel_ref ON ai_payment_receipts(payment_channel, transaction_ref);
CREATE INDEX IF NOT EXISTS idx_ai_receipts_status ON ai_payment_receipts(verification_status, created_at);

INSERT OR IGNORE INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status)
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
