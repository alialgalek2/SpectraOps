<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/ApiKeyVaultService.php';
require_once dirname(__DIR__) . '/src/Services/SmartRouterService.php';
require_once dirname(__DIR__) . '/src/Services/WatchdogService.php';
require_once dirname(__DIR__) . '/src/Services/ExecutivePulseService.php';
require_once dirname(__DIR__) . '/src/Services/FridayNotificationService.php';

use FleetHub\Services\ApiKeyVaultService;
use FleetHub\Services\SmartRouterService;
use FleetHub\Services\WatchdogService;
use FleetHub\Services\ExecutivePulseService;
use FleetHub\Services\FridayNotificationService;

$passed = 0;
$failed = 0;

function assertUR(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$label}\n";
    } else {
        $failed++;
        echo " [FAIL] {$label}\n";
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON;');

foreach ([
    '2026_11_phase1_ai_workforce_sqlite.sql',
    '2026_12_phase5_executive_commander_sqlite.sql',
    '2026_11_25_ai_hotfix_sqlite.sql',
    '2026_12_unified_resilience_sqlite.sql',
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}
$pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN started_at DATETIME DEFAULT NULL");
$pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
$pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE ai_tasks ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
$pdo->exec("ALTER TABLE ai_tasks ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0");
$pdo->exec("CREATE TABLE ai_commander_audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, tool_name TEXT, user_id INTEGER, session_id INTEGER, args_json TEXT, result_ok INTEGER, result_summary TEXT, created_at DATETIME)");
$pdo->exec("CREATE TABLE central_deployments (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)");
$pdo->exec("CREATE TABLE central_error_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, deployment_id INTEGER, error_level TEXT, status TEXT)");
$pdo->exec("CREATE TABLE central_support_tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, deployment_id INTEGER, status TEXT)");
$pdo->exec("CREATE TABLE central_products (id INTEGER PRIMARY KEY AUTOINCREMENT, product_slug TEXT, product_name TEXT)");
$pdo->exec("INSERT INTO central_products (product_slug, product_name) VALUES ('test-app', 'Test App')");
$pdo->exec("INSERT INTO central_deployments (status) VALUES ('healthy')");
$pdo->exec("INSERT INTO central_error_logs (deployment_id, error_level, status) VALUES (1, 'CRITICAL', 'open')");

// 1. Vault encryption & masking
$vault = new ApiKeyVaultService($pdo);
$added = $vault->addKey('gemini', 'AIzaSyTestSecretKey9f2K', 'Primary Gemini');
assertUR($added['key_preview'] === 'AIza...9f2K', 'Vault masks API key preview properly');
$listed = $vault->listVault();
$foundGem = array_values(array_filter($listed['providers'], fn($p) => $p['provider'] === 'gemini'))[0];
assertUR(count($foundGem['keys']) === 1 && !isset($foundGem['keys'][0]['api_key_enc']), 'Vault list never exposes encrypted/plaintext key');

// 2. Smart Router circuit breaker + failover
$vault->addKey('groq', 'gsk_TestFallbackKey1234', 'Burst Groq');
$attempt = 0;
$mockTransport = function (array $messages, array $tools, string $model, bool $json, string $provider, int $keyId) use (&$attempt): array {
    $attempt++;
    if ($provider === 'gemini') {
        throw new RuntimeException('Rate limit exceeded per minute', 429);
    }
    return ['choices' => [['message' => ['role' => 'assistant', 'content' => 'pong']]]];
};
$router = new SmartRouterService($pdo, $mockTransport);
$res = $router->route([['role' => 'user', 'content' => 'hi']], null, false, 'fast', 'smoke_test');
assertUR($res['provider'] === 'groq' && $res['failover'] === true, 'Smart Router fails over from Gemini 429 to Groq');
$expectedGemFast = ApiKeyVaultService::DEFAULT_MODELS['gemini']['fast'];
assertUR($router->getCircuitState('gemini', (int)$added['id'], $expectedGemFast) === 'OPEN', 'Circuit breaker opened for Gemini key after 429');
assertUR(!in_array(ApiKeyVaultService::DEFAULT_MODELS['cerebras']['fast'], ['llama3.1-8b', 'llama-3.3-70b'], true), 'Cerebras default models avoid retired 404 model IDs');
assertUR(!in_array(ApiKeyVaultService::DEFAULT_MODELS['gemini']['primary'], ['gemini-3.8-pro', 'gemini-3.8-ultra', 'gemini-2.5-pro'], true), 'Gemini default models avoid retired/missing 404 model IDs');

// 2b. Remap retired 404 preferredModel IDs cleanly
$usedModels = [];
$captureTransport = function (array $messages, array $tools, string $model, bool $json, string $provider, int $keyId) use (&$usedModels): array {
    $usedModels[] = "{$provider}:{$model}";
    return ['choices' => [['message' => ['role' => 'assistant', 'content' => '{"reply_subject":"OK","draft_body":"Done","risk_level":"low","requires_human_signoff":false,"summary":"ok"}']]]];
};
$vault->addKey('cerebras', 'csk-TestCerebrasKey9999', 'Primary Cerebras');
$router2 = new SmartRouterService($pdo, $captureTransport);
$remapRes = $router2->route([['role' => 'user', 'content' => 'ping']], null, false, 'primary', 'remap_test', 'llama-3.3-70b');
assertUR($remapRes['model'] !== 'llama-3.3-70b' && $remapRes['model'] !== 'gemini-3.8-pro', 'Smart Router remaps retired 404 model IDs automatically');

// 2c. Multi-secret decryption fallback (key encrypted with fallback secret still decrypts when APP_KEY is set)
$fallbackKeyHash = hash('sha256', 'spectraops_vault_fallback_key', true);
$iv = random_bytes(16);
$legacyEnc = base64_encode($iv . openssl_encrypt('csk-LegacyEncryptedKey1234', 'AES-256-CBC', $fallbackKeyHash, OPENSSL_RAW_DATA, $iv));
putenv('APP_KEY=new_app_secret_key_for_test_12345');
assertUR($vault->decrypt($legacyEnc) === 'csk-LegacyEncryptedKey1234', 'Vault decrypts keys across legacy/fallback and active APP_KEY secrets');
putenv('APP_KEY');

// 2d. Root & public .htaccess 404 guards
$rootHt = (string)@file_get_contents(dirname(__DIR__) . '/.htaccess');
$pubHt = (string)@file_get_contents(dirname(__DIR__) . '/public/.htaccess');
assertUR(str_contains($rootHt, 'public/dashboard.php') && str_contains($pubHt, 'RewriteCond %{REQUEST_FILENAME} !-f'), '.htaccess rules prevent /dashboard.php and api/ai/router.php rewrite 404s');

// Verify HTTP 401 emits warning notification
$router->recordFailure('openai', 99, 'gpt-4o-mini', 401, 'Invalid API key', 120, 'sk-t...1234');
$ns = new FridayNotificationService($pdo);
$notifs = $ns->listNotifications('unread');
assertUR($notifs['unread_count'] >= 1, 'HTTP 401 emits warning notification');

// Verify dedup
$d1 = $ns->emit('dup_fp', 'warning', 'Dup', 'First', 'core');
$d2 = $ns->emit('dup_fp', 'warning', 'Dup', 'Second', 'core');
assertUR($d1['id'] === $d2['id'] && $d2['deduped'] === true, 'Notification engine deduplicates by fingerprint');

// 3. Executive Pulse JSON structure
$pulse = (new ExecutivePulseService($pdo))->getSnapshot();
assertUR(isset($pulse['pillar_1_core'], $pulse['pillar_2_hotfix'], $pulse['pillar_3_workforce'], $pulse['router_health']), 'Executive Pulse returns all 3 pillars + router health');

// 4. Watchdog lock release & max-attempt escalation
$staleTime = gmdate('Y-m-d H:i:s', time() - 600);
$pdo->prepare("INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, heartbeat_at, attempts, updated_at) VALUES (1, 1, 1, 'drafting', '1.0.0', ?, 0, ?)")->execute([$staleTime, $staleTime]);
$pdo->prepare("INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, heartbeat_at, attempts, updated_at) VALUES (1, 1, 1, 'drafting', '1.0.0', ?, 3, ?)")->execute([$staleTime, $staleTime]);
$wd = new WatchdogService($pdo);
$wRes = $wd->run('test_watchdog', 180, 3);
assertUR(count($wRes['recovered_hotfixes']) === 1 && count($wRes['failed_hotfixes']) === 1, 'Watchdog retries stalled job and fails job past max_attempts');

echo "\nUnified Resilience Smoke Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
