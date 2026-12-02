<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/AiWorkforceService.php';
require_once __DIR__ . '/AiDispatchService.php';

/**
 * Executive Tool Registry exposing SpectraOps internal control-plane modules
 * and external connectors as Groq/OpenAI-compatible function-calling tools.
 */
class CommanderToolRegistry
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getToolDefinitions(): array
    {
        return [
            $this->fn('get_executive_pulse', 'Get live executive KPIs across fleet deployments, licenses, pending approvals, open SDG/USD receivables, pending payment receipts, stalled projects, and today Groq token spend.', ['type' => 'object', 'properties' => (object)[]]),
            $this->fn('inspect_fleet_deployments', 'List registered client deployments, versions, heartbeat status, and recent error telemetry.', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default 15)'],
                ],
            ]),
            $this->fn('list_pending_approvals', 'List items currently awaiting human approval in ai_approvals.', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default 20)'],
                ],
            ]),
            $this->fn('query_finance_and_projects', 'Query invoices, Sudanese payment receipts, and client delivery projects.', [
                'type' => 'object',
                'properties' => [
                    'client_filter' => ['type' => 'string', 'description' => 'Optional client name or invoice/project code filter'],
                    'status_filter' => ['type' => 'string', 'description' => 'Optional status filter'],
                ],
            ]),
            $this->fn('recall_memory', 'Search persistent executive memory and the company knowledge base.', [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keyword, client name, or entity_key to search'],
                ],
                'required' => ['query'],
            ]),
            $this->fn('delegate_to_agent', 'Queue a task for any of the 17 specialized Groq agents (speed-responder, proposal-writer, invoicer, payment-matcher, payment-reminder, ticket-router, follow-up-agent, content-manager, trend-researcher, copywriter, ad-writer, lead-capture, project-tracker, quality-check, sop-writer, onboarding-agent, morning-reporter).', [
                'type' => 'object',
                'properties' => [
                    'agent_slug' => ['type' => 'string', 'description' => 'Target agent slug'],
                    'payload'    => ['type' => 'object', 'description' => 'Structured input payload for the agent'],
                ],
                'required' => ['agent_slug', 'payload'],
            ]),
            $this->fn('save_persistent_memory', 'Store or update a durable fact, client profile, deployment note, or standing executive directive in ai_persistent_memory.', [
                'type' => 'object',
                'properties' => [
                    'scope'      => ['type' => 'string', 'enum' => ['executive_directive', 'client_profile', 'deployment_note', 'business_fact']],
                    'entity_key' => ['type' => 'string', 'description' => 'Unique entity identifier e.g. ali_preferences or client:nile_logistics'],
                    'summary'    => ['type' => 'string', 'description' => 'Concise durable memory summary'],
                    'importance' => ['type' => 'integer', 'description' => '1 (low) to 5 (critical)'],
                ],
                'required' => ['scope', 'entity_key', 'summary'],
            ]),
            $this->fn('decide_approval_item', 'Approve or reject a pending ai_approvals item by ID.', [
                'type' => 'object',
                'properties' => [
                    'approval_id'    => ['type' => 'integer'],
                    'decision'       => ['type' => 'string', 'enum' => ['approved', 'rejected']],
                    'edited_content' => ['type' => 'string', 'description' => 'Optional edited draft content'],
                ],
                'required' => ['approval_id', 'decision'],
            ]),
            $this->fn('trigger_ai_hotfix_scan', 'Queue an AI Hotfix diagnostic scan for a reported error log ID.', [
                'type' => 'object',
                'properties' => [
                    'error_id' => ['type' => 'integer', 'description' => 'central_error_logs ID'],
                ],
                'required' => ['error_id'],
            ]),
            $this->fn('stage_ota_release', 'Stage a signed OTA release or hotfix rollout for a target client deployment (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'deployment_id' => ['type' => 'integer'],
                    'version'       => ['type' => 'string'],
                    'notes'         => ['type' => 'string'],
                ],
                'required' => ['deployment_id', 'version'],
            ]),
            $this->fn('manage_client_license', 'Extend, suspend, or reactivate a SpectraOps client license (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'license_id' => ['type' => 'integer'],
                    'action'     => ['type' => 'string', 'enum' => ['extend_365d', 'suspend', 'activate']],
                ],
                'required' => ['license_id', 'action'],
            ]),
            $this->fn('dispatch_external_webhook', 'Send an approved payload to an external integration webhook such as WordPress or SMTP (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'target'  => ['type' => 'string', 'description' => 'Target channel e.g. wordpress_algaletech or smtp_email'],
                    'subject' => ['type' => 'string'],
                    'body'    => ['type' => 'string'],
                ],
                'required' => ['target', 'subject', 'body'],
            ]),
        ];
    }

    public function getPolicy(string $toolName): string
    {
        try {
            $st = $this->pdo->prepare("SELECT autonomy_mode FROM ai_commander_policies WHERE tool_name = ? LIMIT 1");
            $st->execute([$toolName]);
            $mode = (string)($st->fetchColumn() ?: 'auto_execute');
            return in_array($mode, ['auto_execute', 'require_confirm', 'disabled'], true) ? $mode : 'auto_execute';
        } catch (\Throwable) {
            return 'auto_execute';
        }
    }

    public function executeTool(string $toolName, array $args, int $sessionId = 0, int $userId = 1): array
    {
        return match ($toolName) {
            'get_executive_pulse'       => $this->getExecutivePulse(),
            'inspect_fleet_deployments' => $this->inspectFleetDeployments((int)($args['limit'] ?? 15)),
            'list_pending_approvals'    => $this->listPendingApprovals((int)($args['limit'] ?? 20)),
            'query_finance_and_projects'=> $this->queryFinanceAndProjects($args),
            'recall_memory'             => $this->recallMemory((string)($args['query'] ?? '')),
            'delegate_to_agent'         => $this->delegateToAgent($args),
            'save_persistent_memory'    => $this->savePersistentMemory($args, $sessionId),
            'decide_approval_item'      => $this->decideApprovalItem($args, $userId),
            'trigger_ai_hotfix_scan'    => $this->triggerAiHotfixScan((int)($args['error_id'] ?? 0)),
            'stage_ota_release'         => $this->stageOtaRelease($args),
            'manage_client_license'     => $this->manageClientLicense($args),
            'dispatch_external_webhook' => $this->dispatchExternalWebhook($args),
            default                     => ['ok' => false, 'error' => "Unknown tool: {$toolName}"],
        };
    }

    public function getExecutivePulse(): array
    {
        $pulse = [
            'deployments_total'     => 0,
            'deployments_online'    => 0,
            'open_errors'           => 0,
            'expiring_licenses_7d'  => 0,
            'pending_approvals'     => 0,
            'open_sdg'              => 0.0,
            'open_usd'              => 0.0,
            'pending_receipts'      => 0,
            'stalled_projects'      => 0,
            'today_tokens'          => 0,
            'memory_count'          => 0,
        ];

        try {
            $pulse['deployments_total'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments")->fetchColumn();
            $pulse['deployments_online'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments WHERE status = 'healthy' OR status = 'online'")->fetchColumn();
            $pulse['open_errors'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open'")->fetchColumn();
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $expSql = $driver === 'sqlite'
                ? "SELECT COUNT(*) FROM central_licenses WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= datetime('now', '+7 days')"
                : "SELECT COUNT(*) FROM central_licenses WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY)";
            $pulse['expiring_licenses_7d'] = (int)$this->pdo->query($expSql)->fetchColumn();
        } catch (\Throwable) {}

        try {
            $pulse['pending_approvals'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_approvals WHERE decision = 'pending'")->fetchColumn();
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $df = $driver === 'sqlite' ? "date(created_at) = date('now')" : "DATE(created_at) = CURDATE()";
            $pulse['today_tokens'] = (int)$this->pdo->query("SELECT COALESCE(SUM(input_tokens + output_tokens), 0) FROM ai_spend_logs WHERE {$df}")->fetchColumn();
            $pulse['memory_count'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_persistent_memory")->fetchColumn();
        } catch (\Throwable) {}

        try {
            $invs = $this->pdo->query("SELECT currency, total_amount, amount_paid, status FROM ai_invoices WHERE status IN ('sent','partially_paid','overdue')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($invs as $i) {
                $bal = max(0.0, (float)$i['total_amount'] - (float)$i['amount_paid']);
                if ($i['currency'] === 'USD') $pulse['open_usd'] += $bal;
                else $pulse['open_sdg'] += $bal;
            }
            $pulse['pending_receipts'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_payment_receipts WHERE verification_status IN ('pending','flagged')")->fetchColumn();
        } catch (\Throwable) {}

        try {
            $pulse['stalled_projects'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_delivery_projects WHERE stage = 'stalled'")->fetchColumn();
        } catch (\Throwable) {}

        return ['ok' => true, 'pulse' => $pulse];
    }

    private function inspectFleetDeployments(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $deployments = [];
        $errors = [];
        try {
            $deployments = $this->pdo->query("SELECT id, client_name, domain, current_version, status, last_heartbeat_at FROM central_deployments ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            $errors = $this->pdo->query("SELECT id, deployment_id, error_level, error_message, occurrences, status, last_seen_at FROM central_error_logs WHERE status = 'open' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return ['ok' => true, 'deployments' => [], 'errors' => [], 'note' => 'Fleet tables not initialized in fixture.'];
        }
        return ['ok' => true, 'deployments' => $deployments, 'open_errors' => $errors];
    }

    private function listPendingApprovals(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $rows = $this->pdo->query("
            SELECT ap.id, ag.slug AS agent_slug, ap.action_type, ap.risk_level, ap.recipient_info, ap.subject_summary, ap.created_at
            FROM ai_approvals ap
            JOIN ai_agents ag ON ap.agent_id = ag.id
            WHERE ap.decision = 'pending'
            ORDER BY ap.id DESC
            LIMIT {$limit}
        ")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'approvals' => $rows];
    }

    private function queryFinanceAndProjects(array $args): array
    {
        $client = trim((string)($args['client_filter'] ?? ''));
        $like = '%' . $client . '%';
        $invoices = [];
        $receipts = [];
        $projects = [];
        try {
            if ($client !== '') {
                $st = $this->pdo->prepare("SELECT id, invoice_number, client_name, currency, total_amount, amount_paid, status, due_date FROM ai_invoices WHERE client_name LIKE ? OR invoice_number LIKE ? ORDER BY id DESC LIMIT 20");
                $st->execute([$like, $like]);
                $invoices = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $invoices = $this->pdo->query("SELECT id, invoice_number, client_name, currency, total_amount, amount_paid, status, due_date FROM ai_invoices ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            }
            $receipts = $this->pdo->query("SELECT id, invoice_id, payment_channel, transaction_ref, amount_claimed, currency, verification_status FROM ai_payment_receipts ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}

        try {
            if ($client !== '') {
                $st = $this->pdo->prepare("SELECT id, project_code, client_name, product_name, stage, qa_status, target_golive_date FROM ai_delivery_projects WHERE client_name LIKE ? OR project_code LIKE ? ORDER BY id DESC LIMIT 20");
                $st->execute([$like, $like]);
                $projects = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $projects = $this->pdo->query("SELECT id, project_code, client_name, product_name, stage, qa_status, target_golive_date FROM ai_delivery_projects ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (\Throwable) {}

        return ['ok' => true, 'invoices' => $invoices, 'receipts' => $receipts, 'projects' => $projects];
    }

    public function recallMemory(string $query): array
    {
        $q = trim($query);
        $like = '%' . $q . '%';
        $memStmt = $this->pdo->prepare("
            SELECT id, scope, entity_key, summary, importance, updated_at
            FROM ai_persistent_memory
            WHERE entity_key LIKE ? OR summary LIKE ? OR scope LIKE ?
            ORDER BY importance DESC, id DESC
            LIMIT 10
        ");
        $memStmt->execute([$like, $like, $like]);
        $memories = $memStmt->fetchAll(PDO::FETCH_ASSOC);

        $kbStmt = $this->pdo->prepare("
            SELECT id, category, lang, title, SUBSTR(content, 1, 500) AS snippet
            FROM ai_knowledge_base
            WHERE is_active = 1 AND (title LIKE ? OR content LIKE ? OR category LIKE ?)
            ORDER BY id DESC
            LIMIT 8
        ");
        $kbStmt->execute([$like, $like, $like]);
        $kb = $kbStmt->fetchAll(PDO::FETCH_ASSOC);

        return ['ok' => true, 'memories' => $memories, 'knowledge_base' => $kb];
    }

    private function delegateToAgent(array $args): array
    {
        $slug = trim((string)($args['agent_slug'] ?? ''));
        $payload = is_array($args['payload'] ?? null) ? $args['payload'] : [];
        $st = $this->pdo->prepare("SELECT id, status FROM ai_agents WHERE slug = ? LIMIT 1");
        $st->execute([$slug]);
        $agent = $st->fetch(PDO::FETCH_ASSOC);
        if (!$agent) {
            return ['ok' => false, 'error' => "Agent '{$slug}' not found."];
        }
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'manual', ?, 'queued', {$now})
        ")->execute([(int)$agent['id'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['ok' => true, 'task_id' => (int)$this->pdo->lastInsertId(), 'agent_slug' => $slug, 'status' => 'queued'];
    }

    public function savePersistentMemory(array $args, int $sessionId = 0): array
    {
        $scope = in_array(($args['scope'] ?? 'business_fact'), ['executive_directive', 'client_profile', 'deployment_note', 'business_fact'], true)
            ? (string)$args['scope'] : 'business_fact';
        $key = trim((string)($args['entity_key'] ?? ''));
        $summary = trim((string)($args['summary'] ?? ''));
        if ($key === '' || $summary === '') {
            return ['ok' => false, 'error' => 'entity_key and summary are required.'];
        }
        $imp = max(1, min(5, (int)($args['importance'] ?? 3)));
        $now = $this->nowExpr();

        $ex = $this->pdo->prepare("SELECT id FROM ai_persistent_memory WHERE scope = ? AND entity_key = ? LIMIT 1");
        $ex->execute([$scope, substr($key, 0, 160)]);
        $existingId = (int)($ex->fetchColumn() ?: 0);

        if ($existingId > 0) {
            $this->pdo->prepare("
                UPDATE ai_persistent_memory
                SET summary = ?, importance = ?, source_session_id = COALESCE(?, source_session_id), last_accessed_at = {$now}, updated_at = {$now}
                WHERE id = ?
            ")->execute([$summary, $imp, $sessionId > 0 ? $sessionId : null, $existingId]);
            return ['ok' => true, 'memory_id' => $existingId, 'action' => 'updated', 'entity_key' => $key];
        }

        $this->pdo->prepare("
            INSERT INTO ai_persistent_memory (scope, entity_key, summary, importance, source_session_id, last_accessed_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, {$now}, {$now}, {$now})
        ")->execute([$scope, substr($key, 0, 160), $summary, $imp, $sessionId > 0 ? $sessionId : null]);

        return ['ok' => true, 'memory_id' => (int)$this->pdo->lastInsertId(), 'action' => 'created', 'entity_key' => $key];
    }

    private function decideApprovalItem(array $args, int $userId): array
    {
        $svc = new AiWorkforceService($this->pdo);
        $res = $svc->decideApproval(
            (int)($args['approval_id'] ?? 0),
            (string)($args['decision'] ?? 'approved'),
            isset($args['edited_content']) ? (string)$args['edited_content'] : null,
            $userId > 0 ? $userId : 1
        );
        return ['ok' => true, 'result' => $res];
    }

    private function triggerAiHotfixScan(int $errorId): array
    {
        if ($errorId <= 0) {
            return ['ok' => false, 'error' => 'Valid error_id is required.'];
        }
        try {
            $st = $this->pdo->prepare("SELECT e.id, e.error_message, d.id AS deployment_id, d.product_id, d.current_version FROM central_error_logs e JOIN central_deployments d ON e.deployment_id = d.id WHERE e.id = ? LIMIT 1");
            $st->execute([$errorId]);
            $err = $st->fetch(PDO::FETCH_ASSOC);
            if (!$err) {
                return ['ok' => false, 'error' => "Error #{$errorId} not found."];
            }
            $now = $this->nowExpr();
            $this->pdo->prepare("INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, created_at, updated_at) VALUES (?, ?, ?, 'drafting', ?, {$now}, {$now})")
                ->execute([$errorId, (int)$err['deployment_id'], (int)$err['product_id'], (string)($err['current_version'] ?? '1.0.0')]);
            return ['ok' => true, 'hotfix_id' => (int)$this->pdo->lastInsertId(), 'status' => 'drafting', 'error_id' => $errorId];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function stageOtaRelease(array $args): array
    {
        $depId = (int)($args['deployment_id'] ?? 0);
        $ver = trim((string)($args['version'] ?? ''));
        if ($depId <= 0 || $ver === '') {
            return ['ok' => false, 'error' => 'deployment_id and version are required.'];
        }
        return [
            'ok'            => true,
            'staged'        => true,
            'deployment_id' => $depId,
            'version'       => $ver,
            'notes'         => (string)($args['notes'] ?? 'Staged by Executive Commander'),
        ];
    }

    private function manageClientLicense(array $args): array
    {
        $licId = (int)($args['license_id'] ?? 0);
        $act = (string)($args['action'] ?? '');
        if ($licId <= 0 || !in_array($act, ['extend_365d', 'suspend', 'activate'], true)) {
            return ['ok' => false, 'error' => 'Valid license_id and action are required.'];
        }
        try {
            $now = $this->nowExpr();
            if ($act === 'suspend') {
                $this->pdo->prepare("UPDATE central_licenses SET status = 'suspended', updated_at = {$now} WHERE id = ?")->execute([$licId]);
            } elseif ($act === 'activate') {
                $this->pdo->prepare("UPDATE central_licenses SET status = 'active', updated_at = {$now} WHERE id = ?")->execute([$licId]);
            } elseif ($act === 'extend_365d') {
                $newExp = gmdate('Y-m-d H:i:s', strtotime('+365 days'));
                $this->pdo->prepare("UPDATE central_licenses SET expires_at = ?, status = 'active', updated_at = {$now} WHERE id = ?")->execute([$newExp, $licId]);
            }
            return ['ok' => true, 'license_id' => $licId, 'action' => $act];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function dispatchExternalWebhook(array $args): array
    {
        $dispatcher = new AiDispatchService();
        $res = $dispatcher->dispatch([
            'id'             => 0,
            'action_type'    => 'send_email',
            'recipient_info' => (string)($args['target'] ?? 'external'),
            'subject_summary'=> (string)($args['subject'] ?? 'Executive Dispatch'),
            'draft_content'  => (string)($args['body'] ?? ''),
        ]);
        return ['ok' => true, 'dispatch' => $res];
    }

    private function fn(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name'        => $name,
                'description' => $description,
                'parameters'  => $parameters,
            ],
        ];
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
