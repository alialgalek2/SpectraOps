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

    public function deleteDevice(int $deviceId): array
    {
        $this->pdo->prepare("DELETE FROM ai_mobile_devices WHERE id = ?")->execute([$deviceId]);
        return ['ok' => true, 'device_id' => $deviceId, 'deleted' => true];
    }

    public function purgeRevokedDevices(): array
    {
        $st = $this->pdo->prepare("DELETE FROM ai_mobile_devices WHERE status = 'revoked'");
        $st->execute();
        return ['ok' => true, 'deleted_count' => $st->rowCount()];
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
            return ['exists' => false, 'version' => 'v1.0.2', 'size_bytes' => 0, 'sha256' => null, 'path' => $path];
        }
        return [
            'exists'     => true,
            'version'    => 'v1.0.2',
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

    public function getModuleData(string $name): array
    {
        $name = strtolower(trim($name));
        $q = fn(string $sql): array => $this->safeQuery($sql);
        return match ($name) {
            'briefings' => ['ok' => true, 'items' => $q("SELECT id, briefing_date, what_came_in, what_went_out, needs_your_yes, created_at FROM ai_briefings ORDER BY briefing_date DESC LIMIT 14")],
            'agents'    => ['ok' => true, 'items' => $q("SELECT id, slug, name, model, status, daily_token_limit, requires_approval, last_run_at FROM ai_agents ORDER BY id ASC")],
            'knowledge' => [
                'ok'       => true,
                'memories' => $q("SELECT id, scope, category, entity_key, summary, importance, is_active, is_core FROM ai_persistent_memory ORDER BY is_core DESC, importance DESC, id DESC LIMIT 40"),
                'files'    => (new CommanderFileService($this->pdo))->listFiles(30),
            ],
            'finance'   => [
                'ok'       => true,
                'invoices' => $q("SELECT id, invoice_number, client_name, amount, currency, status, due_date FROM ai_invoices ORDER BY id DESC LIMIT 30"),
                'receipts' => $q("SELECT id, invoice_id, channel, amount, currency, verification_status, created_at FROM ai_payment_receipts ORDER BY id DESC LIMIT 20"),
            ],
            'growth'    => [
                'ok'       => true,
                'calendar' => $q("SELECT id, platform, title, status, scheduled_for FROM ai_content_calendar ORDER BY id DESC LIMIT 25"),
                'leads'    => $q("SELECT id, source_channel, lead_name, intent_score, status, created_at FROM ai_marketing_leads ORDER BY id DESC LIMIT 25"),
            ],
            'delivery'  => [
                'ok'       => true,
                'projects' => $q("SELECT id, project_code, client_name, stage, qa_status, updated_at FROM ai_delivery_projects ORDER BY id DESC LIMIT 25"),
                'sops'     => $q("SELECT id, title, lang, updated_at FROM ai_knowledge_base WHERE category = 'sop' AND is_active = 1 ORDER BY id DESC LIMIT 20"),
            ],
            'connections' => [
                'ok'        => true,
                'readiness' => (new SocialMediaService($this->pdo))->getChannelReadiness(),
                'social'    => (new SocialMediaService($this->pdo))->listAccounts(),
                'bridges'   => $q("SELECT id, provider, display_name, is_enabled, last_checked_at FROM ai_app_connections ORDER BY id ASC"),
            ],
            'licenses'  => ['ok' => true, 'items' => $q("SELECT l.id, l.license_key, l.client_name, l.license_type, l.status, l.expires_at, p.product_name FROM central_licenses l LEFT JOIN central_products p ON l.product_id = p.id ORDER BY l.id DESC LIMIT 40")],
            'orders'    => ['ok' => true, 'items' => $q("SELECT id, order_number, customer_name, customer_email, product_slug, status, amount, currency, created_at FROM central_store_orders ORDER BY id DESC LIMIT 40")],
            'fleet'     => ['ok' => true, 'items' => $q("SELECT d.id, d.client_name, d.deployment_domain, d.current_version, d.status, d.last_heartbeat_at, p.product_name FROM central_deployments d LEFT JOIN central_products p ON d.product_id = p.id ORDER BY d.id DESC LIMIT 50")],
            'metrics'   => [
                'ok'    => true,
                'pulse' => (new CommanderToolRegistry($this->pdo))->getExecutivePulse()['pulse'] ?? [],
                'runs'  => $q("SELECT id, run_source, tasks_completed, tasks_failed, duration_ms, status, created_at FROM ai_cloud_worker_runs ORDER BY id DESC LIMIT 15"),
            ],
            'errors'    => ['ok' => true, 'items' => $q("SELECT e.id, e.error_level, e.error_message, e.file_path, e.line_number, e.status, e.occurrences, e.last_seen_at, d.client_name FROM central_error_logs e LEFT JOIN central_deployments d ON e.deployment_id = d.id ORDER BY e.id DESC LIMIT 50")],
            'tickets'   => ['ok' => true, 'items' => $q("SELECT t.id, t.ticket_reference, t.subject, t.priority, t.status, t.requester_name, t.created_at, d.client_name FROM central_support_tickets t LEFT JOIN central_deployments d ON t.deployment_id = d.id ORDER BY t.id DESC LIMIT 50")],
            'releases'  => ['ok' => true, 'items' => $q("SELECT r.id, r.version, r.changelog, r.package_filename, r.is_active, r.released_at, p.product_name FROM central_releases r LEFT JOIN central_products p ON r.product_id = p.id ORDER BY r.id DESC LIMIT 30")],
            'hotfix'    => ['ok' => true, 'items' => $q("SELECT id, error_id, status, root_cause, new_version, created_at FROM ai_hotfix_drafts ORDER BY id DESC LIMIT 25")],
            'products'  => ['ok' => true, 'items' => $q("SELECT id, product_slug, product_code, product_name, latest_version FROM central_products ORDER BY id ASC")],
            'models'    => [
                'ok'           => true,
                'active_brain' => (new ExecutiveCommanderService($this->pdo, $this->llmTransport))->getActiveBrain(),
                'items'        => (new ExecutiveCommanderService($this->pdo, $this->llmTransport))->listModels(),
            ],
            default => throw new RuntimeException("Unknown module: {$name}", 400),
        };
    }

    public function deleteRecord(string $entity, int $id): array
    {
        if ($id <= 0) {
            throw new RuntimeException('Valid record id is required.', 400);
        }
        $tableMap = [
            'error'          => 'central_error_logs',
            'ticket'         => 'central_support_tickets',
            'deployment'     => 'central_deployments',
            'license'        => 'central_licenses',
            'order'          => 'central_store_orders',
            'release'        => 'central_releases',
            'product'        => 'central_products',
            'memory'         => 'ai_persistent_memory',
            'file'           => 'ai_commander_files',
            'social_account' => 'ai_social_accounts',
            'workflow'       => 'ai_commander_workflows',
            'hotfix'         => 'ai_hotfix_drafts',
        ];
        if (!isset($tableMap[$entity])) {
            throw new RuntimeException("Unsupported entity: {$entity}", 400);
        }
        $st = $this->pdo->prepare("DELETE FROM {$tableMap[$entity]} WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'entity' => $entity, 'deleted_id' => $id, 'deleted_count' => $st->rowCount()];
    }

    public function runModuleAction(string $action, array $input): array
    {
        $now = $this->nowExpr();
        return match ($action) {
            'toggle_agent'      => (new AiWorkforceService($this->pdo))->toggleAgent((int)($input['id'] ?? 0)),
            'trigger_briefing'  => ['ok' => true, 'task_id' => (new AiWorkforceService($this->pdo))->triggerBriefing('mobile')],
            'run_collections'   => (new AiWorkforceService($this->pdo))->runCollectionsSweep(),
            'sync_social'       => (new SocialMediaService($this->pdo))->syncEngagement(),
            'save_social'       => (new SocialMediaService($this->pdo))->connectAccount($input),
            'toggle_connection' => $this->toggleAppConnection((string)($input['provider'] ?? '')),
            'save_memory'       => (new CommanderToolRegistry($this->pdo))->savePersistentMemory($input, 0),
            'save_model'        => (new ExecutiveCommanderService($this->pdo, $this->llmTransport))->saveModel($input),
            'toggle_model'      => (new ExecutiveCommanderService($this->pdo, $this->llmTransport))->toggleModel((int)($input['id'] ?? 0)),
            'resolve_ticket'    => $this->updateTicketQuick((int)($input['id'] ?? 0), (string)($input['status'] ?? 'resolved')),
            'resolve_error'     => $this->resolveErrorQuick((int)($input['id'] ?? 0)),
            'run_hotfix_scan'   => (new CommanderToolRegistry($this->pdo))->executeTool('trigger_ai_hotfix_scan', ['error_id' => (int)($input['error_id'] ?? 0)]),
            default             => throw new RuntimeException("Unknown module action: {$action}", 400),
        };
    }

    private function safeQuery(string $sql): array
    {
        try {
            return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    private function toggleAppConnection(string $provider): array
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_app_connections SET is_enabled = CASE WHEN is_enabled = 1 THEN 0 ELSE 1 END, updated_at = {$now} WHERE provider = ?")->execute([$provider]);
        return ['ok' => true, 'provider' => $provider];
    }

    private function updateTicketQuick(int $id, string $status): array
    {
        $st = in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true) ? $status : 'resolved';
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE central_support_tickets SET status = ?, updated_at = {$now} WHERE id = ?")->execute([$st, $id]);
        return ['ok' => true, 'id' => $id, 'status' => $st];
    }

    private function resolveErrorQuick(int $id): array
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE central_error_logs SET status = 'resolved', resolved = 1, resolved_at = {$now} WHERE id = ?")->execute([$id]);
        return ['ok' => true, 'id' => $id, 'status' => 'resolved'];
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
