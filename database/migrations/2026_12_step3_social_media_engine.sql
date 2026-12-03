-- Step 3: Company Social Media Publishing, Scheduling & Engagement Engine (MySQL)

CREATE TABLE IF NOT EXISTS ai_social_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    platform ENUM('facebook','instagram','linkedin') NOT NULL,
    account_name VARCHAR(140) NOT NULL,
    account_external_id VARCHAR(120) NOT NULL,
    access_token_enc TEXT NOT NULL,
    token_expires_at DATETIME NULL,
    status ENUM('connected','expired','disconnected') NOT NULL DEFAULT 'connected',
    last_synced_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_social_acc_plat (platform, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_social_posts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    calendar_id INT NULL,
    account_id INT NOT NULL,
    platform ENUM('facebook','instagram','linkedin') NOT NULL,
    language ENUM('en','ar','bilingual') NOT NULL DEFAULT 'bilingual',
    caption TEXT NOT NULL,
    media_url VARCHAR(500) NULL,
    scheduled_for DATETIME NULL,
    status ENUM('draft','awaiting_approval','scheduled','published','failed') NOT NULL DEFAULT 'awaiting_approval',
    external_post_id VARCHAR(160) NULL,
    external_post_url VARCHAR(500) NULL,
    likes_count INT NOT NULL DEFAULT 0,
    comments_count INT NOT NULL DEFAULT 0,
    error_message TEXT NULL,
    published_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (account_id) REFERENCES ai_social_accounts(id) ON DELETE CASCADE,
    INDEX idx_social_posts_sched (status, scheduled_for)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('publish_social_post', 'require_confirm', 'Publish a post immediately to Facebook Page, Instagram Business, or LinkedIn Company Page'),
('schedule_social_campaign', 'auto_execute', 'Schedule a social media post for automated 24/7 cloud publishing'),
('sync_social_engagement', 'auto_execute', 'Sync post likes/comments and convert high-intent social inquiries into leads');
