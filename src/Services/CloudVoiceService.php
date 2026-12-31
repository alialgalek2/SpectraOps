<?php
declare(strict_types=1);

namespace FleetHub\Services;

use CURLFile;
use PDO;

/**
 * Bidirectional Cloud Voice Service:
 * - Groq Whisper STT (whisper-large-v3-turbo) for EN/AR audio clips
 * - Clean spoken-prose formatter (toSpokenText) for Web/Android TTS
 */
class CloudVoiceService
{
    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    public function transcribeAudioFile(
        string $filePath,
        string $mimeType = 'audio/webm',
        ?string $language = null,
        ?int $sessionId = null,
        string $sourceChannel = 'web_console'
    ): array {
        if ($filePath === '' || !is_file($filePath) || (int)@filesize($filePath) <= 0) {
            return ['ok' => false, 'error' => 'Audio file is missing or empty.'];
        }

        $apiKey = '';
        if ($this->pdo !== null) {
            try {
                require_once __DIR__ . '/ApiKeyVaultService.php';
                $usable = (new ApiKeyVaultService($this->pdo))->getUsableKeysForProvider('groq');
                if (!empty($usable)) {
                    $apiKey = (string)$usable[0]['key'];
                }
            } catch (\Throwable) {}
        }
        if ($apiKey === '') {
            $apiKey = trim((string)(getenv('GROQ_API_KEY') ?: ($_ENV['GROQ_API_KEY'] ?? '')));
        }
        if ($apiKey === '') {
            return ['ok' => false, 'error' => 'No Groq API key configured in API Key Vault or .env.'];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL extension is unavailable.'];
        }

        $base = rtrim((string)(getenv('GROQ_BASE_URL') ?: 'https://api.groq.com/openai/v1'), '/');
        $model = trim((string)(getenv('GROQ_WHISPER_MODEL') ?: 'whisper-large-v3-turbo'));
        $postFields = [
            'file'            => new CURLFile($filePath, $mimeType ?: 'audio/webm', basename($filePath)),
            'model'           => $model,
            'response_format' => 'verbose_json',
        ];
        if ($language !== null && trim($language) !== '') {
            $postFields['language'] = trim($language);
        }

        $ch = curl_init("{$base}/audio/transcriptions");
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey],
            CURLOPT_POSTFIELDS     => $postFields,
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
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($raw === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => "Groq Whisper failed (HTTP {$code})" . ($err !== '' ? ": {$err}" : '')];
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded) || !isset($decoded['text'])) {
            return ['ok' => false, 'error' => 'Invalid JSON from Groq Whisper API.'];
        }

        $text = trim((string)$decoded['text']);
        $detectedLang = (string)($decoded['language'] ?? $language ?? 'auto');
        $duration = isset($decoded['duration']) ? (float)$decoded['duration'] : null;

        if ($this->pdo !== null && $text !== '') {
            try {
                $now = ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
                $chan = in_array($sourceChannel, ['web_console', 'android_app'], true) ? $sourceChannel : 'web_console';
                $this->pdo->prepare("
                    INSERT INTO ai_voice_transcripts (session_id, source_channel, audio_mime, language_hint, transcript_text, duration_sec, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, {$now})
                ")->execute([$sessionId, $chan, substr($mimeType, 0, 80), substr($detectedLang, 0, 16), $text, $duration]);
            } catch (\Throwable) {}
        }

        return [
            'ok'           => true,
            'text'         => $text,
            'language'     => $detectedLang,
            'duration_sec' => $duration,
            'model'        => $model,
        ];
    }

    public static function toSpokenText(string $responseText): string
    {
        $s = $responseText;
        // Strip fenced code blocks & inline JSON blobs
        $s = (string)preg_replace('/```[\s\S]*?```/u', ' ', $s);
        $s = (string)preg_replace('/\{[^{}]{20,}\}/u', ' ', $s);
        // Strip markdown table rows and separator lines
        $s = (string)preg_replace('/^\s*\|.*\|\s*$/m', ' ', $s);
        // Strip URLs and long hex hashes
        $s = (string)preg_replace('#https?://\S+#i', '', $s);
        $s = (string)preg_replace('/\b[0-9a-f]{24,}\b/i', '', $s);
        // Strip markdown headings, bullets, bold/italic, backticks
        $s = (string)preg_replace('/^\s*[-*•]+\s+/m', '', $s);
        $s = (string)preg_replace('/[*_`#>~]+/', '', $s);
        // Strip emojis / pictographs
        $s = (string)preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $s);
        // Expand technical abbreviations for natural British English speech
        $s = (string)preg_replace('/\bSDG\b/', 'Sudanese Pounds', $s);
        $s = (string)preg_replace('/\bUSD\b/', 'US Dollars', $s);
        $s = (string)preg_replace('/\bOTA\b/', 'over-the-air', $s);
        $s = (string)preg_replace('/\bAPI\b/', 'A P I', $s);
        $s = (string)preg_replace('/\bSLA\b/', 'S L A', $s);
        $s = (string)preg_replace('/(\d+(?:\.\d+)?)%/', '$1 percent', $s);
        // Collapse whitespace
        $s = (string)preg_replace('/\s+/u', ' ', $s);
        $s = trim($s);
        // Keep spoken playback concise (~3-4 sentences max)
        if (mb_strlen($s) > 480) {
            $sentences = preg_split('/(?<=[.!?؟])\s+/u', $s) ?: [$s];
            $clipped = '';
            foreach ($sentences as $sent) {
                if (mb_strlen($clipped . ' ' . $sent) > 480) break;
                $clipped = trim($clipped . ' ' . $sent);
            }
            $s = $clipped !== '' ? $clipped : (mb_substr($s, 0, 477) . '...');
        }
        return $s;
    }
}
