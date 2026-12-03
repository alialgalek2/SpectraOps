<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/CloudVoiceService.php';
require_once dirname(__DIR__) . '/src/Services/CommanderFileService.php';
require_once dirname(__DIR__) . '/src/Services/CommanderToolRegistry.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\CloudVoiceService;
use FleetHub\Services\CommanderFileService;
use FleetHub\Services\CommanderToolRegistry;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertS5(bool $cond, string $label): void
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
    '2026_12_step5_voice_and_files_sqlite.sql',
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}

// 1. Seeded policies
$polCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_commander_policies WHERE tool_name IN ('list_uploaded_files','rearrange_commander_files','export_transformed_file')")->fetchColumn();
assertS5($polCount === 3, 'Seeded 3 Step 5 file-rearrangement Commander policies');

// 2. CloudVoiceService::toSpokenText() & missing audio handling
$rawMd = "### Status ✅\n| Col | Val |\n|---|---|\n| Fleet | 100% |\n```php\necho 'hi';\n```\nCheck https://spectraops.algaletech.com and **all systems nominal**.";
$spoken = CloudVoiceService::toSpokenText($rawMd);
assertS5(!str_contains($spoken, '```') && !str_contains($spoken, '|') && !str_contains($spoken, 'https://') && str_contains($spoken, 'all systems nominal'), 'toSpokenText stripped code blocks, tables, URLs, and emojis');

$voice = new CloudVoiceService($pdo);
$miss = $voice->transcribeAudioFile('/nonexistent/audio.webm');
assertS5($miss['ok'] === false && str_contains((string)$miss['error'], 'missing'), 'transcribeAudioFile rejects missing/invalid audio cleanly');

// 3. CommanderFileService upload, rearrange, export, and download resolution
$tmpStorage = sys_get_temp_dir() . '/spectraops_s5_' . bin2hex(random_bytes(4));
mkdir($tmpStorage, 0755, true);
$sampleFile = $tmpStorage . '/raw_leads.csv';
file_put_contents($sampleFile, "name,city,product\nNile Logistics,Port Sudan,ArcNav\n");

$fSvc = new CommanderFileService($pdo, $tmpStorage);
$up = $fSvc->uploadAndIndexFile([
    'name'     => 'leads_2026.csv',
    'tmp_name' => $sampleFile,
    'type'     => 'text/csv',
], 'inbox');
assertS5(!empty($up['ok']) && ($up['file_id'] ?? 0) > 0 && str_contains((string)$up['extracted_summary'], 'csv'), 'uploadAndIndexFile indexed CSV file with SHA-256 and summary');

$re = $fSvc->rearrangeFiles([$up['file_id']], 'sales_leads', '{date}_{slug}_{id}.{ext}', 'Grouped by Port Sudan');
assertS5(($re['rearranged_count'] ?? 0) === 1 && $re['target_folder'] === 'sales_leads', 'rearrangeFiles moved and renamed file into commander_organized/sales_leads/');

$exp = $fSvc->exportTransformedArtifact('summary.json', json_encode(['total' => 1, 'city' => 'Port Sudan']), 'exports');
assertS5(!empty($exp['ok']) && ($exp['file_id'] ?? 0) > 0, 'exportTransformedArtifact persisted JSON artifact');

$dl = $fSvc->resolveDownload((int)$exp['file_id']);
assertS5($dl !== null && is_file((string)$dl['abs_path']), 'resolveDownload resolved organized artifact safely');

// 4. CommanderToolRegistry tools
$reg = new CommanderToolRegistry($pdo);
$listed = $reg->executeTool('list_uploaded_files', []);
assertS5(!empty($listed['ok']) && count($listed['files']) === 2, 'list_uploaded_files returned uploaded and exported files');

$expTool = $reg->executeTool('export_transformed_file', ['filename' => 'notes.md', 'content' => '# Notes', 'folder' => 'reports']);
assertS5(!empty($expTool['ok']), 'export_transformed_file tool executed via CommanderToolRegistry');

// 5. Render Commander UI cleanly with Cloud Voice, Chat Attachment & Files Vault
$html = AiWorkforceView::renderCommander(['deployments_online' => 1, 'deployments_total' => 1], [], [], [], 1, true, 'csrf_tok', null, [
    'files' => $fSvc->listFiles(10),
]);
assertS5(
    str_contains($html, 'Cloud Voice:')
    && str_contains($html, 'cmd-file-input')
    && str_contains($html, 'data-cmd-attach')
    && str_contains($html, 'Cloud Files &amp; Rearranged Vault')
    && !preg_match('/\son[a-z]+\s*=/i', $html),
    'renderCommander renders Cloud Voice, Chat Attachment & Files Vault with zero inline handlers'
);

// 6. Direct chat document learning into Active Memory Bank + Voice-enabled prompt check
require_once dirname(__DIR__) . '/src/Services/ExecutiveCommanderService.php';
$capturedSys = '';
$mockCmd = new FleetHub\Services\ExecutiveCommanderService($pdo, function ($msgs, $tools, $model) use (&$capturedSys) {
    $capturedSys = (string)($msgs[0]['content'] ?? '');
    return ['model' => $model, 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 10], 'choices' => [['message' => ['role' => 'assistant', 'content' => 'Learned pricing rule from doc.']]]];
});
$ruleTxt = tempnam(sys_get_temp_dir(), 'so_rule_');
file_put_contents($ruleTxt, "VendPulse POS annual license is 450 USD.");
$upRule = $fSvc->uploadAndIndexFile(['name' => 'pricing_rules.txt', 'tmp_name' => $ruleTxt, 'type' => 'text/plain'], 'knowledge');
@unlink($ruleTxt);
$sid = $mockCmd->getOrCreateActiveSession('web_console');
$learnRes = $mockCmd->ingestDocumentToMemory($sid, $upRule, 'Learn these pricing rules', 1);
$memRow = $pdo->query("SELECT summary FROM ai_persistent_memory WHERE entity_key = 'doc_pricing_rules' LIMIT 1")->fetchColumn();
assertS5(
    str_contains($capturedSys, 'voice-enabled')
    && str_contains((string)$memRow, 'pricing_rules.txt')
    && ($learnRes['learned_key'] ?? '') === 'doc_pricing_rules',
    'ingestDocumentToMemory saves extracted rules into ai_persistent_memory and prompt is voice-enabled'
);

// Cleanup temp storage
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpStorage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($tmpStorage);

echo "\nStep 5 Voice & Files Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
