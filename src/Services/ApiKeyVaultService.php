<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

/**
 * Encrypted Multi-Key API Vault & Provider Control (gemini, groq, cerebras, openai).
 * Keys are encrypted with AES-256-CBC and never returned in plaintext.
 */
class ApiKeyVaultService
{
    public const PROVIDERS = ['gemini', 'groq', 'cerebras', 'openai'];

    public const DEFAULT_BASE_URLS = [
        'gemini'   => 'https://generativelanguage.googleapis.com/v1beta/openai',
        'groq'     => 'https://api.groq.com/openai/v1',
        'cerebras' => 'https://api.cerebras.ai/v1',
        'openai'   => 'https://api.openai.com/v1',
    ];

    public const DEFAULT_MODELS = [
        'gemini'   => ['fast' => 'gemini-3.8-flash', 'primary' => 'gemini-3.8-pro'],
        'groq'     => ['fast' => 'openai/gpt-oss-20b', 'primary' => 'openai/gpt-oss-120b'],
        'cerebras' => ['fast' => 'llama3.1-8b', 'primary' => 'llama-3.3-70b'],
        'openai'   => ['fast' => 'gpt-4o-mini', 'primary' => 'gpt-4o'],
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function listVault(): array
    {
        $providers = [];
        try {
            $pRows = $this->pdo->query("SELECT provider, is_enabled, priority_order, updated_at FROM ai_provider_settings ORDER BY priority_order ASC, provider ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pRows as $pr) {
                $providers[(string)$pr['provider']] = [
                    'provider'       => (string)$pr['provider'],
                    'is_enabled'     => (int)$pr['is_enabled'] === 1,
                    'priority_order' => (int)$pr['priority_order'],
                    'base_url'       => self::DEFAULT_BASE_URLS[(string)$pr['provider']] ?? '',
                    'env_key_set'    => $this->getEnvKey((string)$pr['provider']) !== '',
                    'keys'           => [],
                    'health'         => ['closed' => 0, 'open' => 0, 'half_open' => 0],
                ];
            }
        } catch (\Throwable) {}

        foreach (self::PROVIDERS as $idx => $p) {
            if (!isset($providers[$p])) {
                $providers[$p] = [
                    'provider'       => $p,
                    'is_enabled'     => true,
                    'priority_order' => ($idx + 1) * 10,
                    'base_url'       => self::DEFAULT_BASE_URLS[$p] ?? '',
                    'env_key_set'    => $this->getEnvKey($p) !== '',
                    'keys'           => [],
                    'health'         => ['closed' => 0, 'open' => 0, 'half_open' => 0],
                ];
            }
        }

        try {
            $kRows = $this->pdo->query("SELECT id, provider, label, key_preview, base_url, is_enabled, priority, last_used_at, failure_count, created_at, updated_at FROM ai_api_keys ORDER BY priority ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($kRows as $kr) {
                $p = (string)$kr['provider'];
                if (!isset($providers[$p])) {
                    continue;
                }
                $providers[$p]['keys'][] = [
                    'id'            => (int)$kr['id'],
                    'provider'      => $p,
                    'label'         => (string)$kr['label'],
                    'key_preview'   => (string)$kr['key_preview'],
                    'base_url'      => $kr['base_url'],
                    'is_enabled'    => (int)$kr['is_enabled'] === 1,
                    'priority'      => (int)$kr['priority'],
                    'last_used_at'  => $kr['last_used_at'],
                    'failure_count' => (int)$kr['failure_count'],
                    'updated_at'    => $kr['updated_at'],
                ];
            }
        } catch (\Throwable) {}

        try {
            $hRows = $this->pdo->query("SELECT provider, state, COUNT(*) AS cnt FROM ai_provider_health GROUP BY provider, state")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($hRows as $hr) {
                $p = (string)$hr['provider'];
                $st = strtolower((string)$hr['state']);
                if (isset($providers[$p]['health'][$st])) {
                    $providers[$p]['health'][$st] = (int)$hr['cnt'];
                }
            }
        } catch (\Throwable) {}

        uasort($providers, static fn($a, $b) => $a['priority_order'] <=> $b['priority_order']);
        return ['ok' => true, 'providers' => array_values($providers)];
    }

    public function addKey(string $provider, string $plainKey, string $label = '', ?string $baseUrl = null, int $priority = 10, int $userId = 0): array
    {
        $provider = strtolower(trim($provider));
        $plainKey = trim($plainKey);
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new RuntimeException("Unsupported provider '{$provider}'. Allowed: " . implode(', ', self::PROVIDERS), 400);
        }
        if ($plainKey === '' || strlen($plainKey) < 8) {
            throw new RuntimeException('A valid API key is required.', 400);
        }

        $enc = $this->encrypt($plainKey);
        $preview = self::maskKey($plainKey);
        $now = $this->nowExpr();

        $st = $this->pdo->prepare("
            INSERT INTO ai_api_keys (provider, label, api_key_enc, key_preview, base_url, is_enabled, priority, failure_count, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, ?, 0, {$now}, {$now})
        ");
        $st->execute([$provider, trim($label) ?: ucfirst($provider) . ' Key', $enc, $preview, $baseUrl ? trim($baseUrl) : null, max(1, $priority)]);
        $id = (int)$this->pdo->lastInsertId();

        $this->audit('vault_add_key', ['provider' => $provider, 'key_id' => $id, 'preview' => $preview, 'label' => $label], $userId);
        return ['ok' => true, 'id' => $id, 'provider' => $provider, 'key_preview' => $preview];
    }

    public function replaceKey(int $id, string $plainKey, ?string $label = null, int $userId = 0): array
    {
        $plainKey = trim($plainKey);
        if ($id <= 0 || strlen($plainKey) < 8) {
            throw new RuntimeException('Valid key id and new API key are required.', 400);
        }
        $enc = $this->encrypt($plainKey);
        $preview = self::maskKey($plainKey);
        $now = $this->nowExpr();

        if ($label !== null && trim($label) !== '') {
            $st = $this->pdo->prepare("UPDATE ai_api_keys SET api_key_enc = ?, key_preview = ?, label = ?, failure_count = 0, updated_at = {$now} WHERE id = ?");
            $st->execute([$enc, $preview, trim($label), $id]);
        } else {
            $st = $this->pdo->prepare("UPDATE ai_api_keys SET api_key_enc = ?, key_preview = ?, failure_count = 0, updated_at = {$now} WHERE id = ?");
            $st->execute([$enc, $preview, $id]);
        }
        // Reset circuit breaker for replaced key
        try {
            $this->pdo->prepare("UPDATE ai_provider_health SET state = 'CLOSED', failure_count = 0, cooldown_until = NULL, updated_at = {$now} WHERE key_id = ?")->execute([$id]);
        } catch (\Throwable) {}

        $this->audit('vault_replace_key', ['key_id' => $id, 'preview' => $preview], $userId);
        return ['ok' => $st->rowCount() > 0, 'id' => $id, 'key_preview' => $preview];
    }

    public function deleteKey(int $id, int $userId = 0): array
    {
        if ($id <= 0) {
            throw new RuntimeException('Valid key id is required.', 400);
        }
        $st = $this->pdo->prepare("DELETE FROM ai_api_keys WHERE id = ?");
        $st->execute([$id]);
        try {
            $this->pdo->prepare("DELETE FROM ai_provider_health WHERE key_id = ?")->execute([$id]);
        } catch (\Throwable) {}
        $this->audit('vault_delete_key', ['key_id' => $id], $userId);
        return ['ok' => $st->rowCount() > 0, 'id' => $id];
    }

    public function toggleKey(int $id, ?bool $enabled = null, int $userId = 0): array
    {
        $st = $this->pdo->prepare("SELECT id, is_enabled FROM ai_api_keys WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("API key #{$id} not found.", 404);
        }
        $next = $enabled !== null ? ($enabled ? 1 : 0) : ((int)$row['is_enabled'] === 1 ? 0 : 1);
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_api_keys SET is_enabled = ?, updated_at = {$now} WHERE id = ?")->execute([$next, $id]);
        $this->audit('vault_toggle_key', ['key_id' => $id, 'is_enabled' => $next === 1], $userId);
        return ['ok' => true, 'id' => $id, 'is_enabled' => $next === 1];
    }

    public function toggleProvider(string $provider, bool $enabled, int $userId = 0): array
    {
        $provider = strtolower(trim($provider));
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new RuntimeException("Unsupported provider '{$provider}'.", 400);
        }
        $now = $this->nowExpr();
        $val = $enabled ? 1 : 0;
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->prepare("INSERT INTO ai_provider_settings (provider, is_enabled, priority_order, updated_at) VALUES (?, ?, 50, {$now}) ON CONFLICT(provider) DO UPDATE SET is_enabled = excluded.is_enabled, updated_at = {$now}")
                ->execute([$provider, $val]);
        } else {
            $this->pdo->prepare("INSERT INTO ai_provider_settings (provider, is_enabled, priority_order, updated_at) VALUES (?, ?, 50, {$now}) ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), updated_at = {$now}")
                ->execute([$provider, $val]);
        }
        $this->audit('vault_toggle_provider', ['provider' => $provider, 'is_enabled' => $enabled], $userId);
        return ['ok' => true, 'provider' => $provider, 'is_enabled' => $enabled];
    }

    public function saveProviderOrder(array $orderedProviders, int $userId = 0): array
    {
        $clean = [];
        foreach ($orderedProviders as $p) {
            $p = strtolower(trim((string)$p));
            if (in_array($p, self::PROVIDERS, true) && !in_array($p, $clean, true)) {
                $clean[] = $p;
            }
        }
        foreach (self::PROVIDERS as $p) {
            if (!in_array($p, $clean, true)) {
                $clean[] = $p;
            }
        }
        $now = $this->nowExpr();
        foreach ($clean as $idx => $p) {
            $order = ($idx + 1) * 10;
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->pdo->prepare("INSERT INTO ai_provider_settings (provider, is_enabled, priority_order, updated_at) VALUES (?, 1, ?, {$now}) ON CONFLICT(provider) DO UPDATE SET priority_order = excluded.priority_order, updated_at = {$now}")
                    ->execute([$p, $order]);
            } else {
                $this->pdo->prepare("INSERT INTO ai_provider_settings (provider, is_enabled, priority_order, updated_at) VALUES (?, 1, ?, {$now}) ON DUPLICATE KEY UPDATE priority_order = VALUES(priority_order), updated_at = {$now}")
                    ->execute([$p, $order]);
            }
        }
        $this->audit('vault_save_order', ['order' => $clean], $userId);
        return ['ok' => true, 'order' => $clean];
    }

    public function testKey(int $keyId): array
    {
        $st = $this->pdo->prepare("SELECT * FROM ai_api_keys WHERE id = ? LIMIT 1");
        $st->execute([$keyId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'error' => "API key #{$keyId} not found."];
        }

        $provider = (string)$row['provider'];
        $plain = $this->decrypt((string)$row['api_key_enc']);
        if ($plain === '') {
            return ['ok' => false, 'error' => 'Failed to decrypt key (check APP_KEY).'];
        }
        $base = rtrim((string)($row['base_url'] ?: (self::DEFAULT_BASE_URLS[$provider] ?? '')), '/');
        $model = self::DEFAULT_MODELS[$provider]['fast'] ?? 'gpt-4o-mini';

        $t0 = microtime(true);
        $ch = curl_init("{$base}/chat/completions");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $plain],
            CURLOPT_POSTFIELDS     => json_encode([
                'model'      => $model,
                'messages'   => [['role' => 'user', 'content' => 'ping']],
                'max_tokens' => 4,
            ]),
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);
        $latencyMs = (int)round((microtime(true) - $t0) * 1000);

        $ok = $raw !== false && $code >= 200 && $code < 300;
        return [
            'ok'          => $ok,
            'key_id'      => $keyId,
            'provider'    => $provider,
            'key_preview' => (string)$row['key_preview'],
            'http_code'   => $code,
            'latency_ms'  => $latencyMs,
            'error'       => $ok ? null : ($err ?: "HTTP {$code}"),
        ];
    }

    /**
     * Returns decrypted usable keys for a provider in priority order (vault keys + .env fallback).
     */
    public function getUsableKeysForProvider(string $provider): array
    {
        $provider = strtolower(trim($provider));
        $keys = [];
        try {
            $st = $this->pdo->prepare("SELECT id, api_key_enc, key_preview, base_url FROM ai_api_keys WHERE provider = ? AND is_enabled = 1 ORDER BY priority ASC, id ASC");
            $st->execute([$provider]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $plain = $this->decrypt((string)$row['api_key_enc']);
                if ($plain !== '') {
                    $keys[] = [
                        'id'       => (int)$row['id'],
                        'key'      => $plain,
                        'preview'  => (string)$row['key_preview'],
                        'base_url' => (string)($row['base_url'] ?: (self::DEFAULT_BASE_URLS[$provider] ?? '')),
                    ];
                }
            }
        } catch (\Throwable) {}

        $envKey = $this->getEnvKey($provider);
        if ($envKey !== '') {
            $keys[] = [
                'id'       => 0,
                'key'      => $envKey,
                'preview'  => self::maskKey($envKey),
                'base_url' => self::DEFAULT_BASE_URLS[$provider] ?? '',
            ];
        }
        return $keys;
    }

    public function getOrderedEnabledProviders(): array
    {
        try {
            $rows = $this->pdo->query("SELECT provider FROM ai_provider_settings WHERE is_enabled = 1 ORDER BY priority_order ASC, provider ASC")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($rows)) {
                return array_values(array_intersect(array_map('strtolower', $rows), self::PROVIDERS));
            }
        } catch (\Throwable) {}
        return self::PROVIDERS;
    }

    public static function maskKey(string $plain): string
    {
        $len = strlen($plain);
        if ($len <= 8) {
            return str_repeat('*', max(4, $len));
        }
        return substr($plain, 0, 4) . '...' . substr($plain, -4);
    }

    public function encrypt(string $plain): string
    {
        $key = hash('sha256', $this->vaultSecret(), true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed for API key.');
        }
        return base64_encode($iv . $cipher);
    }

    public function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 16) {
            return '';
        }
        $key = hash('sha256', $this->vaultSecret(), true);
        $plain = openssl_decrypt(substr($raw, 16), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return is_string($plain) ? $plain : '';
    }

    private function vaultSecret(): string
    {
        $s = trim((string)(getenv('APP_KEY') ?: getenv('SPECTRA_VAULT_KEY') ?: getenv('SPECTRA_WORKER_KEY') ?: ''));
        if ($s === '') {
            error_log('[SpectraOps Vault] APP_KEY/SPECTRA_VAULT_KEY not set; using fallback key.');
            return 'spectraops_vault_fallback_key';
        }
        return $s;
    }

    private function getEnvKey(string $provider): string
    {
        return match ($provider) {
            'gemini'   => trim((string)(getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? ''))),
            'groq'     => trim((string)(getenv('GROQ_API_KEY') ?: ($_ENV['GROQ_API_KEY'] ?? ''))),
            'cerebras' => trim((string)(getenv('CEREBRAS_API_KEY') ?: ($_ENV['CEREBRAS_API_KEY'] ?? ''))),
            'openai'   => trim((string)(getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? ''))),
            default    => '',
        };
    }

    private function audit(string $action, array $args, int $userId): void
    {
        try {
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_commander_audit_logs (tool_name, user_id, session_id, args_json, result_ok, result_summary, created_at)
                VALUES (?, ?, 0, ?, 1, 'Vault updated', {$now})
            ")->execute([$action, $userId, json_encode($args, JSON_UNESCAPED_SLASHES)]);
        } catch (\Throwable) {}
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
