<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;

/**
 * Dual Notification Engine (Browser bell/push + Android Commander polling).
 * Deduplicates repeated alerts using fingerprint so incidents do not spam.
 */
class FridayNotificationService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function emit(
        string $fingerprint,
        string $severity,
        string $title,
        string $message,
        string $pillar = 'core',
        ?string $deepLink = null,
        ?string $targetType = null,
        ?int $targetId = null,
        string $channels = 'browser,android'
    ): array {
        $severity = in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info';
        $pillar = in_array($pillar, ['core', 'hotfix', 'workforce', 'router', 'friday'], true) ? $pillar : 'core';
        $fp = substr(trim($fingerprint) !== '' ? trim($fingerprint) : hash('sha256', "{$pillar}:{$title}"), 0, 128);
        $now = $this->nowExpr();

        try {
            // Deduplicate against existing unread/read notification with same fingerprint
            $chk = $this->pdo->prepare("SELECT id FROM friday_notifications WHERE fingerprint = ? AND status IN ('unread','read') ORDER BY id DESC LIMIT 1");
            $chk->execute([$fp]);
            $existingId = (int)($chk->fetchColumn() ?: 0);

            if ($existingId > 0) {
                $this->pdo->prepare("
                    UPDATE friday_notifications
                    SET severity = ?, title = ?, message = ?, deep_link = COALESCE(?, deep_link), status = 'unread', created_at = {$now}
                    WHERE id = ?
                ")->execute([$severity, mb_substr($title, 0, 200), $message, $deepLink, $existingId]);
                return ['ok' => true, 'id' => $existingId, 'deduped' => true];
            }

            $ins = $this->pdo->prepare("
                INSERT INTO friday_notifications
                (fingerprint, severity, title, message, pillar, deep_link, target_type, target_id, status, channels, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'unread', ?, {$now})
            ");
            $ins->execute([
                $fp,
                $severity,
                mb_substr($title, 0, 200),
                $message,
                $pillar,
                $deepLink,
                $targetType,
                $targetId,
                $channels,
            ]);
            return ['ok' => true, 'id' => (int)$this->pdo->lastInsertId(), 'deduped' => false];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function listNotifications(string $status = 'unread', int $limit = 30, int $afterId = 0): array
    {
        $limit = max(1, min(100, $limit));
        $where = [];
        $params = [];

        if ($status === 'active') {
            $where[] = "status IN ('unread','read')";
        } elseif (in_array($status, ['unread', 'read', 'acknowledged', 'dismissed'], true)) {
            $where[] = "status = ?";
            $params[] = $status;
        }
        if ($afterId > 0) {
            $where[] = "id > ?";
            $params[] = $afterId;
        }

        $sql = "SELECT * FROM friday_notifications"
            . (!empty($where) ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY id DESC LIMIT {$limit}";

        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $unreadCount = 0;
        try {
            $unreadCount = (int)$this->pdo->query("SELECT COUNT(*) FROM friday_notifications WHERE status = 'unread'")->fetchColumn();
        } catch (\Throwable) {}

        return ['ok' => true, 'unread_count' => $unreadCount, 'notifications' => $rows];
    }

    public function updateStatus(int $id, string $status): array
    {
        if ($id <= 0 || !in_array($status, ['unread', 'read', 'acknowledged', 'dismissed'], true)) {
            return ['ok' => false, 'error' => 'Valid notification id and status are required.'];
        }
        $now = $this->nowExpr();
        $ackSql = ($status === 'acknowledged') ? ", acknowledged_at = {$now}" : '';
        $st = $this->pdo->prepare("UPDATE friday_notifications SET status = ?{$ackSql} WHERE id = ?");
        $st->execute([$status, $id]);
        return ['ok' => $st->rowCount() > 0, 'id' => $id, 'status' => $status];
    }

    public function createTestNotification(string $severity = 'info'): array
    {
        return $this->emit(
            'test_notification_' . time(),
            in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info',
            'SpectraOps Test Notification',
            'Dual notification engine check for Browser Push and Android Commander polling.',
            'friday',
            '?page=overview#commander-hud',
            'test',
            0
        );
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
