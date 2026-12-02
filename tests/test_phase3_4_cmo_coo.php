<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/AiWorkforceService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertP34(bool $cond, string $label): void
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

$p1Sql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_11_phase1_ai_workforce_sqlite.sql');
$p2Sql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_12_phase2_ai_cfo_coo_sqlite.sql');
$p34Sql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_12_phase3_4_ai_cmo_coo_sqlite.sql');
assertP34(is_string($p1Sql) && is_string($p2Sql) && is_string($p34Sql), 'Loaded Phase 1, 2, and 3/4 SQLite migrations');
$pdo->exec((string)$p1Sql);
$pdo->exec((string)$p2Sql);
$pdo->exec((string)$p34Sql);

$service = new AiWorkforceService($pdo);

// 1. Verify all 17 agents exist with Groq models
$agents = $pdo->query('SELECT slug, model FROM ai_agents')->fetchAll(PDO::FETCH_KEY_PAIR);
assertP34(count($agents) === 17, 'All 17 Groq agents seeded across Phases 1-4');
assertP34(
    ($agents['content-manager'] ?? '') === 'openai/gpt-oss-120b'
    && ($agents['trend-researcher'] ?? '') === 'openai/gpt-oss-20b'
    && ($agents['copywriter'] ?? '') === 'qwen/qwen3.8-27b'
    && ($agents['ad-writer'] ?? '') === 'qwen/qwen3.8-27b'
    && ($agents['lead-capture'] ?? '') === 'openai/gpt-oss-20b'
    && ($agents['project-tracker'] ?? '') === 'openai/gpt-oss-120b'
    && ($agents['quality-check'] ?? '') === 'openai/gpt-oss-120b'
    && ($agents['sop-writer'] ?? '') === 'qwen/qwen3.8-27b'
    && ($agents['onboarding-agent'] ?? '') === 'qwen/qwen3.8-27b',
    'All 9 Phase 3 & 4 agents mapped to expected Groq models'
);

// 2. Social DM lead -> lead-capture -> automatic handoff to speed-responder
$sl = $service->submitSocialLead([
    'source_channel'  => 'whatsapp',
    'external_handle' => '+249912345678',
    'lead_name'       => 'Omer Hassan',
    'phone'           => '+249912345678',
    'language'        => 'ar',
    'raw_message'     => 'We want VendPulse POS for 3 supermarket branches in Port Sudan ASAP.',
]);
assertP34((int)$sl['marketing_lead_id'] > 0 && (int)$sl['task_id'] > 0, 'Social lead stored and lead-capture task queued');
$lcClaim = $service->claimNextTask();
assertP34($lcClaim !== null && $lcClaim['agent']['slug'] === 'lead-capture', 'Claimed lead-capture task');
$lcComp = $service->completeTask((int)$lcClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Qualified VendPulse Lead',
        'draft_body'      => 'High-intent supermarket POS inquiry.',
        'structured_data' => ['interested_product' => 'VendPulse', 'intent_score' => 'high', 'language' => 'ar'],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'input_tokens' => 80, 'output_tokens' => 40,
]);
assertP34((int)($lcComp['handed_off_task_id'] ?? 0) > 0, 'High-intent social lead automatically handed off to speed-responder');
$mlRow = $pdo->query("SELECT status, intent_score, handed_off_task_id FROM ai_marketing_leads WHERE id = " . (int)$sl['marketing_lead_id'])->fetch(PDO::FETCH_ASSOC);
assertP34($mlRow['status'] === 'handed_off' && $mlRow['intent_score'] === 'high', 'ai_marketing_leads updated to handed_off');

// Drain the handed-off speed-responder task
$srDrain = $service->claimNextTask();
assertP34($srDrain !== null && $srDrain['agent']['slug'] === 'speed-responder', 'CRO speed-responder received handed-off social lead');
$service->failTask((int)$srDrain['task']['id'], 'drained_for_test');

// 3. Content Manager -> Copywriter bilingual draft -> approval updates ai_content_calendar
$cmSweep = $service->runMarketingSweep();
$trClaim = $service->claimNextTask(); // trend-researcher
assertP34($trClaim !== null && $trClaim['agent']['slug'] === 'trend-researcher', 'Marketing sweep queued trend-researcher');
$trComp = $service->completeTask((int)$trClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Weekly Trends',
        'draft_body'      => 'Cloud POS & School ERP growth in Port Sudan.',
        'structured_data' => [
            'campaign_name' => 'Sudan Digital Retail Week',
            'topics'        => [['topic_title' => 'VendPulse Offline POS', 'channel' => 'blog_wp', 'language' => 'both']],
        ],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'input_tokens' => 100, 'output_tokens' => 60,
]);
assertP34((int)($trComp['chained_content_manager_task_id'] ?? 0) > 0, 'trend-researcher chained to content-manager');

$cmClaim = $service->claimNextTask();
assertP34($cmClaim !== null && $cmClaim['agent']['slug'] === 'content-manager', 'Claimed content-manager task');
$cmComp = $service->completeTask((int)$cmClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Weekly Content Plan',
        'draft_body'      => '1 bilingual blog post planned.',
        'structured_data' => [
            'campaign_name' => 'Sudan Digital Retail Week',
            'items'         => [[
                'channel'        => 'blog_wp',
                'content_type'   => 'blog_post',
                'language'       => 'both',
                'topic_title'    => 'Why VendPulse Works Offline in Sudan',
                'seo_keywords'   => 'VendPulse, POS Sudan, Bankak',
                'scheduled_date' => '2026-12-05',
            ]],
        ],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_tokens' => 150, 'output_tokens' => 80,
]);
assertP34(!empty($cmComp['chained_writer_tasks']), 'content-manager populated calendar and chained copywriter');
$service->decideApproval((int)$cmComp['approval_id'], 'approved', null, 1);

$cwClaim = $service->claimNextTask();
assertP34($cwClaim !== null && $cwClaim['agent']['slug'] === 'copywriter', 'Claimed chained copywriter task');
$cwComp = $service->completeTask((int)$cwClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Blog: Why VendPulse Works Offline in Sudan',
        'draft_body'      => 'Bilingual EN/AR article body...',
        'structured_data' => ['topic_title' => 'Why VendPulse Works Offline in Sudan', 'channel' => 'blog_wp', 'language' => 'both'],
    ],
    'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_tokens' => 200, 'output_tokens' => 140,
]);
$service->decideApproval((int)$cwComp['approval_id'], 'approved', null, 1);
$calStatus = $pdo->query("SELECT status FROM ai_content_calendar WHERE id = " . (int)$cwComp['calendar_id'])->fetchColumn();
assertP34($calStatus === 'approved', 'Approving copywriter draft updates ai_content_calendar to approved');

// 4. Delivery Project -> Onboarding + QA Audit + SOP Writer publishing into ai_knowledge_base
$proj = $service->createDeliveryProject([
    'client_name'        => 'Red Sea International School',
    'client_email'       => 'it@redseaschool.sd',
    'product_name'       => 'Prism EDU',
    'language'           => 'ar',
    'target_golive_date' => '2026-12-15',
]);
assertP34(preg_match('/^PRJ-\d{4}-0001$/', (string)$proj['project_code']) === 1 && (int)$proj['onboarding_task_id'] > 0, 'Project PRJ-YYYY-0001 created & onboarding-agent queued');

$onbClaim = $service->claimNextTask();
assertP34($onbClaim !== null && $onbClaim['agent']['slug'] === 'onboarding-agent', 'Claimed onboarding-agent task');
$onbComp = $service->completeTask((int)$onbClaim['task']['id'], [
    'output_payload' => ['reply_subject' => 'Welcome Kit: Prism EDU', 'draft_body' => 'Day-1 & Day-7 onboarding checklist...'],
    'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_tokens' => 150, 'output_tokens' => 90,
]);
assertP34((int)$onbComp['approval_id'] > 0, 'onboarding-agent created send_onboarding approval');

$qa = $service->runProjectQa((int)$proj['project_id']);
$qaClaim = $service->claimNextTask();
assertP34($qaClaim !== null && $qaClaim['agent']['slug'] === 'quality-check', 'Claimed quality-check QA audit task');
$qaComp = $service->completeTask((int)$qaClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'QA Audit Failed: SSL Missing',
        'draft_body'      => 'SSL certificate not installed yet.',
        'risk_level'      => 'medium',
        'summary'         => 'Missing HTTPS certificate',
        'structured_data' => ['qa_status' => 'failed', 'blockers' => ['SSL/HTTPS']],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_tokens' => 120, 'output_tokens' => 70,
]);
$qaRisk = $pdo->query("SELECT risk_level FROM ai_approvals WHERE id = " . (int)$qaComp['approval_id'])->fetchColumn();
$projRow = $pdo->query("SELECT qa_status, stage FROM ai_delivery_projects WHERE id = " . (int)$proj['project_id'])->fetch(PDO::FETCH_ASSOC);
assertP34($qaRisk === 'high' && $projRow['qa_status'] === 'failed' && $projRow['stage'] === 'stalled', 'Failed QA forces high-risk approval and marks project stalled');

$sop = $service->generateSop(['title' => 'Prism EDU SSL & Backup Setup', 'notes' => 'Install Let\'s Encrypt and cron mysqldump.', 'language' => 'both']);
$sopClaim = $service->claimNextTask();
assertP34($sopClaim !== null && $sopClaim['agent']['slug'] === 'sop-writer', 'Claimed sop-writer task');
$sopComp = $service->completeTask((int)$sopClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'SOP: Prism EDU SSL & Backup Setup',
        'draft_body'      => 'Step 1: Certbot. Step 2: Nightly backup.',
        'structured_data' => ['title' => 'Prism EDU SSL & Backup Setup', 'category' => 'sop', 'lang' => 'both', 'content' => 'Step 1: Certbot. Step 2: Nightly backup.'],
    ],
    'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_tokens' => 130, 'output_tokens' => 80,
]);
$service->decideApproval((int)$sopComp['approval_id'], 'approved', null, 1);
$kbCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_knowledge_base WHERE category = 'sop' AND title = 'Prism EDU SSL & Backup Setup' AND is_active = 1")->fetchColumn();
assertP34($kbCount === 1, 'Approving publish_sop inserts live active SOP into ai_knowledge_base');

// 5. Render Growth & Content and Delivery & SOPs views cleanly
$calRows = $pdo->query('SELECT * FROM ai_content_calendar ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$mlRows = $pdo->query('SELECT * FROM ai_marketing_leads ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$prRows = $pdo->query('SELECT * FROM ai_delivery_projects ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$htmlG = AiWorkforceView::renderGrowth($calRows, $mlRows, ['drafted_content' => 0, 'approved_content' => 1, 'total_leads' => 1, 'handed_off_leads' => 1], true, 'csrf_tok');
$htmlD = AiWorkforceView::renderDelivery($prRows, ['active_projects' => 0, 'pending_qa' => 0, 'stalled_projects' => 1, 'published_sops' => 1], true, 'csrf_tok');
assertP34(str_contains($htmlG, 'Bilingual Content &amp; Ad Calendar') && str_contains($htmlG, 'Omer Hassan') && !preg_match('/\bonclick\s*=/i', $htmlG), 'renderGrowth renders cleanly with no inline handlers');
assertP34(str_contains($htmlD, 'Client Software Deployments') && str_contains($htmlD, 'Red Sea International School') && !preg_match('/\bonclick\s*=/i', $htmlD), 'renderDelivery renders cleanly with no inline handlers');

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
