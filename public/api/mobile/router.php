<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/Services/MobileCommanderController.php';

use FleetHub\Database;
use FleetHub\Services\MobileCommanderController;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$route = trim((string)($_GET['route'] ?? ''), '/');
$raw = file_get_contents('php://input');
$json = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
$input = is_array($json) ? array_merge($_POST, $json) : $_POST;

try {
    $pdo = Database::getConnection();
    $ctrl = new MobileCommanderController($pdo);

    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $device = $ctrl->authenticateBearer($authHeader, $clientIp);

    if ($route === 'handshake' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->handshake($device, $input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'pulse' && $method === 'GET') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->pulse()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'capabilities' && $method === 'GET') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->getCapabilities()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'chat' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->chat($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'confirm' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->confirm($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'approvals' && $method === 'GET') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->listApprovals()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'approvals/decide' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->decideApproval($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'brain' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->switchBrain($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'routine' && $method === 'POST') {
        echo json_encode(['status' => 'success', 'data' => $ctrl->runRoutine($input)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'alerts/poll' && $method === 'GET') {
        $sinceId = (int)($_GET['since_id'] ?? 0);
        echo json_encode(['status' => 'success', 'data' => $ctrl->pollAlerts($sinceId, (int)$device['id'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'transcribe' && $method === 'POST') {
        $lang = isset($_POST['language']) ? (string)$_POST['language'] : null;
        $sid = isset($_POST['session_id']) ? (int)$_POST['session_id'] : null;
        $res = $ctrl->transcribeAudio($_FILES['audio'] ?? [], $lang, $sid);
        echo json_encode(['status' => !empty($res['ok']) ? 'success' : 'error', 'data' => $res, 'message' => $res['error'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'files/upload' && $method === 'POST') {
        $folder = (string)($_POST['folder'] ?? 'inbox');
        $learn = !empty($_POST['learn']);
        $inst = (string)($_POST['instruction'] ?? $_POST['message'] ?? '');
        $sid = (int)($_POST['session_id'] ?? 0);
        $res = $ctrl->uploadFile($_FILES['file'] ?? [], $folder, $learn, $inst, $sid);
        http_response_code(201);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'module' && $method === 'GET') {
        $name = (string)($_GET['name'] ?? 'fleet');
        echo json_encode(['status' => 'success', 'data' => $ctrl->getModuleData($name)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'record/delete' && $method === 'POST') {
        $res = $ctrl->deleteRecord((string)($input['entity'] ?? ''), (int)($input['id'] ?? 0));
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($route === 'module/action' && $method === 'POST') {
        $res = $ctrl->runModuleAction((string)($input['action'] ?? ''), $input);
        echo json_encode(['status' => 'success', 'data' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Unknown Mobile Commander API route.']);
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
