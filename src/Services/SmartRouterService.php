<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/ApiKeyVaultService.php';
require_once __DIR__ . '/FridayNotificationService.php';

/**
 * Unified Smart Router + Circuit Breaker (CLOSED / OPEN / HALF_OPEN).
 * Centralizes LLM execution for Friday, AI Hotfix, and all Workforce agents
 * across gemini -> groq -> cerebras -> openai with strict cPanel timeouts.
 */
class SmartRouterService
{
    public const CONNECT_TIMEOUT = 5;
    public const REQUEST_TIMEOUT = 30;
    public const DEADLINE_BUDGET = 55;

    private PDO $pdo;
    private ApiKeyVaultService $vault;
    private FridayNotificationService $notifier;
    /** @var callable|null */
    private $transport;

    public function __construct(PDO $pdo, ?callable $transport = null)
    {
        $this->pdo = $pdo;
        $this->vault = new ApiKeyVaultService($pdo);
        $this->notifier = new FridayNotificationService($pdo);
        $this->transport = $transport;
    }

    public const RETIRED_404_MODELS = [
        'llama3.1-8b',
        'llama-3.3-70b',
        'llama-3.3-70b-versatile',
        'gemini-3.8-pro',
        'gemini-3.8-ultra',
        'gemini-2.5-flash',
        'gemini-2.5-pro',
    ];

    /**
     * Route a chat completion across healthy keys & providers with circuit-breaker failover.
     */
    public function route(
        array $messages,
        ?array $tools = null,
        bool $jsonMode = false,
        string $tier = 'primary',
        string $caller = 'unknown',
        ?string $preferredModel = null
    ): array {
        $tier = ($tier === 'fast') ? 'fast' : 'primary';
        $maxTokens = ($tier === 'fast') ? 1536 : 4096;
        $deadline = microtime(true) + self::DEADLINE_BUDGET;

        // Gracefully map any legacy OpenRouter or retired 404 model preference to auto
        $preferredModel = self::normalizePreferredModel($preferredModel);

        $candidates = $this->buildCandidates($tier, $preferredModel);
        if (empty($candidates)) {
            $this->notifier->emit(
                'router_no_providers_available',
                'critical',
                'Friday & AI Router Exhausted',
                'No enabled LLM provider keys are available in the Vault or .env.',
                'router',
                '?page=ai_commander&tab=tools'
            );
            throw new RuntimeException('No healthy AI provider keys configured.', 503);
        }

        $lastErr = null;
        $failoverReason = null;

        foreach ($candidates as $cand) {
            if (microtime(true) >= $deadline) {
                $failoverReason = 'deadline_exceeded';
                break;
            }

            $provider = $cand['provider'];
            $keyId = (int)$cand['key_id'];
            $model = $cand['model'];
            $preview = $cand['preview'];

            $state = $this->getCircuitState($provider, $keyId, $model);
            if ($state === 'OPEN') {
                continue;
            }

            $t0 = microtime(true);
            $httpCode = 0;
            try {
                if ($this->transport !== null) {
                    $data = ($this->transport)($messages, $tools ?? [], $model, $jsonMode, $provider, $keyId);
                    $httpCode = 200;
                } else {
                    [$data, $httpCode] = $this->executeHttp(
                        $cand['base_url'],
                        $cand['api_key'],
                        $model,
                        $messages,
                        $tools,
                        $jsonMode,
                        $maxTokens
                    );
                }
                $latencyMs = (int)round((microtime(true) - $t0) * 1000);
                $content = trim((string)($data['choices'][0]['message']['content'] ?? ''));
                $hasToolCalls = !empty($data['choices'][0]['message']['tool_calls']);
                if ($content === '' && !$hasToolCalls) {
                    throw new RuntimeException('Empty response payload from provider', 502);
                }

                $this->recordSuccess($provider, $keyId, $model, $latencyMs);
                $this->logCall($provider, $keyId, $preview, $model, $tier, 'ok', $httpCode, $latencyMs, $failoverReason, $caller);

                return [
                    'data'       => $data,
                    'provider'   => $provider,
                    'model'      => $model,
                    'key_id'     => $keyId,
                    'latency_ms' => $latencyMs,
                    'failover'   => $failoverReason !== null,
                ];
            } catch (\Throwable $e) {
                $latencyMs = (int)round((microtime(true) - $t0) * 1000);
                $code = (int)$e->getCode();
                $msg = $e->getMessage();
                $this->recordFailure($provider, $keyId, $model, $code, $msg, $latencyMs, $preview);
                $failoverReason = "HTTP {$code}: " . substr($msg, 0, 120);
                $this->logCall($provider, $keyId, $preview, $model, $tier, 'error', $code, $latencyMs, $failoverReason, $caller);
                $lastErr = $e;
            }
        }

        // All providers/keys exhausted -> emit critical notification (20% human escalation)
        $this->notifier->emit(
            'router_all_exhausted_' . $caller,
            'critical',
            'All AI Providers In Cooldown / Failed',
            "Smart Router exhausted all candidates for {$caller}. Last error: " . ($lastErr ? $lastErr->getMessage() : 'deadline exceeded'),
            'router',
            '?page=ai_commander&tab=tools'
        );

        throw $lastErr ?? new RuntimeException('All AI providers failed or are in cooldown.', 503);
    }

    public function getHealthSummary(): array
    {
        $rows = [];
        try {
            $rows = $this->pdo->query("SELECT * FROM ai_provider_health ORDER BY provider ASC, key_id ASC, model_key ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}
        return ['ok' => true, 'health' => $rows];
    }

    public function getRecentLogs(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $rows = [];
        try {
            $rows = $this->pdo->query("SELECT * FROM ai_router_logs ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}
        return ['ok' => true, 'logs' => $rows];
    }

    public function getCircuitState(string $provider, int $keyId, string $model): string
    {
        try {
            $st = $this->pdo->prepare("SELECT state, cooldown_until FROM ai_provider_health WHERE provider = ? AND key_id = ? AND model_key = ? LIMIT 1");
            $st->execute([$provider, $keyId, $model]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return 'CLOSED';
            }
            if ($row['state'] === 'OPEN' && !empty($row['cooldown_until'])) {
                $until = @strtotime((string)$row['cooldown_until'] . ' UTC');
                if ($until !== false && time() >= $until) {
                    $now = $this->nowExpr();
                    $this->pdo->prepare("UPDATE ai_provider_health SET state = 'HALF_OPEN', updated_at = {$now} WHERE provider = ? AND key_id = ? AND model_key = ?")
                        ->execute([$provider, $keyId, $model]);
                    return 'HALF_OPEN';
                }
            }
            return (string)$row['state'];
        } catch (\Throwable) {
            return 'CLOSED';
        }
    }

    public function recordSuccess(string $provider, int $keyId, string $model, int $latencyMs): void
    {
        $now = $this->nowExpr();
        try {
            $this->upsertHealth($provider, $keyId, $model, 'CLOSED', 0, null, 200, null, $latencyMs);
            if ($keyId > 0) {
                $this->pdo->prepare("UPDATE ai_api_keys SET last_used_at = {$now} WHERE id = ?")->execute([$keyId]);
            }
        } catch (\Throwable) {}
    }

    public function recordFailure(string $provider, int $keyId, string $model, int $httpCode, string $errorMsg, int $latencyMs, string $preview = ''): void
    {
        try {
            $st = $this->pdo->prepare("SELECT failure_count FROM ai_provider_health WHERE provider = ? AND key_id = ? AND model_key = ? LIMIT 1");
            $st->execute([$provider, $keyId, $model]);
            $prevFails = (int)($st->fetchColumn() ?: 0);
            $fails = $prevFails + 1;

            $lower = strtolower($errorMsg);
            $state = 'CLOSED';
            $cooldownSec = 0;

            if (in_array($httpCode, [401, 402, 403], true)) {
                $state = 'OPEN';
                $cooldownSec = 86400; // 24h until human fixes key/billing
                $this->notifier->emit(
                    "key_auth_fail:{$provider}:{$keyId}",
                    'warning',
                    "Invalid / Exhausted API Key ({$provider})",
                    "Key {$preview} returned HTTP {$httpCode}. Rotated out automatically.",
                    'router',
                    '?page=ai_commander&tab=tools'
                );
            } elseif ($httpCode === 404) {
                $state = 'OPEN';
                $cooldownSec = 3600; // 1h cooldown on missing/retired model ID
            } elseif ($httpCode === 429) {
                $state = 'OPEN';
                $isDaily = str_contains($lower, 'per day') || str_contains($lower, 'daily') || str_contains($lower, 'rpd') || str_contains($lower, 'tpd') || str_contains($lower, 'quota');
                $cooldownSec = $isDaily ? 21600 : 60; // 6h for daily cap, 60s for RPM/TPM
            } elseif ($httpCode === 0 || $httpCode >= 500 || $fails >= 3) {
                $state = 'OPEN';
                $cooldownSec = 180; // 3 min cooldown
            }

            $cooldownUntil = $cooldownSec > 0 ? gmdate('Y-m-d H:i:s', time() + $cooldownSec) : null;
            $this->upsertHealth($provider, $keyId, $model, $state, $fails, $cooldownUntil, $httpCode, substr($errorMsg, 0, 480), $latencyMs);

            if ($keyId > 0) {
                $this->pdo->prepare("UPDATE ai_api_keys SET failure_count = failure_count + 1 WHERE id = ?")->execute([$keyId]);
            }
        } catch (\Throwable) {}
    }

    private function upsertHealth(string $provider, int $keyId, string $model, string $state, int $fails, ?string $cooldownUntil, int $code, ?string $error, int $latencyMs): void
    {
        $now = $this->nowExpr();
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = "INSERT INTO ai_provider_health (provider, key_id, model_key, state, failure_count, cooldown_until, last_status_code, last_error, last_latency_ms, last_used_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, {$now}, {$now})
                    ON CONFLICT(provider, key_id, model_key) DO UPDATE SET
                    state = excluded.state, failure_count = excluded.failure_count, cooldown_until = excluded.cooldown_until,
                    last_status_code = excluded.last_status_code, last_error = excluded.last_error, last_latency_ms = excluded.last_latency_ms,
                    last_used_at = {$now}, updated_at = {$now}";
        } else {
            $sql = "INSERT INTO ai_provider_health (provider, key_id, model_key, state, failure_count, cooldown_until, last_status_code, last_error, last_latency_ms, last_used_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, {$now}, {$now})
                    ON DUPLICATE KEY UPDATE
                    state = VALUES(state), failure_count = VALUES(failure_count), cooldown_until = VALUES(cooldown_until),
                    last_status_code = VALUES(last_status_code), last_error = VALUES(last_error), last_latency_ms = VALUES(last_latency_ms),
                    last_used_at = {$now}, updated_at = {$now}";
        }
        $this->pdo->prepare($sql)->execute([$provider, $keyId, $model, $state, $fails, $cooldownUntil, $code, $error, $latencyMs]);
    }

    public static function normalizePreferredModel(?string $preferredModel): ?string
    {
        if ($preferredModel === null) {
            return null;
        }
        $clean = trim($preferredModel);
        $lower = strtolower($clean);
        if ($clean === '' || $lower === 'auto' || str_contains($lower, 'openrouter') || in_array($lower, self::RETIRED_404_MODELS, true)) {
            return null;
        }
        return $clean;
    }

    private function buildCandidates(string $tier, ?string $preferredModel): array
    {
        $providers = $this->vault->getOrderedEnabledProviders();
        $preferredList = [];
        $fallbackList = [];

        foreach ($providers as $provider) {
            $keys = $this->vault->getUsableKeysForProvider($provider);
            if (empty($keys)) {
                continue;
            }
            $matchesPref = ($preferredModel !== null && $this->modelMatchesProvider($preferredModel, $provider));
            $model = $matchesPref
                ? $preferredModel
                : (ApiKeyVaultService::DEFAULT_MODELS[$provider][$tier] ?? ApiKeyVaultService::DEFAULT_MODELS[$provider]['primary']);

            foreach ($keys as $k) {
                $entry = [
                    'provider' => $provider,
                    'key_id'   => (int)$k['id'],
                    'api_key'  => (string)$k['key'],
                    'preview'  => (string)$k['preview'],
                    'base_url' => (string)$k['base_url'],
                    'model'    => $model,
                ];
                if ($matchesPref) {
                    $preferredList[] = $entry;
                } else {
                    $fallbackList[] = $entry;
                }
            }
        }
        return array_merge($preferredList, $fallbackList);
    }

    private function modelMatchesProvider(string $model, string $provider): bool
    {
        $m = strtolower($model);
        return match ($provider) {
            'gemini'   => str_starts_with($m, 'gemini-') || str_starts_with($m, 'gemma-'),
            'openai'   => str_starts_with($m, 'gpt-4') || str_starts_with($m, 'o1') || str_starts_with($m, 'o3') || str_starts_with($m, 'o4'),
            'cerebras' => in_array($m, ['gpt-oss-120b', 'qwen-3.8-27b', 'inkling-2-small'], true),
            'groq'     => str_starts_with($m, 'openai/gpt-oss-') || str_starts_with($m, 'qwen/') || str_starts_with($m, 'allam-'),
            default    => false,
        };
    }

    private function executeHttp(string $baseUrl, string $apiKey, string $model, array $messages, ?array $tools, bool $jsonMode, int $maxTokens): array
    {
        $url = rtrim($baseUrl, '/') . '/chat/completions';
        $body = [
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => 0.25,
            'max_tokens'  => $maxTokens,
        ];
        if (!empty($tools)) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        } elseif ($jsonMode) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey, 'User-Agent: SpectraOps/1.0'],
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if (!ini_get('curl.cainfo')) {
            foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem', 'C:\\xampp\\php\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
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
                $dec = json_decode($raw, true);
                if (is_array($dec)) {
                    $detail = trim((string)($dec['error']['message'] ?? $dec[0]['error']['message'] ?? $dec['message'] ?? ''));
                }
            }
            throw new RuntimeException($detail !== '' ? $detail : "HTTP {$code}", $code > 0 ? $code : 0);
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON from LLM provider', 502);
        }
        return [$decoded, $code];
    }

    private function logCall(string $provider, int $keyId, string $preview, string $model, string $tier, string $status, int $httpCode, int $latencyMs, ?string $failoverReason, string $caller): void
    {
        try {
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_router_logs (provider, key_id, key_preview, model_key, tier, status, http_code, latency_ms, failover_reason, caller, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$now})
            ")->execute([$provider, $keyId, $preview, $model, $tier, $status, $httpCode, $latencyMs, $failoverReason ? substr($failoverReason, 0, 250) : null, substr($caller, 0, 64)]);
        } catch (\Throwable) {}
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
