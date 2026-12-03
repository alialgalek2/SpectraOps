<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/QrSvgEncoder.php';
require_once __DIR__ . '/ExecutiveCommanderService.php';
require_once __DIR__ . '/CloudWorkerService.php';
require_once __DIR__ . '/AiWorkforceService.php';
require_once __DIR__ . '/CloudVoiceService.php';
require_once __DIR__ . '/CommanderFileService.php';

/**
 * Mobile Commander Controller:
 * - QR Code & deep-link device provisioning (SHA-256 hashed bearer tokens)
 * - Bearer-authenticated mobile REST API (/api/mobile/*)
 * - Push-alert feed for Android WorkManager polling
 */
class MobileCommanderController
{
    private PDO $pdo;
    /** @var callable|null */
    private $llmTransport;

    public function __construct(PDO $pdo, ?callable $llmTransport = null)
    {
        $this->pdo = $pdo;
        $this->llmTransport = $llmTransport;
    }

    public static function pushAlert(PDO $pdo, string $severity, string $category, string $title, string $body, string $screen = 'commander', ?int $refId = null): void
    {
        try {
            $sev = in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info';
            $now = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
            $pdo->prepare("
                INSERT INTO ai_mobile_alerts (severity, category, title, body, deep_link_screen, reference_id, is_acknowledged, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 0, {$now})
            ")->execute([$sev, substr($category, 0, 60), substr($title, 0, 160), $body, substr($screen, 0, 64), $refId]);
        } catch (\Throwable) {}
    }

    public function createPairing(string $deviceName, string $baseUrl): array
    {
        $name = trim($deviceName) !== '' ? substr(trim($deviceName), 0, 120) : 'Android Commander';
        $rawToken = 'spc_mob_' . bin2hex(random_bytes(28));
        $tokenHash = hash('sha256', $rawToken);
        $prefix = substr($rawToken, 0, 14) . '...';
        $pairingCode = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 900);
        $now = $this->nowExpr();

        $this->pdo->prepare("
            INSERT INTO ai_mobile_devices (device_name, device_platform, device_token_hash, token_prefix, status, pairing_code, pairing_expires_at, created_at)
            VALUES (?, 'android', ?, ?, 'pending_pair', ?, ?, {$now})
        ")->execute([$name, $tokenHash, $prefix, $pairingCode, $expiresAt]);
        $devId = (int)$this->pdo->lastInsertId();

        $hostClean = rtrim(trim($baseUrl), '/');
        $deepLink = 'spectraops://pair?host=' . rawurlencode($hostClean)
            . '&token=' . rawurlencode($rawToken)
            . '&device=' . rawurlencode($name);
        $qrSvg = QrSvgEncoder::renderSvg($deepLink, 220);

        return [
            'device_id'    => $devId,
            'device_name'  => $name,
            'token_prefix' => $prefix,
            'pairing_code' => $pairingCode,
            'expires_at'   => $expiresAt,
            'deep_link'    => $deepLink,
            'qr_svg'       => $qrSvg,
            'qr_data_uri'  => 'data:image/svg+xml;base64,' . base64_encode($qrSvg),
        ];
    }

    public function revokeDevice(int $deviceId): array
    {
        $this->pdo->prepare("UPDATE ai_mobile_devices SET status = 'revoked' WHERE id = ?")->execute([$deviceId]);
        return ['ok' => true, 'device_id' => $deviceId, 'status' => 'revoked'];
    }

    public function listDevices(): array
    {
        return $this->pdo->query("
            SELECT id, device_name, device_platform, token_prefix, app_version, status, pairing_code, pairing_expires_at, last_ip, last_seen_at, last_alert_cursor_id, created_at
            FROM ai_mobile_devices
            ORDER BY id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getApkInfo(): array
    {
        $path = dirname(__DIR__, 2) . '/storage/releases/SpectraOps-Commander.apk';
        if (!is_file($path)) {
            return ['exists' => false, 'version' => 'v1.0.0', 'size_bytes' => 0, 'sha256' => null, 'path' => $path];
        }
        return [
            'exists'     => true,
            'version'    => 'v1.0.0',
            'size_bytes' => (int)filesize($path),
            'sha256'     => hash_file('sha256', $path) ?: null,
            'path'       => $path,
        ];
    }

    public function authenticateBearer(string $authHeader, string $clientIp = ''): array
    {
        if (!preg_match('/^\s*Bearer\s+(.+)$/i', $authHeader, $m)) {
            throw new RuntimeException('Missing Bearer token.', 401);
        }
        $raw = trim($m[1]);
        if ($raw === '') {
            throw new RuntimeException('Empty Bearer token.', 401);
        }
        $hash = hash('sha256', $raw);
        $st = $this->pdo->prepare("SELECT * FROM ai_mobile_devices WHERE device_token_hash = ? LIMIT 1");
        $st->execute([$hash]);
        $dev = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dev || $dev['status'] === 'revoked') {
            throw new RuntimeException('Invalid or revoked mobile device token.', 401);
        }
        if ($dev['status'] === 'pending_pair' && !empty($dev['pairing_expires_at'])) {
            if (strtotime((string)$dev['pairing_expires_at'] . ' UTC') < time()) {
                throw new RuntimeException('Pairing token expired. Generate a new QR code in SpectraOps.', 401);
            }
        }

        $now = $this->nowExpr();
        $nextStatus = $dev['status'] === 'pending_pair' ? 'active' : $dev['status'];
        $this->pdo->prepare("UPDATE ai_mobile_devices SET status = ?, last_seen_at = {$now}, last_ip = ? WHERE id = ?")
            ->execute([$nextStatus, substr($clientIp, 0, 64), (int)$dev['id']]);
        $dev['status'] = $nextStatus;
        return $dev;
    }

    public function handshake(array $device, array $input): array
    {
        $ver = substr(trim((string)($input['app_version'] ?? '1.0.0')), 0, 32);
        $name = trim((string)($input['device_name'] ?? ''));
        if ($ver !== '' || $name !== '') {
            $this->pdo->prepare("UPDATE ai_mobile_devices SET app_version = ?, device_name = COALESCE(NULLIF(?, ''), device_name) WHERE id = ?")
                ->execute([$ver, substr($name, 0, 120), (int)$device['id']]);
        }

        $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
        $routines = $this->pdo->query("SELECT slug, title, trigger_phrases FROM ai_commander_routines WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        return [
            'ok'           => true,
            'device_id'    => (int)$device['id'],
            'device_name'  => $name !== '' ? $name : $device['device_name'],
            'active_brain' => $cmd->getActiveBrain(),
            'routines'     => $routines,
        ];
    }

    public function pulse(): array
    {
        $reg = new CommanderToolRegistry($this->pdo);
        $cw = new CloudWorkerService($this->pdo, $this->llmTransport);
        $alerts = $this->pdo->query("SELECT id, severity, category, title, body, deep_link_screen, reference_id, created_at FROM ai_mobile_alerts WHERE is_acknowledged = 0 ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        return [
            'ok'            => true,
            'pulse'         => $reg->getExecutivePulse()['pulse'] ?? [],
            'worker_status' => $cw->getStatus(),
            'alerts'        => $alerts,
        ];
    }

    public function chat(array $input): array
    {
        $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
        $sid = (int)($input['session_id'] ?? 0) ?: $cmd->getOrCreateActiveSession('web_console');
        $res = $cmd->chat($sid, (string)($input['message'] ?? ''), 1);
        $res['speech_text'] = (string)($res['spoken_reply'] ?? CloudVoiceService::toSpokenText((string)($res['reply'] ?? '')));
        return $res;
    }

    public function transcribeAudio(array $file, ?string $language = null, ?int $sessionId = null): array
    {
        $voice = new CloudVoiceService($this->pdo);
        $tmp = (string)($file['tmp_name'] ?? '');
        $mime = (string)($file['type'] ?? 'audio/webm');
        return $voice->transcribeAudioFile($tmp, $mime, $language, $sessionId, 'android_app');
    }

    public function uploadFile(array $file, string $folder = 'inbox', bool $learn = false, string $instruction = '', int $sessionId = 0): array
    {
        $files = new CommanderFileService($this->pdo);
        $res = $files->uploadAndIndexFile($file, $folder);
        if ($learn) {
            $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
            $sid = $sessionId > 0 ? $sessionId : $cmd->getOrCreateActiveSession('web_console');
            $learnRes = $cmd->ingestDocumentToMemory($sid, $res, $instruction, 1);
            $res['learning'] = $learnRes;
            $res['session_id'] = $learnRes['session_id'] ?? $sid;
            $res['reply'] = $learnRes['reply'] ?? '';
            $res['speech_text'] = $learnRes['spoken_reply'] ?? '';
        }
        return $res;
    }

    public function getCapabilities(): array
    {
        $reg = new CommanderToolRegistry($this->pdo);
        $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
        $tools = array_map(fn($t) => [
            'name'        => $t['function']['name'] ?? '',
            'description' => $t['function']['description'] ?? '',
        ], $reg->getToolDefinitions());

        $routines = [];
        $workflows = [];
        $deployments = [];
        $social = [];
        try {
            $routines = $this->pdo->query("SELECT slug, title, trigger_phrases FROM ai_commander_routines WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $workflows = $this->pdo->query("SELECT id, name, schedule_type, run_time_cat, is_active FROM ai_commander_workflows WHERE is_active = 1 ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            $social = $this->pdo->query("SELECT id, platform, account_name, status FROM ai_social_accounts WHERE status = 'connected' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            $deployments = $this->pdo->query("SELECT id, client_name, domain, current_version, status, last_heartbeat_at FROM central_deployments ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}

        return [
            'ok'              => true,
            'active_brain'    => $cmd->getActiveBrain(),
            'tools'           => $tools,
            'routines'        => $routines,
            'workflows'       => $workflows,
            'deployments'     => $deployments,
            'social_channels' => $social,
        ];
    }

    public function confirm(array $input): array
    {
        $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
        $sid = (int)($input['session_id'] ?? 0) ?: $cmd->getOrCreateActiveSession('web_console');
        $tool = (string)($input['tool_name'] ?? '');
        $args = is_array($input['args'] ?? null) ? $input['args'] : [];
        return $cmd->confirmPendingAction($sid, $tool, $args, 1);
    }

    public function listApprovals(): array
    {
        $rows = $this->pdo->query("
            SELECT ap.id, ag.slug AS agent_slug, ag.name AS agent_name, ap.action_type, ap.risk_level, ap.recipient_info, ap.subject_summary, ap.draft_content, ap.created_at
            FROM ai_approvals ap
            JOIN ai_agents ag ON ap.agent_id = ag.id
            WHERE ap.decision = 'pending'
            ORDER BY ap.id DESC
            LIMIT 30
        ")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'approvals' => $rows];
    }

    public function decideApproval(array $input): array
    {
        $svc = new AiWorkforceService($this->pdo);
        $apId = (int)($input['approval_id'] ?? 0);
        $decision = (string)($input['decision'] ?? '');
        $edited = isset($input['edited_content']) ? (string)$input['edited_content'] : null;
        return $svc->decideApproval($apId, $decision, $edited, 1);
    }

    public function switchBrain(array $input): array
    {
        $reg = new CommanderToolRegistry($this->pdo);
        return $reg->switchCommanderBrain((string)($input['model'] ?? ''));
    }

    public function runRoutine(array $input): array
    {
        $reg = new CommanderToolRegistry($this->pdo);
        return $reg->runNamedRoutine(['slug_or_phrase' => (string)($input['slug'] ?? '')], 0, 1);
    }

    public function pollAlerts(int $sinceId, int $deviceId): array
    {
        $st = $this->pdo->prepare("SELECT id, severity, category, title, body, deep_link_screen, reference_id, created_at FROM ai_mobile_alerts WHERE id > ? ORDER BY id ASC LIMIT 30");
        $st->execute([$sinceId]);
        $alerts = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($alerts)) {
            $maxId = (int)end($alerts)['id'];
            $this->pdo->prepare("UPDATE ai_mobile_devices SET last_alert_cursor_id = ? WHERE id = ?")->execute([$maxId, $deviceId]);
        }
        return ['ok' => true, 'alerts' => $alerts];
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
