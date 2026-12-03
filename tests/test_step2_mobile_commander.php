<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/MobileCommanderController.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\MobileCommanderController;
use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertS2(bool $cond, string $label): void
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
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

$mockLlm = function (array $messages, array $tools): array {
    return [
        'model' => 'openai/gpt-oss-120b',
        'usage' => ['prompt_tokens' => 75, 'completion_tokens' => 30],
        'choices' => [[
            'message' => ['role' => 'assistant', 'content' => '**Pulse OK**: 0 open errors, all systems nominal.'],
        ]],
    ];
};

$ctrl = new MobileCommanderController($pdo, $mockLlm);

// 1. QR Pairing Token Creation
$pair = $ctrl->createPairing('Ali Redmi Note 14 Pro', 'https://spectraops.algaletech.com/public');
assertS2(($pair['device_id'] ?? 0) > 0, 'createPairing persisted pending_pair device');
assertS2(str_starts_with((string)$pair['deep_link'], 'spectraops://pair?host='), 'createPairing generated spectraops://pair deep link');
assertS2(str_contains((string)$pair['qr_svg'], '<svg') && str_contains((string)$pair['qr_svg'], '<rect'), 'createPairing generated valid pure-PHP SVG QR code');

parse_str((string)parse_url((string)$pair['deep_link'], PHP_URL_QUERY), $qParams);
$rawToken = (string)($qParams['token'] ?? '');
assertS2(str_starts_with($rawToken, 'spc_mob_'), 'Deep link contains spc_mob_ bearer token');

// 2. Bearer Handshake (promotes pending_pair -> active)
$dev = $ctrl->authenticateBearer('Bearer ' . $rawToken, '102.45.12.8');
assertS2($dev['status'] === 'active', 'authenticateBearer promoted device to active');
$hs = $ctrl->handshake($dev, ['app_version' => '1.0.0']);
assertS2(!empty($hs['ok']) && $hs['active_brain'] === 'openai/gpt-oss-120b' && count($hs['routines']) === 2, 'Mobile handshake returned active brain and routines');

// 3. Mobile Chat Command
$chat = $ctrl->chat(['message' => 'Status check']);
assertS2(str_contains((string)$chat['reply'], 'Pulse OK') && $chat['speech_text'] === 'Pulse OK: 0 open errors, all systems nominal.', 'Mobile chat returned reply and markdown-stripped speech_text');

// 4. Approval creation -> Mobile alert -> Mobile approval decision
$aiSvc = new AiWorkforceService($pdo);
$lead = $aiSvc->enqueueLead(['name' => 'Port Sudan Shipping', 'email' => 'ops@psship.sd', 'message' => 'Need ArcNav']);
$job = $aiSvc->claimNextTask();
$comp = $aiSvc->completeTask((int)$job['task']['id'], [
    'output_payload' => [
        'reply_subject' => 'ArcNav Quote',
        'draft_body' => 'ArcNav Starter is $2,800 USD.',
        'risk_level' => 'low',
        'requires_human_signoff' => true,
        'summary' => 'Quoted ArcNav',
    ],
    'provider' => 'groq',
    'model' => 'openai/gpt-oss-120b',
]);
$apId = (int)($comp['approval_id'] ?? 0);
assertS2($apId > 0, 'Approval created and mobile alert pushed');

$alertsRes = $ctrl->pollAlerts(0, (int)$dev['id']);
assertS2(count($alertsRes['alerts']) >= 1 && $alertsRes['alerts'][0]['category'] === 'approval_required', 'pollAlerts returned approval_required alert');

$dec = $ctrl->decideApproval(['approval_id' => $apId, 'decision' => 'approved']);
assertS2(($dec['decision'] ?? '') === 'approved', 'Mobile decideApproval approved pending item');

// 5. Device Revocation blocks subsequent Bearer auth with 401
$ctrl->revokeDevice((int)$dev['id']);
$blocked401 = false;
try {
    $ctrl->authenticateBearer('Bearer ' . $rawToken, '102.45.12.8');
} catch (\RuntimeException $e) {
    $blocked401 = ($e->getCode() === 401);
}
assertS2($blocked401, 'Revoked device immediately blocked with HTTP 401');

// 6. UI Render Check (zero inline handlers)
$html = AiWorkforceView::renderMobileApp($ctrl->listDevices(), $ctrl->getApkInfo(), 1, true, 'csrf_tok', $pair);
assertS2(str_contains($html, 'QR Code') && str_contains($html, 'Paired Mobile Devices') && !preg_match('/\son[a-z]+\s*=/i', $html), 'renderMobileApp renders cleanly with zero inline handlers');

echo "\nStep 2 Mobile Commander Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
