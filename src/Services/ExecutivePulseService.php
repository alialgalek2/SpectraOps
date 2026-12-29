<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;

require_once __DIR__ . '/ApiKeyVaultService.php';

/**
 * Lightweight Executive Pulse aggregator across all 3 SpectraOps pillars
 * + Smart Router health, suitable for API polling and Friday system context injection.
 */
class ExecutivePulseService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getSnapshot(): array
    {
        $pulse = [
            'generated_at' => gmdate('c'),
            'pillar_1_core' => [
                'deployments_total'  => 0,
                'deployments_online' => 0,
                'open_errors'        => 0,
                'critical_errors'    => 0,
                'open_tickets'       => 0,
            ],
            'pillar_2_hotfix' => [
                'by_stage' => [],
                'stalled'  => [],
            ],
            'pillar_3_workforce' => [
                'agents_total'   => 0,
                'agents_on_auto' => 0,
                'queued_tasks'   => 0,
                'stuck_tasks'    => 0,
                'failed_tasks'   => 0,
                'agents'         => [],
            ],
            'router_health' => [],
        ];

        // Pillar 1: Core telemetry, fleet & tickets
        try {
            $pulse['pillar_1_core']['deployments_total'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments")->fetchColumn();
            $pulse['pillar_1_core']['deployments_online'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments WHERE status IN ('healthy','online')")->fetchColumn();
            $pulse['pillar_1_core']['open_errors'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open'")->fetchColumn();
            $pulse['pillar_1_core']['critical_errors'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open' AND error_level IN ('CRITICAL','FATAL')")->fetchColumn();
        } catch (\Throwable) {}
        try {
            $pulse['pillar_1_core']['open_tickets'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_support_tickets WHERE status IN ('open','in_progress')")->fetchColumn();
        } catch (\Throwable) {}

        // Pillar 2: AI Hotfix counts & stalled runs
        try {
            $rows = $this->pdo->query("SELECT status, COUNT(*) AS cnt FROM central_hotfixes GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $pulse['pillar_2_hotfix']['by_stage'][(string)$r['status']] = (int)$r['cnt'];
            }
            $pulse['pillar_2_hotfix']['stalled'] = $this->pdo->query("SELECT id, status, model, updated_at FROM central_hotfixes WHERE status IN ('drafting','failed') ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}

        // Pillar 3: AI Workforce agents & tasks
        try {
            $agents = $this->pdo->query("SELECT slug, name, department, model, status FROM ai_agents ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $pulse['pillar_3_workforce']['agents_total'] = count($agents);
            $pulse['pillar_3_workforce']['agents_on_auto'] = count(array_filter($agents, static fn($a) => ($a['model'] ?? '') === 'auto'));
            $pulse['pillar_3_workforce']['agents'] = $agents;
        } catch (\Throwable) {}
        try {
            $pulse['pillar_3_workforce']['queued_tasks'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'queued'")->fetchColumn();
            $pulse['pillar_3_workforce']['stuck_tasks'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'processing'")->fetchColumn();
            $pulse['pillar_3_workforce']['failed_tasks'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'failed'")->fetchColumn();
        } catch (\Throwable) {}

        // Smart Router health summary
        try {
            $vault = (new ApiKeyVaultService($this->pdo))->listVault();
            foreach ($vault['providers'] ?? [] as $p) {
                $pulse['router_health'][] = [
                    'provider'    => $p['provider'],
                    'enabled'     => $p['is_enabled'],
                    'vault_keys'  => count($p['keys'] ?? []),
                    'env_key_set' => $p['env_key_set'],
                    'health'      => $p['health'],
                ];
            }
        } catch (\Throwable) {}

        return $pulse;
    }

    public function getContextSummary(): string
    {
        $s = $this->getSnapshot();
        $p1 = $s['pillar_1_core'];
        $p2 = $s['pillar_2_hotfix'];
        $p3 = $s['pillar_3_workforce'];

        $hfParts = [];
        foreach ($p2['by_stage'] as $st => $cnt) {
            $hfParts[] = "{$st}={$cnt}";
        }
        $hfLine = !empty($hfParts) ? implode(', ', $hfParts) : 'none';

        $rParts = [];
        foreach ($s['router_health'] as $rh) {
            $status = $rh['enabled'] ? 'on' : 'off';
            $rParts[] = "{$rh['provider']}({$status}, keys={$rh['vault_keys']}" . ($rh['env_key_set'] ? '+env' : '') . ", open={$rh['health']['open']})";
        }

        return implode("\n", [
            "Pillar 1 (Core): {$p1['deployments_online']}/{$p1['deployments_total']} online, {$p1['open_errors']} open errors ({$p1['critical_errors']} critical), {$p1['open_tickets']} open tickets.",
            "Pillar 2 (Hotfix): {$hfLine}. Stalled/failed: " . count($p2['stalled']) . ".",
            "Pillar 3 (Workforce): {$p3['agents_total']} agents ({$p3['agents_on_auto']} on auto), tasks queued={$p3['queued_tasks']}, processing={$p3['stuck_tasks']}, failed={$p3['failed_tasks']}.",
            "Router Health: " . (!empty($rParts) ? implode(' | ', $rParts) : 'default'),
        ]);
    }
}
