-- Step 7: Official Email (info@algaletech.com) & All Social Channels (FB, IG, LinkedIn, X, WhatsApp, Telegram, YouTube) (MySQL)

ALTER TABLE ai_social_accounts
    MODIFY COLUMN platform ENUM('facebook','instagram','linkedin','x','whatsapp','telegram','youtube') NOT NULL,
    MODIFY COLUMN status ENUM('connected','expired','disconnected','ready_optional') NOT NULL DEFAULT 'connected';

ALTER TABLE ai_social_posts
    MODIFY COLUMN platform ENUM('facebook','instagram','linkedin','x','whatsapp','telegram','youtube') NOT NULL;

INSERT IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('get_channel_readiness', 'auto_execute', 'Check connection status and missing credentials for info@algaletech.com and all social channels');
