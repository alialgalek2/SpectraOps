<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/OperatorAuth.php';
require_once dirname(__DIR__, 3) . '/src/Services/AiWorkforceService.php';
require_once dirname(__DIR__, 3) . '/src/Services/ExecutiveCommanderService.php';
require_once dirname(__DIR__, 3) . '/src/Services/CloudWorkerService.php';
require_once dirname(__DIR__, 3) . '/src/Services/MobileCommanderController.php';
require_once dirname(__DIR__, 3) . '/src/Services/SocialMediaService.php';
require_once dirname(__DIR__, 3) . '/src/Services/CloudVoiceService.php';
require_once dirname(__DIR__, 3) . '/src/Services/CommanderFileService.php';

use FleetHub\Database;
use FleetHub\OperatorAuth;
use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\ExecutiveCommanderService;
use FleetHub\Services\CloudWorkerService;
use FleetHub\Services\MobileCommanderController;
use FleetHub\Services\SocialMediaService;
use FleetHub\Services\CloudVoiceService;
use FleetHub\Services\CommanderFileService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === 'router.php' || str_starts_with($route, 'router.php/')) {
    $route = trim(substr($route, strlen('router.php')), '/');
}
if ($route === '' && !empty($_SERVER['QUERY_STRING'])) {
    // Handle duplicate ?route=router.php&route=actual/route from legacy mod_rewrite rules
    if (preg_match_all('/(?:^|&)route=([^&]+)/', (string)$_SERVER['QUERY_STRING'], $rm) && !empty($rm[1])) {
        foreach (array_reverse($rm[1]) as $candRoute) {
            $dec = trim(rawurldecode((string)$candRoute), '/');
            if ($dec !== '' && $dec !== 'router.php') {
                $route = $dec;
                break;
            }
        }
    }
}
if ($route === '' && !empty($_SERVER['REQUEST_URI'])) {
    $reqPath = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('#/api/ai/(?!router\.php$)(.+)$#', $reqPath, $pm)) {
        $route = trim($pm[1], '/');
    }
}
$raw = file_get_contents('php://input');
$json = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
$input = is_array($json) ? array_merge($_POST, $json) : $_POST;

try {
    $pdo = Database::getConnection();
    $service = new AiWorkforceService($pdo);

    // Helper: Worker Key Auth
    $requireWorkerAuth = static function (): void {
        $expected = trim((string)(getenv('SPECTRA_WORKER_KEY') ?: ''));
        $provided = trim((string)($_SERVER['HTTP_X_SPECTRA_WORKER_KEY'] ?? ($_GET['key'] ?? '')));
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Invalid or missing X-Spectra-Worker-Key.']);
            exit;
        }
    };

    $runImmediateTick = static function () use ($pdo): array {
        try {
            return (new CloudWorkerService($pdo))->triggerImmediateTick();
        } catch (\Throwable) {
            return ['ok' => false, 'skipped' => true];
        }
    };

    // 1. Worker & Ingestion Endpoints
    if ($route === 'webhooks/lead' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->enqueueLead($input);
        $res['cloud_tick'] = $runImmediateTick();
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/next-task' && $method === 'GET') {
        $requireWorkerAuth();
        $claimed = $service->claimNextTask();
        echo json_encode(['status' => 'success', 'data' => $claimed], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (preg_match('#^worker/tasks/(\d+)/complete$#', $route, $m) && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->completeTask((int)$m[1], $input);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (preg_match('#^worker/tasks/(\d+)/fail$#', $route, $m) && $method === 'POST') {
        $requireWorkerAuth();
        $errMsg = trim((string)($input['error_message'] ?? 'Unknown worker error'));
        $service->failTask((int)$m[1], $errMsg);
        echo json_encode(['status' => 'success', 'message' => 'Task marked failed.']);
        exit;
    }

    if ($route === 'worker/heartbeat' && $method === 'POST') {
        $requireWorkerAuth();
        $slugs = is_array($input['active_agent_slugs'] ?? null) ? $input['active_agent_slugs'] : [];
        $updated = $service->recordHeartbeat($slugs);
        echo json_encode(['status' => 'success', 'data' => ['updated_agents' => $updated]]);
        exit;
    }

    if ($route === 'worker/trigger-briefing' && $method === 'POST') {
        $requireWorkerAuth();
        $source = (string)($input['trigger_source'] ?? 'cron_730am');
        $taskId = $service->triggerBriefing($source);
        echo json_encode(['status' => 'success', 'data' => ['task_id' => $taskId]]);
        exit;
    }

    if ($route === 'webhooks/payment-receipt' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->submitPaymentReceipt($input);
        $res['cloud_tick'] = $runImmediateTick();
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/ticket' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->enqueueSupportTicket($input);
        $res['cloud_tick'] = $runImmediateTick();
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/run-collections-sweep' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->runCollectionsSweep();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/social-lead' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->submitSocialLead($input);
        $res['cloud_tick'] = $runImmediateTick();
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/cloud-tick' && ($method === 'POST' || $method === 'GET')) {
        $requireWorkerAuth();
        $cw = new CloudWorkerService($pdo);
        $q = $cw->processQueue(8, 'http_cron');
        $s = $cw->runDueSchedules();
        echo json_encode(['status' => 'success', 'data' => ['queue' => $q, 'schedules' => $s]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/run-marketing-sweep' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->runMarketingSweep();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/run-delivery-sweep' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->runDeliverySweep();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/kb-summary' && $method === 'GET') {
        $requireWorkerAuth();
        $activeCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_knowledge_base WHERE is_active = 1")->fetchColumn();
        $yahooCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_knowledge_base WHERE content LIKE '%algaletech@yahoo.com%' OR title LIKE '%algaletech@yahoo.com%'")->fetchColumn();
        $titles = $pdo->query("SELECT id, category, lang, title FROM ai_knowledge_base WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => 'success', 'data' => ['active_kb' => $activeCount, 'yahoo_refs' => $yahooCount, 'entries' => $titles]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'worker/commander-heartbeat' && $method === 'POST') {
        $requireWorkerAuth();
        $cmd = new ExecutiveCommanderService($pdo);
        $res = $cmd->runProactiveHeartbeat();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/telegram' && $method === 'POST') {
        $expectedTg = trim((string)(getenv('TELEGRAM_WEBHOOK_SECRET') ?: ''));
        $providedTg = trim((string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''));
        if ($expectedTg === '' || $providedTg === '' || !hash_equals($expectedTg, $providedTg)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Invalid Telegram webhook secret.']);
            exit;
        }
        $cmd = new ExecutiveCommanderService($pdo);
        $res = $cmd->handleTelegramWebhook($input);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/meta' && $method === 'GET') {
        $expected = trim((string)(getenv('META_WEBHOOK_VERIFY_TOKEN') ?: ''));
        $token = (string)($_GET['hub_verify_token'] ?? '');
        $challenge = (string)($_GET['hub_challenge'] ?? '');
        if ($expected !== '' && hash_equals($expected, $token)) {
            header('Content-Type: text/plain');
            echo $challenge;
            exit;
        }
        http_response_code(403);
        echo 'Invalid verify token';
        exit;
    }

    if ($route === 'webhooks/meta' && $method === 'POST') {
        $plat = strtolower((string)($input['platform'] ?? 'facebook'));
        $res = $service->submitSocialLead([
            'source_channel'  => (string)($input['source_channel'] ?? ($plat === 'instagram' ? 'instagram_dm' : 'facebook_dm')),
            'lead_name'       => (string)($input['lead_name'] ?? $input['sender_name'] ?? 'Meta Prospect'),
            'external_handle' => (string)($input['external_handle'] ?? $input['sender_handle'] ?? ''),
            'raw_message'     => (string)($input['raw_message'] ?? $input['message'] ?? json_encode($input)),
            'language'        => (string)($input['language'] ?? 'en'),
        ]);
        $res['cloud_tick'] = $runImmediateTick();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/whatsapp' && $method === 'GET') {
        $expected = trim((string)(getenv('META_WEBHOOK_VERIFY_TOKEN') ?: ''));
        $token = (string)($_GET['hub_verify_token'] ?? '');
        $challenge = (string)($_GET['hub_challenge'] ?? '');
        if ($expected !== '' && hash_equals($expected, $token)) {
            header('Content-Type: text/plain');
            echo $challenge;
            exit;
        }
        http_response_code(403);
        echo 'Invalid verify token';
        exit;
    }

    if ($route === 'webhooks/whatsapp' && $method === 'POST') {
        $res = $service->submitSocialLead([
            'source_channel'  => 'whatsapp',
            'lead_name'       => (string)($input['lead_name'] ?? $input['sender_name'] ?? 'WhatsApp Prospect'),
            'external_handle' => (string)($input['from'] ?? $input['phone'] ?? ''),
            'phone'           => (string)($input['phone'] ?? $input['from'] ?? ''),
            'raw_message'     => (string)($input['raw_message'] ?? $input['message'] ?? json_encode($input)),
            'language'        => (string)($input['language'] ?? 'ar'),
        ]);
        $res['cloud_tick'] = $runImmediateTick();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/email-inbound' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->submitSocialLead([
            'source_channel' => 'website_landing',
            'lead_name'      => (string)($input['sender_name'] ?? $input['from_name'] ?? 'Email Inquiry'),
            'email'          => (string)($input['from_email'] ?? $input['email'] ?? ''),
            'raw_message'    => trim((string)($input['subject'] ?? '') . "\n" . (string)($input['body'] ?? $input['raw_message'] ?? '')),
            'language'       => (string)($input['language'] ?? 'en'),
        ]);
        $res['cloud_tick'] = $runImmediateTick();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 2. Dashboard Control Endpoints (Session + Admin + CSRF for writes)
    if ($method !== 'GET' && empty($_SERVER['HTTP_X_CSRF_TOKEN']) && !empty($input['csrf_token'])) {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = (string)$input['csrf_token'];
    }
    OperatorAuth::requireOperatorApi($method !== 'GET');
    $userId = (int)($_SESSION['fleet_user_id'] ?? 0);

    if ($route === 'csrf-token' && $method === 'GET') {
        echo json_encode(['status' => 'success', 'data' => ['csrf_token' => (string)($_SESSION['csrf_token'] ?? '')]]);
        exit;
    }

    if (preg_match('#^approvals/(\d+)/decide$#', $route, $m) && $method === 'POST') {
        $decision = (string)($input['decision'] ?? '');
        $edited = isset($input['edited_content']) ? (string)$input['edited_content'] : null;
        $res = $service->decideApproval((int)$m[1], $decision, $edited, $userId);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (preg_match('#^agents/(\d+)/toggle$#', $route, $m) && $method === 'POST') {
        $res = $service->toggleAgent((int)$m[1]);
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'tasks/trigger-briefing' && $method === 'POST') {
        $source = (string)($input['trigger_source'] ?? 'manual');
        $taskId = $service->triggerBriefing($source);
        echo json_encode(['status' => 'success', 'data' => ['task_id' => $taskId]]);
        exit;
    }

    if (preg_match('#^approvals/(\d+)/convert-to-invoice$#', $route, $m) && $method === 'POST') {
        $res = $service->convertApprovalToInvoice((int)$m[1]);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'invoices/create' && $method === 'POST') {
        $res = $service->createManualInvoice($input);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (preg_match('#^invoices/(\d+)/record-receipt$#', $route, $m) && $method === 'POST') {
        $input['invoice_id'] = (int)$m[1];
        $res = $service->submitPaymentReceipt($input);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'content/create' && $method === 'POST') {
        $res = $service->createContentRequest($input);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'projects/create' && $method === 'POST') {
        $res = $service->createDeliveryProject($input);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (preg_match('#^projects/(\d+)/run-qa$#', $route, $m) && $method === 'POST') {
        $res = $service->runProjectQa((int)$m[1]);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'sops/generate' && $method === 'POST') {
        $res = $service->generateSop($input);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 3. Executive Commander Console Endpoints
    $cmdService = new ExecutiveCommanderService($pdo);

    if ($route === 'commander/chat' && $method === 'POST') {
        $sid = (int)($input['session_id'] ?? 0);
        if ($sid <= 0) {
            $sid = $cmdService->getOrCreateActiveSession('web_console');
        }
        $res = $cmdService->chat($sid, (string)($input['message'] ?? ''), $userId);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/confirm' && $method === 'POST') {
        $sid = (int)($input['session_id'] ?? 0);
        $toolName = (string)($input['tool_name'] ?? '');
        $args = is_array($input['args'] ?? null) ? $input['args'] : [];
        $res = $cmdService->confirmPendingAction($sid, $toolName, $args, $userId);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/sessions' && $method === 'GET') {
        $rows = $pdo->query("SELECT id, channel, title, status, updated_at FROM ai_commander_sessions ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => 'success', 'data' => $rows]);
        exit;
    }

    if ($route === 'commander/sessions/new' && $method === 'POST') {
        $sid = $cmdService->createSession('web_console', null, trim((string)($input['title'] ?? 'Executive Session')) ?: 'Executive Session');
        echo json_encode(['status' => 'success', 'data' => ['session_id' => $sid]]);
        exit;
    }

    if ($route === 'commander/memory/delete' && $method === 'POST') {
        $cmdService->deleteMemory((int)($input['memory_id'] ?? 0));
        echo json_encode(['status' => 'success']);
        exit;
    }

    if ($route === 'commander/memory/save' && $method === 'POST') {
        $reg = new \FleetHub\Services\CommanderToolRegistry($pdo);
        $res = $reg->savePersistentMemory($input, (int)($input['session_id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($route === 'commander/memory/toggle' && $method === 'POST') {
        $memId = (int)($input['memory_id'] ?? 0);
        $nowExpr = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
        $pdo->prepare("UPDATE ai_persistent_memory SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END, updated_at = {$nowExpr} WHERE id = ?")->execute([$memId]);
        echo json_encode(['status' => 'success', 'data' => ['memory_id' => $memId]]);
        exit;
    }

    if ($route === 'commander/memory/update' && $method === 'POST') {
        $reg = new \FleetHub\Services\CommanderToolRegistry($pdo);
        echo json_encode(['status' => 'success', 'data' => $reg->updatePersistentMemory($input)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($route === 'commander/tts' && $method === 'POST') {
        $text = CloudVoiceService::toSpokenText((string)($input['text'] ?? ''));
        $cancel = !empty($input['cancel']);
        echo json_encode(['status' => 'success', 'data' => [
            'ok'          => false,
            'cancelled'   => $cancel,
            'timeout_ms'  => 8000,
            'fallback'    => 'browser_en_gb',
            'spoken_text' => $cancel ? '' : $text,
        ]], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($route === 'commander/policies/toggle' && $method === 'POST') {
        $res = $cmdService->togglePolicy((string)($input['tool_name'] ?? ''));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'worker/run-now' && $method === 'POST') {
        $cw = new CloudWorkerService($pdo);
        $q = $cw->processQueue(8, 'manual_ui');
        $s = $cw->runDueSchedules();
        echo json_encode(['status' => 'success', 'data' => ['queue' => $q, 'schedules' => $s]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/switch-brain' && $method === 'POST') {
        $reg = new \FleetHub\Services\CommanderToolRegistry($pdo);
        $res = $reg->switchCommanderBrain((string)($input['model'] ?? ''));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'commander/models' && $method === 'GET') {
        echo json_encode(['status' => 'success', 'data' => [
            'active_brain' => $cmdService->getActiveBrain(),
            'models'       => $cmdService->listModels(),
        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/models/save' && $method === 'POST') {
        $res = $cmdService->saveModel($input);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/models/toggle' && $method === 'POST') {
        $res = $cmdService->toggleModel((int)($input['model_id'] ?? $input['id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'commander/models/delete' && $method === 'POST') {
        $res = $cmdService->deleteModel((int)($input['model_id'] ?? $input['id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'commander/workflows/toggle' && $method === 'POST') {
        $wfId = (int)($input['workflow_id'] ?? 0);
        $pdo->prepare("UPDATE ai_commander_workflows SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = ?")->execute([$wfId]);
        echo json_encode(['status' => 'success', 'data' => ['workflow_id' => $wfId]]);
        exit;
    }

    if ($route === 'commander/workflows/delete' && $method === 'POST') {
        $wfId = (int)($input['workflow_id'] ?? 0);
        $pdo->prepare("DELETE FROM ai_commander_workflows WHERE id = ?")->execute([$wfId]);
        echo json_encode(['status' => 'success']);
        exit;
    }

    if ($route === 'commander/routines/run' && $method === 'POST') {
        $reg = new \FleetHub\Services\CommanderToolRegistry($pdo);
        $res = $reg->runNamedRoutine(['slug_or_phrase' => (string)($input['slug'] ?? '')], 0, $userId);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'connections/save' && $method === 'POST') {
        $provider = trim((string)($input['provider'] ?? ''));
        $enabled = isset($input['is_enabled']) ? (!empty($input['is_enabled']) ? 1 : 0) : null;
        $nowExpr = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
        if ($enabled === null) {
            $pdo->prepare("UPDATE ai_app_connections SET is_enabled = CASE WHEN is_enabled = 1 THEN 0 ELSE 1 END, updated_at = {$nowExpr} WHERE provider = ?")->execute([$provider]);
            $st = $pdo->prepare("SELECT is_enabled FROM ai_app_connections WHERE provider = ? LIMIT 1");
            $st->execute([$provider]);
            $enabled = (int)$st->fetchColumn();
        } else {
            $pdo->prepare("UPDATE ai_app_connections SET is_enabled = ?, updated_at = {$nowExpr} WHERE provider = ?")->execute([$enabled, $provider]);
        }
        echo json_encode(['status' => 'success', 'data' => ['provider' => $provider, 'is_enabled' => $enabled]]);
        exit;
    }

    if ($route === 'connections/email/save' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        $res = $soc->updateEnvSettings([
            'IMAP_HOST'        => $input['imap_host'] ?? '',
            'IMAP_PORT'        => $input['imap_port'] ?? '',
            'IMAP_USER'        => 'info@algaletech.com',
            'IMAP_PASS'        => $input['imap_pass'] ?? '',
            'SMTP_HOST'        => $input['smtp_host'] ?? '',
            'SMTP_PORT'        => $input['smtp_port'] ?? '',
            'SMTP_USER'        => 'info@algaletech.com',
            'SMTP_FROM'        => 'info@algaletech.com',
            'SMTP_PASS'        => $input['smtp_pass'] ?? '',
            'CPANEL_HOST'      => $input['cpanel_host'] ?? '',
            'CPANEL_USER'      => $input['cpanel_user'] ?? '',
            'CPANEL_API_TOKEN' => $input['cpanel_api_token'] ?? '',
        ]);
        echo json_encode(['status' => 'success', 'data' => ['updated_keys' => $res['updated_keys'], 'readiness' => $soc->getChannelReadiness()]], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'connections/email/test' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        $res = $soc->testEmailConnection();
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'connections/bridges/save' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        $res = $soc->updateEnvSettings([
            'GROQ_API_KEY'              => $input['groq_api_key'] ?? '',
            'TELEGRAM_BOT_TOKEN'        => $input['telegram_bot_token'] ?? '',
            'TELEGRAM_WEBHOOK_SECRET'   => $input['telegram_webhook_secret'] ?? '',
            'WHATSAPP_PHONE_NUMBER_ID'  => $input['whatsapp_phone_number_id'] ?? '',
            'META_WEBHOOK_VERIFY_TOKEN' => $input['meta_webhook_verify_token'] ?? '',
            'COMPOSIO_API_KEY'          => $input['composio_api_key'] ?? '',
            'WPVIBE_WEBHOOK_URL'        => $input['wpvibe_webhook_url'] ?? '',
        ]);
        echo json_encode(['status' => 'success', 'data' => ['updated_keys' => $res['updated_keys']]], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'mobile/pair/create' && $method === 'POST') {
        $mob = new MobileCommanderController($pdo);
        $baseUrl = trim((string)(getenv('SPECTRA_BASE_URL') ?: 'https://spectraops.algaletech.com/public'));
        $res = $mob->createPairing((string)($input['device_name'] ?? 'Android Commander'), $baseUrl);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'mobile/devices/revoke' && $method === 'POST') {
        $mob = new MobileCommanderController($pdo);
        $res = $mob->revokeDevice((int)($input['device_id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'mobile/devices/delete' && $method === 'POST') {
        $mob = new MobileCommanderController($pdo);
        $res = $mob->deleteDevice((int)($input['device_id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'mobile/devices/purge-revoked' && $method === 'POST') {
        $mob = new MobileCommanderController($pdo);
        $res = $mob->purgeRevokedDevices();
        echo json_encode(['status' => 'success', 'data' => $res]);
        exit;
    }

    if ($route === 'mobile/download-apk' && $method === 'GET') {
        $mob = new MobileCommanderController($pdo);
        $apk = $mob->getApkInfo();
        if (empty($apk['exists'])) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'APK not compiled yet. Run: cd android-commander && .\\gradlew assembleRelease', 'apk' => $apk], JSON_UNESCAPED_SLASHES);
            exit;
        }
        header('Content-Type: application/vnd.android.package-archive');
        header('Content-Disposition: attachment; filename="SpectraOps-Commander.apk"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (string)$apk['size_bytes']);
        readfile((string)$apk['path']);
        exit;
    }

    if ($route === 'social/accounts/save' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        echo json_encode(['status' => 'success', 'data' => $soc->connectAccount($input)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'social/accounts/disconnect' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        echo json_encode(['status' => 'success', 'data' => $soc->disconnectAccount((int)($input['account_id'] ?? 0))]);
        exit;
    }

    if ($route === 'social/posts/publish' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        echo json_encode(['status' => 'success', 'data' => $soc->createOrPublishPost($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'social/sync' && $method === 'POST') {
        $soc = new SocialMediaService($pdo);
        echo json_encode(['status' => 'success', 'data' => $soc->syncEngagement()], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'social/readiness' && $method === 'GET') {
        $soc = new SocialMediaService($pdo);
        echo json_encode(['status' => 'success', 'data' => $soc->getChannelReadiness()], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/transcribe' && $method === 'POST') {
        $voice = new CloudVoiceService($pdo);
        $file = $_FILES['audio'] ?? [];
        $tmp = (string)($file['tmp_name'] ?? '');
        $mime = (string)($file['type'] ?? 'audio/webm');
        $lang = isset($_POST['language']) ? (string)$_POST['language'] : null;
        $sid = isset($_POST['session_id']) ? (int)$_POST['session_id'] : null;
        $res = $voice->transcribeAudioFile($tmp, $mime, $lang, $sid, 'web_console');
        echo json_encode(['status' => !empty($res['ok']) ? 'success' : 'error', 'data' => $res, 'message' => $res['error'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (($route === 'commander/files/upload' || $route === 'commander/upload') && $method === 'POST') {
        $files = new CommanderFileService($pdo);
        $folder = (string)($_POST['folder'] ?? 'inbox');
        $res = $files->uploadAndIndexFile($_FILES['file'] ?? ($_FILES['chat_file'] ?? []), $folder);
        if (!empty($_POST['learn']) || $route === 'commander/upload') {
            $sid = (int)($_POST['session_id'] ?? 0) ?: $cmdService->getOrCreateActiveSession('web_console');
            $inst = (string)($_POST['instruction'] ?? $_POST['message'] ?? '');
            $res['learning'] = $cmdService->ingestDocumentToMemory($sid, $res, $inst, $userId);
        }
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'commander/files/download' && $method === 'GET') {
        $files = new CommanderFileService($pdo);
        $rec = $files->resolveDownload((int)($_GET['id'] ?? 0));
        if (!$rec) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'File not found.']);
            exit;
        }
        header('Content-Type: ' . $rec['mime_type']);
        header('Content-Disposition: attachment; filename="' . basename((string)$rec['original_name']) . '"');
        header('Content-Length: ' . (string)filesize((string)$rec['abs_path']));
        readfile((string)$rec['abs_path']);
        exit;
    }

    // ---- Step 1: Encrypted Multi-Key API Vault Endpoints ----
    if (str_starts_with($route, 'vault/')) {
        require_once dirname(__DIR__, 3) . '/src/Services/ApiKeyVaultService.php';
        $vault = new \FleetHub\Services\ApiKeyVaultService($pdo);
        if ($route === 'vault/list' && $method === 'GET') {
            echo json_encode(['status' => 'success', 'data' => $vault->listVault()], JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($route === 'vault/keys/add' && $method === 'POST') {
            $res = $vault->addKey((string)($input['provider'] ?? ''), (string)($input['api_key'] ?? ''), (string)($input['label'] ?? ''), isset($input['base_url']) ? (string)$input['base_url'] : null, (int)($input['priority'] ?? 10), $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/keys/replace' && $method === 'POST') {
            $res = $vault->replaceKey((int)($input['id'] ?? $input['key_id'] ?? 0), (string)($input['api_key'] ?? ''), isset($input['label']) ? (string)$input['label'] : null, $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/keys/delete' && $method === 'POST') {
            $res = $vault->deleteKey((int)($input['id'] ?? $input['key_id'] ?? 0), $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/keys/toggle' && $method === 'POST') {
            $en = array_key_exists('is_enabled', $input) ? filter_var($input['is_enabled'], FILTER_VALIDATE_BOOLEAN) : null;
            $res = $vault->toggleKey((int)($input['id'] ?? $input['key_id'] ?? 0), $en, $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/keys/test' && $method === 'POST') {
            $res = $vault->testKey((int)($input['id'] ?? $input['key_id'] ?? 0));
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/providers/toggle' && $method === 'POST') {
            $res = $vault->toggleProvider((string)($input['provider'] ?? ''), filter_var($input['is_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN), $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
        if ($route === 'vault/providers/order' && $method === 'POST') {
            $order = is_array($input['order'] ?? null) ? $input['order'] : [];
            $res = $vault->saveProviderOrder($order, $userId);
            echo json_encode(['status' => 'success', 'data' => $res]);
            exit;
        }
    }

    // ---- Step 2: Smart Router Health & Logs ----
    if (($route === 'router/health' || $route === 'router/logs') && $method === 'GET') {
        require_once dirname(__DIR__, 3) . '/src/Services/SmartRouterService.php';
        $sr = new \FleetHub\Services\SmartRouterService($pdo);
        $data = ($route === 'router/health') ? $sr->getHealthSummary() : $sr->getRecentLogs((int)($_GET['limit'] ?? 50));
        echo json_encode(['status' => 'success', 'data' => $data], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ---- Step 3: Stuck-Job Watchdog Trigger ----
    if ($route === 'watchdog/run' && $method === 'POST') {
        require_once dirname(__DIR__, 3) . '/src/Services/WatchdogService.php';
        $wd = new \FleetHub\Services\WatchdogService($pdo);
        $res = $wd->run('api', max(30, (int)($input['stale_seconds'] ?? 180)), max(1, (int)($input['max_attempts'] ?? 3)));
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ---- Step 4: Executive Pulse Snapshot ----
    if ($route === 'executive/pulse' && $method === 'GET') {
        require_once dirname(__DIR__, 3) . '/src/Services/ExecutivePulseService.php';
        $ep = new \FleetHub\Services\ExecutivePulseService($pdo);
        echo json_encode(['status' => 'success', 'data' => $ep->getSnapshot()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ---- Step 6: Dual Notification Engine (Browser + Android Commander) ----
    if (str_starts_with($route, 'notifications')) {
        require_once dirname(__DIR__, 3) . '/src/Services/FridayNotificationService.php';
        $ns = new \FleetHub\Services\FridayNotificationService($pdo);
        if ($route === 'notifications' && $method === 'GET') {
            $status = (string)($_GET['status'] ?? 'active');
            $limit = (int)($_GET['limit'] ?? 30);
            $afterId = (int)($_GET['after_id'] ?? 0);
            echo json_encode(['status' => 'success', 'data' => $ns->listNotifications($status, $limit, $afterId)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($route === 'notifications/ack' && $method === 'POST') {
            echo json_encode(['status' => 'success', 'data' => $ns->updateStatus((int)($input['id'] ?? 0), 'acknowledged')]);
            exit;
        }
        if ($route === 'notifications/read' && $method === 'POST') {
            echo json_encode(['status' => 'success', 'data' => $ns->updateStatus((int)($input['id'] ?? 0), 'read')]);
            exit;
        }
        if ($route === 'notifications/dismiss' && $method === 'POST') {
            echo json_encode(['status' => 'success', 'data' => $ns->updateStatus((int)($input['id'] ?? 0), 'dismissed')]);
            exit;
        }
        if ($route === 'notifications/test' && $method === 'POST') {
            echo json_encode(['status' => 'success', 'data' => $ns->createTestNotification((string)($input['severity'] ?? 'info'))]);
            exit;
        }
    }

    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Unknown AI Workforce API route.']);
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
