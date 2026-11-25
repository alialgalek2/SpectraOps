<?php
declare(strict_types=1);

/**
 * Background worker to draft an AI hotfix within a 120s limit.
 * Usage: php bin/hotfix-draft.php --error-id=123 [--hotfix-id=5] [--user-id=1]
 */
@set_time_limit(120);

require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Hotfix/HotfixService.php';

use FleetHub\Database;
use FleetHub\Hotfix\HotfixService;

$opts = getopt('', ['error-id:', 'hotfix-id::', 'user-id::']);
$errorId = (int)($opts['error-id'] ?? 0);
$hotfixId = isset($opts['hotfix-id']) ? (int)$opts['hotfix-id'] : null;
$userId = isset($opts['user-id']) ? (int)$opts['user-id'] : null;

if ($errorId <= 0) {
    fwrite(STDERR, "Usage: php bin/hotfix-draft.php --error-id=ID [--hotfix-id=ID] [--user-id=ID]\n");
    exit(1);
}

$pdo = Database::getConnection();
$service = new HotfixService($pdo);

try {
    $id = $service->draftFromError($errorId, $userId ?: null, $hotfixId ?: null);
    echo "Drafted hotfix #{$id}\n";
    exit(0);
} catch (\Throwable $e) {
    if ($hotfixId) {
        $pdo->prepare("UPDATE central_hotfixes SET status = 'failed', diagnosis = ? WHERE id = ?")
            ->execute(['Drafting failed: ' . $e->getMessage(), $hotfixId]);
    }
    fwrite(STDERR, "Hotfix draft error: " . $e->getMessage() . "\n");
    exit(1);
}
