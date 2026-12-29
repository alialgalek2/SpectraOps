<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'");
header('X-Frame-Options: DENY');

require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/OperatorAuth.php';
require_once dirname(__DIR__, 3) . '/src/Hotfix/HotfixService.php';

use FleetHub\Database;
use FleetHub\OperatorAuth;
use FleetHub\Hotfix\HotfixService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawBody = file_get_contents('php://input');
$jsonInput = (is_string($rawBody) && $rawBody !== '') ? json_decode($rawBody, true) : null;
$input = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;

if ($method !== 'GET' && empty($_SERVER['HTTP_X_CSRF_TOKEN']) && !empty($input['csrf_token'])) {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = (string)$input['csrf_token'];
}

OperatorAuth::requireOperatorApi($method !== 'GET');

$action = (string)($_GET['action'] ?? ($input['action'] ?? 'list'));
$userId = (int)($_SESSION['fleet_user_id'] ?? 0);
$userRole = (string)($_SESSION['fleet_user_role'] ?? 'viewer');
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

try {
    $pdo = Database::getConnection();
    $service = new HotfixService($pdo);

    switch ($action) {
        case 'list':
            if ($method !== 'GET') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $rows = $pdo->query("
                SELECT h.id, h.error_id, h.deployment_id, h.product_id, h.status, h.diagnosis,
                       h.confidence, h.lines_added, h.lines_removed, h.base_version, h.model,
                       h.created_at, h.updated_at,
                       e.error_message, e.error_level, e.file_path, e.line_number,
                       d.client_name, p.product_name, p.product_slug
                FROM central_hotfixes h
                JOIN central_error_logs e ON h.error_id = e.id
                JOIN central_deployments d ON h.deployment_id = d.id
                JOIN central_products p ON h.product_id = p.id
                ORDER BY h.id DESC
                LIMIT 100
            ")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['status' => 'success', 'data' => $rows], JSON_UNESCAPED_SLASHES);
            break;

        case 'get':
            if ($method !== 'GET') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid hotfix id is required.']);
                exit;
            }
            $hf = $service->getHotfix($id);
            if ($hf && ($hf['status'] ?? '') === 'drafting') {
                $hf = $service->recoverStaleDraft($id);
            }
            if (!$hf) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Hotfix not found.']);
                exit;
            }
            $rollout = $service->getRolloutRows($id);
            $audit = $service->getAuditRows($id);
            $plan = $hf['status'] === 'needs_review'
                ? $service->planRolloutWaves((int)$hf['product_id'], (string)$hf['base_version'], (int)$hf['deployment_id'])
                : null;

            echo json_encode([
                'status' => 'success',
                'data'   => [
                    'hotfix'  => $hf,
                    'rollout' => $rollout,
                    'audit'   => $audit,
                    'plan'    => $plan,
                ],
            ], JSON_UNESCAPED_SLASHES);
            break;

        case 'draft':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $errorId = (int)($input['error_id'] ?? 0);
            if ($errorId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid error_id is required.']);
                exit;
            }
            if (!empty($input['sync'])) {
                $hfId = $service->draftFromError($errorId, $userId ?: null);
                echo json_encode(['status' => 'success', 'data' => ['hotfix_id' => $hfId]]);
                break;
            }

            // Spawn background worker with 120s limit
            $errStmt = $pdo->prepare("
                SELECT e.id, d.id AS deployment_id, d.product_id, d.current_version
                FROM central_error_logs e
                JOIN central_deployments d ON e.deployment_id = d.id
                WHERE e.id = ? LIMIT 1
            ");
            $errStmt->execute([$errorId]);
            $errRow = $errStmt->fetch(PDO::FETCH_ASSOC);
            if (!$errRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Error incident not found.']);
                exit;
            }

            $nowExpr = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
            $baseVer = ltrim(trim((string)($errRow['current_version'] ?? '1.0.0')), 'vV') ?: '1.0.0';
            $ins = $pdo->prepare("
                INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, triggered_by_user_id, created_at, updated_at)
                VALUES (?, ?, ?, 'drafting', ?, ?, {$nowExpr}, {$nowExpr})
            ");
            $ins->execute([$errorId, (int)$errRow['deployment_id'], (int)$errRow['product_id'], $baseVer, $userId ?: null]);
            $hfId = (int)$pdo->lastInsertId();

            $mode = $service->dispatchDraftWorker($errorId, $hfId, $userId ?: null);
            $updated = $service->getHotfix($hfId);

            echo json_encode(['status' => 'success', 'data' => ['hotfix_id' => $hfId, 'state' => $updated['status'] ?? ($mode === 'sync' ? 'needs_review' : 'drafting')]]);
            break;

        case 'draft_ticket':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $ticketId = (int)($input['ticket_id'] ?? 0);
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid ticket_id is required.']);
                exit;
            }
            $res = $service->dispatchFromTicket($ticketId, $userId ?: null);
            echo json_encode(['status' => 'success', 'data' => $res]);
            break;

        case 'approve':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $note = trim((string)($input['note'] ?? ''));
            $confirm = filter_var($input['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $res = $service->approveAndStartCanary($id, $userId, $userRole, $note, $confirm, $ip);
            echo json_encode(['status' => 'success', 'data' => $res]);
            break;

        case 'reject':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $note = trim((string)($input['note'] ?? ''));
            $service->reject($id, $userId, $userRole, $note, $ip);
            echo json_encode(['status' => 'success', 'message' => 'Hotfix rejected.']);
            break;

        case 'verify':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $res = $service->verifyActiveWave($id, $userId, $userRole, $ip);
            echo json_encode(['status' => 'success', 'data' => $res]);
            break;

        case 'advance':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $res = $service->advanceWave($id, $userId, $userRole, $ip);
            echo json_encode(['status' => 'success', 'data' => $res]);
            break;

        case 'rollback':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $note = trim((string)($input['note'] ?? 'Rolled back by administrator'));
            $service->rollback($id, $userId, $note, false, $ip);
            echo json_encode(['status' => 'success', 'message' => 'Hotfix rolled back.']);
            break;

        case 'redraft':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $hf = $service->getHotfix($id);
            if ($hf && ($hf['status'] ?? '') === 'drafting') {
                $hf = $service->recoverStaleDraft($id);
            }
            if (!$hf) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Hotfix not found.']);
                exit;
            }
            $errorId = (int)$hf['error_id'];
            if (!empty($input['sync'])) {
                $service->draftFromError($errorId, $userId ?: null, $id);
                echo json_encode(['status' => 'success', 'data' => ['hotfix_id' => $id]]);
                break;
            }
            $nowExpr = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
            $pdo->prepare("UPDATE central_hotfixes SET status = 'drafting', updated_at = {$nowExpr} WHERE id = ?")->execute([$id]);
            $mode = $service->dispatchDraftWorker($errorId, $id, $userId ?: null);
            $updated = $service->getHotfix($id);
            echo json_encode(['status' => 'success', 'data' => ['hotfix_id' => $id, 'state' => $updated['status'] ?? ($mode === 'sync' ? 'needs_review' : 'drafting')]]);
            break;

        case 'reset':
            if ($method !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
                exit;
            }
            $id = (int)($input['id'] ?? 0);
            $res = $service->forceResetStage(
                $id,
                $userId,
                $userRole,
                trim((string)($input['target_status'] ?? '')),
                trim((string)($input['note'] ?? '')),
                $ip
            );
            echo json_encode(['status' => 'success', 'data' => $res]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
            break;
    }
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
