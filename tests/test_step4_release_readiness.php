<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/CloudWorkerService.php';
require_once dirname(__DIR__) . '/src/Services/ExecutiveCommanderService.php';
require_once dirname(__DIR__) . '/src/Services/MobileCommanderController.php';
require_once dirname(__DIR__) . '/src/Services/SocialMediaService.php';

use FleetHub\Services\CloudWorkerService;
use FleetHub\Services\ExecutiveCommanderService;
use FleetHub\Services\MobileCommanderController;
use FleetHub\Services\SocialMediaService;

$passed = 0;
$failed = 0;

function assertS4(bool $cond, string $label): void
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
    '2026_12_step2_mobile_commander_sqlite.sql',
    '2026_12_step3_social_media_engine_sqlite.sql',
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

// 1. Full 24/7 Cloud Flow: Commander saves directive + delegates -> CloudWorker processes -> Fresh session recalls
$cmdHop = 0;
$recalledPrompt = '';
$mockCmd = function (array $messages, array $tools) use (&$cmdHop, &$recalledPrompt): array {
    $cmdHop++;
    if ($cmdHop === 1) {
        return [
            'model' => 'openai/gpt-oss-120b',
            'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 40],
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [
                        ['id' => 'tc_mem', 'type' => 'function', 'function' => ['name' => 'save_persistent_memory', 'arguments' => json_encode(['scope' => 'executive_directive', 'entity_key' => 'port_sudan_sla', 'summary' => '24h on-site SLA for Port Sudan Enterprise clients.', 'importance' => 5])]],
                        ['id' => 'tc_del', 'type' => 'function', 'function' => ['name' => 'delegate_to_agent', 'arguments' => json_encode(['agent_slug' => 'proposal-writer', 'payload' => ['name' => 'Red Sea Port Corp', 'inquiry_type' => 'quote', 'message' => 'ArcNav Enterprise']])]],
                    ],
                ],
            ]],
        ];
    }
    if ($cmdHop === 2) {
        return [
            'model' => 'openai/gpt-oss-120b',
            'usage' => ['prompt_tokens' => 110, 'completion_tokens' => 30],
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Saved SLA directive and queued proposal-writer for Red Sea Port Corp.'],
            ]],
        ];
    }
    $recalledPrompt = (string)($messages[0]['content'] ?? '');
    return [
        'model' => 'openai/gpt-oss-120b',
        'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 25],
        'choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Confirmed: 24h on-site SLA applies.'],
        ]],
    ];
};

$cmd = new ExecutiveCommanderService($pdo, $mockCmd);
$s1 = $cmd->createSession('web_console', null, 'E2E Cloud');
$r1 = $cmd->chat($s1, 'Remember 24h SLA for Port Sudan Enterprise and draft quote for Red Sea Port Corp.', 1);
assertS4(count($r1['tool_trace']) === 2, 'Commander executed save_persistent_memory + delegate_to_agent');

$mockWorker = fn(array $m, array $t, string $mod, bool $j): array => [
    'model' => $mod,
    'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 40],
    'choices' => [[
        'message' => [
            'role' => 'assistant',
            'content' => json_encode([
                'reply_subject' => 'ArcNav Enterprise Quote',
                'draft_body' => 'Dear Red Sea Port Corp, ArcNav Enterprise is $5,500 USD with 24h SLA.',
                'risk_level' => 'low',
                'requires_human_signoff' => true,
                'summary' => 'Quoted ArcNav Enterprise',
            ]),
        ],
    ]],
];
$cw = new CloudWorkerService($pdo, $mockWorker);
$qRes = $cw->processQueue(5, 'cpanel_cli');
assertS4(($qRes['tasks_completed'] ?? 0) === 1, 'CloudWorkerService completed delegated proposal-writer task');

$s2 = $cmd->createSession('web_console', null, 'E2E Recall');
$cmd->chat($s2, 'What is our Port Sudan SLA?', 1);
assertS4(str_contains($recalledPrompt, 'port_sudan_sla'), 'Fresh Commander session recalled persistent directive');

// 2. Mobile QR/Token Pairing Flow -> Handshake -> Alert Poll -> Revoke
$mob = new MobileCommanderController($pdo);
$pair = $mob->createPairing('CEO Pixel 9', 'https://spectraops.algaletech.com/public');
parse_str((string)parse_url((string)$pair['deep_link'], PHP_URL_QUERY), $qp);
$rawTok = (string)($qp['token'] ?? '');
$dev = $mob->authenticateBearer('Bearer ' . $rawTok, '102.45.0.1');
$hs = $mob->handshake($dev, ['app_version' => '1.0.0']);
$alerts = $mob->pollAlerts(0, (int)$dev['id']);
assertS4(!empty($hs['ok']) && count($alerts['alerts']) >= 1, 'Mobile handshake succeeded and polled approval_required alert');

$mob->revokeDevice((int)$dev['id']);
$revoked = false;
try {
    $mob->authenticateBearer('Bearer ' . $rawTok, '102.45.0.1');
} catch (\RuntimeException $e) {
    $revoked = ($e->getCode() === 401);
}
assertS4($revoked, 'Mobile device revocation blocked subsequent bearer call with HTTP 401');

// 3. Social Media Flow: Encrypted account -> Sandbox publish -> Engagement sync
$soc = new SocialMediaService($pdo);
$acc = $soc->connectAccount([
    'platform'            => 'facebook',
    'account_name'        => 'Algale Tech Official',
    'account_external_id' => '100555999',
    'access_token'        => 'sandbox_e2e_token',
]);
$post = $soc->createOrPublishPost([
    'account_id'  => $acc['account_id'],
    'platform'    => 'facebook',
    'language'    => 'bilingual',
    'caption'     => 'SpectraOps 24/7 Cloud Commander is live.',
    'publish_now' => true,
]);
$sync = $soc->syncEngagement((int)$acc['account_id']);
assertS4(!empty($post['ok']) && ($post['status'] ?? '') === 'published' && ($sync['posts_synced'] ?? 0) === 1, 'Social media encrypted account published & synced in sandbox mode');

echo "\nStep 4 Release Readiness E2E Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
