<?php
declare(strict_types=1);

/**
 * CLI/Cron Watchdog entrypoint for stuck AI Hotfix runs and AI Workforce tasks.
 * Usage: php bin/watchdog.php
 */
@set_time_limit(60);

require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Services/WatchdogService.php';

use FleetHub\Database;
use FleetHub\Services\WatchdogService;

$pdo = Database::getConnection();
$wd = new WatchdogService($pdo);
$res = $wd->run('cron', 180, 3);
echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
