<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

use FleetHub\Services\UpdateSigner;
use FleetHub\Services\AlertMailer;
use PDO;
use RuntimeException;
use ZipArchive;

require_once __DIR__ . '/Redactor.php';
require_once __DIR__ . '/AiClient.php';
require_once __DIR__ . '/FakeAiClient.php';
require_once __DIR__ . '/ProviderAiClient.php';
require_once __DIR__ . '/DiffValidator.php';
require_once dirname(__DIR__) . '/Services/UpdateSigner.php';
require_once dirname(__DIR__) . '/Services/AlertMailer.php';

class HotfixService
{
    private PDO $pdo;
    private AiClient $ai;
    private Redactor $redactor;
    private DiffValidator $validator;
    private ?UpdateSigner $signer;
    private string $packagesDir;

    public function __construct(
        PDO $pdo,
        ?AiClient $ai = null,
        ?Redactor $redactor = null,
        ?DiffValidator $validator = null,
        ?UpdateSigner $signer = null,
        ?string $packagesDir = null
    ) {
        $this->pdo = $pdo;
        $this->ai = $ai ?? new ProviderAiClient(null, null, null, $pdo);
        $this->redactor = $redactor ?? new Redactor();
        $this->validator = $validator ?? new DiffValidator();
        $this->signer = $signer;
        $this->packagesDir = $packagesDir ?? (dirname(__DIR__, 2) . '/storage/hotfixes/packages');
    }

    /**
     * Draft an AI hotfix from an error incident. Returns hotfix ID.
     */
    public function draftFromError(int $errorId, ?int $triggeredByUserId = null, ?int $existingHotfixId = null): int
    {
        $stmt = $this->pdo->prepare("
            SELECT e.*, d.id AS deployment_id, d.product_id, d.current_version, d.client_name,
                   p.product_slug, p.product_name, p.latest_version AS product_latest_version
            FROM central_error_logs e
            JOIN central_deployments d ON e.deployment_id = d.id
            JOIN central_products p ON d.product_id = p.id
            WHERE e.id = ?
            LIMIT 1
        ");
        $stmt->execute([$errorId]);
        $err = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$err) {
            throw new RuntimeException("Error incident #{$errorId} not found.");
        }

        $deploymentId = (int)$err['deployment_id'];
        $productId = (int)$err['product_id'];
        $baseVersion = ltrim(trim((string)($err['current_version'] ?: ($err['product_latest_version'] ?: '1.0.0'))), 'vV') ?: '1.0.0';
        $modelName = $this->ai->getModelName();

        if ($existingHotfixId !== null && $existingHotfixId > 0) {
            $hotfixId = $existingHotfixId;
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'drafting', model = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$modelName, $hotfixId]);
        } else {
            $ins = $this->pdo->prepare("
                INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, model, triggered_by_user_id, created_at, updated_at)
                VALUES (?, ?, ?, 'drafting', ?, ?, ?, " . $this->nowExpr() . ", " . $this->nowExpr() . ")
            ");
            $ins->execute([$errorId, $deploymentId, $productId, $baseVersion, $modelName, $triggeredByUserId]);
            $hotfixId = (int)$this->pdo->lastInsertId();
        }
        $this->appendActivity($hotfixId, 'init', "Drafting started for error #{$errorId} ({$err['product_slug']} v{$baseVersion})");

        // 1. Check if config/infrastructure issue (not patchable in code)
        $configReason = $this->detectNonPatchableIssue((string)$err['error_message'], (string)($err['stack_trace'] ?? ''));
        if ($configReason !== null) {
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'no_fix', diagnosis = ?, confidence = 0, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$configReason, $hotfixId]);
            $this->appendActivity($hotfixId, 'no_fix', $configReason, 'warn');
            $this->recordAudit($hotfixId, $triggeredByUserId, 'drafted', $configReason);
            return $hotfixId;
        }

        // 2. Prepare temporary source copy from release package or codebase
        $tempDir = $this->createTempDir('so_hf_' . $hotfixId . '_');
        try {
            $this->appendActivity($hotfixId, 'source_prep', "Preparing release source for {$err['product_slug']} v{$baseVersion}");
            $sourceReady = $this->prepareReleaseSource($productId, (string)$err['product_slug'], $baseVersion, $tempDir);
            $relFile = ltrim(str_replace('\\', '/', trim((string)($err['file_path'] ?? ''))), './');
            $lineNum = (int)($err['line_number'] ?? 0);

            $redactedMsg = $this->redactor->redact((string)$err['error_message']);
            $redactedTrace = $this->redactor->redact((string)($err['stack_trace'] ?? ''));
            $codeWindow = ($sourceReady && $relFile !== '')
                ? $this->redactor->extractCodeWindow($tempDir . '/' . $relFile, $lineNum, 30)
                : '';

            $prompt = $this->buildPrompt($redactedMsg, $redactedTrace, $relFile, $lineNum, $codeWindow, (string)$err['product_slug'], $baseVersion);

            $this->appendActivity($hotfixId, 'ai_request', "Requesting patch synthesis via Smart Router ({$modelName})");
            $aiOutput = $this->ai->generatePatch($prompt);
            $actualModel = $this->ai->getModelName();
            if ($actualModel !== '' && $actualModel !== $modelName) {
                $modelName = $actualModel;
                $this->pdo->prepare("UPDATE central_hotfixes SET model = ? WHERE id = ?")->execute([$modelName, $hotfixId]);
            }
            $this->appendActivity($hotfixId, 'diff_validate', "Received AI response from {$modelName}; validating unified diff", 'ok');
            $diagnosis = trim((string)($aiOutput['diagnosis'] ?? ''));
            $confidence = max(0, min(100, (int)($aiOutput['confidence'] ?? 0)));

            // 3. Validate JSON & Diff bounds
            $val = $this->validator->validate($aiOutput);
            if (!$val['valid']) {
                $status = $val['no_fix'] ? 'no_fix' : 'failed';
                $reason = $val['reason'] ?: 'Patch validation failed.';
                $this->pdo->prepare("UPDATE central_hotfixes SET status = ?, diagnosis = ?, confidence = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                    ->execute([$status, $diagnosis !== '' ? "{$diagnosis} ({$reason})" : $reason, $confidence, $hotfixId]);
                $this->appendActivity($hotfixId, $status, $reason, $status === 'no_fix' ? 'warn' : 'error');
                $this->recordAudit($hotfixId, $triggeredByUserId, 'drafted', $reason);
                return $hotfixId;
            }

            // 4. Apply diff to temporary copy
            $this->appendActivity($hotfixId, 'diff_apply', 'Applying proposed diff to isolated workspace');
            $changedFiles = [];
            $combinedDiff = [];
            $applyError = null;
            $alreadyFixedInSource = false;
            foreach ($val['files'] as $f) {
                $targetPath = $tempDir . '/' . $f['path'];
                try {
                    $this->validator->applyUnifiedDiffToFile($targetPath, $f['unified_diff']);
                    $changedFiles[] = $f['path'];
                    $combinedDiff[] = "--- a/{$f['path']}\n+++ b/{$f['path']}\n" . trim($f['unified_diff']);
                } catch (\Throwable $e) {
                    if ($this->isDiffAlreadyApplied($targetPath, $f['unified_diff'])) {
                        $alreadyFixedInSource = true;
                        $applyError = 'Already fixed in current baseline source.';
                    } else {
                        $applyError = $e->getMessage();
                    }
                    break;
                }
            }

            if ($applyError !== null) {
                $nextStatus = $alreadyFixedInSource ? 'no_fix' : 'failed';
                $msg = $alreadyFixedInSource
                    ? ($diagnosis !== '' ? "{$diagnosis} (Already fixed in current baseline source.)" : 'Already fixed in current baseline source.')
                    : ($diagnosis . ' (Diff apply failed: ' . $applyError . ')');
                $this->pdo->prepare("UPDATE central_hotfixes SET status = ?, diagnosis = ?, confidence = ?, patch_diff = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                    ->execute([$nextStatus, $msg, $confidence, implode("\n", $combinedDiff), $hotfixId]);
                $this->appendActivity($hotfixId, $nextStatus, $applyError, $alreadyFixedInSource ? 'warn' : 'error');
                $this->recordAudit($hotfixId, $triggeredByUserId, 'drafted', $alreadyFixedInSource ? $applyError : ('Diff apply failed: ' . $applyError));
                return $hotfixId;
            }

            // 5. Run safety checks
            $this->appendActivity($hotfixId, 'safety_checks', 'Running syntax, scope, and safety checks');
            $checks = $this->runSafetyChecks($tempDir, $changedFiles, $val['lines_added'], $val['lines_removed'], $combinedDiff);

            // 6. Build signed hotfix zip package outside web root
            $this->appendActivity($hotfixId, 'package_sign', 'Building signed hotfix archive');
            [$pkgPath, $pkgSha256, $signature, $signCheck] = $this->buildSignedPackage($hotfixId, (string)$err['product_slug'], $baseVersion, $tempDir, $changedFiles);
            $checks[] = $signCheck;

            $this->pdo->prepare("
                UPDATE central_hotfixes
                SET status = 'needs_review',
                    diagnosis = ?,
                    confidence = ?,
                    patch_diff = ?,
                    files_json = ?,
                    lines_added = ?,
                    lines_removed = ?,
                    checks_json = ?,
                    package_path = ?,
                    package_sha256 = ?,
                    signature = ?,
                    updated_at = " . $this->nowExpr() . "
                WHERE id = ?
            ")->execute([
                $diagnosis,
                $confidence,
                implode("\n\n", $combinedDiff),
                json_encode($changedFiles, JSON_UNESCAPED_SLASHES),
                $val['lines_added'],
                $val['lines_removed'],
                json_encode($checks, JSON_UNESCAPED_SLASHES),
                $pkgPath,
                $pkgSha256,
                $signature,
                $hotfixId,
            ]);

            $this->appendActivity($hotfixId, 'needs_review', "Patch ready for review ({$confidence}% confidence, " . count($changedFiles) . ' file(s))', 'ok');
            $this->recordAudit($hotfixId, $triggeredByUserId, 'drafted', "Drafted patch ({$confidence}% confidence)");
            return $hotfixId;
        } catch (\Throwable $e) {
            $this->appendActivity($hotfixId, 'failed', 'Drafting error: ' . $e->getMessage(), 'error');
            throw $e;
        } finally {
            $this->removeTempDir($tempDir);
        }
    }

    /**
     * Server-side enforced approval + staged rollout planning.
     */
    public function approveAndStartCanary(int $hotfixId, int $userId, string $userRole, string $note, bool $confirm, string $ip = ''): array
    {
        if (strtolower($userRole) !== 'admin') {
            throw new RuntimeException('Only administrators can approve hotfixes.', 403);
        }
        if (!$confirm) {
            throw new RuntimeException('Confirmation checkbox must be checked.', 400);
        }
        $note = trim($note);
        if ($note === '') {
            throw new RuntimeException('An audit note is required to approve a hotfix.', 400);
        }

        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }
        if ($hf['status'] !== 'needs_review') {
            throw new RuntimeException("Hotfix must be in needs_review state to approve (currently {$hf['status']}).", 409);
        }

        $checks = json_decode((string)($hf['checks_json'] ?? '[]'), true) ?: [];
        foreach ($checks as $chk) {
            if (($chk['status'] ?? '') === 'fail') {
                throw new RuntimeException('Cannot approve a hotfix with a failed safety check: ' . ($chk['name'] ?? 'unknown'), 422);
            }
        }

        $requireSecond = filter_var(getenv('HOTFIX_REQUIRE_SECOND_APPROVER') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        if ($requireSecond) {
            $adminCount = (int)$this->pdo->query("SELECT COUNT(*) FROM central_users WHERE role = 'admin'")->fetchColumn();
            if ($adminCount > 1 && !empty($hf['triggered_by_user_id']) && (int)$hf['triggered_by_user_id'] === $userId) {
                throw new RuntimeException('A second administrator must approve a hotfix you drafted (HOTFIX_REQUIRE_SECOND_APPROVER is enabled).', 403);
            }
        }

        // Plan rollout waves: canary (origin deployment), wave1 (25% of same product+version, min 1), wave2 (rest)
        $plan = $this->planRolloutWaves((int)$hf['product_id'], (string)$hf['base_version'], (int)$hf['deployment_id']);

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("DELETE FROM central_hotfix_rollout WHERE hotfix_id = ?")->execute([$hotfixId]);

            $insRoll = $this->pdo->prepare("
                INSERT INTO central_hotfix_rollout (hotfix_id, wave, deployment_id, state, note)
                VALUES (?, ?, ?, 'pending', ?)
            ");

            // Canary is queued immediately as pending; wave1/wave2 are staged after canary
            foreach ($plan['canary'] as $depId) {
                $insRoll->execute([$hotfixId, 'canary', $depId, 'Canary target']);
            }
            foreach ($plan['wave1'] as $depId) {
                $insRoll->execute([$hotfixId, 'wave1', $depId, 'Queued for Wave 1']);
            }
            foreach ($plan['wave2'] as $depId) {
                $insRoll->execute([$hotfixId, 'wave2', $depId, 'Queued for Wave 2']);
            }

            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'rolling_out', updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$hotfixId]);

            $this->recordAudit($hotfixId, $userId, 'approved', $note, $ip);
            $this->recordAudit($hotfixId, $userId, 'rollout_started', 'Canary rollout started', $ip);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'hotfix_id' => $hotfixId,
            'status'    => 'rolling_out',
            'plan'      => $plan,
        ];
    }

    public function reject(int $hotfixId, int $userId, string $userRole, string $note, string $ip = ''): void
    {
        if (strtolower($userRole) !== 'admin') {
            throw new RuntimeException('Only administrators can reject hotfixes.', 403);
        }
        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }
        $this->pdo->prepare("UPDATE central_hotfixes SET status = 'rejected', updated_at = " . $this->nowExpr() . " WHERE id = ?")
            ->execute([$hotfixId]);
        $this->syncTicketStatus($hotfixId, 'rejected');
        $this->recordAudit($hotfixId, $userId, 'rejected', trim($note) ?: 'Rejected by administrator', $ip);
    }

    public function advanceWave(int $hotfixId, ?int $userId = null, string $userRole = 'admin', string $ip = ''): array
    {
        if ($userId !== null && strtolower($userRole) !== 'admin') {
            throw new RuntimeException('Only administrators can advance rollout waves.', 403);
        }
        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }
        if (!in_array($hf['status'], ['approved', 'rolling_out', 'verifying'], true)) {
            throw new RuntimeException("Hotfix is not currently rolling out ({$hf['status']}).", 409);
        }

        $waves = ['canary', 'wave1', 'wave2'];
        $rows = $this->getRolloutRows($hotfixId);
        $currentWave = $this->determineActiveWave($rows);

        if ($currentWave === null) {
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'shipped', updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$hotfixId]);
            $this->syncTicketStatus($hotfixId, 'shipped');
            return ['status' => 'shipped', 'wave' => null];
        }

        $waveRows = array_filter($rows, static fn($r) => $r['wave'] === $currentWave);
        foreach ($waveRows as $wr) {
            if ($wr['state'] !== 'verified') {
                throw new RuntimeException("Cannot advance from {$currentWave}: deployment #{$wr['deployment_id']} is {$wr['state']} (must be verified).", 409);
            }
        }

        $nextIdx = array_search($currentWave, $waves, true) + 1;
        $nextWave = $waves[$nextIdx] ?? null;
        $hasNext = $nextWave !== null && count(array_filter($rows, static fn($r) => $r['wave'] === $nextWave)) > 0;

        if (!$hasNext) {
            // Check if wave2 also empty -> shipped!
            $nextWave2 = $waves[$nextIdx + 1] ?? null;
            $hasNext2 = $nextWave2 !== null && count(array_filter($rows, static fn($r) => $r['wave'] === $nextWave2)) > 0;
            if (!$hasNext2) {
                $this->pdo->prepare("UPDATE central_hotfixes SET status = 'shipped', updated_at = " . $this->nowExpr() . " WHERE id = ?")
                    ->execute([$hotfixId]);
                $this->syncTicketStatus($hotfixId, 'shipped');
                $this->recordAudit($hotfixId, $userId, 'wave_advanced', "All waves verified; hotfix shipped", $ip);
                return ['status' => 'shipped', 'wave' => null];
            }
            $nextWave = $nextWave2;
        }

        $this->pdo->prepare("UPDATE central_hotfixes SET status = 'rolling_out', updated_at = " . $this->nowExpr() . " WHERE id = ?")
            ->execute([$hotfixId]);
        $this->recordAudit($hotfixId, $userId, 'wave_advanced', "Advanced from {$currentWave} to {$nextWave}", $ip);

        return ['status' => 'rolling_out', 'wave' => $nextWave];
    }

    /**
     * Run post-patch verification checks on the active rollout wave (Stage 4 -> Stage 5 -> Shipped).
     * Unblocks manual/staged rollouts when external client heartbeats are not reporting automatically.
     */
    public function verifyActiveWave(int $hotfixId, int $userId, string $userRole = 'admin', string $ip = ''): array
    {
        if (strtolower($userRole) !== 'admin') {
            throw new RuntimeException('Only administrators can verify rollout waves.', 403);
        }
        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }
        if (!in_array($hf['status'], ['approved', 'rolling_out', 'verifying'], true)) {
            throw new RuntimeException("Hotfix must be in approved, rolling_out, or verifying state (currently {$hf['status']}).", 409);
        }

        $rows = $this->getRolloutRows($hotfixId);
        if (empty($rows)) {
            $plan = $this->planRolloutWaves((int)$hf['product_id'], (string)$hf['base_version'], (int)$hf['deployment_id']);
            $insRoll = $this->pdo->prepare("
                INSERT INTO central_hotfix_rollout (hotfix_id, wave, deployment_id, state, note)
                VALUES (?, ?, ?, 'pending', ?)
            ");
            foreach ($plan['canary'] as $depId) {
                $insRoll->execute([$hotfixId, 'canary', $depId, 'Canary target']);
            }
            foreach ($plan['wave1'] as $depId) {
                $insRoll->execute([$hotfixId, 'wave1', $depId, 'Queued for Wave 1']);
            }
            foreach ($plan['wave2'] as $depId) {
                $insRoll->execute([$hotfixId, 'wave2', $depId, 'Queued for Wave 2']);
            }
            $rows = $this->getRolloutRows($hotfixId);
        }

        $activeWave = $this->determineActiveWave($rows);
        if ($activeWave === null) {
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'shipped', updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$hotfixId]);
            $this->recordAudit($hotfixId, $userId, 'wave_advanced', 'All rollout waves already verified; marked shipped', $ip);
            return ['status' => 'shipped', 'wave' => null, 'verified_count' => 0];
        }

        $verifiedCount = 0;
        $now = $this->nowExpr();
        $waveRows = array_filter($rows, static fn($r) => $r['wave'] === $activeWave);
        foreach ($waveRows as $wr) {
            if ($wr['state'] === 'verified') {
                continue;
            }
            $depId = (int)$wr['deployment_id'];
            $appliedAt = (string)($wr['applied_at'] ?? '');
            if ($appliedAt !== '') {
                $errChk = $this->pdo->prepare("
                    SELECT COUNT(*) FROM central_error_logs
                    WHERE deployment_id = ? AND error_level IN ('CRITICAL', 'FATAL')
                      AND last_seen_at >= ?
                ");
                $errChk->execute([$depId, $appliedAt]);
                if ((int)$errChk->fetchColumn() > 0) {
                    throw new RuntimeException("Verification blocked: deployment #{$depId} reported a new CRITICAL/FATAL error after applying patch.", 409);
                }
            }
            $this->pdo->prepare("
                UPDATE central_hotfix_rollout
                SET state = 'verified',
                    delivered_at = COALESCE(delivered_at, {$now}),
                    applied_at = COALESCE(applied_at, {$now}),
                    verified_at = {$now},
                    note = 'Post-patch health check passed (verified by admin)'
                WHERE id = ?
            ")->execute([(int)$wr['id']]);
            $verifiedCount++;
        }

        // Re-check if any further waves remain
        $updatedRows = $this->getRolloutRows($hotfixId);
        $nextWave = $this->determineActiveWave($updatedRows);
        $newStatus = ($nextWave === null) ? 'shipped' : 'verifying';

        $this->pdo->prepare("UPDATE central_hotfixes SET status = ?, updated_at = {$now} WHERE id = ?")
            ->execute([$newStatus, $hotfixId]);
        $this->syncTicketStatus($hotfixId, $newStatus);

        $msg = ($newStatus === 'shipped')
            ? "Verified {$activeWave} ({$verifiedCount} deployment(s)); all waves complete — hotfix shipped."
            : "Verified {$activeWave} ({$verifiedCount} deployment(s)); ready to advance to {$nextWave}.";
        $this->recordAudit($hotfixId, $userId, 'wave_advanced', $msg, $ip);

        return [
            'status'         => $newStatus,
            'wave'           => $nextWave,
            'verified_wave'  => $activeWave,
            'verified_count' => $verifiedCount,
        ];
    }

    public function rollback(int $hotfixId, ?int $userId, string $note, bool $isAutoStop = false, string $ip = ''): void
    {
        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }

        $this->pdo->prepare("
            UPDATE central_hotfix_rollout
            SET state = 'reverted', note = ?
            WHERE hotfix_id = ? AND state IN ('pending', 'delivered', 'applied', 'verified', 'failed')
        ")->execute([substr($note, 0, 250), $hotfixId]);

        $this->pdo->prepare("UPDATE central_hotfixes SET status = 'rolled_back', updated_at = " . $this->nowExpr() . " WHERE id = ?")
            ->execute([$hotfixId]);
        $this->syncTicketStatus($hotfixId, 'rolled_back');

        $action = $isAutoStop ? 'auto_stopped' : 'rolled_back';
        $this->recordAudit($hotfixId, $userId, $action, $note, $ip);

        if ($isAutoStop) {
            try {
                $mailer = new AlertMailer();
                $mailer->sendCriticalAlert(
                    ['client_name' => 'Hotfix #' . $hotfixId, 'deployment_domain' => 'fleet'],
                    'Auto-Stopped & Rolled Back: ' . $note
                );
            } catch (\Throwable) {
                // Non-fatal if SMTP is not configured
            }
        }
    }

    /**
     * Plan rollout waves for eligible deployments matching product_id and base_version.
     */
    public function planRolloutWaves(int $productId, string $baseVersion, int $canaryDeploymentId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, current_version
            FROM central_deployments
            WHERE product_id = ? AND (is_active = 1 OR is_active IS NULL)
            ORDER BY id ASC
        ");
        $stmt->execute([$productId]);
        $all = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $othersSameVersion = [];
        $excluded = [];
        foreach ($all as $d) {
            $dId = (int)$d['id'];
            if ($dId === $canaryDeploymentId) {
                continue;
            }
            $ver = ltrim(trim((string)($d['current_version'] ?? '')), 'vV');
            if ($ver === $baseVersion) {
                $othersSameVersion[] = $dId;
            } else {
                $excluded[] = ['id' => $dId, 'version' => $ver];
            }
        }

        $wave1 = [];
        $wave2 = [];
        if (!empty($othersSameVersion)) {
            $w1Count = max(1, (int)ceil(count($othersSameVersion) * 0.25));
            $wave1 = array_slice($othersSameVersion, 0, $w1Count);
            $wave2 = array_slice($othersSameVersion, $w1Count);
        }

        return [
            'canary'   => [$canaryDeploymentId],
            'wave1'    => $wave1,
            'wave2'    => $wave2,
            'excluded' => $excluded,
        ];
    }

    /**
     * Evaluate active rollouts (idempotent cron tick).
     */
    public function tickRollouts(int $verifyMinHeartbeats = 3, int $verifyMinMinutes = 15, int $missedHbTimeoutMin = 10): array
    {
        $stmt = $this->pdo->query("
            SELECT * FROM central_hotfixes
            WHERE status IN ('rolling_out', 'verifying')
            ORDER BY id ASC
        ");
        $active = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        foreach ($active as $hf) {
            $hfId = (int)$hf['id'];
            $rows = $this->getRolloutRows($hfId);
            $activeWave = $this->determineActiveWave($rows);
            if ($activeWave === null) {
                $this->pdo->prepare("UPDATE central_hotfixes SET status = 'shipped', updated_at = " . $this->nowExpr() . " WHERE id = ?")
                    ->execute([$hfId]);
                $results[$hfId] = 'shipped';
                continue;
            }

            $waveRows = array_filter($rows, static fn($r) => $r['wave'] === $activeWave);
            $allVerified = true;
            $stopped = false;

            foreach ($waveRows as $wr) {
                $depId = (int)$wr['deployment_id'];
                if ($wr['state'] === 'failed') {
                    $this->rollback($hfId, null, "Auto-stopped: deployment #{$depId} reported apply_failed in {$activeWave}", true);
                    $results[$hfId] = 'auto_stopped';
                    $stopped = true;
                    break;
                }
                if ($wr['state'] !== 'applied' && $wr['state'] !== 'verified') {
                    $allVerified = false;
                    continue;
                }
                if ($wr['state'] === 'verified') {
                    continue;
                }

                // State is 'applied' -> check for critical errors or missed heartbeats
                $appliedAt = (string)($wr['applied_at'] ?? '');
                if ($appliedAt !== '') {
                    // Check for new critical errors after applied_at
                    $errChk = $this->pdo->prepare("
                        SELECT COUNT(*) FROM central_error_logs
                        WHERE deployment_id = ? AND error_level IN ('CRITICAL', 'FATAL')
                          AND last_seen_at >= ?
                    ");
                    $errChk->execute([$depId, $appliedAt]);
                    if ((int)$errChk->fetchColumn() > 0) {
                        $this->pdo->prepare("UPDATE central_hotfix_rollout SET state = 'failed', note = 'New critical error after apply' WHERE id = ?")
                            ->execute([(int)$wr['id']]);
                        $this->rollback($hfId, null, "Auto-stopped: deployment #{$depId} sent new critical error after applying hotfix #{$hfId}", true);
                        $results[$hfId] = 'auto_stopped';
                        $stopped = true;
                        break;
                    }

                    // Check missed heartbeats (> 10 minutes after applying without a recent heartbeat)
                    $depStmt = $this->pdo->prepare("SELECT last_heartbeat_at FROM central_deployments WHERE id = ?");
                    $depStmt->execute([$depId]);
                    $lastHb = (string)($depStmt->fetchColumn() ?: '');
                    $appliedTs = strtotime($appliedAt);
                    $lastHbTs = $lastHb !== '' ? strtotime($lastHb) : 0;

                    if ($appliedTs > 0 && (time() - max($appliedTs, $lastHbTs)) > ($missedHbTimeoutMin * 60)) {
                        $this->pdo->prepare("UPDATE central_hotfix_rollout SET state = 'failed', note = 'Missed heartbeat > 10m' WHERE id = ?")
                            ->execute([(int)$wr['id']]);
                        $this->rollback($hfId, null, "Auto-stopped: deployment #{$depId} missed heartbeats for > {$missedHbTimeoutMin} minutes after applying hotfix #{$hfId}", true);
                        $results[$hfId] = 'auto_stopped';
                        $stopped = true;
                        break;
                    }

                    // Check verification criteria: >= 3 heartbeats after applied_at OR >= 15 minutes clean
                    $hbChk = $this->pdo->prepare("
                        SELECT COUNT(*) FROM central_heartbeats
                        WHERE deployment_id = ? AND recorded_at >= ?
                    ");
                    $hbChk->execute([$depId, $appliedAt]);
                    $hbCount = (int)$hbChk->fetchColumn();
                    $elapsedMin = $appliedTs > 0 ? (time() - $appliedTs) / 60.0 : 0.0;

                    if ($hbCount >= $verifyMinHeartbeats || $elapsedMin >= $verifyMinMinutes) {
                        $this->pdo->prepare("UPDATE central_hotfix_rollout SET state = 'verified', verified_at = " . $this->nowExpr() . " WHERE id = ?")
                            ->execute([(int)$wr['id']]);
                    } else {
                        $allVerified = false;
                    }
                } else {
                    $allVerified = false;
                }
            }

            if ($stopped) {
                continue;
            }

            if ($allVerified) {
                $adv = $this->advanceWave($hfId);
                $results[$hfId] = $adv['status'];
            } else {
                $results[$hfId] = 'verifying';
            }
        }

        return $results;
    }

    public function getHotfix(int $hotfixId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT h.*, e.error_message, e.error_level, e.file_path, e.line_number, e.occurrences,
                   d.client_name, d.deployment_domain, p.product_name, p.product_slug
            FROM central_hotfixes h
            JOIN central_error_logs e ON h.error_id = e.id
            JOIN central_deployments d ON h.deployment_id = d.id
            JOIN central_products p ON h.product_id = p.id
            WHERE h.id = ?
            LIMIT 1
        ");
        $stmt->execute([$hotfixId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        unset($row['package_path']); // Never expose server filesystem path
        return $row;
    }

    public function getRolloutRows(int $hotfixId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT r.*, d.client_name, d.deployment_domain, d.current_version
            FROM central_hotfix_rollout r
            JOIN central_deployments d ON r.deployment_id = d.id
            WHERE r.hotfix_id = ?
            ORDER BY CASE r.wave WHEN 'canary' THEN 1 WHEN 'wave1' THEN 2 ELSE 3 END, r.id ASC
        ");
        $stmt->execute([$hotfixId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAuditRows(int $hotfixId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT a.*, u.name AS user_name
            FROM central_hotfix_audit a
            LEFT JOIN central_users u ON a.user_id = u.id
            WHERE a.hotfix_id = ?
            ORDER BY a.id ASC
        ");
        $stmt->execute([$hotfixId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function determineActiveWave(array $rolloutRows): ?string
    {
        foreach (['canary', 'wave1', 'wave2'] as $wave) {
            $inWave = array_filter($rolloutRows, static fn($r) => $r['wave'] === $wave);
            if (empty($inWave)) {
                continue;
            }
            foreach ($inWave as $r) {
                if ($r['state'] !== 'verified') {
                    return $wave;
                }
            }
        }
        return null;
    }

    public function recordAudit(int $hotfixId, ?int $userId, string $action, string $note = '', string $ip = ''): void
    {
        // Append-only: strictly INSERT only
        $stmt = $this->pdo->prepare("
            INSERT INTO central_hotfix_audit (hotfix_id, user_id, action, note, ip, created_at)
            VALUES (?, ?, ?, ?, ?, " . $this->nowExpr() . ")
        ");
        $stmt->execute([$hotfixId, $userId, $action, $note, $ip !== '' ? $ip : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')]);
    }

    public function detectNonPatchableIssue(string $message, string $trace = ''): ?string
    {
        $combined = strtolower($message . ' ' . $trace);
        $patterns = [
            'smtp'                   => 'Config issue: SMTP credentials or mail server configuration.',
            'authentication failed'  => 'Config issue: external service authentication failed.',
            'no space left on device' => 'Infrastructure issue: disk full on target host.',
            'disk full'              => 'Infrastructure issue: disk full on target host.',
            'missing env'            => 'Config issue: missing environment variable.',
            'connection refused'     => 'Infrastructure issue: network or database connection refused.',
            'could not resolve host' => 'Infrastructure issue: DNS resolution failure.',
        ];
        foreach ($patterns as $needle => $reason) {
            if (str_contains($combined, $needle)) {
                return $reason;
            }
        }
        return null;
    }

    private function isDiffAlreadyApplied(string $targetPath, string $unifiedDiff): bool
    {
        if (!is_file($targetPath)) {
            return false;
        }
        $src = (string)file_get_contents($targetPath);
        $addedLines = [];
        foreach (preg_split('/\r\n|\r|\n/', $unifiedDiff) ?: [] as $line) {
            if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
                $trimmed = trim(substr($line, 1));
                if ($trimmed !== '') {
                    $addedLines[] = $trimmed;
                }
            }
        }
        if (empty($addedLines)) {
            return false;
        }
        foreach ($addedLines as $needle) {
            if (!str_contains($src, $needle)) {
                return false;
            }
        }
        return true;
    }

    private function buildPrompt(string $msg, string $trace, string $file, int $line, string $codeWindow, string $slug, string $version): string
    {
        return "You are a senior PHP engineer drafting a minimal hotfix for {$slug} v{$version}.\n"
            . "Error: {$msg}\n"
            . "Location: {$file}:{$line}\n"
            . "Stack trace:\n{$trace}\n\n"
            . "Source window:\n{$codeWindow}\n\n"
            . "Return STRICT JSON only: {\"diagnosis\": \"...\", \"confidence\": 0-100, \"files\": [{\"path\": \"relative/path.php\", \"unified_diff\": \"@@ -line,count +line,count @@\\n...\"}]}\n"
            . "Rules: Use exact @@ -oldStart,oldCount +newStart,newCount @@ unified diff hunks with ' ', '-', '+' line prefixes matching the numbered source window. If the source window already fixes the issue, return \"files\": [] and explain in \"diagnosis\". Max 3 files, max 80 changed lines. Never touch .env, config/, vendor/, migrations/, or update code.";
    }

    private function prepareReleaseSource(int $productId, string $slug, string $baseVersion, string $tempDir): bool
    {
        // Prefer the full codebase directory (has complete source tree) over patch zip packages
        $codebaseDir = dirname(__DIR__, 2) . '/storage/codebases/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        if (is_dir($codebaseDir)) {
            $this->copyDir($codebaseDir, $tempDir);
            return true;
        }

        // Fallback: try to extract from release package zip (may be partial/patch-only)
        $updatesDir = dirname(__DIR__, 2) . '/public/downloads/updates';
        $stmt = $this->pdo->prepare("
            SELECT package_filename FROM central_releases
            WHERE product_id = ? AND is_active = 1
            ORDER BY CASE WHEN version = ? THEN 0 ELSE 1 END, id DESC
            LIMIT 1
        ");
        $stmt->execute([$productId, $baseVersion]);
        $pkg = (string)($stmt->fetchColumn() ?: '');

        if ($pkg !== '' && is_file($updatesDir . '/' . $pkg) && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($updatesDir . '/' . $pkg) === true) {
                $zip->extractTo($tempDir);
                $zip->close();
                return true;
            }
        }

        return false;
    }

    private function runSafetyChecks(string $tempDir, array $changedFiles, int $added, int $removed, array $combinedDiff): array
    {
        $checks = [];
        $phpBin = $this->resolveCliPhpBinary();
        $canExec = $this->isExecAvailable();

        // 1. php -l on every changed PHP file
        $t0 = microtime(true);
        $lintStatus = 'pass';
        $lintDetail = count($changedFiles) . ' file(s)';
        if (!$canExec || $phpBin === null) {
            $lintStatus = 'warn';
            $lintDetail = 'CLI php -l unavailable in this hosting environment';
        } else {
            foreach ($changedFiles as $rel) {
                if (!str_ends_with(strtolower($rel), '.php')) {
                    continue;
                }
                $full = $tempDir . '/' . $rel;
                $cmd = escapeshellarg($phpBin) . ' -l ' . escapeshellarg($full) . ' 2>&1';
                $out = [];
                $code = 0;
                @exec($cmd, $out, $code);
                if ($code !== 0) {
                    $lintStatus = 'fail';
                    $lintDetail = $rel . ': ' . implode(' ', $out);
                    break;
                }
            }
        }
        $checks[] = [
            'name'     => 'Syntax check passes',
            'status'   => $lintStatus,
            'detail'   => ($lintStatus === 'warn' ? '' : 'php -l on ') . $lintDetail,
            'duration' => round(microtime(true) - $t0, 2) . ' s',
        ];

        // 2. Scope check
        $checks[] = [
            'name'     => 'Scope is small',
            'status'   => (count($changedFiles) <= DiffValidator::MAX_FILES && ($added + $removed) <= DiffValidator::MAX_CHANGED_LINES) ? 'pass' : 'fail',
            'detail'   => count($changedFiles) . ' file(s), +' . $added . ' -' . $removed . ' lines',
            'duration' => '',
        ];

        // 3. Product test command if present (60s timeout)
        $t1 = microtime(true);
        $testRunner = null;
        foreach (['tests/run_tests.php', 'phpunit.xml'] as $cand) {
            if (is_file($tempDir . '/' . $cand)) {
                $testRunner = $cand;
                break;
            }
        }
        if ($testRunner === 'tests/run_tests.php') {
            $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($tempDir . '/tests/run_tests.php') . ' 2>&1';
            $out = [];
            $code = 0;
            @exec($cmd, $out, $code);
            $checks[] = [
                'name'     => $code === 0 ? 'Existing tests pass' : 'Existing tests failed',
                'status'   => $code === 0 ? 'pass' : 'fail',
                'detail'   => $code === 0 ? 'Product test suite passed' : substr(implode(' ', $out), 0, 160),
                'duration' => round(microtime(true) - $t1, 2) . ' s',
            ];
        }

        // 4. Test coverage reference check
        $fnMatch = '';
        if (preg_match('/function\s+([a-zA-Z0-9_]+)\s*\(/', implode("\n", $combinedDiff), $m)) {
            $fnMatch = $m[1];
        }
        $hasRef = false;
        if ($fnMatch !== '' && is_dir($tempDir . '/tests')) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tempDir . '/tests', \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $fileInfo) {
                if ($fileInfo->isFile() && str_contains((string)file_get_contents($fileInfo->getPathname()), $fnMatch)) {
                    $hasRef = true;
                    break;
                }
            }
        }
        $checks[] = [
            'name'     => $hasRef ? 'Tests reference changed function' : 'No test covers the changed path',
            'status'   => $hasRef ? 'pass' : 'warn',
            'detail'   => $hasRef ? "Referenced in tests ({$fnMatch})" : 'Accept the risk with a note before rollout',
            'duration' => '',
        ];

        return $checks;
    }

    private function buildSignedPackage(int $hotfixId, string $slug, string $baseVersion, string $tempDir, array $changedFiles): array
    {
        if (!is_dir($this->packagesDir)) {
            @mkdir($this->packagesDir, 0750, true);
        }

        $pkgPath = rtrim($this->packagesDir, '/\\') . '/hotfix_' . $hotfixId . '.zip';
        $manifestFiles = [];

        $zip = new ZipArchive();
        if ($zip->open($pkgPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create hotfix package at {$pkgPath}");
        }

        foreach ($changedFiles as $rel) {
            $src = $tempDir . '/' . $rel;
            $zip->addFile($src, $rel);
            $manifestFiles[$rel] = (string)hash_file('sha256', $src);
        }

        $manifest = [
            'hotfix_id'    => $hotfixId,
            'product_slug' => $slug,
            'base_version' => $baseVersion,
            'files'        => $manifestFiles,
            'created_at'   => gmdate('c'),
        ];
        $zip->addFromString('hotfix_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->close();

        $sha256 = (string)hash_file('sha256', $pkgPath);
        $signature = '';
        $signedOk = false;
        try {
            $signer = $this->signer ?? new UpdateSigner();
            $signature = $signer->signChecksum($sha256);
            $signedOk = $signer->verifyChecksum($sha256, $signature);
        } catch (\Throwable $e) {
            $signedOk = false;
        }

        $check = [
            'name'     => $signedOk ? 'Package is signed' : 'Package signing failed',
            'status'   => $signedOk ? 'pass' : 'fail',
            'detail'   => $signedOk ? ('SHA-256 ' . substr($sha256, 0, 12) . '…, signature verified') : 'Missing or invalid release_private.pem',
            'duration' => '',
        ];

        return [$pkgPath, $sha256, $signature, $check];
    }

    /**
     * Dispatch hotfix drafting in background CLI if available, or synchronously in-process
     * when running under cPanel/lsphp/php-fpm or disabled exec().
     */
    public function dispatchDraftWorker(int $errorId, int $hotfixId, ?int $userId = null): string
    {
        $worker = dirname(__DIR__, 2) . '/bin/hotfix-draft.php';
        $phpBin = $this->resolveCliPhpBinary();

        if ($phpBin !== null && $this->isExecAvailable() && is_file($worker)) {
            if (strncasecmp(PHP_OS, 'WIN', 3) === 0) {
                $disabled = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
                if (function_exists('popen') && !in_array('popen', $disabled, true)) {
                    @pclose(@popen("start /B \"\" \"{$phpBin}\" \"{$worker}\" --error-id={$errorId} --hotfix-id={$hotfixId} --user-id=" . (int)$userId . " > NUL 2>&1", 'r'));
                    return 'background';
                }
            } else {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($worker) . " --error-id={$errorId} --hotfix-id={$hotfixId} --user-id=" . (int)$userId . ' > /dev/null 2>&1 &');
                return 'background';
            }
        }

        // Synchronous fallback for shared/cPanel hosting where CLI spawn is unavailable
        @set_time_limit(120);
        try {
            $this->draftFromError($errorId, $userId ?: null, $hotfixId);
        } catch (\Throwable $e) {
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'failed', diagnosis = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute(['Drafting failed: ' . $e->getMessage(), $hotfixId]);
        }
        return 'sync';
    }

    /**
     * Recover a hotfix stuck in 'drafting' (e.g., background worker failed on cPanel)
     * if it has been idle for >= $staleSeconds.
     */
    public function recoverStaleDraft(int $hotfixId, int $staleSeconds = 45): ?array
    {
        $hf = $this->getHotfix($hotfixId);
        if (!$hf || ($hf['status'] ?? '') !== 'drafting') {
            return $hf;
        }

        $updatedAt = (string)($hf['updated_at'] ?? '');
        $ts = $updatedAt !== '' ? @strtotime($updatedAt . ' UTC') : false;
        if ($ts !== false && (time() - $ts) < $staleSeconds) {
            return $hf;
        }

        // Claim recovery by bumping updated_at so concurrent polls don't duplicate work
        $this->pdo->prepare("UPDATE central_hotfixes SET updated_at = " . $this->nowExpr() . " WHERE id = ? AND status = 'drafting'")
            ->execute([$hotfixId]);

        @set_time_limit(120);
        try {
            $uid = !empty($hf['triggered_by_user_id']) ? (int)$hf['triggered_by_user_id'] : null;
            $this->draftFromError((int)$hf['error_id'], $uid, $hotfixId);
        } catch (\Throwable $e) {
            $this->pdo->prepare("UPDATE central_hotfixes SET status = 'failed', diagnosis = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute(['Drafting failed: ' . $e->getMessage(), $hotfixId]);
        }

        return $this->getHotfix($hotfixId);
    }

    private function isExecAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
        return !in_array('exec', $disabled, true);
    }

    private function resolveCliPhpBinary(): ?string
    {
        $bin = defined('PHP_BINARY') ? (string)PHP_BINARY : '';
        if (strncasecmp(PHP_OS, 'WIN', 3) === 0) {
            if ($bin !== '' && !str_contains(strtolower(basename($bin)), 'php-cgi')) {
                return $bin;
            }
            return 'php';
        }

        if ($bin !== '' && preg_match('/^php(?:\d+(?:\.\d+)?)?$/i', basename($bin)) && is_executable($bin)) {
            return $bin;
        }
        foreach ([
            '/usr/local/bin/php',
            '/usr/bin/php',
            '/opt/cpanel/ea-php83/root/usr/bin/php',
            '/opt/cpanel/ea-php82/root/usr/bin/php',
            '/opt/cpanel/ea-php81/root/usr/bin/php',
            '/opt/cpanel/ea-php80/root/usr/bin/php',
        ] as $candidate) {
            if (@is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Force-reset a stuck or stalled hotfix stage (admin-only).
     */
    public function forceResetStage(int $hotfixId, int $userId, string $userRole, string $targetStatus = '', string $note = '', string $ip = ''): array
    {
        if (strtolower($userRole) !== 'admin') {
            throw new RuntimeException('Only administrators can reset hotfix stages.', 403);
        }
        $hf = $this->getHotfix($hotfixId);
        if (!$hf) {
            throw new RuntimeException('Hotfix not found.', 404);
        }

        if ($targetStatus === '') {
            $targetStatus = trim((string)($hf['patch_diff'] ?? '')) !== '' ? 'needs_review' : 'failed';
        }
        if (!in_array($targetStatus, ['needs_review', 'failed', 'rejected'], true)) {
            $targetStatus = 'failed';
        }
        if ($targetStatus === 'needs_review' && trim((string)($hf['patch_diff'] ?? '')) === '') {
            $targetStatus = 'failed';
        }

        $reason = trim($note) !== '' ? trim($note) : "Stage force-reset from {$hf['status']} to {$targetStatus}";
        $this->pdo->prepare("UPDATE central_hotfixes SET status = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
            ->execute([$targetStatus, $hotfixId]);
        $this->appendActivity($hotfixId, $targetStatus, $reason, 'warn');
        $this->recordAudit($hotfixId, $userId, 'rolled_back', $reason, $ip);

        return [
            'hotfix_id' => $hotfixId,
            'previous'  => $hf['status'],
            'status'    => $targetStatus,
        ];
    }

    public function appendActivity(int $hotfixId, string $step, string $message, string $level = 'info'): void
    {
        try {
            $st = $this->pdo->prepare("SELECT activity_log_json FROM central_hotfixes WHERE id = ? LIMIT 1");
            $st->execute([$hotfixId]);
            $raw = $st->fetchColumn();
            $log = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($log)) {
                $log = [];
            }
            $log[] = [
                'ts'      => gmdate('Y-m-d H:i:s'),
                'step'    => $step,
                'level'   => $level,
                'message' => mb_substr(trim($message), 0, 500),
            ];
            if (count($log) > 40) {
                $log = array_slice($log, -40);
            }
            $this->pdo->prepare("UPDATE central_hotfixes SET current_step = ?, activity_log_json = ?, updated_at = " . $this->nowExpr() . " WHERE id = ?")
                ->execute([$step, json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $hotfixId]);
        } catch (\Throwable) {
            // Columns may not exist in older minimal test schemas
        }
    }

    /**
     * Dispatch an open/in_progress Support Ticket into the AI Hotfix pipeline.
     * Creates or reuses a linked central_error_logs record and links ticket_id.
     */
    public function dispatchFromTicket(int $ticketId, ?int $userId = null): array
    {
        $st = $this->pdo->prepare("
            SELECT t.*, d.id AS dep_id, d.product_id, d.current_version, d.client_name
            FROM central_support_tickets t
            JOIN central_deployments d ON t.deployment_id = d.id
            WHERE t.id = ?
            LIMIT 1
        ");
        $st->execute([$ticketId]);
        $ticket = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) {
            throw new RuntimeException("Support ticket #{$ticketId} not found.", 404);
        }

        try {
            $existing = $this->pdo->prepare("
                SELECT id, status FROM central_hotfixes
                WHERE ticket_id = ? AND status IN ('drafting','needs_review','approved','rolling_out','verifying')
                ORDER BY id DESC LIMIT 1
            ");
            $existing->execute([$ticketId]);
            $ex = $existing->fetch(PDO::FETCH_ASSOC);
            if ($ex) {
                return ['hotfix_id' => (int)$ex['id'], 'status' => $ex['status'], 'reused' => true];
            }
        } catch (\Throwable) {}

        $now = $this->nowExpr();
        $depId = (int)$ticket['dep_id'];
        $prodId = (int)$ticket['product_id'];
        $baseVer = ltrim(trim((string)($ticket['current_version'] ?? '1.0.0')), 'vV') ?: '1.0.0';
        $tRef = (string)($ticket['ticket_reference'] ?: ('TKT-' . $ticketId));
        $errMsg = "[Support Ticket {$tRef}] " . trim((string)$ticket['subject']);
        $trace = trim((string)$ticket['message']) . (!empty($ticket['system_snapshot']) ? "\n\nSnapshot:\n" . $ticket['system_snapshot'] : '');
        $errHash = substr(hash('sha256', "support_ticket:{$ticketId}"), 0, 32);

        $chkErr = $this->pdo->prepare("SELECT id FROM central_error_logs WHERE deployment_id = ? AND error_hash = ? LIMIT 1");
        $chkErr->execute([$depId, $errHash]);
        $errorId = (int)($chkErr->fetchColumn() ?: 0);

        if ($errorId <= 0) {
            $insErr = $this->pdo->prepare("
                INSERT INTO central_error_logs
                (deployment_id, error_hash, error_level, error_message, stack_trace, occurrences, first_seen_at, last_seen_at, occurred_at, status, created_at)
                VALUES (?, ?, 'ERROR', ?, ?, 1, {$now}, {$now}, {$now}, 'open', {$now})
            ");
            $insErr->execute([$depId, $errHash, mb_substr($errMsg, 0, 500), $trace]);
            $errorId = (int)$this->pdo->lastInsertId();
        }

        try {
            $insHf = $this->pdo->prepare("
                INSERT INTO central_hotfixes (error_id, ticket_id, deployment_id, product_id, status, base_version, triggered_by_user_id, created_at, updated_at)
                VALUES (?, ?, ?, ?, 'drafting', ?, ?, {$now}, {$now})
            ");
            $insHf->execute([$errorId, $ticketId, $depId, $prodId, $baseVer, $userId ?: null]);
        } catch (\Throwable) {
            $insHf = $this->pdo->prepare("
                INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, triggered_by_user_id, created_at, updated_at)
                VALUES (?, ?, ?, 'drafting', ?, ?, {$now}, {$now})
            ");
            $insHf->execute([$errorId, $depId, $prodId, $baseVer, $userId ?: null]);
        }
        $hfId = (int)$this->pdo->lastInsertId();

        $this->pdo->prepare("UPDATE central_support_tickets SET status = 'in_progress', updated_at = {$now} WHERE id = ? AND status = 'open'")
            ->execute([$ticketId]);
        $this->appendActivity($hfId, 'init', "Dispatched from Support Ticket {$tRef}: {$ticket['subject']}");

        $mode = $this->dispatchDraftWorker($errorId, $hfId, $userId);
        $updated = $this->getHotfix($hfId);

        return [
            'hotfix_id' => $hfId,
            'error_id'  => $errorId,
            'ticket_id' => $ticketId,
            'status'    => $updated['status'] ?? ($mode === 'sync' ? 'needs_review' : 'drafting'),
            'reused'    => false,
        ];
    }

    public function syncTicketStatus(int $hotfixId, string $hotfixStatus): void
    {
        try {
            $st = $this->pdo->prepare("SELECT ticket_id FROM central_hotfixes WHERE id = ? LIMIT 1");
            $st->execute([$hotfixId]);
            $ticketId = (int)($st->fetchColumn() ?: 0);
            if ($ticketId <= 0) {
                return;
            }
            $now = $this->nowExpr();
            $nextTicketStatus = match ($hotfixStatus) {
                'shipped'                  => 'resolved',
                'rolling_out', 'verifying' => 'in_progress',
                'rejected', 'rolled_back'  => 'open',
                default                    => null,
            };
            if ($nextTicketStatus !== null) {
                $this->pdo->prepare("UPDATE central_support_tickets SET status = ?, updated_at = {$now} WHERE id = ?")
                    ->execute([$nextTicketStatus, $ticketId]);
            }
        } catch (\Throwable) {}
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }

    private function createTempDir(string $prefix): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . bin2hex(random_bytes(4));
        mkdir($dir, 0755, true);
        return $dir;
    }

    private function copyDir(string $src, string $dst): void
    {
        if (!is_dir($dst)) {
            @mkdir($dst, 0755, true);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    @mkdir($target, 0755, true);
                }
            } else {
                @copy($item->getPathname(), $target);
            }
        }
    }

    private function removeTempDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
