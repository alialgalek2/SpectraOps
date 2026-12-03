-- Step 3: Company Social Media Publishing, Scheduling & Engagement Engine (SQLite)

CREATE TABLE IF NOT EXISTS ai_social_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    platform TEXT NOT NULL CHECK(platform IN ('facebook','instagram','linkedin')),
    account_name TEXT NOT NULL,
    account_external_id TEXT NOT NULL,
    access_token_enc TEXT NOT NULL,
    token_expires_at DATETIME NULL,
    status TEXT NOT NULL DEFAULT 'connected' CHECK(status IN ('connected','expired','disconnected')),
    last_synced_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_social_acc_plat ON ai_social_accounts(platform, status);

CREATE TABLE IF NOT EXISTS ai_social_posts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    calendar_id INTEGER NULL,
    account_id INTEGER NOT NULL,
    platform TEXT NOT NULL CHECK(platform IN ('facebook','instagram','linkedin')),
    language TEXT NOT NULL DEFAULT 'bilingual' CHECK(language IN ('en','ar','bilingual')),
    caption TEXT NOT NULL,
    media_url TEXT NULL,
    scheduled_for DATETIME NULL,
    status TEXT NOT NULL DEFAULT 'awaiting_approval' CHECK(status IN ('draft','awaiting_approval','scheduled','published','failed')),
    external_post_id TEXT NULL,
    external_post_url TEXT NULL,
    likes_count INTEGER NOT NULL DEFAULT 0,
    comments_count INTEGER NOT NULL DEFAULT 0,
    error_message TEXT NULL,
    published_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (account_id) REFERENCES ai_social_accounts(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_social_posts_sched ON ai_social_posts(status, scheduled_for);

INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('publish_social_post', 'require_confirm', 'Publish a post immediately to Facebook Page, Instagram Business, or LinkedIn Company Page'),
('schedule_social_campaign', 'auto_execute', 'Schedule a social media post for automated 24/7 cloud publishing'),
('sync_social_engagement', 'auto_execute', 'Sync post likes/comments and convert high-intent social inquiries into leads');
