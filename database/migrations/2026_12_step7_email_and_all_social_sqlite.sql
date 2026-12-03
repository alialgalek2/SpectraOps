-- Step 7: Official Email (info@algaletech.com) & All Social Channels (SQLite policy seed; table CHECK upgrade handled in Database.php)

INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('get_channel_readiness', 'auto_execute', 'Check connection status and missing credentials for info@algaletech.com and all social channels');
