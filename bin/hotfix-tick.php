<?php
declare(strict_types=1);

/**
 * Cron worker to evaluate active AI hotfix rollouts every minute (idempotent).
 * Cron: * * * * * php /path/to/bin/hotfix-tick.php
 */
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Hotfix/HotfixService.php';

use FleetHub\Database;
use FleetHub\Hotfix\HotfixService;

$pdo = Database::getConnection();
$service = new HotfixService($pdo);
$results = $service->tickRollouts();

if (PHP_SAPI === 'cli') {
    echo json_encode(['ok' => true, 'rollouts' => $results], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
