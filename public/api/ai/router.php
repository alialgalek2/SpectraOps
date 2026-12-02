<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/OperatorAuth.php';
require_once dirname(__DIR__, 3) . '/src/Services/AiWorkforceService.php';

use FleetHub\Database;
use FleetHub\OperatorAuth;
use FleetHub\Services\AiWorkforceService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$route = trim((string)($_GET['route'] ?? ''), '/');
$raw = file_get_contents('php://input');
$json = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
$input = is_array($json) ? array_merge($_POST, $json) : $_POST;

try {
    $pdo = Database::getConnection();
    $service = new AiWorkforceService($pdo);

    // Helper: Worker Key Auth
    $requireWorkerAuth = static function (): void {
        $expected = trim((string)(getenv('SPECTRA_WORKER_KEY') ?: ''));
        $provided = trim((string)($_SERVER['HTTP_X_SPECTRA_WORKER_KEY'] ?? ''));
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Invalid or missing X-Spectra-Worker-Key.']);
            exit;
        }
    };

    // 1. Worker & Ingestion Endpoints
    if ($route === 'webhooks/lead' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->enqueueLead($input);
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
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'webhooks/ticket' && $method === 'POST') {
        $requireWorkerAuth();
        $res = $service->enqueueSupportTicket($input);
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
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_SLASHES);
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

    // 2. Dashboard Control Endpoints (Session + Admin + CSRF)
    if ($method !== 'GET' && empty($_SERVER['HTTP_X_CSRF_TOKEN']) && !empty($input['csrf_token'])) {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = (string)$input['csrf_token'];
    }
    OperatorAuth::requireOperatorApi(true);
    $userId = (int)($_SESSION['fleet_user_id'] ?? 0);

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

    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Unknown AI Workforce API route.']);
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
