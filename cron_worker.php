<?php
declare(strict_types=1);

/**
 * SpectraOps 24/7 Cloud PHP Worker & Cron Entrypoint (iFastNet cPanel / CLI).
 * Usage: /usr/local/bin/php /home/<user>/spectraops.algaletech.com/cron_worker.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/Services/CloudWorkerService.php';

use FleetHub\Database;
use FleetHub\Services\CloudWorkerService;

$pdo = Database::getConnection();
$worker = new CloudWorkerService($pdo);

$queueRes = $worker->processQueue(8, 'cpanel_cli');
$schedRes = $worker->runDueSchedules();

echo json_encode([
    'ok'        => true,
    'timestamp' => gmdate('c'),
    'queue'     => $queueRes,
    'schedules' => $schedRes,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
