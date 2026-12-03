-- Step 2: SpectraOps Commander Android App, QR Pairing & Mobile Alerts (MySQL)

CREATE TABLE IF NOT EXISTS ai_mobile_devices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_name VARCHAR(120) NOT NULL,
    device_platform VARCHAR(40) NOT NULL DEFAULT 'android',
    device_token_hash VARCHAR(128) NOT NULL UNIQUE,
    token_prefix VARCHAR(24) NOT NULL,
    app_version VARCHAR(32) NULL,
    status ENUM('pending_pair','active','revoked') NOT NULL DEFAULT 'pending_pair',
    pairing_code VARCHAR(32) NULL,
    pairing_expires_at DATETIME NULL,
    last_ip VARCHAR(64) NULL,
    last_seen_at DATETIME NULL,
    last_alert_cursor_id INT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mobile_dev_status (status, last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_mobile_alerts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    severity ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
    category VARCHAR(60) NOT NULL,
    title VARCHAR(160) NOT NULL,
    body TEXT NOT NULL,
    deep_link_screen VARCHAR(64) NOT NULL DEFAULT 'commander',
    reference_id INT NULL,
    is_acknowledged TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mobile_alerts_ack (is_acknowledged, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
