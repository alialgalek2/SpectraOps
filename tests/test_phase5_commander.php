<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/ExecutiveCommanderService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\ExecutiveCommanderService;
use FleetHub\Services\CommanderToolRegistry;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertP5(bool $cond, string $label): void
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
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

$policiesCount = (int)$pdo->query('SELECT COUNT(*) FROM ai_commander_policies')->fetchColumn();
assertP5($policiesCount === 12, 'Seeded 12 Commander tool autonomy policies');

// 1. Multi-step tool execution (get_executive_pulse + delegate_to_agent) in English
$hop1 = 0;
$mockEn = function (array $messages, array $tools) use (&$hop1): array {
    $hop1++;
    if ($hop1 === 1) {
        return [
            'model' => 'openai/gpt-oss-120b',
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40],
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [
                        ['id' => 'tc_1', 'type' => 'function', 'function' => ['name' => 'get_executive_pulse', 'arguments' => '{}']],
                        ['id' => 'tc_2', 'type' => 'function', 'function' => ['name' => 'delegate_to_agent', 'arguments' => json_encode(['agent_slug' => 'proposal-writer', 'payload' => ['name' => 'Nile Logistics', 'inquiry_type' => 'quote', 'message' => 'ArcNav Enterprise']])]],
                    ],
                ],
            ]],
        ];
    }
    return [
        'model' => 'openai/gpt-oss-120b',
        'usage' => ['prompt_tokens' => 180, 'completion_tokens' => 60],
        'choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Pulse checked and proposal-writer task queued for Nile Logistics.'],
        ]],
    ];
};

$cmd = new ExecutiveCommanderService($pdo, $mockEn);
$s1 = $cmd->createSession('web_console', null, 'EN Test');
$res1 = $cmd->chat($s1, 'Check pulse and delegate a quote for Nile Logistics.', 1);
assertP5(str_contains($res1['reply'], 'Nile Logistics') && count($res1['tool_trace']) === 2, 'Multi-step EN tool execution (get_executive_pulse + delegate_to_agent)');
$queuedPw = (int)$pdo->query("SELECT COUNT(*) FROM ai_tasks t JOIN ai_agents a ON t.agent_id = a.id WHERE a.slug = 'proposal-writer' AND t.status = 'queued'")->fetchColumn();
assertP5($queuedPw === 1, 'delegate_to_agent enqueued proposal-writer task');

// 2. Persistent memory save & recall across a new session + Arabic reply
$hop2 = 0;
$capturedSysPrompt = '';
$mockAr = function (array $messages, array $tools) use (&$hop2, &$capturedSysPrompt): array {
    $hop2++;
    if ($hop2 === 1) {
        return [
            'model' => 'openai/gpt-oss-120b',
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 30],
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [
                        ['id' => 'tc_m1', 'type' => 'function', 'function' => ['name' => 'save_persistent_memory', 'arguments' => json_encode(['scope' => 'executive_directive', 'entity_key' => 'ali_currency_rule', 'summary' => 'All enterprise quotes must be in USD with Bankak SDG option.', 'importance' => 5])]],
                    ],
                ],
            ]],
        ];
    }
    if ($hop2 === 2) {
        return [
            'model' => 'openai/gpt-oss-120b',
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40],
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'تم حفظ التوجيه التنفيذي بنجاح.'],
            ]],
        ];
    }
    // Session 2 turn
    $capturedSysPrompt = (string)($messages[0]['content'] ?? '');
    return [
        'model' => 'openai/gpt-oss-120b',
        'usage' => ['prompt_tokens' => 110, 'completion_tokens' => 35],
        'choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'تذكرت القاعدة: التسعير بالدولار مع خيار بنكك.'],
        ]],
    ];
};

$cmdAr = new ExecutiveCommanderService($pdo, $mockAr);
$sAr1 = $cmdAr->createSession('web_console', null, 'AR Memory');
$resAr1 = $cmdAr->chat($sAr1, 'احفظ قاعدة: كل عروض الأسعار بالدولار مع خيار الدفع عبر بنكك.', 1);
assertP5(str_contains($resAr1['reply'], 'تم حفظ'), 'Arabic command saved persistent memory directive');

$sAr2 = $cmdAr->createSession('web_console', null, 'AR Recall');
$resAr2 = $cmdAr->chat($sAr2, 'ما هي قاعدة التسعير؟', 1);
assertP5(str_contains($capturedSysPrompt, 'ali_currency_rule') && str_contains($resAr2['reply'], 'بنكك'), 'Persistent memory recalled into new session system prompt');

// 3. Confirmation gate blocks stage_ota_release until explicit confirmPendingAction()
$mockGate = function (array $messages, array $tools): array {
    return [
        'model' => 'openai/gpt-oss-120b',
        'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 25],
        'choices' => [[
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => [
                    ['id' => 'tc_ota', 'type' => 'function', 'function' => ['name' => 'stage_ota_release', 'arguments' => json_encode(['deployment_id' => 1, 'version' => '1.5.0', 'notes' => 'Security patch'])]],
                ],
            ],
        ]],
    ];
};
$cmdGate = new ExecutiveCommanderService($pdo, $mockGate);
$sGate = $cmdGate->createSession('web_console', null, 'Gate Test');
$resGate = $cmdGate->chat($sGate, 'Stage OTA 1.5.0 for deployment 1', 1);
assertP5(!empty($resGate['pending_action']) && $resGate['pending_action']['tool_name'] === 'stage_ota_release', 'Confirmation gate blocked stage_ota_release and returned pending_action');

$confirmed = $cmdGate->confirmPendingAction($sGate, 'stage_ota_release', ['deployment_id' => 1, 'version' => '1.5.0'], 1);
assertP5(!empty($confirmed['ok']) && !empty($confirmed['result']['staged']), 'confirmPendingAction executed stage_ota_release after explicit confirmation');

// 4. Proactive heartbeat logs alert when flagged receipt exists
$pdo->exec("INSERT INTO ai_payment_receipts (payment_channel, transaction_ref, amount_claimed, currency, verification_status) VALUES ('bankak', 'BNK-FLAG-1', 1000, 'SDG', 'flagged')");
$hb = $cmd->runProactiveHeartbeat();
assertP5($hb['alerts_count'] >= 1, 'Proactive heartbeat detected flagged payment receipt');

// 5. Render Commander UI cleanly with no inline handlers
$reg = new CommanderToolRegistry($pdo);
$pulse = $reg->getExecutivePulse()['pulse'];
$msgs = $pdo->query("SELECT * FROM ai_commander_messages WHERE session_id = {$sGate} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$mems = $pdo->query("SELECT * FROM ai_persistent_memory ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$pols = $pdo->query("SELECT * FROM ai_commander_policies ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$htmlCmd = AiWorkforceView::renderCommander($pulse, $msgs, $mems, $pols, $sGate, true, 'csrf_tok', $resGate['pending_action']);
assertP5(
    str_contains($htmlCmd, 'Executive Command Console')
    && str_contains($htmlCmd, 'Active Memory Bank')
    && str_contains($htmlCmd, 'Tool Autonomy Matrix')
    && !preg_match('/\bonclick\s*=/i', $htmlCmd),
    'renderCommander renders cleanly with no inline handlers'
);

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
