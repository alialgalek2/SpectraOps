-- Unified SpectraOps Resilience Migration (SQLite) - Idempotent

CREATE TABLE IF NOT EXISTS ai_api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    label TEXT NOT NULL DEFAULT '',
    api_key_enc TEXT NOT NULL,
    key_preview TEXT NOT NULL,
    base_url TEXT DEFAULT NULL,
    is_enabled INTEGER NOT NULL DEFAULT 1,
    priority INTEGER NOT NULL DEFAULT 10,
    last_used_at DATETIME DEFAULT NULL,
    failure_count INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_vault_provider ON ai_api_keys(provider, is_enabled, priority);

CREATE TABLE IF NOT EXISTS ai_provider_settings (
    provider TEXT PRIMARY KEY,
    is_enabled INTEGER NOT NULL DEFAULT 1,
    priority_order INTEGER NOT NULL DEFAULT 10,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

INSERT OR IGNORE INTO ai_provider_settings (provider, is_enabled, priority_order) VALUES
('gemini',   1, 10),
('groq',     1, 20),
('cerebras', 1, 30),
('openai',   1, 40);

CREATE TABLE IF NOT EXISTS ai_provider_health (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    key_id INTEGER NOT NULL DEFAULT 0,
    model_key TEXT NOT NULL DEFAULT '',
    state TEXT NOT NULL DEFAULT 'CLOSED' CHECK(state IN ('CLOSED','OPEN','HALF_OPEN')),
    failure_count INTEGER NOT NULL DEFAULT 0,
    cooldown_until DATETIME DEFAULT NULL,
    last_status_code INTEGER DEFAULT NULL,
    last_error TEXT DEFAULT NULL,
    last_latency_ms INTEGER DEFAULT NULL,
    last_used_at DATETIME DEFAULT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, key_id, model_key)
);
CREATE INDEX IF NOT EXISTS idx_health_state ON ai_provider_health(state, cooldown_until);

CREATE TABLE IF NOT EXISTS ai_router_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    key_id INTEGER NOT NULL DEFAULT 0,
    key_preview TEXT DEFAULT NULL,
    model_key TEXT NOT NULL,
    tier TEXT NOT NULL DEFAULT 'primary',
    status TEXT NOT NULL DEFAULT 'ok',
    http_code INTEGER DEFAULT NULL,
    latency_ms INTEGER DEFAULT NULL,
    failover_reason TEXT DEFAULT NULL,
    caller TEXT DEFAULT 'unknown',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_router_logs_created ON ai_router_logs(created_at);

CREATE TABLE IF NOT EXISTS friday_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fingerprint TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'info' CHECK(severity IN ('info','warning','critical')),
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    pillar TEXT NOT NULL DEFAULT 'core' CHECK(pillar IN ('core','hotfix','workforce','router','friday')),
    deep_link TEXT DEFAULT NULL,
    target_type TEXT DEFAULT NULL,
    target_id INTEGER DEFAULT NULL,
    status TEXT NOT NULL DEFAULT 'unread' CHECK(status IN ('unread','read','acknowledged','dismissed')),
    channels TEXT NOT NULL DEFAULT 'browser,android',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    acknowledged_at DATETIME DEFAULT NULL
);
CREATE INDEX IF NOT EXISTS idx_fn_status ON friday_notifications(status, severity, created_at);
CREATE INDEX IF NOT EXISTS idx_fn_fp ON friday_notifications(fingerprint, status);
