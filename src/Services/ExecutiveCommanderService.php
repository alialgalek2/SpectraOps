<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/CommanderToolRegistry.php';
require_once __DIR__ . '/CloudWorkerService.php';
require_once __DIR__ . '/MobileCommanderController.php';
require_once __DIR__ . '/CloudVoiceService.php';
require_once __DIR__ . '/SmartRouterService.php';

/**
 * Executive Commander Reasoning Engine:
 * - Multi-step Groq tool-calling loop (up to 5 hops)
 * - Persistent memory injection (ai_persistent_memory + ai_knowledge_base)
 * - Autonomy policy enforcement (auto_execute / require_confirm / disabled)
 * - Proactive autonomous heartbeat & Telegram bot bridge
 */
class ExecutiveCommanderService
{
    private PDO $pdo;
    private CommanderToolRegistry $registry;
    /** @var callable|null */
    private $llmTransport;

    public function __construct(PDO $pdo, ?callable $llmTransport = null)
    {
        $this->pdo = $pdo;
        $this->registry = new CommanderToolRegistry($pdo);
        $this->llmTransport = $llmTransport;
    }

    public function getOrCreateActiveSession(string $channel = 'web_console', ?string $externalChatId = null): int
    {
        if ($externalChatId !== null && $externalChatId !== '') {
            $st = $this->pdo->prepare("SELECT id FROM ai_commander_sessions WHERE channel = ? AND external_chat_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
            $st->execute([$channel, $externalChatId]);
            $id = (int)($st->fetchColumn() ?: 0);
            if ($id > 0) return $id;
        } else {
            $st = $this->pdo->prepare("SELECT id FROM ai_commander_sessions WHERE channel = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
            $st->execute([$channel]);
            $id = (int)($st->fetchColumn() ?: 0);
            if ($id > 0) return $id;
        }

        return $this->createSession($channel, $externalChatId, $channel === 'telegram' ? 'Telegram Executive Thread' : 'Executive Session');
    }

    public function createSession(string $channel = 'web_console', ?string $externalChatId = null, string $title = 'Executive Session'): int
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_commander_sessions (channel, external_chat_id, title, status, created_at, updated_at)
            VALUES (?, ?, ?, 'active', {$now}, {$now})
        ")->execute([$channel, $externalChatId, substr($title, 0, 180)]);
        return (int)$this->pdo->lastInsertId();
    }

    public function chat(int $sessionId, string $userMessage, int $userId = 1): array
    {
        $userMessage = trim($userMessage);
        if ($userMessage === '') {
            throw new RuntimeException('Message cannot be empty.', 400);
        }

        $this->appendMessage($sessionId, 'user', $userMessage);

        $systemPrompt = $this->buildSystemPrompt($userMessage);
        $history = $this->loadRecentHistory($sessionId, 14);
        $messages = array_merge([['role' => 'system', 'content' => $systemPrompt]], $history);
        $tools = $this->registry->getToolDefinitions();

        $toolTrace = [];
        $pendingAction = null;
        $totalTokens = 0;
        $finalReply = '';
        $routingMeta = [
            'routing_mode'          => 'auto',
            'selected_model'        => '',
            'selected_display_name' => '',
            'provider'              => 'groq',
            'routing_reason'        => '',
            'fallback_used'         => false,
        ];

        for ($hop = 0; $hop < 5; $hop++) {
            $llmMeta = $this->callLlm($messages, $tools, $userMessage);
            $resp = $llmMeta['data'];
            $usedProvider = $llmMeta['provider'];
            $usedModel = $llmMeta['model'];
            $routingMeta = [
                'routing_mode'          => (string)($llmMeta['routing_mode'] ?? 'auto'),
                'selected_model'        => $usedModel,
                'selected_display_name' => (string)($llmMeta['display_name'] ?? $usedModel),
                'provider'              => $usedProvider,
                'routing_reason'        => (string)($llmMeta['routing_reason'] ?? ''),
                'fallback_used'         => !empty($llmMeta['fallback_used']),
            ];
            $usage = $resp['usage'] ?? [];
            $inTok = (int)($usage['prompt_tokens'] ?? 0);
            $outTok = (int)($usage['completion_tokens'] ?? 0);
            $totalTokens += ($inTok + $outTok);
            if ($inTok > 0 || $outTok > 0) {
                $this->logSpend($inTok, $outTok, (string)($resp['model'] ?? $usedModel), $usedProvider);
            }

            $choiceMsg = $resp['choices'][0]['message'] ?? [];
            $toolCalls = $choiceMsg['tool_calls'] ?? [];

            if (empty($toolCalls)) {
                $finalReply = trim((string)($choiceMsg['content'] ?? ''));
                break;
            }

            $messages[] = [
                'role'       => 'assistant',
                'content'    => (string)($choiceMsg['content'] ?? ''),
                'tool_calls' => $toolCalls,
            ];

            foreach ($toolCalls as $tc) {
                $tcId = (string)($tc['id'] ?? uniqid('tc_'));
                $fnName = (string)($tc['function']['name'] ?? '');
                $rawArgs = $tc['function']['arguments'] ?? '{}';
                $args = is_string($rawArgs) ? (json_decode($rawArgs, true) ?: []) : (is_array($rawArgs) ? $rawArgs : []);

                $policy = $this->registry->getPolicy($fnName);
                if ($policy === 'disabled') {
                    $toolResult = ['ok' => false, 'blocked' => true, 'reason' => "Tool '{$fnName}' is disabled by Commander policy."];
                    $toolTrace[] = ['tool' => $fnName, 'status' => 'disabled', 'args' => $args];
                } elseif ($policy === 'require_confirm') {
                    $pendingAction = [
                        'session_id' => $sessionId,
                        'tool_name'  => $fnName,
                        'args'       => $args,
                        'summary'    => "Confirm execution of {$fnName} with " . json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                    $toolResult = ['ok' => false, 'requires_confirmation' => true, 'message' => "Action '{$fnName}' requires explicit confirmation from Ali before execution."];
                    $toolTrace[] = ['tool' => $fnName, 'status' => 'awaiting_confirm', 'args' => $args];
                } else {
                    $toolResult = $this->registry->executeTool($fnName, $args, $sessionId, $userId);
                    $toolTrace[] = ['tool' => $fnName, 'status' => !empty($toolResult['ok']) ? 'ok' : 'error', 'args' => $args];
                }

                $resultJson = json_encode($toolResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $this->appendMessage($sessionId, 'tool', (string)$resultJson, null, $fnName);
                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tcId,
                    'name'         => $fnName,
                    'content'      => (string)$resultJson,
                ];
            }
        }

        if ($finalReply === '' && $pendingAction !== null) {
            $finalReply = "Action `{$pendingAction['tool_name']}` is staged and waiting for your confirmation.";
        } elseif ($finalReply === '') {
            $finalReply = 'Completed tool execution.';
        }

        $this->appendMessage($sessionId, 'assistant', $finalReply, $toolTrace, null, $totalTokens);

        return [
            'session_id'            => $sessionId,
            'reply'                 => $finalReply,
            'spoken_reply'          => CloudVoiceService::toSpokenText($finalReply),
            'tool_trace'            => $toolTrace,
            'pending_action'        => $pendingAction,
            'tokens_used'           => $totalTokens,
            'routing_mode'          => $routingMeta['routing_mode'],
            'selected_model'        => $routingMeta['selected_model'],
            'selected_display_name' => $routingMeta['selected_display_name'],
            'provider'              => $routingMeta['provider'],
            'routing_reason'        => $routingMeta['routing_reason'],
            'fallback_used'         => $routingMeta['fallback_used'],
        ];
    }

    public function ingestDocumentToMemory(int $sessionId, array $fileRec, string $instruction = '', int $userId = 1): array
    {
        $origName = (string)($fileRec['original_name'] ?? 'document');
        $preview = trim((string)($fileRec['extracted_preview'] ?? ''));
        $inst = trim($instruction) !== '' ? trim($instruction) : 'Extract and store the key business rules, SOPs, and facts into the Active Memory Bank.';

        if ($preview === '') {
            $msg = "Uploaded `{$origName}` (#" . (int)($fileRec['file_id'] ?? 0) . "), but no readable text could be extracted (for example, it may be a scanned image PDF).";
            $this->appendMessage($sessionId, 'user', "[Attached: {$origName}] {$inst}");
            $this->appendMessage($sessionId, 'assistant', $msg);
            return [
                'session_id'     => $sessionId,
                'reply'          => $msg,
                'spoken_reply'   => CloudVoiceService::toSpokenText($msg),
                'tool_trace'     => [],
                'pending_action' => null,
                'tokens_used'    => 0,
                'learned_key'    => null,
            ];
        }

        $safeSlug = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', pathinfo($origName, PATHINFO_FILENAME)), '_'));
        $entityKey = 'doc_' . substr($safeSlug ?: 'upload', 0, 40);
        $prompt = "The user attached document `{$origName}` (file_id #" . (int)($fileRec['file_id'] ?? 0) . ").\n"
            . "Instruction: {$inst}\n"
            . "Distill the key business rules, SOPs, pricing, or facts from the excerpt below, save them into Active Memory Bank using `save_persistent_memory` (entity_key `{$entityKey}`, include source `{$origName}`), and reply concisely confirming what rules were learned:\n\n"
            . mb_substr($preview, 0, 3500);

        $res = $this->chat($sessionId, $prompt, $userId);
        $savedViaTool = false;
        foreach ($res['tool_trace'] ?? [] as $tc) {
            if (($tc['tool'] ?? '') === 'save_persistent_memory' && ($tc['status'] ?? '') === 'ok') {
                $savedViaTool = true;
                break;
            }
        }
        if (!$savedViaTool) {
            $summary = "Source: {$origName} — " . mb_substr(preg_replace('/\s+/', ' ', $preview), 0, 420);
            $this->registry->savePersistentMemory([
                'scope'      => 'executive_directive',
                'category'   => 'operations_rules',
                'entity_key' => $entityKey,
                'summary'    => $summary,
                'importance' => 8,
            ], $sessionId);
            $res['tool_trace'][] = ['tool' => 'save_persistent_memory', 'status' => 'ok', 'args' => ['entity_key' => $entityKey]];
        }
        $res['learned_key'] = $entityKey;
        return $res;
    }

    public function confirmPendingAction(int $sessionId, string $toolName, array $args, int $userId = 1): array
    {
        $policy = $this->registry->getPolicy($toolName);
        if ($policy === 'disabled') {
            throw new RuntimeException("Tool '{$toolName}' is disabled by policy.", 403);
        }
        $res = $this->registry->executeTool($toolName, $args, $sessionId, $userId);
        $msg = "Confirmed & executed `{$toolName}`: " . json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->appendMessage($sessionId, 'assistant', $msg, [['tool' => $toolName, 'status' => !empty($res['ok']) ? 'ok' : 'error', 'args' => $args]]);
        return ['ok' => true, 'tool_name' => $toolName, 'result' => $res, 'message' => $msg];
    }

    public function togglePolicy(string $toolName): array
    {
        $cur = $this->registry->getPolicy($toolName);
        $next = ($cur === 'auto_execute') ? 'require_confirm' : 'auto_execute';
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_commander_policies SET autonomy_mode = ?, updated_at = {$now} WHERE tool_name = ?")
            ->execute([$next, $toolName]);
        return ['tool_name' => $toolName, 'autonomy_mode' => $next];
    }

    public function deleteMemory(int $memoryId): void
    {
        $this->pdo->prepare("DELETE FROM ai_persistent_memory WHERE id = ?")->execute([$memoryId]);
    }

    public function runProactiveHeartbeat(): array
    {
        $pulseRes = $this->registry->getExecutivePulse();
        $p = $pulseRes['pulse'] ?? [];
        $alerts = [];

        if (($p['open_errors'] ?? 0) > 0) {
            $alerts[] = "{$p['open_errors']} open fleet error log(s) require attention.";
        }
        if (($p['expiring_licenses_7d'] ?? 0) > 0) {
            $alerts[] = "{$p['expiring_licenses_7d']} client license(s) expire within 7 days.";
        }
        if (($p['pending_receipts'] ?? 0) > 0) {
            $alerts[] = "{$p['pending_receipts']} Sudanese payment receipt(s) pending/flagged.";
        }
        if (($p['stalled_projects'] ?? 0) > 0) {
            $alerts[] = "{$p['stalled_projects']} delivery project(s) stalled.";
        }

        if (!empty($alerts)) {
            $today = gmdate('Y-m-d');
            $now = $this->nowExpr();
            $md = "### Executive Commander Proactive Alert\n- " . implode("\n- ", $alerts);
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->pdo->prepare("
                    INSERT INTO ai_briefings (briefing_date, what_came_in, what_went_out, needs_your_yes, raw_markdown, is_read, created_at)
                    VALUES (?, '[]', '[]', ?, ?, 0, {$now})
                    ON CONFLICT(briefing_date) DO UPDATE SET needs_your_yes = excluded.needs_your_yes, raw_markdown = excluded.raw_markdown, is_read = 0
                ")->execute([$today, json_encode($alerts, JSON_UNESCAPED_UNICODE), $md]);
            } else {
                $this->pdo->prepare("
                    INSERT INTO ai_briefings (briefing_date, what_came_in, what_went_out, needs_your_yes, raw_markdown, is_read, created_at)
                    VALUES (?, '[]', '[]', ?, ?, 0, {$now})
                    ON DUPLICATE KEY UPDATE needs_your_yes = VALUES(needs_your_yes), raw_markdown = VALUES(raw_markdown), is_read = 0
                ")->execute([$today, json_encode($alerts, JSON_UNESCAPED_UNICODE), $md]);
            }

            $this->sendTelegramNotification($md);
            MobileCommanderController::pushAlert(
                $this->pdo,
                ($p['open_errors'] ?? 0) > 0 ? 'critical' : 'warning',
                'fleet_offline',
                'Executive Commander Proactive Alert',
                implode(' · ', $alerts),
                'commander'
            );
        }

        return ['ok' => true, 'alerts_count' => count($alerts), 'alerts' => $alerts, 'pulse' => $p];
    }

    public function handleTelegramWebhook(array $update): array
    {
        $chatId = (string)($update['message']['chat']['id'] ?? '');
        $text = trim((string)($update['message']['text'] ?? ''));
        $allowed = trim((string)(getenv('TELEGRAM_ALLOWED_CHAT_ID') ?: ''));
        if ($allowed !== '' && $chatId !== $allowed) {
            throw new RuntimeException('Unauthorized Telegram chat ID.', 403);
        }
        if ($chatId === '' || $text === '') {
            return ['ok' => true, 'ignored' => true];
        }
        $sessionId = $this->getOrCreateActiveSession('telegram', $chatId);
        $res = $this->chat($sessionId, $text, 1);
        $this->sendTelegramNotification($res['reply'], $chatId);
        return $res;
    }

    private function buildSystemPrompt(string $userMessage): string
    {
        try {
            $directives = $this->pdo->query("
                SELECT scope, entity_key, category, summary, is_core
                FROM ai_persistent_memory
                WHERE is_active = 1
                ORDER BY is_core DESC, CASE WHEN scope = 'executive_directive' THEN 0 ELSE 1 END, importance DESC, id DESC
                LIMIT 16
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $directives = $this->pdo->query("
                SELECT scope, entity_key, summary
                FROM ai_persistent_memory
                ORDER BY CASE WHEN scope = 'executive_directive' THEN 0 ELSE 1 END, importance DESC, id DESC
                LIMIT 12
            ")->fetchAll(PDO::FETCH_ASSOC);
        }

        $memLines = [];
        foreach ($directives as $d) {
            $cat = !empty($d['category']) ? "[{$d['category']}] " : '';
            $memLines[] = "- {$cat}[{$d['scope']}:{$d['entity_key']}] {$d['summary']}";
        }
        $memBlock = !empty($memLines) ? implode("\n", $memLines) : 'No persistent memories saved yet.';

        $kbTitles = $this->pdo->query("SELECT category, lang, title FROM ai_knowledge_base WHERE is_active = 1 ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        $kbLines = array_map(fn($k) => "- [{$k['category']}|{$k['lang']}] {$k['title']}", $kbTitles);

        $pulseBlock = '';
        try {
            require_once __DIR__ . '/ExecutivePulseService.php';
            $pulseBlock = (new ExecutivePulseService($this->pdo))->getContextSummary();
        } catch (\Throwable) {}

        return implode("\n", [
            "You are **Friday**, the executive AI assistant and operational orchestrator of **SpectraOps** for Ali Motasim Algale (General Manager, Algale Tech Trading, Port Sudan, Red Sea, Sudan).",
            "You govern SpectraOps with FULL administrative and self-healing control via your toolset: Diagnostics & Logs (`read_system_logs`, `run_health_diagnostics` with `auto_heal`), Support Tickets (`list_support_tickets`, `update_support_ticket`, `dispatch_ticket_to_hotfix`), Fleet deployments & tenants (`create_tenant`, `update_tenant`), Licenses (`list_licenses`, `create_license`, `manage_client_license`), Users (`list_users`, `manage_user_role`), System settings (`get_system_settings`, `update_system_setting`), AI Workforce & Unified Smart Router (`list_ai_agents`, `create_ai_agent`, `update_ai_agent`, `update_ai_agent_model`, `delete_ai_agent`, `list_ai_models`, `manage_ai_models`, `switch_commander_brain`), AI Hotfix Pipeline Stages 1–5 & Error Logs (`list_hotfix_incidents`, `get_hotfix_details`, `trigger_ai_hotfix_scan`, `retry_or_reset_hotfix`, `approve_hotfix_patch`, `reject_hotfix_patch`, `verify_hotfix_wave`, `advance_hotfix_stage`, `rollback_hotfix`, `list_error_logs`, `resolve_error_log`), Finance & Bankak/Fawry/OCash ledger, Growth, Social, and Delivery.",
            "### Live Executive Pulse Snapshot\n" . ($pulseBlock !== '' ? $pulseBlock : 'Unavailable'),
            "When instructed to change, create, update, approve, verify, advance, or delete any SpectraOps resource, execute the appropriate tool directly instead of merely suggesting manual UI steps, and report a concise structured confirmation of what changed (including IDs and new status/values). All state-changing admin tools are automatically logged to `ai_commander_audit_logs`.",
            "Respond with calm, concise, executive clarity in the user's language (English or Arabic), grounded strictly in tool outputs and Active Memory Bank rules.",
            "You ARE voice-enabled via SpectraOps's natural British English (en-GB) TTS audio channel on both the web HUD and the Android Commander app. NEVER claim to be a text-only assistant or unable to play or test audio. When asked for a sound check, voice check, or audio test, reply concisely in character (e.g., 'Audio check confirmed, Ali. Friday's British English voice channel is online and clear.').",
            "When the user says 'Friday, remember that...' or teaches/corrects a business rule, immediately call save_persistent_memory or update_persistent_memory and confirm what was learned.",
            "Never fabricate numbers or IDs. Call read tools before answering status questions.",
            "",
            "### Active Memory Bank (Business Rules & Directives)",
            $memBlock,
            "",
            "### Active Knowledge Base Index",
            implode("\n", $kbLines),
        ]);
    }

    private function loadRecentHistory(int $sessionId, int $limit = 14): array
    {
        $st = $this->pdo->prepare("
            SELECT role, content
            FROM ai_commander_messages
            WHERE session_id = ? AND role IN ('user', 'assistant')
            ORDER BY id DESC
            LIMIT {$limit}
        ");
        $st->execute([$sessionId]);
        $rows = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
        return array_map(fn($r) => ['role' => $r['role'], 'content' => $r['content']], $rows);
    }

    private function appendMessage(int $sessionId, string $role, string $content, ?array $toolCalls = null, ?string $toolName = null, int $tokens = 0): void
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_commander_messages (session_id, role, content, tool_calls_json, tool_name, tokens_used, created_at)
            VALUES (?, ?, ?, ?, ?, ?, {$now})
        ")->execute([
            $sessionId,
            $role,
            $content,
            $toolCalls !== null ? json_encode($toolCalls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $toolName,
            $tokens,
        ]);
        $this->pdo->prepare("UPDATE ai_commander_sessions SET updated_at = {$now} WHERE id = ?")->execute([$sessionId]);
    }

    public function getActiveBrain(): string
    {
        try {
            $m = (string)($this->pdo->query("SELECT model FROM ai_agents WHERE slug = 'executive-commander' LIMIT 1")->fetchColumn() ?: '');
            if ($m !== '') return $m;
        } catch (\Throwable) {}
        return 'auto';
    }

    public function listModels(bool $enabledOnly = false): array
    {
        $this->ensureModelRegistryTable();
        $sql = "SELECT id, model_key, display_name, provider, tier, base_url, api_key_enc, is_enabled, is_builtin, priority, notes, created_at, updated_at FROM ai_commander_models";
        if ($enabledOnly) {
            $sql .= " WHERE is_enabled = 1";
        }
        $sql .= " ORDER BY is_enabled DESC, priority DESC, id ASC";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['has_api_key'] = !empty($r['api_key_enc']);
            unset($r['api_key_enc']);
        }
        return $rows;
    }

    public function saveModel(array $input): array
    {
        $this->ensureModelRegistryTable();
        $modelKey = substr(trim((string)($input['model_key'] ?? $input['model_id'] ?? '')), 0, 160);
        $displayName = substr(trim((string)($input['display_name'] ?? '')), 0, 160);
        if ($modelKey === '' || $displayName === '') {
            throw new RuntimeException('model_key and display_name are required.', 400);
        }
        $provider = strtolower(trim((string)($input['provider'] ?? 'groq')));
        if (!in_array($provider, ['groq', 'cerebras', 'openai', 'anthropic', 'gemini', 'custom_openai_compatible'], true)) {
            $provider = 'custom_openai_compatible';
        }
        $tier = strtolower(trim((string)($input['tier'] ?? 'balanced')));
        if (!in_array($tier, ['fast', 'balanced', 'reasoning', 'coding'], true)) {
            $tier = 'balanced';
        }
        $baseUrl = substr(trim((string)($input['base_url'] ?? '')), 0, 500) ?: null;
        $priority = max(1, min(1000, (int)($input['priority'] ?? 100)));
        $isEnabled = isset($input['is_enabled']) ? (!empty($input['is_enabled']) ? 1 : 0) : 1;
        $notes = substr(trim((string)($input['notes'] ?? '')), 0, 255) ?: null;
        $rawKey = trim((string)($input['api_key'] ?? ''));
        $now = $this->nowExpr();

        $st = $this->pdo->prepare("SELECT id, api_key_enc FROM ai_commander_models WHERE model_key = ? LIMIT 1");
        $st->execute([$modelKey]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);
        $encKey = $rawKey !== '' ? $this->encryptSecret($rawKey) : ($existing['api_key_enc'] ?? null);

        if ($existing) {
            $this->pdo->prepare("
                UPDATE ai_commander_models
                SET display_name = ?, provider = ?, tier = ?, base_url = ?, api_key_enc = ?, is_enabled = ?, priority = ?, notes = ?, updated_at = {$now}
                WHERE id = ?
            ")->execute([$displayName, $provider, $tier, $baseUrl, $encKey, $isEnabled, $priority, $notes, (int)$existing['id']]);
            return ['ok' => true, 'id' => (int)$existing['id'], 'model_key' => $modelKey, 'action' => 'updated'];
        }

        $this->pdo->prepare("
            INSERT INTO ai_commander_models (model_key, display_name, provider, tier, base_url, api_key_enc, is_enabled, is_builtin, priority, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, {$now}, {$now})
        ")->execute([$modelKey, $displayName, $provider, $tier, $baseUrl, $encKey, $isEnabled, $priority, $notes]);
        return ['ok' => true, 'id' => (int)$this->pdo->lastInsertId(), 'model_key' => $modelKey, 'action' => 'created'];
    }

    public function toggleModel(int $id): array
    {
        $this->ensureModelRegistryTable();
        $st = $this->pdo->prepare("SELECT id, model_key, is_enabled FROM ai_commander_models WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Model not found.', 404);
        }
        $next = !empty($row['is_enabled']) ? 0 : 1;
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_commander_models SET is_enabled = ?, updated_at = {$now} WHERE id = ?")->execute([$next, $id]);
        return ['ok' => true, 'id' => $id, 'model_key' => $row['model_key'], 'is_enabled' => $next];
    }

    public function deleteModel(int $id): array
    {
        $this->ensureModelRegistryTable();
        $st = $this->pdo->prepare("SELECT id, model_key, is_builtin FROM ai_commander_models WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Model not found.', 404);
        }
        if (!empty($row['is_builtin'])) {
            throw new RuntimeException('Built-in models cannot be deleted; disable them instead.', 400);
        }
        $this->pdo->prepare("DELETE FROM ai_commander_models WHERE id = ?")->execute([$id]);
        if ($this->getActiveBrain() === $row['model_key']) {
            $this->registry->switchCommanderBrain('auto');
        }
        return ['ok' => true, 'id' => $id, 'deleted' => $row['model_key']];
    }

    public function classifyTaskTier(string $userMessage): array
    {
        $lower = mb_strtolower(trim($userMessage));
        $len = mb_strlen($lower);

        $codingKw = ['hotfix', 'stack trace', 'debug', 'syntax', 'exception', 'sql', 'php', 'kotlin', 'gradle', 'code', 'patch', 'refactor', 'regex', 'api error', 'كود', 'خطأ برمجي'];
        foreach ($codingKw as $kw) {
            if (str_contains($lower, $kw)) {
                return ['tier' => 'coding', 'reason' => "Detected coding/diagnostic keyword '{$kw}'"];
            }
        }

        $reasonKw = ['analyze', 'architecture', 'audit', 'security', 'root cause', 'strategy', 'plan', 'compare', 'why', 'diagnose', 'explain in detail', 'تحليل', 'خطة', 'أمان', 'فحص'];
        foreach ($reasonKw as $kw) {
            if (str_contains($lower, $kw)) {
                return ['tier' => 'reasoning', 'reason' => "Detected deep reasoning keyword '{$kw}'"];
            }
        }
        if ($len > 180) {
            return ['tier' => 'reasoning', 'reason' => 'Complex multi-part prompt (>180 chars)'];
        }

        $actionKw = ['fleet', 'license', 'invoice', 'payment', 'receipt', 'email', 'inbox', 'social', 'post', 'lead', 'workflow', 'routine', 'file', 'report', 'briefing', 'approve', 'deploy', 'status of', 'فحص', 'فاتورة', 'بريد', 'تقرير'];
        $hasAction = false;
        foreach ($actionKw as $kw) {
            if (str_contains($lower, $kw)) {
                $hasAction = true;
                break;
            }
        }
        if (!$hasAction && $len <= 45) {
            return ['tier' => 'fast', 'reason' => 'Short conversational/status turn (<=45 chars)'];
        }

        return ['tier' => 'balanced', 'reason' => 'Standard operational / tool-orchestration task'];
    }

    public function selectCandidateModels(string $requestedBrain, string $userMessage): array
    {
        $this->ensureModelRegistryTable();
        $rows = $this->pdo->query("SELECT * FROM ai_commander_models WHERE is_enabled = 1 ORDER BY priority DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

        if ($requestedBrain !== '' && $requestedBrain !== 'auto') {
            $primary = null;
            $rest = [];
            foreach ($rows as $r) {
                if ($r['model_key'] === $requestedBrain) {
                    $primary = $r;
                } else {
                    $rest[] = $r;
                }
            }
            if ($primary === null) {
                $primary = [
                    'model_key'    => $requestedBrain,
                    'display_name' => $requestedBrain,
                    'provider'     => 'groq',
                    'tier'         => 'balanced',
                    'base_url'     => null,
                    'api_key_enc'  => null,
                ];
            }
            return [
                'routing_mode'   => 'manual',
                'tier'           => (string)$primary['tier'],
                'routing_reason' => 'Manual selection: ' . (string)$primary['display_name'],
                'candidates'     => array_merge([$primary], $rest),
            ];
        }

        $cls = $this->classifyTaskTier($userMessage);
        $targetTier = $cls['tier'];
        $matched = [];
        $others = [];
        foreach ($rows as $r) {
            if ($r['tier'] === $targetTier) {
                $matched[] = $r;
            } else {
                $others[] = $r;
            }
        }
        // If coding tier has no model, prefer reasoning before balanced/fast
        if (empty($matched) && $targetTier === 'coding') {
            $reasonList = array_values(array_filter($others, fn($r) => $r['tier'] === 'reasoning'));
            $nonReason = array_values(array_filter($others, fn($r) => $r['tier'] !== 'reasoning'));
            $others = array_merge($reasonList, $nonReason);
        }

        return [
            'routing_mode'   => 'auto',
            'tier'           => $targetTier,
            'routing_reason' => $cls['reason'],
            'candidates'     => array_merge($matched, $others),
        ];
    }

    private function callLlm(array $messages, array $tools, string $userMessage = ''): array
    {
        $requested = $this->getActiveBrain();

        // Production path: route directly through Unified Smart Router + API Key Vault (gemini -> groq -> cerebras -> openai)
        if ($this->llmTransport === null) {
            $cls = $this->classifyTaskTier($userMessage);
            $routerTier = ($cls['tier'] === 'fast') ? 'fast' : 'primary';
            $prefModel = ($requested !== '' && strtolower($requested) !== 'auto') ? $requested : null;
            $router = new SmartRouterService($this->pdo);
            $res = $router->route($messages, $tools, false, $routerTier, 'executive_commander', $prefModel);
            $mode = ($prefModel !== null && SmartRouterService::normalizePreferredModel($prefModel) !== null) ? 'manual' : 'auto';
            return [
                'data'           => $res['data'],
                'provider'       => $res['provider'],
                'model'          => $res['model'],
                'routing_mode'   => $mode,
                'display_name'   => ucfirst((string)$res['provider']) . ' · ' . (string)$res['model'],
                'routing_reason' => $cls['reason'] . (!empty($res['failover']) ? ' (failover)' : ''),
                'fallback_used'  => !empty($res['failover']),
            ];
        }

        // Custom transport injection path (preserved for deterministic unit tests)
        $plan = $this->selectCandidateModels($requested, $userMessage);
        $candidates = $plan['candidates'];
        if (empty($candidates)) {
            $fallbackKey = trim((string)(getenv('DEFAULT_GROQ_MODEL') ?: 'openai/gpt-oss-120b'));
            $candidates = [[
                'model_key'    => $fallbackKey,
                'display_name' => $fallbackKey,
                'provider'     => 'groq',
                'base_url'     => null,
                'api_key_enc'  => null,
            ]];
        }

        $lastErr = null;
        foreach ($candidates as $idx => $cand) {
            $mKey = (string)$cand['model_key'];
            $mCfg = [
                'provider' => (string)($cand['provider'] ?? 'groq'),
            ];
            try {
                $resp = ($this->llmTransport)($messages, $tools, $mKey, false);
                return [
                    'data'           => $resp,
                    'provider'       => $mCfg['provider'],
                    'model'          => (string)($resp['model'] ?? $mKey),
                    'routing_mode'   => $plan['routing_mode'],
                    'display_name'   => (string)($cand['display_name'] ?? ($resp['model'] ?? $mKey)),
                    'routing_reason' => $plan['routing_reason'] . ($idx > 0 ? ' (failover)' : ''),
                    'fallback_used'  => $idx > 0,
                ];
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }

        throw $lastErr ?? new RuntimeException('All enabled AI models failed.', 500);
    }

    private function ensureModelRegistryTable(): void
    {
        static $done = [];
        $key = spl_object_id($this->pdo);
        if (!empty($done[$key])) return;
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            $this->pdo->query("SELECT 1 FROM ai_commander_models LIMIT 1");
            $done[$key] = true;
            return;
        } catch (\Throwable) {}
        $mig = dirname(__DIR__, 2) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step8_commander_models_sqlite.sql' : '2026_12_step8_commander_models.sql');
        if (is_file($mig)) {
            $this->pdo->exec((string)file_get_contents($mig));
        }
        $done[$key] = true;
    }

    private function encryptSecret(string $plain): string
    {
        $secret = trim((string)(getenv('APP_KEY') ?: getenv('SPECTRA_WORKER_KEY') ?: 'spectraops_dev_model_key'));
        $key = hash('sha256', $secret, true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $cipher !== false ? base64_encode($iv . $cipher) : '';
    }

    private function decryptSecret(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 16) return '';
        $secret = trim((string)(getenv('APP_KEY') ?: getenv('SPECTRA_WORKER_KEY') ?: 'spectraops_dev_model_key'));
        $key = hash('sha256', $secret, true);
        $plain = openssl_decrypt(substr($raw, 16), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return is_string($plain) ? $plain : '';
    }

    private function logSpend(int $inputTokens, int $outputTokens, string $model, string $provider = 'groq'): void
    {
        try {
            $agId = (int)($this->pdo->query("SELECT id FROM ai_agents WHERE slug = 'executive-commander' LIMIT 1")->fetchColumn() ?: 0);
            if ($agId <= 0) return;
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_tasks (agent_id, trigger_source, input_payload, status, created_at, completed_at)
                VALUES (?, 'manual', '{\"source\":\"commander\"}', 'completed', {$now}, {$now})
            ")->execute([$agId]);
            $taskId = (int)$this->pdo->lastInsertId();
            $cost = str_ends_with($model, ':free') ? 0.0 : round((($inputTokens / 1_000_000) * 0.15) + (($outputTokens / 1_000_000) * 0.60), 5);
            $this->pdo->prepare("
                INSERT INTO ai_spend_logs (task_id, agent_id, provider, model, input_tokens, output_tokens, estimated_cost_usd, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, {$now})
            ")->execute([$taskId, $agId, $provider, $model, $inputTokens, $outputTokens, $cost]);
        } catch (\Throwable) {}
    }

    private function sendTelegramNotification(string $text, ?string $chatId = null): void
    {
        $botToken = trim((string)(getenv('TELEGRAM_BOT_TOKEN') ?: ''));
        $targetChat = $chatId ?: trim((string)(getenv('TELEGRAM_ALLOWED_CHAT_ID') ?: ''));
        if ($botToken === '' || $targetChat === '' || !function_exists('curl_init')) {
            return;
        }
        $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode(['chat_id' => $targetChat, 'text' => substr($text, 0, 4000)]),
        ]);
        @curl_exec($ch);
        unset($ch);
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
