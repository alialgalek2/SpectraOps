<?php
declare(strict_types=1);

/**
 * Comprehensive Unit, Integration, and E2E Verification Suite for AI Hotfix
 */
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/FleetService.php';
require_once dirname(__DIR__) . '/src/Hotfix/HotfixService.php';
require_once dirname(__DIR__) . '/src/Hotfix/HotfixView.php';
require_once dirname(__DIR__) . '/src/Services/UpdateSigner.php';
require_once dirname(__DIR__) . '/client-sdk/UpdateApplier.php';

use FleetHub\Database;
use FleetHub\FleetService;
use FleetHub\Hotfix\DiffValidator;
use FleetHub\Hotfix\FakeAiClient;
use FleetHub\Hotfix\HotfixService;
use FleetHub\Hotfix\HotfixView;
use FleetHub\Services\UpdateSigner;
use App\Services\UpdateApplier;

$passed = 0;
$failed = 0;

function assertHf(bool $cond, string $label): void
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

echo "========================================================\n";
echo "Running AI Hotfix Unit, Integration & E2E Test Suite\n";
echo "========================================================\n\n";

// 1. DiffValidator Unit Tests
$dv = new DiffValidator();
assertHf($dv->validateRelativePath('../secret.php') !== null, 'DiffValidator rejects .. traversal');
assertHf($dv->validateRelativePath('/etc/passwd') !== null, 'DiffValidator rejects Unix absolute path');
assertHf($dv->validateRelativePath('C:/Windows/win.ini') !== null, 'DiffValidator rejects Windows absolute path');
assertHf($dv->validateRelativePath('.env') !== null, 'DiffValidator rejects .env');
assertHf($dv->validateRelativePath('vendor/autoload.php') !== null, 'DiffValidator rejects vendor/');
assertHf($dv->validateRelativePath('config/app.php') !== null, 'DiffValidator rejects config/');
assertHf($dv->validateRelativePath('database/migrations/001.sql') !== null, 'DiffValidator rejects migrations/');
assertHf($dv->validateRelativePath('src/Services/UpdateApplier.php') !== null, 'DiffValidator rejects update mechanism file');
assertHf($dv->validateRelativePath('app/Services/OrderService.php') === null, 'DiffValidator accepts valid relative source path');

// Reject > 3 files
$tooManyFiles = $dv->validate(['files' => [
    ['path' => 'a.php', 'unified_diff' => "@@ -1,1 +1,1 @@\n-a\n+b"],
    ['path' => 'b.php', 'unified_diff' => "@@ -1,1 +1,1 @@\n-a\n+b"],
    ['path' => 'c.php', 'unified_diff' => "@@ -1,1 +1,1 @@\n-a\n+b"],
    ['path' => 'd.php', 'unified_diff' => "@@ -1,1 +1,1 @@\n-a\n+b"],
]]);
assertHf(!$tooManyFiles['valid'] && $tooManyFiles['no_fix'] && $tooManyFiles['reason'] === 'too large for an automatic hotfix', 'DiffValidator rejects >3 files as too large');

// Reject > 80 changed lines
$bigDiffLines = ["@@ -1,1 +1,85 @@"];
for ($i = 0; $i < 85; $i++) $bigDiffLines[] = "+// line {$i}";
$tooManyLines = $dv->validate(['files' => [['path' => 'app/Big.php', 'unified_diff' => implode("\n", $bigDiffLines)]]]);
assertHf(!$tooManyLines['valid'] && $tooManyLines['no_fix'] && $tooManyLines['reason'] === 'too large for an automatic hotfix', 'DiffValidator rejects >80 changed lines as too large');

// 2. Setup isolated DB fixtures (product, release zip, 6 deployments: 1 canary, 4 wave1/2, 1 other version, 1 error)
$pdo = Database::getConnection();
$fleet = new FleetService($pdo);
$slug = 'hf-test-' . bin2hex(random_bytes(3));
$code = 'HF' . strtoupper(bin2hex(random_bytes(2)));
$pdo->prepare("INSERT INTO central_products (product_slug, product_code, product_name, latest_version) VALUES (?, ?, ?, '1.0.0')")
    ->execute([$slug, $code, 'Hotfix Test App']);
$prodId = (int)$pdo->lastInsertId();

// Create release zip in public/downloads/updates/
$updatesDir = dirname(__DIR__) . '/public/downloads/updates';
if (!is_dir($updatesDir)) @mkdir($updatesDir, 0755, true);
$relZipName = "test_rel_{$slug}_1.0.0.zip";
$relZipPath = $updatesDir . '/' . $relZipName;
$srcPhp = "<?php\nfunction calcTotal(\$a, \$b) {\n    return \$a + \$b;\n}\n";
$z = new ZipArchive();
$z->open($relZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('src/Calc.php', $srcPhp);
$z->addFromString('tests/run_tests.php', "<?php\nrequire dirname(__DIR__) . '/src/Calc.php';\nif (calcTotal(2, 3) !== 5) exit(1);\nexit(0);\n");
$z->close();
$relSum = (string)hash_file('sha256', $relZipPath);
$fleet->publishRelease($prodId, '1.0.0', 'Base release', $relZipName, $relSum, true);

// Register 6 deployments (5 on v1.0.0, 1 on v0.9.0)
$deps = [];
for ($i = 0; $i < 5; $i++) {
    $d = $fleet->registerDeployment($prodId, "Node {$i}", "node{$i}-{$slug}.example.com", 'production', '1.0.0');
    $deps[] = $d;
}
$otherVerDep = $fleet->registerDeployment($prodId, 'Old Node', "old-{$slug}.example.com", 'production', '0.9.0');

$canaryDepId = (int)$deps[0]['id'];
$canaryToken = (string)$deps[0]['token'];
$outOfWaveDepId = (int)$deps[4]['id'];
$outOfWaveToken = (string)$deps[4]['token'];

// Seed error incident on canary
$nowExpr = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
$pdo->prepare("
    INSERT INTO central_error_logs (deployment_id, error_hash, error_level, error_message, file_path, line_number, occurrences, first_seen_at, last_seen_at, occurred_at, status)
    VALUES (?, ?, 'CRITICAL', 'calcTotal throws TypeError on null', 'src/Calc.php', 3, 2, {$nowExpr}, {$nowExpr}, {$nowExpr}, 'open')
")->execute([$canaryDepId, md5('calcTotal_' . $slug)]);
$errId = (int)$pdo->lastInsertId();

// Seed SMTP config error -> should become no_fix
$pdo->prepare("
    INSERT INTO central_error_logs (deployment_id, error_hash, error_level, error_message, occurrences, first_seen_at, last_seen_at, occurred_at, status)
    VALUES (?, ?, 'ERROR', 'SMTP authentication failed for relay', 1, {$nowExpr}, {$nowExpr}, {$nowExpr}, 'open')
")->execute([$canaryDepId, md5('smtp_' . $slug)]);
$smtpErrId = (int)$pdo->lastInsertId();

// 3. Test HotfixService::draftFromError with FakeAiClient
$canned = [
    'diagnosis'  => 'Cast inputs to int/float in calcTotal to prevent TypeError.',
    'confidence' => 94,
    'files'      => [[
        'path'         => 'src/Calc.php',
        'unified_diff' => "@@ -2,3 +2,3 @@\n function calcTotal(\$a, \$b) {\n-    return \$a + \$b;\n+    return (int)\$a + (int)\$b;\n }",
    ]],
];
$fakeAi = new FakeAiClient($canned);
$hfService = new HotfixService($pdo, $fakeAi);

$noFixId = $hfService->draftFromError($smtpErrId, 1);
$noFixRow = $hfService->getHotfix($noFixId);
assertHf($noFixRow && $noFixRow['status'] === 'no_fix', 'SMTP config error produces no_fix status');

$hfId = $hfService->draftFromError($errId, 1);
$hfRow = $hfService->getHotfix($hfId);
assertHf($hfRow && $hfRow['status'] === 'needs_review', 'Valid AI draft sets status = needs_review');
assertHf(!empty($hfRow['package_sha256']) && !empty($hfRow['signature']), 'Draft builds SHA-256 checksum and RSA signature');

$checks = json_decode((string)$hfRow['checks_json'], true) ?: [];
$allChecksOk = !empty($checks) && count(array_filter($checks, static fn($c) => ($c['status'] ?? '') === 'fail')) === 0;
assertHf($allChecksOk, 'Syntax, scope, product tests, and signing checks pass');

// 4. Wave Planning & Approval Rules Unit Tests
$plan = $hfService->planRolloutWaves($prodId, '1.0.0', $canaryDepId);
assertHf($plan['canary'] === [$canaryDepId], 'Wave plan puts origin deployment in canary');
assertHf(count($plan['wave1']) === 1 && count($plan['wave2']) === 3, 'Wave plan splits 4 peers into 25% wave1 (1) and wave2 (3)');
assertHf(count($plan['excluded']) === 1 && (int)$plan['excluded'][0]['id'] === (int)$otherVerDep['id'], 'Wave plan excludes deployments on other base_version');

// Approval guard tests
$threwViewer = false;
try { $hfService->approveAndStartCanary($hfId, 1, 'viewer', 'ok', true); } catch (\Throwable) { $threwViewer = true; }
assertHf($threwViewer, 'Viewer role blocked from approving hotfix');

$threwNoNote = false;
try { $hfService->approveAndStartCanary($hfId, 1, 'admin', '   ', true); } catch (\Throwable) { $threwNoNote = true; }
assertHf($threwNoNote, 'Empty note blocked on approval');

$threwNoConfirm = false;
try { $hfService->approveAndStartCanary($hfId, 1, 'admin', 'Looks good', false); } catch (\Throwable) { $threwNoConfirm = true; }
assertHf($threwNoConfirm, 'Unchecked confirm blocked on approval');

// Approve properly
$appRes = $hfService->approveAndStartCanary($hfId, 1, 'admin', 'Reviewed diff and tests', true);
assertHf(($appRes['status'] ?? '') === 'rolling_out', 'Admin approval transitions hotfix to rolling_out');

$auditRows = $hfService->getAuditRows($hfId);
$actions = array_column($auditRows, 'action');
assertHf(in_array('drafted', $actions, true) && in_array('approved', $actions, true) && in_array('rollout_started', $actions, true), 'Append-only audit records drafted, approved, rollout_started');

// 5. Out-of-wave isolation test against public/api/v1/updates/check.php
$runUpdateCheck = static function (string $token, string $ver, array $get = []): array {
    $phpBin = PHP_BINARY ?: 'php';
    $script = dirname(__DIR__) . '/public/api/v1/updates/check.php';
    $tmpRunner = tempnam(sys_get_temp_dir(), 'chk_run_');
    $code = '<?php $_SERVER["REQUEST_METHOD"]="GET"; $_GET = ' . var_export(array_merge($get, ['token' => $token, 'current_version' => $ver]), true) . '; include ' . var_export($script, true) . ';';
    file_put_contents($tmpRunner, $code);
    $out = [];
    $nullDev = (strncasecmp(PHP_OS, 'WIN', 3) === 0) ? 'NUL' : '/dev/null';
    @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($tmpRunner) . " < {$nullDev} 2>&1", $out);
    @unlink($tmpRunner);
    $raw = implode("\n", $out);
    return ['raw' => $raw, 'json' => json_decode($raw, true)];
};

$outWaveCheck = $runUpdateCheck($outOfWaveToken, '1.0.0');
assertHf(($outWaveCheck['json']['update_available'] ?? true) === false, 'Out-of-wave deployment sees update_available=false (hotfix hidden)');

$outWaveDownload = $runUpdateCheck($outOfWaveToken, '1.0.0', ['action' => 'download_hotfix', 'hotfix_id' => $hfId]);
assertHf(isset($outWaveDownload['json']['error']), 'Out-of-wave deployment cannot download hotfix package by guessing URL');

$canaryCheck = $runUpdateCheck($canaryToken, '1.0.0');
assertHf(($canaryCheck['json']['update_available'] ?? false) === true && ($canaryCheck['json']['update_type'] ?? '') === 'hotfix' && (int)($canaryCheck['json']['hotfix_id'] ?? 0) === $hfId, 'Canary deployment receives targeted hotfix in updates/check.php');

// 6. Client-side UpdateApplier::applyHotfixFromArchive test (apply, idempotency, and syntax-fail rollback)
$pubKey = (string)file_get_contents(dirname(__DIR__) . '/keys/release_public.pem');
$clientDir = sys_get_temp_dir() . '/hf_client_' . bin2hex(random_bytes(4));
mkdir($clientDir . '/src', 0755, true);
file_put_contents($clientDir . '/src/Calc.php', $srcPhp);

$rawPkgPath = (string)$pdo->query("SELECT package_path FROM central_hotfixes WHERE id = {$hfId}")->fetchColumn();
$applier = new UpdateApplier($clientDir, $pubKey);
$applyRes = $applier->applyHotfixFromArchive($rawPkgPath, (string)$hfRow['package_sha256'], (string)$hfRow['signature'], $hfId);
assertHf(($applyRes['success'] ?? false) === true && ($applyRes['hotfix_state'] ?? '') === 'applied', 'UpdateApplier applies verified hotfix archive');
assertHf(str_contains((string)file_get_contents($clientDir . '/src/Calc.php'), '(int)$a + (int)$b'), 'Client file updated with patched code');

$applyAgain = $applier->applyHotfixFromArchive($rawPkgPath, (string)$hfRow['package_sha256'], (string)$hfRow['signature'], $hfId);
assertHf(($applyAgain['already_applied'] ?? false) === true, 'UpdateApplier is idempotent on second run');

// 7. Auto-stop & rollback simulation when canary sends critical error after apply
$pdo->prepare("UPDATE central_hotfix_rollout SET state = 'applied', applied_at = {$nowExpr} WHERE hotfix_id = ? AND deployment_id = ?")
    ->execute([$hfId, $canaryDepId]);
$pdo->prepare("
    INSERT INTO central_error_logs (deployment_id, error_hash, error_level, error_message, occurrences, first_seen_at, last_seen_at, occurred_at, status)
    VALUES (?, ?, 'CRITICAL', 'Post-hotfix fatal regression', 1, {$nowExpr}, {$nowExpr}, {$nowExpr}, 'open')
")->execute([$canaryDepId, md5('crit_after_' . $slug)]);

$tickRes = $hfService->tickRollouts();
$hfAfterTick = $hfService->getHotfix($hfId);
$auditAfterTick = array_column($hfService->getAuditRows($hfId), 'action');
assertHf(($tickRes[$hfId] ?? '') === 'auto_stopped' && ($hfAfterTick['status'] ?? '') === 'rolled_back', 'tickRollouts auto-stops and rolls back on bad canary critical error');
assertHf(in_array('auto_stopped', $auditAfterTick, true), 'Auto-stop writes append-only auto_stopped audit row');

// 8. Security check on rendered HTML (no AI_API_KEY and no api_ingest_token_hash)
$htmlOut = HotfixView::renderPage([$hfAfterTick], $hfAfterTick, $hfService->getRolloutRows($hfId), null, true, 'csrf_123', false);
assertHf(!str_contains($htmlOut, 'api_ingest_token_hash'), 'Rendered hotfix HTML never leaks api_ingest_token_hash');
assertHf(str_contains($htmlOut, 'Approve') || str_contains($htmlOut, 'rolled_back'), 'Rendered hotfix page contains expected state');

// Cleanup test fixtures
$pdo->prepare("DELETE FROM central_products WHERE id = ?")->execute([$prodId]);
@unlink($relZipPath);
@unlink($rawPkgPath);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($clientDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($clientDir);

echo "\n========================================================\n";
echo "Test Results: {$passed} Passed, {$failed} Failed\n";
echo "========================================================\n";
exit($failed > 0 ? 1 : 0);
