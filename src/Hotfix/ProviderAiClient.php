<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

use PDO;
use RuntimeException;

require_once dirname(__DIR__) . '/Services/CloudWorkerService.php';

/**
 * Production AI client routing through Friday's Smart Router (ai_commander_models:
 * Groq, OpenAI, Gemini) when $pdo is provided, with env-based fallback.
 * Never logs API keys and never exposes them in exceptions or responses.
 */
class ProviderAiClient implements AiClient
{
    private string $provider;
    private string $apiKey;
    private string $model;
    private string $groqBaseUrl;
    private ?PDO $pdo;

    public function __construct(?string $provider = null, ?string $apiKey = null, ?string $model = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo;
        $this->provider = strtolower(trim((string)($provider ?? (getenv('AI_PROVIDER') ?: 'groq'))));
        $this->apiKey = trim((string)($apiKey ?? (getenv('AI_API_KEY') ?: (getenv('GROQ_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: '')))));
        $defaultModel = match ($this->provider) {
            'openai' => 'gpt-4o-mini',
            'gemini' => 'gemini-3.8-flash',
            default  => getenv('HOTFIX_GROQ_MODEL') ?: (getenv('DEFAULT_GROQ_MODEL') ?: 'openai/gpt-oss-120b'),
        };
        $this->model = trim((string)($model ?? (getenv('AI_MODEL') ?: $defaultModel)));
        $this->groqBaseUrl = rtrim(trim((string)(getenv('GROQ_BASE_URL') ?: 'https://api.groq.com/openai/v1')), '/');
    }

    public function getModelName(): string
    {
        return $this->model;
    }

    public function generatePatch(string $prompt): array
    {
        if ($this->pdo !== null) {
            $routed = $this->generateViaSmartRouter($prompt);
            if ($routed !== null) {
                return $routed;
            }
        }

        if ($this->apiKey === '' || $this->apiKey === 'YOUR_API_KEY') {
            throw new RuntimeException('No configured AI provider keys (GROQ_API_KEY, OPENAI_API_KEY, or GEMINI_API_KEY) in .env.');
        }

        if ($this->provider === 'openai') {
            return $this->callOpenAi($prompt);
        }
        if ($this->provider === 'gemini') {
            return $this->callGemini($prompt);
        }

        return $this->callGroq($prompt);
    }

    private function generateViaSmartRouter(string $prompt): ?array
    {
        try {
            $rows = $this->pdo->query("SELECT model_key, provider, tier, base_url, api_key_enc FROM ai_commander_models WHERE is_enabled = 1 ORDER BY priority DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }
        if (empty($rows)) {
            return null;
        }

        // Prioritize coding/reasoning models first, then balanced/fast
        $ordered = array_merge(
            array_values(array_filter($rows, static fn($r) => in_array($r['tier'] ?? '', ['coding', 'reasoning'], true))),
            array_values(array_filter($rows, static fn($r) => !in_array($r['tier'] ?? '', ['coding', 'reasoning'], true)))
        );

        $worker = new \FleetHub\Services\CloudWorkerService($this->pdo);
        $messages = [
            ['role' => 'system', 'content' => 'You are an expert software engineer. Return a valid JSON object only matching the requested schema.'],
            ['role' => 'user', 'content' => $prompt],
        ];

        $lastErr = null;
        foreach ($ordered as $cand) {
            $mKey = (string)$cand['model_key'];
            $mCfg = [
                'provider' => strtolower(trim((string)($cand['provider'] ?? 'groq'))),
                'base_url' => (string)($cand['base_url'] ?? ''),
                'api_key'  => !empty($cand['api_key_enc']) ? $this->decryptSecret((string)$cand['api_key_enc']) : '',
            ];
            try {
                $res = $worker->callLlmChat($mKey, $messages, null, true, $mCfg);
                $text = (string)($res['data']['choices'][0]['message']['content'] ?? '');
                $decoded = $this->decodeStrictJson($text);
                $this->model = (string)($res['model'] ?? $mKey);
                $this->provider = (string)($res['provider'] ?? $mCfg['provider']);
                return $decoded;
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }

        throw $lastErr ?? new RuntimeException('All Smart Router models failed to generate a hotfix patch.');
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

    private function callGroq(string $prompt): array
    {
        $url = $this->groqBaseUrl . '/chat/completions';
        $body = json_encode([
            'model' => $this->model,
            'temperature' => 0.2,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'You are an expert software engineer. Return a valid JSON object only matching the requested schema.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $resp = $this->httpPostJson($url, $body ?: '{}', [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ]);

        $text = (string)($resp['choices'][0]['message']['content'] ?? '');
        return $this->decodeStrictJson($text);
    }

    private function callGemini(string $prompt): array
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($this->model) . ':generateContent';
        $body = json_encode([
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ], JSON_UNESCAPED_SLASHES);

        $resp = $this->httpPostJson($url, $body ?: '{}', [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $this->apiKey,
        ]);

        $text = (string)($resp['candidates'][0]['content']['parts'][0]['text'] ?? '');
        return $this->decodeStrictJson($text);
    }

    private function callOpenAi(string $prompt): array
    {
        $url = 'https://api.openai.com/v1/chat/completions';
        $body = json_encode([
            'model' => $this->model,
            'temperature' => 0.1,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'Return strict JSON only.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $resp = $this->httpPostJson($url, $body ?: '{}', [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ]);

        $text = (string)($resp['choices'][0]['message']['content'] ?? '');
        return $this->decodeStrictJson($text);
    }

    private function httpPostJson(string $url, string $jsonBody, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL extension is required for AI provider requests.');
        }

        $raw = false;
        $code = 0;
        $err = '';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 90,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_POSTFIELDS => $jsonBody,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            unset($ch);

            if ($raw !== false && $code >= 200 && $code < 300) {
                break;
            }
            if ($attempt === 0 && ($code === 429 || $code === 503)) {
                sleep(2);
                continue;
            }
            break;
        }

        if ($raw === false || $code < 200 || $code >= 300) {
            $detail = $err;
            if ($detail === '' && is_string($raw) && $raw !== '') {
                $errDecoded = json_decode($raw, true);
                if (is_array($errDecoded)) {
                    $detail = trim((string)($errDecoded['error']['message'] ?? $errDecoded['message'] ?? ''));
                }
            }
            throw new RuntimeException("AI provider request failed (HTTP {$code})" . ($detail !== '' ? ": {$detail}" : '.'));
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('AI provider returned non-JSON HTTP response.');
        }

        return $decoded;
    }

    private function decodeStrictJson(string $text): array
    {
        $clean = trim($text);
        if (str_starts_with($clean, '```')) {
            $clean = (string)preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $clean);
        }
        $decoded = json_decode(trim($clean), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('AI model output was not valid JSON.');
        }
        return $decoded;
    }
}
