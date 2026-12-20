<?php
declare(strict_types=1);

/**
 * Idempotent migration: purge OpenRouter models from ai_commander_models,
 * reassign any agents still referencing OpenRouter models to Groq default,
 * and seed Groq, OpenAI, and Gemini models.
 */

require_once dirname(__DIR__, 2) . '/src/Database.php';

use FleetHub\Database;

$pdo = Database::getConnection();
$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

// 1. Reassign any agents pointing at OpenRouter models
$stmt = $pdo->prepare("UPDATE ai_agents SET model = 'openai/gpt-oss-120b' WHERE LOWER(model) LIKE '%openrouter%' OR LOWER(model) LIKE '%:free%'");
$stmt->execute();
$agentsUpdated = $stmt->rowCount();

// 2. Delete OpenRouter rows from ai_commander_models
$del = $pdo->prepare("DELETE FROM ai_commander_models WHERE LOWER(provider) = 'openrouter' OR LOWER(model_key) LIKE '%openrouter%'");
$del->execute();
$modelsDeleted = $del->rowCount();

// 3. Ensure Groq, OpenAI, and Gemini models exist
$models = [
    ['openai/gpt-oss-20b',  'Groq · GPT-OSS 20B',   'groq',   'fast',      90, 'Low-latency fast status & voice replies'],
    ['qwen/qwen3.8-27b',    'Groq · Qwen 3.8 27B',  'groq',   'balanced',  95, 'Balanced tool orchestration & bilingual chat'],
    ['openai/gpt-oss-120b', 'Groq · GPT-OSS 120B',  'groq',   'reasoning', 100, 'Deep reasoning, planning & diagnostics'],
    ['gpt-4o',              'OpenAI · GPT-4o',       'openai', 'reasoning', 100, 'Flagship reasoning & tool use'],
    ['gpt-4o-mini',         'OpenAI · GPT-4o Mini',  'openai', 'balanced',  95, 'Fast, cost-effective reasoning'],
    ['o1-preview',          'OpenAI · o1 Preview',   'openai', 'reasoning', 98, 'Advanced reasoning for complex tasks'],
    ['o1-mini',             'OpenAI · o1 Mini',      'openai', 'reasoning', 97, 'Faster advanced reasoning'],
    ['gemini-3.8-flash',    'Gemini · 3.8 Flash',    'gemini', 'fast',      92, 'Ultra-fast multimodal with 1M context'],
    ['gemini-3.8-pro',      'Gemini · 3.8 Pro',      'gemini', 'balanced',  96, 'Balanced multimodal reasoning'],
    ['gemini-3.8-ultra',    'Gemini · 3.8 Ultra',    'gemini', 'reasoning', 99, 'Most capable multimodal model'],
];

if ($driver === 'sqlite') {
    $ins = $pdo->prepare("
        INSERT OR IGNORE INTO ai_commander_models
            (model_key, display_name, provider, tier, is_enabled, is_builtin, priority, notes)
        VALUES (?, ?, ?, ?, 1, 1, ?, ?)
    ");
} else {
    $ins = $pdo->prepare("
        INSERT IGNORE INTO ai_commander_models
            (model_key, display_name, provider, tier, is_enabled, is_builtin, priority, notes)
        VALUES (?, ?, ?, ?, 1, 1, ?, ?)
    ");
}

$seeded = 0;
foreach ($models as $m) {
    $ins->execute($m);
    $seeded += $ins->rowCount();
}

// 4. Clean any stale commander session brain preference referencing OpenRouter
$sessionsUpdated = 0;
try {
    $sUpd = $pdo->prepare("UPDATE ai_commander_sessions SET preferred_model = 'auto' WHERE LOWER(preferred_model) LIKE '%openrouter%'");
    $sUpd->execute();
    $sessionsUpdated = $sUpd->rowCount();
} catch (\Throwable) {
    // Table/column may vary on older schemas
}

echo "Migration complete ({$driver}): agents_reassigned={$agentsUpdated}, openrouter_models_deleted={$modelsDeleted}, models_seeded={$seeded}, sessions_reset={$sessionsUpdated}\n";
