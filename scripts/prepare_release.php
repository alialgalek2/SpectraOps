<?php
declare(strict_types=1);

/**
 * SpectraOps Release Readiness & Manifest Generator
 * Usage: php scripts/prepare_release.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root = dirname(__DIR__);
$phpBin = PHP_BINARY ?: 'php';
$errors = [];

// 1. Collect all PHP files in src/, public/, and cron_worker.php
$phpFiles = [];
if (is_file($root . '/cron_worker.php')) {
    $phpFiles[] = $root . '/cron_worker.php';
}
foreach (['src', 'public'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $phpFiles[] = $file->getPathname();
        }
    }
}
sort($phpFiles);

foreach ($phpFiles as $f) {
    $cmd = escapeshellarg($phpBin) . ' -l ' . escapeshellarg($f) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        $errors[] = "PHP lint failed for {$f}: " . implode(' ', $out);
    }
}
echo "[OK] PHP linted " . count($phpFiles) . " file(s).\n";

// 2. JS syntax check via node --check
$jsChecked = 0;
foreach (['public/assets/js/spectraops-ui.js', 'ai-worker/index.js'] as $relJs) {
    $p = $root . '/' . $relJs;
    if (!is_file($p)) continue;
    exec('node --check ' . escapeshellarg($p) . ' 2>&1', $out, $code);
    if ($code !== 0) {
        $errors[] = "JS check failed for {$relJs}: " . implode(' ', $out);
    } else {
        $jsChecked++;
    }
}
echo "[OK] JS syntax checked {$jsChecked} file(s).\n";

// 3. Verify Phase 5 and Steps 1-3 migrations exist & are idempotent
$requiredMigrations = [
    '2026_12_phase5_executive_commander.sql',
    '2026_12_phase5_executive_commander_sqlite.sql',
    '2026_12_step1_cloud_worker_247.sql',
    '2026_12_step1_cloud_worker_247_sqlite.sql',
    '2026_12_step2_mobile_commander.sql',
    '2026_12_step2_mobile_commander_sqlite.sql',
    '2026_12_step3_social_media_engine.sql',
    '2026_12_step3_social_media_engine_sqlite.sql',
    '2026_12_step5_voice_and_files.sql',
    '2026_12_step5_voice_and_files_sqlite.sql',
    '2026_12_step7_email_and_all_social.sql',
    '2026_12_step7_email_and_all_social_sqlite.sql',
];

$migHashes = [];
foreach ($requiredMigrations as $mig) {
    $mp = $root . '/database/migrations/' . $mig;
    if (!is_file($mp)) {
        $errors[] = "Missing migration: {$mig}";
        continue;
    }
    $sql = (string)file_get_contents($mp);
    $upSql = strtoupper($sql);
    if (!str_contains($upSql, 'CREATE TABLE IF NOT EXISTS') && !str_contains($upSql, 'INSERT IGNORE') && !str_contains($upSql, 'INSERT OR IGNORE')) {
        $errors[] = "Migration not idempotent (missing CREATE TABLE IF NOT EXISTS / INSERT IGNORE): {$mig}";
    }
    $migHashes[$mig] = hash_file('sha256', $mp);
}
echo "[OK] Verified " . count($migHashes) . " idempotent SQL migrations.\n";

if (!empty($errors)) {
    foreach ($errors as $e) {
        fwrite(STDERR, "[FAIL] {$e}\n");
    }
    exit(1);
}

// 4. Generate storage/releases/release-manifest.json
$artifactPaths = [
    'cron_worker.php',
    'src/Database.php',
    'src/Services/CloudWorkerService.php',
    'src/Services/ExecutiveCommanderService.php',
    'src/Services/CommanderToolRegistry.php',
    'src/Services/MobileCommanderController.php',
    'src/Services/QrSvgEncoder.php',
    'src/Services/SocialMediaService.php',
    'src/Services/CloudVoiceService.php',
    'src/Services/CommanderFileService.php',
    'src/Services/AiWorkforceService.php',
    'src/Services/AiWorkforceView.php',
    'public/api/ai/router.php',
    'public/api/mobile/router.php',
    'public/dashboard.php',
    'public/assets/js/spectraops-ui.js',
    'storage/releases/SpectraOps-Commander.apk',
];

$artifacts = [];
foreach ($artifactPaths as $rel) {
    $full = $root . '/' . $rel;
    if (is_file($full)) {
        $artifacts[$rel] = [
            'sha256' => hash_file('sha256', $full),
            'bytes'  => filesize($full),
        ];
    }
}

$relDir = $root . '/storage/releases';
if (!is_dir($relDir)) {
    mkdir($relDir, 0755, true);
}
$manifestPath = $relDir . '/release-manifest.json';
$manifest = [
    'app'          => 'SpectraOps Executive Commander',
    'version'      => '2026.12.step4',
    'generated_at' => gmdate('c'),
    'migrations'   => $migHashes,
    'artifacts'    => $artifacts,
];
file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
echo "[OK] Wrote release manifest: storage/releases/release-manifest.json (" . count($artifacts) . " artifacts).\n";
exit(0);
