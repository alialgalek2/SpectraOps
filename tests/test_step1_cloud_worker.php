<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/CloudWorkerService.php';
require_once dirname(__DIR__) . '/src/Services/ExecutiveCommanderService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\CloudWorkerService;
use FleetHub\Services\ExecutiveCommanderService;
use FleetHub\Services\CommanderToolRegistry;
use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertS1(bool $cond, string $label): void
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
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

// 1. Seeded routines, connections, and policies
$routinesCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_commander_routines")->fetchColumn();
$connCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_app_connections")->fetchColumn();
$polCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_commander_policies")->fetchColumn();
assertS1($routinesCount === 2, 'Seeded 2 default named routines (morning-command, full-security-patrol)');
assertS1($connCount === 3, 'Seeded 3 external app connections');
assertS1($polCount === 19, 'All 19 Commander tool policies seeded (12 Phase5 + 7 Step1)');

// 2. CloudWorkerService::processQueue() without Node.js
$aiSvc = new AiWorkforceService($pdo);
$lead = $aiSvc->enqueueLead([
    'name'    => 'Red Sea Logistics',
    'email'   => 'ops@redsealogistics.sd',
    'message' => 'Need ArcNav Starter quote.',
]);
assertS1(($lead['task_id'] ?? 0) > 0, 'Enqueued lead task for CloudWorkerService');

$mockWorkerLlm = function (array $messages, array $tools, string $model, bool $jsonMode): array {
    return [
        'model' => $model,
        'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 45],
        'choices' => [[
            'message' => [
                'role' => 'assistant',
                'content' => json_encode([
                    'reply_subject' => 'ArcNav Starter Quotation',
                    'draft_body' => 'Dear Red Sea Logistics, ArcNav Starter is $2,800 USD.',
                    'risk_level' => 'low',
                    'requires_human_signoff' => true,
                    'summary' => 'Quoted ArcNav Starter ($2,800 USD).',
                ]),
            ],
        ]],
    ];
};

$cw = new CloudWorkerService($pdo, $mockWorkerLlm);
$qRes = $cw->processQueue(5, 'cpanel_cli');
assertS1(($qRes['tasks_completed'] ?? 0) === 1 && ($qRes['tasks_failed'] ?? 0) === 0, 'CloudWorkerService::processQueue() completed queued task without Node.js');
$runsCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_cloud_worker_runs")->fetchColumn();
assertS1($runsCount === 1, 'Cloud worker run logged in ai_cloud_worker_runs');

// 3. switch_commander_brain (Groq <-> OpenRouter)
$reg = new CommanderToolRegistry($pdo);
$cmd = new ExecutiveCommanderService($pdo, $mockWorkerLlm);
$sw1 = $reg->executeTool('switch_commander_brain', ['model' => 'openrouter/google/gemma-4-27b-it:free']);
assertS1(!empty($sw1['ok']) && $sw1['provider'] === 'openrouter' && $cmd->getActiveBrain() === 'openrouter/google/gemma-4-27b-it:free', 'switch_commander_brain switched to OpenRouter free model');
$sw2 = $reg->executeTool('switch_commander_brain', ['model' => 'openai/gpt-oss-120b']);
assertS1(!empty($sw2['ok']) && $sw2['provider'] === 'groq' && $cmd->getActiveBrain() === 'openai/gpt-oss-120b', 'switch_commander_brain switched back to Groq GPT-OSS 120B');

// 4. run_security_audit
$audit = $reg->executeTool('run_security_audit', ['targets' => ['invalid_domain_!@#', '127.0.0.1']]);
assertS1(!empty($audit['ok']) && isset($audit['reports'][0]['missing_headers']) && isset($audit['reports'][0]['exposed_paths']), 'run_security_audit returns structured header and path exposure diagnostics');

// 5. create_scheduled_workflow + runDueSchedules()
$wfRes = $reg->executeTool('create_scheduled_workflow', [
    'name'               => 'Daily 09:00 Inbox & Fleet Check',
    'instruction_prompt' => 'Summarize fleet errors and open approvals.',
    'schedule_type'      => 'daily',
    'run_time_cat'       => '09:00',
]);
assertS1(!empty($wfRes['ok']) && ($wfRes['workflow_id'] ?? 0) > 0, 'create_scheduled_workflow created persistent 24/7 workflow');

$mockSchedLlm = function (array $messages, array $tools, string $model, bool $jsonMode): array {
    return [
        'model' => $model,
        'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 25],
        'choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Workflow executed: 0 open errors, 1 pending approval.'],
        ]],
    ];
};
$cwSched = new CloudWorkerService($pdo, $mockSchedLlm);
$nowCat = new DateTimeImmutable('2026-12-02 10:30:00', new DateTimeZone('Africa/Khartoum'));
$schedRes = $cwSched->runDueSchedules($nowCat);
assertS1(in_array((int)$wfRes['workflow_id'], $schedRes['workflows_ran'] ?? [], true), 'runDueSchedules() executed due natural-language workflow');
$wfSummary = (string)$pdo->query("SELECT last_result_summary FROM ai_commander_workflows WHERE id = " . (int)$wfRes['workflow_id'])->fetchColumn();
assertS1(str_contains($wfSummary, 'Workflow executed'), 'Workflow last_result_summary persisted');

// 6. run_named_routine ('morning-command')
$rtRes = $reg->executeTool('run_named_routine', ['slug_or_phrase' => 'morning-command']);
assertS1(!empty($rtRes['ok']) && ($rtRes['steps_executed'] ?? 0) === 4, 'run_named_routine executed all 4 steps of morning-command');

// 7. draft_corporate_email -> ai_approvals
$emRes = $reg->executeTool('draft_corporate_email', ['to' => 'client@example.com', 'subject' => 'Follow-up', 'body' => 'Hello from info@algaletech.com']);
assertS1(!empty($emRes['ok']) && ($emRes['approval_id'] ?? 0) > 0, 'draft_corporate_email queued outbound draft into ai_approvals');

// 8. Render check for upgraded Commander UI
$html = AiWorkforceView::renderCommander(['deployments_online' => 1, 'deployments_total' => 1], [], [], [], 1, true, 'csrf_tok', null, [
    'active_brain'  => 'openai/gpt-oss-120b',
    'worker_status' => $cwSched->getStatus(),
    'workflows'     => $pdo->query("SELECT * FROM ai_commander_workflows")->fetchAll(PDO::FETCH_ASSOC),
    'routines'      => $pdo->query("SELECT * FROM ai_commander_routines")->fetchAll(PDO::FETCH_ASSOC),
    'connections'   => $pdo->query("SELECT * FROM ai_app_connections")->fetchAll(PDO::FETCH_ASSOC),
]);
assertS1(str_contains($html, 'Run Cloud Tick Now') && str_contains($html, '24/7 Scheduled Workflows') && str_contains($html, 'Connected Apps'), 'AiWorkforceView::renderCommander renders Cloud Worker, Brain Switcher, Workflows, and Connected Apps');

echo "\nStep 1 Cloud Worker Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
