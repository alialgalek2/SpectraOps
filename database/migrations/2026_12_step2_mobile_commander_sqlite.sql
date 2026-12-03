-- Step 2: SpectraOps Commander Android App, QR Pairing & Mobile Alerts (SQLite)

CREATE TABLE IF NOT EXISTS ai_mobile_devices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    device_name TEXT NOT NULL,
    device_platform TEXT NOT NULL DEFAULT 'android',
    device_token_hash TEXT NOT NULL UNIQUE,
    token_prefix TEXT NOT NULL,
    app_version TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending_pair' CHECK(status IN ('pending_pair','active','revoked')),
    pairing_code TEXT NULL,
    pairing_expires_at DATETIME NULL,
    last_ip TEXT NULL,
    last_seen_at DATETIME NULL,
    last_alert_cursor_id INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_mobile_dev_status ON ai_mobile_devices(status, last_seen_at);

CREATE TABLE IF NOT EXISTS ai_mobile_alerts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    severity TEXT NOT NULL DEFAULT 'info' CHECK(severity IN ('info','warning','critical')),
    category TEXT NOT NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    deep_link_screen TEXT NOT NULL DEFAULT 'commander',
    reference_id INTEGER NULL,
    is_acknowledged INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_mobile_alerts_ack ON ai_mobile_alerts(is_acknowledged, id);
