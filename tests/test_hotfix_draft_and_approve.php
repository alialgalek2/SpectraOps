<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Hotfix/DiffValidator.php';
require_once dirname(__DIR__) . '/src/Hotfix/HotfixView.php';

use FleetHub\Hotfix\DiffValidator;
use FleetHub\Hotfix\HotfixView;

$passed = 0;
$failed = 0;

function assertHda(bool $cond, string $label): void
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

$dv = new DiffValidator();

// 1. Empty unified_diff should classify as no_fix rather than broken hunk error
$emptyRes = $dv->validate([
    'diagnosis' => 'Already nullable in source.',
    'confidence' => 90,
    'files' => [['path' => 'src/Services/HubClient.php', 'unified_diff' => '']],
]);
assertHda($emptyRes['valid'] === false && $emptyRes['no_fix'] === true, 'Empty unified_diff classifies as no_fix');

// 2. Markdown-fenced diff and fallback 'diff' key should normalize and validate
$fencedRes = $dv->validate([
    'diagnosis' => 'Make property nullable.',
    'confidence' => 95,
    'files' => [[
        'path' => 'src/Services/HubClient.php',
        'diff' => "```diff\n@@ -7,1 +7,1 @@\n-    private static TelemetryReporter \$instance;\n+    private static ?TelemetryReporter \$instance = null;\n```",
    ]],
]);
assertHda($fencedRes['valid'] === true && $fencedRes['lines_added'] === 1 && $fencedRes['lines_removed'] === 1, 'Markdown-fenced diff with fallback key validates');

// 3. Fuzzy hunk offset in applyUnifiedDiffToFile()
$tmpFile = tempnam(sys_get_temp_dir(), 'hf_test_');
file_put_contents($tmpFile, implode("\n", [
    '<?php',
    'namespace App\\Services;',
    '',
    'class HubClient {',
    '    private static TelemetryReporter $instance;',
    '    public static function reset(): void {',
    '        self::$instance = null;',
    '    }',
    '}',
]));
// Intentionally offset @@ -10,1 +10,1 @@ when actual line is 5
$offsetDiff = "@@ -10,1 +10,1 @@\n-    private static TelemetryReporter \$instance;\n+    private static ?TelemetryReporter \$instance = null;\n";
$fuzzyOk = true;
try {
    $dv->applyUnifiedDiffToFile($tmpFile, $offsetDiff);
    $updated = (string)file_get_contents($tmpFile);
    $fuzzyOk = str_contains($updated, '?TelemetryReporter $instance = null;');
} catch (\Throwable $e) {
    $fuzzyOk = false;
}
@unlink($tmpFile);
assertHda($fuzzyOk, 'applyUnifiedDiffToFile() resolves minor line-number offset');

// 4. HotfixView renders enabled #hf-approve-btn when checks pass, disabled when a check fails
$baseHf = [
    'id' => 34,
    'error_id' => 364,
    'status' => 'needs_review',
    'error_message' => 'TypeError in reset()',
    'client_name' => 'Prism EDU',
    'product_name' => 'Prism EDU',
    'base_version' => '2.5.16',
    'file_path' => 'src/Services/HubClient.php',
    'line_number' => 26,
    'occurrences' => 1,
    'diagnosis' => 'Make $instance nullable.',
    'confidence' => 95,
    'model' => 'openai/gpt-oss-120b',
    'patch_diff' => $offsetDiff,
    'files_json' => json_encode(['src/Services/HubClient.php']),
    'lines_added' => 1,
    'lines_removed' => 1,
    'checks_json' => json_encode([['name' => 'Syntax check passes', 'status' => 'pass', 'detail' => 'ok']]),
];

$htmlPass = HotfixView::renderPage([], $baseHf, [], null, true, 'tok');
assertHda(
    str_contains($htmlPass, 'id="hf-approve-btn"') && !preg_match('/id="hf-approve-btn"[^>]*\bdisabled\b/', $htmlPass),
    'Approve button is not hardcoded disabled when safety checks pass'
);

$failHf = $baseHf;
$failHf['checks_json'] = json_encode([['name' => 'Syntax check passes', 'status' => 'fail', 'detail' => 'syntax error']]);
$htmlFail = HotfixView::renderPage([], $failHf, [], null, true, 'tok');
assertHda(
    (bool)preg_match('/id="hf-approve-btn"[^>]*\bdisabled\b/', $htmlFail),
    'Approve button remains disabled when a safety check failed'
);

echo "\nHotfix Draft & Approve Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
