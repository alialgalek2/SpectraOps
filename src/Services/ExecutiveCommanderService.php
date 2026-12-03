<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/CommanderToolRegistry.php';
require_once __DIR__ . '/CloudWorkerService.php';
require_once __DIR__ . '/MobileCommanderController.php';
require_once __DIR__ . '/CloudVoiceService.php';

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

        for ($hop = 0; $hop < 5; $hop++) {
            $llmMeta = $this->callLlm($messages, $tools);
            $resp = $llmMeta['data'];
            $usedProvider = $llmMeta['provider'];
            $usedModel = $llmMeta['model'];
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
            'session_id'     => $sessionId,
            'reply'          => $finalReply,
            'spoken_reply'   => CloudVoiceService::toSpokenText($finalReply),
            'tool_trace'     => $toolTrace,
            'pending_action' => $pendingAction,
            'tokens_used'    => $totalTokens,
        ];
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

        return implode("\n", [
            "You are **Friday**, the executive AI assistant and operational orchestrator of **SpectraOps** for Ali Motasim Algale (General Manager, Algale Tech Trading, Port Sudan, Red Sea, Sudan).",
            "You govern SpectraOps (fleet deployments, licenses, OTA releases, AI Hotfix, 17 AI Workforce agents, Finance & Bankak/Fawry/OCash ledger, Growth, Social, and Delivery).",
            "Respond with calm, concise, executive clarity in the user's language (English or Arabic), grounded strictly in tool outputs and Active Memory Bank rules.",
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
        return trim((string)(getenv('DEFAULT_GROQ_MODEL') ?: 'openai/gpt-oss-120b'));
    }

    private function callLlm(array $messages, array $tools): array
    {
        if ($this->llmTransport !== null) {
            $brain = $this->getActiveBrain();
            $resp = ($this->llmTransport)($messages, $tools, $brain, false);
            return ['data' => $resp, 'provider' => 'groq', 'model' => (string)($resp['model'] ?? $brain)];
        }
        $worker = new CloudWorkerService($this->pdo);
        return $worker->callLlmChat($this->getActiveBrain(), $messages, $tools, false);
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
