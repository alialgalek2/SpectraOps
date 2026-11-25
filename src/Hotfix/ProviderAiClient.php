<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

use RuntimeException;

/**
 * Production AI client reading AI_PROVIDER, AI_API_KEY, and AI_MODEL from environment.
 * Never logs the API key and never exposes it in exceptions or responses.
 */
class ProviderAiClient implements AiClient
{
    private string $provider;
    private string $apiKey;
    private string $model;

    public function __construct(?string $provider = null, ?string $apiKey = null, ?string $model = null)
    {
        $this->provider = strtolower(trim((string)($provider ?? (getenv('AI_PROVIDER') ?: 'gemini'))));
        $this->apiKey = trim((string)($apiKey ?? (getenv('AI_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: ''))));
        $this->model = trim((string)($model ?? (getenv('AI_MODEL') ?: ($this->provider === 'openai' ? 'gpt-4o-mini' : 'gemini-2.5-flash'))));
    }

    public function getModelName(): string
    {
        return $this->model;
    }

    public function generatePatch(string $prompt): array
    {
        if ($this->apiKey === '' || $this->apiKey === 'YOUR_API_KEY') {
            throw new RuntimeException('AI_API_KEY is not configured in .env.');
        }

        if ($this->provider === 'openai') {
            return $this->callOpenAi($prompt);
        }

        return $this->callGemini($prompt);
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

        if ($raw === false || $code < 200 || $code >= 300) {
            throw new RuntimeException("AI provider request failed (HTTP {$code})" . ($err !== '' ? ": {$err}" : '.'));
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
