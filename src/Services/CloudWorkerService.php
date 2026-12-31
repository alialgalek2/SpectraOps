<?php
declare(strict_types=1);

namespace FleetHub\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

require_once __DIR__ . '/AiWorkforceService.php';
require_once __DIR__ . '/ExecutiveCommanderService.php';
require_once __DIR__ . '/SocialMediaService.php';
require_once __DIR__ . '/SmartRouterService.php';
require_once __DIR__ . '/ApiKeyVaultService.php';

/**
 * Native 24/7 Cloud PHP Worker & Cron Engine:
 * - Multi-provider LLM client (Groq primary, OpenAI & Gemini support)
 * - Lock-guarded atomic task queue processor
 * - CAT (Africa/Khartoum) built-in sweeps & natural-language workflows
 */
class CloudWorkerService
{
    private PDO $pdo;
    /** @var callable|null */
    private $llmTransport;

    private const PRICING = [
        'openai/gpt-oss-120b'     => ['in' => 0.15, 'out' => 0.60],
        'openai/gpt-oss-20b'      => ['in' => 0.075, 'out' => 0.30],
        'qwen/qwen3.8-27b'        => ['in' => 0.80, 'out' => 4.00],
        'llama-3.3-70b-versatile' => ['in' => 0.59, 'out' => 0.79],
    ];

    public function __construct(PDO $pdo, ?callable $llmTransport = null)
    {
        $this->pdo = $pdo;
        $this->llmTransport = $llmTransport;
    }

    public function callLlmChat(string $model, array $messages, ?array $tools = null, bool $jsonMode = false, array $modelConfig = []): array
    {
        $providerHint = strtolower(trim((string)($modelConfig['provider'] ?? '')));
        if ($this->llmTransport !== null) {
            $resp = ($this->llmTransport)($messages, $tools ?? [], $model, $jsonMode);
            $provider = $providerHint !== '' ? $providerHint : 'groq';
            return ['data' => $resp, 'provider' => $provider, 'model' => $model];
        }

        $customUrl = trim((string)($modelConfig['base_url'] ?? ''));
        $customKey = trim((string)($modelConfig['api_key'] ?? ''));
        if ($providerHint === '') {
            $providerHint = $this->inferProviderFromModel($model);
        }

        if ($customKey === '' && in_array($providerHint, ApiKeyVaultService::PROVIDERS, true)) {
            $usable = (new ApiKeyVaultService($this->pdo))->getUsableKeysForProvider($providerHint);
            if (!empty($usable)) {
                $customKey = (string)$usable[0]['key'];
                if ($customUrl === '' && !empty($usable[0]['base_url'])) {
                    $customUrl = (string)$usable[0]['base_url'];
                }
            }
        }

        if (in_array($providerHint, ['openai', 'gemini', 'cerebras', 'custom_openai_compatible'], true)) {
            $defaultBase = match ($providerHint) {
                'gemini'   => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'cerebras' => 'https://api.cerebras.ai/v1',
                'openai'   => 'https://api.openai.com/v1',
                default    => '',
            };
            $base = rtrim($customUrl !== '' ? $customUrl : $defaultBase, '/');
            if ($base === '') {
                throw new RuntimeException("Base URL is required for custom_openai_compatible model '{$model}'.", 400);
            }
            $envKey = match ($providerHint) {
                'gemini'   => $this->env('GEMINI_API_KEY'),
                'cerebras' => $this->env('CEREBRAS_API_KEY'),
                'openai'   => $this->env('OPENAI_API_KEY'),
                default    => $this->env('GROQ_API_KEY'),
            };
            $key = $customKey !== '' ? $customKey : $envKey;
            $endpoint = str_ends_with($base, '/chat/completions') ? $base : "{$base}/chat/completions";
            $data = $this->postChatCompletion($endpoint, $key, $model, $messages, $tools, $jsonMode);
            return ['data' => $data, 'provider' => $providerHint, 'model' => $model];
        }

        if ($providerHint === 'anthropic') {
            $key = $customKey !== '' ? $customKey : $this->env('ANTHROPIC_API_KEY');
            if ($customUrl !== '') {
                $base = rtrim($customUrl, '/');
                $endpoint = str_ends_with($base, '/chat/completions') ? $base : "{$base}/chat/completions";
                $data = $this->postChatCompletion($endpoint, $key, $model, $messages, $tools, $jsonMode);
                return ['data' => $data, 'provider' => 'anthropic', 'model' => $model];
            }
            $data = $this->postAnthropicCompletion($key, $model, $messages);
            return ['data' => $data, 'provider' => 'anthropic', 'model' => $model];
        }

        $groqBase = rtrim($customUrl !== '' ? $customUrl : $this->env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'), '/');
        $groqKey = $customKey !== '' ? $customKey : $this->env('GROQ_API_KEY');
        try {
            $data = $this->postChatCompletion(
                "{$groqBase}/chat/completions",
                $groqKey,
                $model,
                $messages,
                $tools,
                $jsonMode
            );
            return ['data' => $data, 'provider' => 'groq', 'model' => $model];
        } catch (RuntimeException $e) {
            throw $e;
        }
    }

    public function processQueue(int $maxTasks = 8, string $runSource = 'cpanel_cli'): array
    {
        $start = microtime(true);
        $lockFile = dirname(__DIR__, 2) . '/storage/logs/cloud_worker.lock';
        if (!$this->acquireLock($lockFile, 180)) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'Worker lock active'];
        }

        $claimed = 0;
        $completed = 0;
        $failed = 0;
        $errors = [];
        $svc = new AiWorkforceService($this->pdo);

        try {
            for ($i = 0; $i < $maxTasks; $i++) {
                $job = $svc->claimNextTask();
                if (!$job || empty($job['task']['id'])) {
                    break;
                }
                $claimed++;
                $taskId = (int)$job['task']['id'];
                $agent = $job['agent'] ?? [];
                $model = (string)($agent['model'] ?? $this->env('DEFAULT_GROQ_MODEL', 'openai/gpt-oss-120b'));

                try {
                    [$sysPrompt, $userPrompt] = $this->buildTaskPrompts($job);
                    $res = $this->callTaskLlmWithFailover($model, [
                        ['role' => 'system', 'content' => $sysPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ]);

                    $data = $res['data'];
                    $rawText = trim((string)($data['choices'][0]['message']['content'] ?? ''));
                    $decoded = json_decode($rawText, true);
                    $outputJson = is_array($decoded) ? $decoded : ['draft_body' => $rawText, 'parse_warning' => 'Fallback raw text'];

                    $inTok = (int)($data['usage']['prompt_tokens'] ?? 0);
                    $outTok = (int)($data['usage']['completion_tokens'] ?? 0);

                    $svc->completeTask($taskId, [
                        'output_payload'     => $outputJson,
                        'provider'           => $res['provider'],
                        'model'              => $res['model'],
                        'input_tokens'       => $inTok,
                        'output_tokens'      => $outTok,
                        'estimated_cost_usd' => $this->estimateCost($res['model'], $inTok, $outTok),
                    ]);
                    $completed++;
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = "Task #{$taskId}: " . $e->getMessage();
                    $svc->failTask($taskId, $e->getMessage());
                }
            }
        } finally {
            @unlink($lockFile);
        }

        $durationMs = (int)round((microtime(true) - $start) * 1000);
        $this->recordRun($runSource, $claimed, $completed, $failed, null, $durationMs, $failed > 0 && $completed === 0 ? 'failed' : 'completed', $errors ? implode('; ', $errors) : null);

        return [
            'ok'              => true,
            'run_source'      => $runSource,
            'tasks_claimed'   => $claimed,
            'tasks_completed' => $completed,
            'tasks_failed'    => $failed,
            'duration_ms'     => $durationMs,
        ];
    }

    public function triggerImmediateTick(): array
    {
        return $this->processQueue(2, 'instant_webhook');
    }

    public function runDueSchedules(?DateTimeImmutable $nowCat = null): array
    {
        $tz = new DateTimeZone('Africa/Khartoum');
        $nowCat = $nowCat ? $nowCat->setTimezone($tz) : new DateTimeImmutable('now', $tz);
        $today = $nowCat->format('Y-m-d');
        $hm = $nowCat->format('H:i');
        $dow = (int)$nowCat->format('w'); // 0=Sun..6=Sat

        $svc = new AiWorkforceService($this->pdo);
        $cmd = new ExecutiveCommanderService($this->pdo, $this->llmTransport);
        $triggered = [];

        // Built-in scheduled sweeps
        if ($hm >= '07:30' && !$this->ranOnDate('morning_briefing', $today, $tz)) {
            $svc->triggerBriefing('cron_730am');
            $this->markCronState('morning_briefing', 'queued');
            $triggered[] = 'morning_briefing';
        }
        if ($hm >= '09:00' && !$this->ranOnDate('collections_sweep', $today, $tz)) {
            $svc->runCollectionsSweep();
            $this->markCronState('collections_sweep', 'ok');
            $triggered[] = 'collections_sweep';
        }
        if ($dow === 1 && $hm >= '08:00' && !$this->ranOnDate('marketing_sweep', $today, $tz)) {
            $svc->runMarketingSweep();
            $this->markCronState('marketing_sweep', 'ok');
            $triggered[] = 'marketing_sweep';
        }
        if ($hm >= '10:00' && !$this->ranOnDate('delivery_sweep', $today, $tz)) {
            $svc->runDeliverySweep();
            $this->markCronState('delivery_sweep', 'ok');
            $triggered[] = 'delivery_sweep';
        }
        if ($this->hoursSince('commander_heartbeat', $nowCat) >= 4.0) {
            $cmd->runProactiveHeartbeat();
            $this->markCronState('commander_heartbeat', 'ok');
            $triggered[] = 'commander_heartbeat';
        }

        // User-created natural-language workflows
        $wfRan = [];
        $workflows = $this->pdo->query("SELECT * FROM ai_commander_workflows WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($workflows as $wf) {
            if (!$this->isWorkflowDue($wf, $nowCat)) {
                continue;
            }
            try {
                $sid = $cmd->getOrCreateActiveSession('autonomous_heartbeat');
                $res = $cmd->chat($sid, "[Scheduled Workflow: {$wf['name']}]\n{$wf['instruction_prompt']}", 1);
                $summary = mb_substr(trim((string)($res['reply'] ?? 'Executed')), 0, 500);
                $nowExpr = $this->nowExpr();
                $this->pdo->prepare("UPDATE ai_commander_workflows SET last_run_at = {$nowExpr}, last_result_summary = ? WHERE id = ?")
                    ->execute([$summary, (int)$wf['id']]);
                $wfRan[] = (int)$wf['id'];
            } catch (\Throwable $e) {
                $nowExpr = $this->nowExpr();
                $this->pdo->prepare("UPDATE ai_commander_workflows SET last_run_at = {$nowExpr}, last_result_summary = ? WHERE id = ?")
                    ->execute(['Error: ' . mb_substr($e->getMessage(), 0, 300), (int)$wf['id']]);
            }
        }
        if (!empty($wfRan)) {
            $this->markCronState('custom_workflows', 'ran:' . implode(',', $wfRan));
            $triggered[] = 'custom_workflows(' . count($wfRan) . ')';
        }

        try {
            $socRes = (new SocialMediaService($this->pdo))->publishDueScheduledPosts();
            if (($socRes['published_count'] ?? 0) > 0) {
                $triggered[] = 'social_posts(' . $socRes['published_count'] . ')';
            }
        } catch (\Throwable) {}

        return ['ok' => true, 'triggered' => $triggered, 'workflows_ran' => $wfRan];
    }

    public function getStatus(): array
    {
        $lastRun = null;
        $queued = 0;
        $activeWf = 0;
        try {
            $lastRun = $this->pdo->query("SELECT * FROM ai_cloud_worker_runs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
            $queued = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'queued'")->fetchColumn();
            $activeWf = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_commander_workflows WHERE is_active = 1")->fetchColumn();
        } catch (\Throwable) {}

        return ['last_run' => $lastRun, 'queued_tasks' => $queued, 'active_workflows' => $activeWf];
    }

    private function buildTaskPrompts(array $job): array
    {
        $task = $job['task'] ?? [];
        $agent = $job['agent'] ?? [];
        $kbList = is_array($job['knowledge_base'] ?? null) ? $job['knowledge_base'] : [];
        $kbBlock = $kbList
            ? implode("\n\n", array_map(fn($k) => '[' . strtoupper((string)$k['category']) . ' | ' . strtoupper((string)$k['lang']) . "] {$k['title']}:\n{$k['content']}", $kbList))
            : 'No knowledge base entries provided.';

        $memRows = [];
        try {
            $memRows = $this->pdo->query("SELECT scope, entity_key, summary FROM ai_persistent_memory ORDER BY importance DESC, id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}
        $memBlock = $memRows
            ? implode("\n", array_map(fn($m) => "- [{$m['scope']}:{$m['entity_key']}] {$m['summary']}", $memRows))
            : 'None.';

        $sysPrompt = implode("\n", [
            (string)($agent['system_prompt'] ?? 'You are a SpectraOps AI Workforce agent.'),
            '',
            '### Executive Persistent Memory',
            $memBlock,
            '',
            '### Company Knowledge Base',
            $kbBlock,
            '',
            'You MUST respond with a valid JSON object matching the schema: {"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": boolean, "summary": string}.',
        ]);

        $payloadJson = json_encode($task['input_payload'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $slug = (string)($agent['slug'] ?? '');
        $hint = match ($slug) {
            'morning-reporter' => 'Include keys: reply_subject, draft_body, what_came_in (array), what_went_out (array), needs_your_yes (array), raw_markdown, risk_level, requires_human_signoff, summary.',
            'invoicer'         => 'Include structured_data: {language, currency, payment_channel, due_days, line_items, subtotal, total_amount}.',
            'payment-matcher'  => 'Include structured_data: {confidence_score, verification_status ("matched"|"flagged"), anomaly_flags}.',
            'ticket-router'    => 'Include structured_data: {product, urgency, category}.',
            'quality-check'    => 'Include structured_data: {qa_status ("passed"|"failed"), blockers}.',
            default            => 'Return valid JSON with reply_subject, draft_body, risk_level, requires_human_signoff, summary.',
        };

        $userPrompt = "Agent: {$slug}\n{$hint}\n\nTask payload:\n{$payloadJson}";
        return [$sysPrompt, $userPrompt];
    }

    private function postChatCompletion(string $url, string $apiKey, string $model, array $messages, ?array $tools, bool $jsonMode, array $extraHeaders = []): array
    {
        if ($apiKey === '') {
            throw new RuntimeException("Missing API key for {$url}", 500);
        }
        $body = [
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => 0.25,
        ];
        if (!empty($tools)) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        } elseif ($jsonMode) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $headers = array_merge([
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ], $extraHeaders);

        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if (!ini_get('curl.cainfo')) {
            foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                if (is_file($ca)) {
                    $opts[CURLOPT_CAINFO] = $ca;
                    break;
                }
            }
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($raw === false || $code < 200 || $code >= 300) {
            $detail = $err;
            if ($detail === '' && is_string($raw) && $raw !== '') {
                $errDecoded = json_decode($raw, true);
                if (is_array($errDecoded)) {
                    $detail = trim((string)($errDecoded['error']['message'] ?? $errDecoded['message'] ?? ''));
                }
                if ($detail === '') {
                    $detail = trim(substr(preg_replace('/\s+/', ' ', $raw) ?? '', 0, 200));
                }
            }
            throw new RuntimeException("LLM API failed (HTTP {$code})" . ($detail !== '' ? ": {$detail}" : ''), $code > 0 ? $code : 500);
        }
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON from LLM API.');
        }
        return $decoded;
    }

    private function postAnthropicCompletion(string $apiKey, string $model, array $messages): array
    {
        if ($apiKey === '') {
            throw new RuntimeException('Missing Anthropic API key.', 500);
        }
        $system = '';
        $antMsgs = [];
        foreach ($messages as $m) {
            $r = (string)($m['role'] ?? 'user');
            $c = (string)($m['content'] ?? '');
            if ($r === 'system') {
                $system .= ($system !== '' ? "\n\n" : '') . $c;
            } elseif ($r === 'user' || $r === 'assistant') {
                $antMsgs[] = ['role' => $r, 'content' => $c];
            }
        }
        $payload = ['model' => $model, 'max_tokens' => 2048, 'messages' => $antMsgs ?: [['role' => 'user', 'content' => 'Hello']]];
        if ($system !== '') $payload['system'] = $system;

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-api-key: ' . $apiKey, 'anthropic-version: 2023-06-01'],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $decoded = json_decode((string)$raw, true);
        if ($raw === false || $code < 200 || $code >= 300 || !is_array($decoded)) {
            throw new RuntimeException("Anthropic API failed (HTTP {$code})", $code > 0 ? $code : 500);
        }
        $text = (string)($decoded['content'][0]['text'] ?? '');
        return [
            'model'   => $model,
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text]]],
            'usage'   => [
                'prompt_tokens'     => (int)($decoded['usage']['input_tokens'] ?? 0),
                'completion_tokens' => (int)($decoded['usage']['output_tokens'] ?? 0),
            ],
        ];
    }

    private function isWorkflowDue(array $wf, DateTimeImmutable $nowCat): bool
    {
        $lastRun = !empty($wf['last_run_at']) ? new DateTimeImmutable((string)$wf['last_run_at'], new DateTimeZone('UTC')) : null;
        $lastCat = $lastRun ? $lastRun->setTimezone($nowCat->getTimezone()) : null;
        $type = (string)($wf['schedule_type'] ?? 'daily');
        $targetHm = (string)($wf['run_time_cat'] ?? '09:00');

        if ($type === 'hourly') {
            return !$lastCat || ($nowCat->getTimestamp() - $lastCat->getTimestamp()) >= 3600;
        }
        if ($type === 'interval_hours') {
            $hrs = max(1, (int)($wf['interval_hours'] ?? 4));
            return !$lastCat || ($nowCat->getTimestamp() - $lastCat->getTimestamp()) >= ($hrs * 3600);
        }
        if ($type === 'weekly') {
            $targetDow = (int)($wf['day_of_week'] ?? 1);
            if ((int)$nowCat->format('w') !== $targetDow || $nowCat->format('H:i') < $targetHm) {
                return false;
            }
            return !$lastCat || $lastCat->format('Y-m-d') !== $nowCat->format('Y-m-d');
        }
        // daily
        if ($nowCat->format('H:i') < $targetHm) {
            return false;
        }
        return !$lastCat || $lastCat->format('Y-m-d') !== $nowCat->format('Y-m-d');
    }

    private function ranOnDate(string $jobKey, string $todayCat, DateTimeZone $tz): bool
    {
        $st = $this->pdo->prepare("SELECT last_run_at FROM ai_cron_state WHERE job_key = ? LIMIT 1");
        $st->execute([$jobKey]);
        $val = $st->fetchColumn();
        if (!$val) return false;
        $dt = (new DateTimeImmutable((string)$val, new DateTimeZone('UTC')))->setTimezone($tz);
        return $dt->format('Y-m-d') === $todayCat;
    }

    private function hoursSince(string $jobKey, DateTimeImmutable $nowCat): float
    {
        $st = $this->pdo->prepare("SELECT last_run_at FROM ai_cron_state WHERE job_key = ? LIMIT 1");
        $st->execute([$jobKey]);
        $val = $st->fetchColumn();
        if (!$val) return 999.0;
        $dt = new DateTimeImmutable((string)$val, new DateTimeZone('UTC'));
        return ($nowCat->getTimestamp() - $dt->getTimestamp()) / 3600.0;
    }

    private function markCronState(string $jobKey, string $status): void
    {
        $now = $this->nowExpr();
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->prepare("
                INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at)
                VALUES (?, {$now}, ?, {$now})
                ON CONFLICT(job_key) DO UPDATE SET last_run_at = {$now}, last_status = excluded.last_status, updated_at = {$now}
            ")->execute([$jobKey, substr($status, 0, 40)]);
        } else {
            $this->pdo->prepare("
                INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at)
                VALUES (?, {$now}, ?, {$now})
                ON DUPLICATE KEY UPDATE last_run_at = {$now}, last_status = VALUES(last_status), updated_at = {$now}
            ")->execute([$jobKey, substr($status, 0, 40)]);
        }
    }

    private function recordRun(string $source, int $claimed, int $completed, int $failed, ?string $sweeps, int $durationMs, string $status, ?string $error): void
    {
        try {
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_cloud_worker_runs (run_source, tasks_claimed, tasks_completed, tasks_failed, sweeps_triggered, duration_ms, status, error_message, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, {$now})
            ")->execute([$source, $claimed, $completed, $failed, $sweeps, $durationMs, $status, $error]);
        } catch (\Throwable) {}
    }

    private function acquireLock(string $lockFile, int $ttlSeconds): bool
    {
        $dir = dirname($lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_file($lockFile) && (time() - (int)@filemtime($lockFile)) < $ttlSeconds) {
            return false;
        }
        return @file_put_contents($lockFile, (string)getmypid()) !== false;
    }

    private function estimateCost(string $model, int $inTok, int $outTok): float
    {
        $rate = self::PRICING[$model] ?? self::PRICING['openai/gpt-oss-120b'];
        return round((($inTok / 1_000_000) * $rate['in']) + (($outTok / 1_000_000) * $rate['out']), 6);
    }

    private function env(string $key, string $default = ''): string
    {
        return trim((string)(getenv($key) ?: ($_ENV[$key] ?? $default)));
    }

    /**
     * Execute an AI Workforce task with automatic provider resolution and cross-model/provider failover
     * (handles HTTP 429 rate limits, missing secondary keys, and transient 5xx responses).
     */
    private function callTaskLlmWithFailover(string $primaryModel, array $messages): array
    {
        if ($this->llmTransport === null) {
            $pref = (trim($primaryModel) !== '' && strtolower(trim($primaryModel)) !== 'auto') ? trim($primaryModel) : null;
            $router = new SmartRouterService($this->pdo);
            return $router->route($messages, null, true, 'primary', 'workforce_worker', $pref);
        }

        $candidates = $this->buildTaskModelCandidates($primaryModel);
        $lastErr = null;
        $rateLimited = false;
        $firstProvider = null;

        // First pass: try primary, then prefer different providers if rate-limited
        $remaining = $candidates;
        while (!empty($remaining)) {
            $cand = array_shift($remaining);
            if ($firstProvider === null) {
                $firstProvider = (string)$cand['provider'];
            }
            try {
                $res = $this->callLlmChat((string)$cand['model_key'], $messages, null, true, [
                    'provider' => (string)$cand['provider'],
                    'base_url' => (string)($cand['base_url'] ?? ''),
                    'api_key'  => (string)($cand['api_key'] ?? ''),
                ]);
                $content = trim((string)($res['data']['choices'][0]['message']['content'] ?? ''));
                if ($content === '') {
                    throw new RuntimeException("Empty LLM response from {$cand['provider']}/{$cand['model_key']}", 502);
                }
                return $res;
            } catch (\Throwable $e) {
                $lastErr = $e;
                $is429 = ((int)$e->getCode() === 429) || str_contains($e->getMessage(), '429') || stripos($e->getMessage(), 'rate limit') !== false;
                if ($is429 && !$rateLimited && count($remaining) > 1) {
                    $rateLimited = true;
                    // Reorder remaining candidates so other providers are tried before same-provider models
                    $otherProv = [];
                    $sameProv = [];
                    foreach ($remaining as $r) {
                        if ((string)$r['provider'] !== $firstProvider) {
                            $otherProv[] = $r;
                        } else {
                            $sameProv[] = $r;
                        }
                    }
                    $remaining = array_merge($otherProv, $sameProv);
                } elseif ($is429) {
                    $rateLimited = true;
                }
            }
        }

        // Bounded single retry after brief backoff if all candidates hit rate limits on live HTTP
        if ($rateLimited && $this->llmTransport === null && !empty($candidates)) {
            sleep(2);
            foreach ($candidates as $cand) {
                try {
                    return $this->callLlmChat((string)$cand['model_key'], $messages, null, true, [
                        'provider' => (string)$cand['provider'],
                        'base_url' => (string)($cand['base_url'] ?? ''),
                        'api_key'  => (string)($cand['api_key'] ?? ''),
                    ]);
                } catch (\Throwable $e) {
                    $lastErr = $e;
                }
            }
        }

        throw $lastErr ?? new RuntimeException('All enabled AI models failed for task.', 500);
    }

    private function buildTaskModelCandidates(string $primaryModel): array
    {
        $primaryModel = trim($primaryModel);
        $registryRows = [];
        try {
            $registryRows = $this->pdo->query(
                "SELECT model_key, provider, base_url, api_key_enc FROM ai_commander_models WHERE is_enabled = 1 ORDER BY priority DESC, id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $registryRows = [];
        }

        $byKey = [];
        foreach ($registryRows as $r) {
            $k = (string)$r['model_key'];
            $byKey[$k] = [
                'model_key' => $k,
                'provider'  => strtolower(trim((string)($r['provider'] ?? 'groq'))),
                'base_url'  => (string)($r['base_url'] ?? ''),
                'api_key'   => !empty($r['api_key_enc']) ? $this->decryptModelSecret((string)$r['api_key_enc']) : '',
            ];
        }

        $candidates = [];
        $seen = [];
        if ($primaryModel !== '' && strtolower($primaryModel) !== 'auto') {
            if (isset($byKey[$primaryModel])) {
                $candidates[] = $byKey[$primaryModel];
            } else {
                $candidates[] = [
                    'model_key' => $primaryModel,
                    'provider'  => $this->inferProviderFromModel($primaryModel),
                    'base_url'  => '',
                    'api_key'   => '',
                ];
            }
            $seen[$primaryModel] = true;
        }

        foreach ($byKey as $k => $entry) {
            if (!isset($seen[$k])) {
                $candidates[] = $entry;
                $seen[$k] = true;
            }
        }

        if (empty($candidates)) {
            $fallback = $this->env('DEFAULT_GROQ_MODEL', 'openai/gpt-oss-120b');
            $candidates[] = [
                'model_key' => $fallback,
                'provider'  => $this->inferProviderFromModel($fallback),
                'base_url'  => '',
                'api_key'   => '',
            ];
        }

        return $candidates;
    }

    private function inferProviderFromModel(string $model): string
    {
        $m = strtolower(trim($model));
        if (str_starts_with($m, 'gemini-') || str_starts_with($m, 'gemma-')) {
            return 'gemini';
        }
        if (in_array($m, ['gpt-oss-120b', 'qwen-3.8-27b', 'inkling-2-small'], true)) {
            return 'cerebras';
        }
        if (str_starts_with($m, 'gpt-4') || str_starts_with($m, 'o1') || str_starts_with($m, 'o3') || str_starts_with($m, 'o4')) {
            return 'openai';
        }
        if (str_starts_with($m, 'claude-')) {
            return 'anthropic';
        }
        return 'groq';
    }

    private function decryptModelSecret(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 16) return '';
        $secret = trim((string)(getenv('APP_KEY') ?: getenv('SPECTRA_WORKER_KEY') ?: 'spectraops_dev_model_key'));
        $key = hash('sha256', $secret, true);
        $plain = openssl_decrypt(substr($raw, 16), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return is_string($plain) ? $plain : '';
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
