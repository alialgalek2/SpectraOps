-- Step 8: Dynamic Commander Model Registry & Auto Smart Router (SQLite)

CREATE TABLE IF NOT EXISTS ai_commander_models (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    model_key TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    provider TEXT NOT NULL DEFAULT 'groq',
    tier TEXT NOT NULL DEFAULT 'balanced' CHECK(tier IN ('fast','balanced','reasoning','coding')),
    base_url TEXT NULL,
    api_key_enc TEXT NULL,
    is_enabled INTEGER NOT NULL DEFAULT 1,
    is_builtin INTEGER NOT NULL DEFAULT 0,
    priority INTEGER NOT NULL DEFAULT 100,
    notes TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cmd_models_tier ON ai_commander_models(is_enabled, tier, priority);

INSERT OR IGNORE INTO ai_commander_models (model_key, display_name, provider, tier, is_enabled, is_builtin, priority, notes)
VALUES
('openai/gpt-oss-20b', 'Groq · GPT-OSS 20B', 'groq', 'fast', 1, 1, 90, 'Low-latency fast status & voice replies'),
('qwen/qwen3.8-27b', 'Groq · Qwen 3.8 27B', 'groq', 'balanced', 1, 1, 95, 'Balanced tool orchestration & bilingual chat'),
('openai/gpt-oss-120b', 'Groq · GPT-OSS 120B', 'groq', 'reasoning', 1, 1, 100, 'Deep reasoning, planning & diagnostics'),
('openrouter/google/gemma-4-27b-it:free', 'OpenRouter · Gemma 4 27B (Free)', 'openrouter', 'balanced', 1, 1, 80, 'Free OpenRouter balanced fallback'),
('openrouter/qwen/qwen-2.5-72b-instruct:free', 'OpenRouter · Qwen 2.5 72B (Free)', 'openrouter', 'coding', 1, 1, 85, 'Free OpenRouter coding & analysis');

UPDATE ai_agents SET model = 'auto' WHERE slug = 'executive-commander' AND (model = 'openai/gpt-oss-120b' OR model = '');
