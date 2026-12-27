<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/CloudWorkerService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceService.php';

use FleetHub\Services\CloudWorkerService;
use FleetHub\Services\AiWorkforceService;

$passed = 0;
$failed = 0;

function assert429(bool $cond, string $label): void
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
    '2026_12_phase2_ai_cfo_coo_sqlite.sql',
    '2026_12_phase3_4_ai_cmo_coo_sqlite.sql',
    '2026_12_phase5_executive_commander_sqlite.sql',
    '2026_12_step1_cloud_worker_247_sqlite.sql',
    '2026_12_step8_commander_models_sqlite.sql',
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

// Create minimal central_deployments & central_error_logs for failTask/completeTask telemetry test
$pdo->exec("
    CREATE TABLE IF NOT EXISTS central_deployments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        site_code TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    INSERT INTO central_deployments (site_code) VALUES ('TEST-SITE');
    CREATE TABLE IF NOT EXISTS central_error_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        deployment_id INTEGER NOT NULL,
        error_hash TEXT,
        error_level TEXT,
        error_message TEXT,
        file_path TEXT,
        occurrences INTEGER DEFAULT 1,
        first_seen_at DATETIME,
        last_seen_at DATETIME,
        occurred_at DATETIME,
        status TEXT DEFAULT 'open',
        resolved INTEGER DEFAULT 0,
        resolved_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
");

$aiSvc = new AiWorkforceService($pdo);

// Test 1: CloudWorkerService::processQueue() fails over on HTTP 429 to another model/provider
$lead = $aiSvc->enqueueLead([
    'name'    => 'Nile Tech',
    'email'   => 'info@niletech.sd',
    'message' => 'Need VendPulse quote.',
]);
$taskId = (int)$lead['task_id'];

$attemptedModels = [];
$mockTransport = function (array $messages, array $tools, string $model, bool $jsonMode) use (&$attemptedModels): array {
    $attemptedModels[] = $model;
    if (count($attemptedModels) === 1) {
        throw new RuntimeException('LLM API failed (HTTP 429): Rate limit reached for model ' . $model, 429);
    }
    return [
        'model' => $model,
        'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 40],
        'choices' => [[
            'message' => [
                'role' => 'assistant',
                'content' => json_encode([
                    'reply_subject' => 'VendPulse Quotation',
                    'draft_body' => 'VendPulse quote attached.',
                    'risk_level' => 'low',
                    'requires_human_signoff' => true,
                    'summary' => 'Quoted VendPulse.',
                ]),
            ],
        ]],
    ];
};

$cw = new CloudWorkerService($pdo, $mockTransport);
$qRes = $cw->processQueue(5, 'cpanel_cli');

assert429(($qRes['tasks_completed'] ?? 0) === 1, 'processQueue() completes task after HTTP 429 failover');
assert429(($qRes['tasks_failed'] ?? -1) === 0, 'processQueue() records 0 failed tasks after failover');
assert429(count($attemptedModels) >= 2 && $attemptedModels[0] !== $attemptedModels[1], 'processQueue() switched to a different fallback model on HTTP 429');

// Test 2: completeTask() auto-resolves open central_error_logs for that task
$lead2 = $aiSvc->enqueueLead([
    'name'    => 'Khartoum Retail',
    'email'   => 'ops@krtretail.sd',
    'message' => 'Need POS support.',
]);
$taskId2 = (int)$lead2['task_id'];
$aiSvc->failTask($taskId2, 'LLM API failed (HTTP 429)');
$openBefore = (int)$pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open' AND error_message LIKE '%Task #{$taskId2}%'")->fetchColumn();
assert429($openBefore === 1, 'failTask() logged open error in central_error_logs');

$pdo->prepare("UPDATE ai_tasks SET status = 'processing', error_message = NULL WHERE id = ?")->execute([$taskId2]);
$aiSvc->completeTask($taskId2, [
    'output_payload' => ['reply_subject' => 'Re: POS', 'draft_body' => 'Fixed', 'risk_level' => 'low', 'requires_human_signoff' => false, 'summary' => 'Done'],
    'provider' => 'openai',
    'model' => 'gpt-4o-mini',
    'input_tokens' => 50,
    'output_tokens' => 25,
    'estimated_cost_usd' => 0.0001,
]);
$openAfter = (int)$pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open' AND error_message LIKE '%Task #{$taskId2}%'")->fetchColumn();
$resolvedAfter = (int)$pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'resolved' AND resolved = 1 AND error_message LIKE '%Task #{$taskId2}%'")->fetchColumn();
assert429($openAfter === 0 && $resolvedAfter === 1, 'completeTask() auto-resolved central_error_logs entry for retried task');

echo "\nCloudWorker 429 Failover Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
