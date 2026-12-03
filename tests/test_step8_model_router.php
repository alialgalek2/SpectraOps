<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/ExecutiveCommanderService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\ExecutiveCommanderService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertS8(bool $cond, string $label): void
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

$calls = [];
$failFirst = false;
$transport = function (array $messages, array $tools, string $model, bool $jsonMode) use (&$calls, &$failFirst): array {
    $calls[] = $model;
    if ($failFirst && count($calls) === 1) {
        throw new RuntimeException('Simulated 429 rate limit', 429);
    }
    return [
        'model'   => $model,
        'usage'   => ['prompt_tokens' => 40, 'completion_tokens' => 15],
        'choices' => [['message' => ['role' => 'assistant', 'content' => "Handled by {$model}"]]],
    ];
};

$cmd = new ExecutiveCommanderService($pdo, $transport);

// 1. Default brain is 'auto' and 5 built-in models are seeded
$models = $cmd->listModels();
assertS8($cmd->getActiveBrain() === 'auto' && count($models) === 5, 'Default brain is auto and 5 built-in models seeded');

// 2. Save custom coding model with API key (masked in listModels)
$saved = $cmd->saveModel([
    'model_key'    => 'gemini-2.5-flash',
    'display_name' => 'Gemini 2.5 Flash',
    'provider'     => 'gemini',
    'tier'         => 'coding',
    'priority'     => 150,
    'api_key'      => 'secret_gemini_key_123',
]);
$modelsAfter = $cmd->listModels();
$gem = array_values(array_filter($modelsAfter, fn($m) => $m['model_key'] === 'gemini-2.5-flash'))[0] ?? null;
assertS8(!empty($saved['ok']) && $gem && !empty($gem['has_api_key']) && !isset($gem['api_key_enc']), 'Custom model saved with masked API key');

// 3. Auto task-based routing across fast, coding, and balanced tiers
$sid = $cmd->getOrCreateActiveSession('web_console');
$fastRes = $cmd->chat($sid, 'hi', 1);
$codeRes = $cmd->chat($sid, 'Debug this PHP hotfix stack trace', 1);
$balRes  = $cmd->chat($sid, 'Check fleet status and open invoices', 1);
assertS8(
    $fastRes['routing_mode'] === 'auto' && $fastRes['selected_model'] === 'openai/gpt-oss-20b'
    && $codeRes['selected_model'] === 'gemini-2.5-flash'
    && $balRes['selected_model'] === 'qwen/qwen3.8-27b',
    'Auto router selects fast, coding, and balanced models by task'
);

// 4. Automatic failover when primary model errors
$calls = [];
$failFirst = true;
$failRes = $cmd->chat($sid, 'Debug this SQL exception', 1);
$failFirst = false;
assertS8(!empty($failRes['fallback_used']) && count($calls) === 2 && $failRes['selected_model'] !== 'gemini-2.5-flash', 'Automatic failover switches to next healthy model on error');

// 5. Manual selection override + toggle + delete resets to auto
$reg = new FleetHub\Services\CommanderToolRegistry($pdo);
$reg->switchCommanderBrain('gemini-2.5-flash');
$manRes = $cmd->chat($sid, 'hi', 1);
assertS8($manRes['routing_mode'] === 'manual' && $manRes['selected_model'] === 'gemini-2.5-flash', 'Manual selection overrides auto router');

$tog = $cmd->toggleModel((int)$gem['id']);
$del = $cmd->deleteModel((int)$gem['id']);
assertS8($tog['is_enabled'] === 0 && $del['deleted'] === 'gemini-2.5-flash' && $cmd->getActiveBrain() === 'auto', 'Toggle & delete custom model works and resets active brain to auto');

// 6. Render Commander UI with Auto option, Manage Models modal, and zero inline handlers
$html = AiWorkforceView::renderCommander([], [], [], [], $sid, true, 'csrf_tok', null, [
    'active_brain' => $cmd->getActiveBrain(),
    'models'       => $cmd->listModels(),
    'last_routing' => $fastRes,
]);
assertS8(
    str_contains($html, 'Auto (Smart Router)')
    && str_contains($html, 'dlg-cmd-models')
    && str_contains($html, 'data-cmd-brain-select')
    && !preg_match('/\son[a-z]+\s*=/i', $html),
    'renderCommander renders Auto router, Manage Models modal, and zero inline handlers'
);

echo "\nStep 8 Model Router Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
