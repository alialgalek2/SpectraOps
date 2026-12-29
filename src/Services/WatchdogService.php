<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;

require_once __DIR__ . '/FridayNotificationService.php';
require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';

/**
 * Idempotent Stuck-Job Watchdog for AI Hotfix runs and AI Workforce tasks.
 * Detects stalled active jobs past threshold, increments attempts, retries up to maxAttempts,
 * and escalates critical notifications when maxAttempts is exhausted.
 */
class WatchdogService
{
    private PDO $pdo;
    private FridayNotificationService $notifier;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->notifier = new FridayNotificationService($pdo);
    }

    public function run(string $actor = 'watchdog', int $staleSeconds = 180, int $maxAttempts = 3): array
    {
        $staleSeconds = max(30, $staleSeconds);
        $maxAttempts = max(1, $maxAttempts);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $staleSeconds);
        $now = $this->nowExpr();

        $recoveredHotfixes = [];
        $failedHotfixes = [];
        $recoveredTasks = [];
        $failedTasks = [];

        // 1. Stuck AI Hotfix jobs (drafting)
        try {
            $st = $this->pdo->prepare("
                SELECT id, error_id, status, COALESCE(heartbeat_at, updated_at) AS last_beat, attempts
                FROM central_hotfixes
                WHERE status = 'drafting' AND COALESCE(heartbeat_at, updated_at) <= ?
                ORDER BY id ASC LIMIT 10
            ");
            $st->execute([$cutoff]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $hfId = (int)$row['id'];
                $attempts = (int)($row['attempts'] ?? 0) + 1;
                if ($attempts > $maxAttempts) {
                    $reason = "Watchdog exhausted max attempts ({$maxAttempts}) while stalled in drafting.";
                    $this->pdo->prepare("UPDATE central_hotfixes SET status = 'failed', diagnosis = ?, attempts = ?, updated_at = {$now} WHERE id = ?")
                        ->execute([$reason, $attempts, $hfId]);
                    $failedHotfixes[] = $hfId;
                    $this->audit('watchdog_fail_hotfix', ['hotfix_id' => $hfId, 'actor' => $actor, 'attempts' => $attempts], $reason);
                    $this->notifier->emit(
                        "hotfix_max_retries:{$hfId}",
                        'critical',
                        "AI Hotfix #{$hfId} Exhausted Retries",
                        $reason,
                        'hotfix',
                        "?page=hotfix&id={$hfId}",
                        'hotfix',
                        $hfId
                    );
                } else {
                    $this->pdo->prepare("UPDATE central_hotfixes SET attempts = ?, heartbeat_at = {$now}, updated_at = {$now} WHERE id = ?")
                        ->execute([$attempts, $hfId]);
                    $recoveredHotfixes[] = $hfId;
                    $this->audit('watchdog_retry_hotfix', ['hotfix_id' => $hfId, 'actor' => $actor, 'attempt' => $attempts], "Released stale lock for retry #{$attempts}");
                }
            }
        } catch (\Throwable) {}

        // 2. Stuck AI Workforce tasks (processing)
        try {
            $st = $this->pdo->prepare("
                SELECT id, agent_id, status, COALESCE(heartbeat_at, started_at, created_at) AS last_beat, attempts
                FROM ai_tasks
                WHERE status = 'processing' AND COALESCE(heartbeat_at, started_at, created_at) <= ?
                ORDER BY id ASC LIMIT 20
            ");
            $st->execute([$cutoff]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $tid = (int)$row['id'];
                $attempts = (int)($row['attempts'] ?? 0) + 1;
                if ($attempts > $maxAttempts) {
                    $reason = "Watchdog exhausted max attempts ({$maxAttempts}) while task remained in processing.";
                    $this->pdo->prepare("UPDATE ai_tasks SET status = 'failed', error_message = ?, attempts = ?, completed_at = {$now} WHERE id = ?")
                        ->execute([$reason, $attempts, $tid]);
                    $failedTasks[] = $tid;
                    $this->audit('watchdog_fail_task', ['task_id' => $tid, 'actor' => $actor, 'attempts' => $attempts], $reason);
                    $this->notifier->emit(
                        "workforce_task_max_retries:{$tid}",
                        'critical',
                        "AI Workforce Task #{$tid} Exhausted Retries",
                        $reason,
                        'workforce',
                        '?page=ai_agents',
                        'ai_task',
                        $tid
                    );
                } else {
                    $this->pdo->prepare("UPDATE ai_tasks SET status = 'queued', started_at = NULL, heartbeat_at = NULL, attempts = ? WHERE id = ?")
                        ->execute([$attempts, $tid]);
                    $recoveredTasks[] = $tid;
                    $this->audit('watchdog_retry_task', ['task_id' => $tid, 'actor' => $actor, 'attempt' => $attempts], "Re-queued stalled task (attempt {$attempts})");
                }
            }
        } catch (\Throwable) {}

        return [
            'ok'                 => true,
            'actor'              => $actor,
            'cutoff_utc'         => $cutoff,
            'recovered_hotfixes' => $recoveredHotfixes,
            'failed_hotfixes'    => $failedHotfixes,
            'recovered_tasks'    => $recoveredTasks,
            'failed_tasks'       => $failedTasks,
        ];
    }

    private function audit(string $toolName, array $args, string $summary): void
    {
        try {
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_commander_audit_logs (tool_name, user_id, session_id, args_json, result_ok, result_summary, created_at)
                VALUES (?, 0, 0, ?, 1, ?, {$now})
            ")->execute([$toolName, json_encode($args, JSON_UNESCAPED_SLASHES), substr($summary, 0, 250)]);
        } catch (\Throwable) {}
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
