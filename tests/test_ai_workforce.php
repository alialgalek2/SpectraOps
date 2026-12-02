<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/AiWorkforceService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertAw(bool $cond, string $label): void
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

$schemaSql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_11_phase1_ai_workforce_sqlite.sql');
assertAw(is_string($schemaSql) && $schemaSql !== '', 'Loaded SQLite migration file');
$pdo->exec((string)$schemaSql);

$service = new AiWorkforceService($pdo);

// 1. Verify seeded agents and KB
$agents = $pdo->query('SELECT * FROM ai_agents ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
assertAw(count($agents) === 3, 'Seeded 3 Phase 1 agents');
$agentModels = array_column($agents, 'model', 'slug');
assertAw(
    ($agentModels['speed-responder'] ?? '') === 'openai/gpt-oss-120b'
    && ($agentModels['proposal-writer'] ?? '') === 'qwen/qwen3.8-27b'
    && ($agentModels['morning-reporter'] ?? '') === 'openai/gpt-oss-20b',
    'Seeded agents map to Groq models (gpt-oss-120b, qwen3.8-27b, gpt-oss-20b)'
);
$kb = $pdo->query('SELECT * FROM ai_knowledge_base')->fetchAll(PDO::FETCH_ASSOC);
assertAw(count($kb) >= 3, 'Seeded initial knowledge base entries');

// 2. Enqueue info lead -> 1 task (speed-responder)
$lead1 = $service->enqueueLead([
    'name'         => 'Alice',
    'email'        => 'alice@example.com',
    'message'      => 'Tell me about SpectraOps',
    'inquiry_type' => 'general',
]);
assertAw((int)$lead1['task_id'] > 0 && $lead1['chained_task_id'] === null, 'General lead queues 1 task (speed-responder)');

// 3. Enqueue quote lead -> 2 tasks (speed-responder + proposal-writer)
$lead2 = $service->enqueueLead([
    'name'         => 'Tariq',
    'email'        => 'tariq@school.edu',
    'message'      => 'Please send a quote for 500 students',
    'inquiry_type' => 'quote',
]);
assertAw((int)$lead2['task_id'] > 0 && (int)$lead2['chained_task_id'] > 0, 'Quote lead queues 2 tasks (speed-responder + proposal-writer)');

// 4. Claim next task
$claimed1 = $service->claimNextTask();
assertAw($claimed1 !== null && $claimed1['agent']['slug'] === 'speed-responder', 'Claimed first queued task for speed-responder');
assertAw(count($claimed1['knowledge_base']) >= 3, 'Claimed task includes active knowledge base context');

// 5. Complete task -> creates approval & spend log
$comp1 = $service->completeTask((int)$claimed1['task']['id'], [
    'output_payload' => [
        'subject'     => 'Re: SpectraOps Inquiry',
        'draft_reply' => 'Hello Alice, thank you for reaching out to Algale Tech!',
        'language'    => 'en',
    ],
    'provider'           => 'groq',
    'model'              => 'openai/gpt-oss-120b',
    'input_tokens'       => 400,
    'output_tokens'      => 120,
    'estimated_cost_usd' => 0.000132,
]);
assertAw($comp1['status'] === 'awaiting_approval', 'Completed responder task transitions to awaiting_approval');
assertAw((int)$comp1['approval_id'] > 0, 'Approval record created for speed-responder');
assertAw($service->getTodayAgentTokens((int)$agents[0]['id']) === 520, 'Spend log records today tokens accurately');
$loggedProvider = $pdo->query('SELECT provider FROM ai_spend_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
assertAw($loggedProvider === 'groq', 'Spend log records provider = groq');

// 6. Decide approval (approved with edited content) -> dispatch + task completed
$dec = $service->decideApproval((int)$comp1['approval_id'], 'approved', 'Hello Alice — edited by admin!', 1);
$savedEdited = $pdo->query('SELECT edited_content FROM ai_approvals WHERE id = ' . (int)$comp1['approval_id'])->fetchColumn();
assertAw($dec['decision'] === 'approved' && $savedEdited === 'Hello Alice — edited by admin!', 'Approval decision and edited content persisted');
$taskStatus1 = $pdo->query('SELECT status FROM ai_tasks WHERE id = ' . (int)$claimed1['task']['id'])->fetchColumn();
assertAw($taskStatus1 === 'completed', 'Approved task transitions from awaiting_approval to completed');

// 7. Daily token limit enforcement skips over-cap agent
$pdo->exec("UPDATE ai_agents SET daily_token_limit = 500 WHERE slug = 'speed-responder'");
$claimed2 = $service->claimNextTask(); // lead2 speed-responder should be skipped because 520 >= 500
assertAw($claimed2 !== null && $claimed2['agent']['slug'] !== 'speed-responder', 'Agent over daily token limit is skipped when claiming');
assertAw($claimed2 !== null && $claimed2['agent']['slug'] === 'proposal-writer', 'Proposal writer task claimed when speed-responder is over cap');

// 8. Fail task
$service->failTask((int)$claimed2['task']['id'], 'Simulated Gemini timeout');
$failRow = $pdo->query('SELECT status, error_message FROM ai_tasks WHERE id = ' . (int)$claimed2['task']['id'])->fetch(PDO::FETCH_ASSOC);
assertAw($failRow['status'] === 'failed' && str_contains((string)$failRow['error_message'], 'timeout'), 'failTask records failed status and error_message');

// 9. Toggle agent & heartbeat
$tog = $service->toggleAgent((int)$agents[0]['id']);
assertAw($tog['status'] === 'paused', 'toggleAgent switches active -> paused');
$tog2 = $service->toggleAgent((int)$agents[0]['id']);
assertAw($tog2['status'] === 'active', 'toggleAgent switches paused -> active');
$hbCount = $service->recordHeartbeat(['speed-responder', 'proposal-writer', 'morning-reporter']);
assertAw($hbCount === 3, 'recordHeartbeat updates all 3 active agent slugs');

// 10. Trigger morning briefing & complete it
$pdo->exec("UPDATE ai_agents SET daily_token_limit = 50000 WHERE slug = 'speed-responder'");
// Drain remaining queued speed-responder task from lead2 first
$drain = $service->claimNextTask();
if ($drain) {
    $service->failTask((int)$drain['task']['id'], 'drained');
}
$bfTaskId = $service->triggerBriefing('manual_test');
assertAw($bfTaskId > 0, 'triggerBriefing queues morning-reporter task');
$bfClaim = $service->claimNextTask();
assertAw($bfClaim !== null && $bfClaim['agent']['slug'] === 'morning-reporter', 'Claimed morning-reporter task');
assertAw(isset($bfClaim['task']['input_payload']['leads_received']), 'Morning reporter task receives live leads_received metric');

$bfComplete = $service->completeTask((int)$bfClaim['task']['id'], [
    'output_payload' => [
        'what_came_in'   => ['2 new leads from web'],
        'what_went_out'  => ['1 approved reply sent'],
        'needs_your_yes' => ['0 pending approvals'],
        'raw_markdown'   => 'All systems nominal.',
    ],
    'provider'           => 'groq',
    'model'              => 'openai/gpt-oss-20b',
    'input_tokens'       => 300,
    'output_tokens'      => 100,
    'estimated_cost_usd' => 0.000105,
]);
assertAw($bfComplete['status'] === 'completed', 'Morning briefing task marks completed');
$bfRow = $pdo->query('SELECT * FROM ai_briefings ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
assertAw($bfRow !== false && str_contains((string)$bfRow['raw_markdown'], 'nominal'), 'Morning briefing saved into ai_briefings');

// 11. Render all 4 AiWorkforceView pages cleanly without inline handlers
$briefings = $pdo->query('SELECT * FROM ai_briefings ORDER BY briefing_date DESC')->fetchAll(PDO::FETCH_ASSOC);
$approvals = $pdo->query('SELECT ap.*, ag.name AS agent_name, ag.slug AS agent_slug, t.trigger_source AS task_source, t.input_payload AS task_payload FROM ai_approvals ap JOIN ai_agents ag ON ap.agent_id = ag.id JOIN ai_tasks t ON ap.task_id = t.id ORDER BY ap.id DESC')->fetchAll(PDO::FETCH_ASSOC);
$agentsView = $pdo->query('SELECT * FROM ai_agents ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
foreach ($agentsView as &$av) {
    $av['today_tokens'] = $service->getTodayAgentTokens((int)$av['id']);
}
unset($av);
$kbView = $pdo->query('SELECT * FROM ai_knowledge_base ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);

$html1 = AiWorkforceView::renderBriefing($briefings, $briefings[0] ?? null, (string)($briefings[0]['briefing_date'] ?? ''), true, 'csrf_tok');
$html2 = AiWorkforceView::renderApprovals($approvals, $approvals[0] ?? null, true, 'csrf_tok');
$html3 = AiWorkforceView::renderAgents($agentsView, true, 'csrf_tok');
$html4 = AiWorkforceView::renderKnowledge($kbView, 'all', 'all', true, 'csrf_tok');

assertAw(str_contains($html1, 'What Came In') && !preg_match('/\bonclick\s*=/i', $html1), 'renderBriefing renders cleanly with no inline handlers');
assertAw(str_contains($html2, 'Pending Approvals') && !preg_match('/\bonclick\s*=/i', $html2), 'renderApprovals renders cleanly with no inline handlers');
assertAw(str_contains($html3, 'Speed Responder') && !preg_match('/\bonclick\s*=/i', $html3), 'renderAgents renders cleanly with no inline handlers');
assertAw(str_contains($html4, 'Algale Tech') && !preg_match('/\bonclick\s*=/i', $html4), 'renderKnowledge renders cleanly with no inline handlers');

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
