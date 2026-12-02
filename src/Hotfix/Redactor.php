<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

/**
 * Redacts secrets, credentials, tokens, connection strings, emails, and .env values
 * before any error trace or source code window leaves the server to an AI provider.
 */
class Redactor
{
    /** @var string[] */
    private array $envSecrets = [];

    public function __construct(?string $envFilePath = null)
    {
        $path = $envFilePath ?? dirname(__DIR__, 2) . '/.env';
        if (is_string($path) && is_file($path)) {
            $this->loadEnvSecrets($path);
        }
        foreach (['AI_API_KEY', 'GROQ_API_KEY', 'GEMINI_API_KEY', 'DB_PASSWORD', 'FLEET_SECRET_KEY', 'APP_KEY', 'WEBHOOK_SECRET'] as $key) {
            $val = getenv($key);
            if (is_string($val) && strlen($val) >= 4) {
                $this->envSecrets[] = $val;
            }
        }
        $this->envSecrets = array_values(array_unique(array_filter($this->envSecrets, static fn($s) => strlen($s) >= 4)));
    }

    /**
     * Redact sensitive data from any text (stack traces, error messages, code windows).
     */
    public function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // 1. Replace exact .env secret values (longest first)
        if (!empty($this->envSecrets)) {
            $secrets = $this->envSecrets;
            usort($secrets, static fn($a, $b) => strlen($b) <=> strlen($a));
            foreach ($secrets as $sec) {
                $text = str_replace($sec, '[REDACTED_SECRET]', $text);
            }
        }

        // 2. PEM private key blocks
        $text = (string)preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/',
            '[REDACTED_PRIVATE_KEY]',
            $text
        );

        // 3. Connection strings / URIs with credentials (mysql://user:pass@host, pgsql://, redis://, etc.)
        $text = (string)preg_replace(
            '/\b([a-z][a-z0-9+.-]{1,15}:\/\/)([^:\s\/@]+):([^@\s\/]+)@/i',
            '$1[REDACTED_USER]:[REDACTED_PASSWORD]@',
            $text
        );

        // 4. DSN password/pwd parameters (e.g. mysql:host=...;password=secret;)
        $text = (string)preg_replace(
            '/((?:password|passwd|pwd)\s*=\s*)([^\s;\'"]+)/i',
            '$1[REDACTED]',
            $text
        );

        // 5. Authorization Bearer / Basic headers
        $text = (string)preg_replace(
            '/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{6,}/i',
            '$1 [REDACTED_TOKEN]',
            $text
        );

        // 6. Known token prefixes (SpectraOps flt_, SPEC-, OpenAI sk-, Google AIza, GitHub ghp_/gho_, Slack xox)
        $text = (string)preg_replace('/\bflt_[A-Za-z0-9_-]{8,}\b/', '[REDACTED_TOKEN]', $text);
        $text = (string)preg_replace('/\bSPEC-[A-Z0-9]+-[A-Z0-9-]+\b/', '[REDACTED_LICENSE]', $text);
        $text = (string)preg_replace('/\b(?:sk-[A-Za-z0-9_-]{12,}|AIza[0-9A-Za-z_-]{20,}|gh[po]_[A-Za-z0-9]{16,}|xox[baprs]-[A-Za-z0-9-]{10,})\b/', '[REDACTED_API_KEY]', $text);

        // 7. Key/value pairs or variable assignments in code, JSON, or .env snippets
        $text = (string)preg_replace(
            '/([\'"]?(?:\$?(?:pass|password|passwd|pwd|secret|api_key|apikey|access_token|auth_token|private_key|client_secret|db_pass|smtp_pass))[\'"]?\s*(?:=>|:|=)\s*)([\'"])([^\'"]{3,})\2/i',
            '$1$2[REDACTED]$2',
            $text
        );

        // 8. Email addresses
        $text = (string)preg_replace(
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
            '[REDACTED_EMAIL]',
            $text
        );

        return $text;
    }

    /**
     * Extract a ~60-line window (default +/-30 lines) around the failing line and redact it.
     */
    public function extractCodeWindow(string $filePath, int $lineNumber, int $radius = 30): string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return '';
        }

        $lines = @file($filePath, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines) || empty($lines)) {
            return '';
        }

        $total = count($lines);
        $target = max(1, min($total, $lineNumber > 0 ? $lineNumber : 1));
        $start = max(1, $target - $radius);
        $end = min($total, $target + $radius);

        $out = [];
        for ($i = $start; $i <= $end; $i++) {
            $marker = ($i === $target) ? '>>> ' : '    ';
            $out[] = sprintf('%s%4d | %s', $marker, $i, $lines[$i - 1]);
        }

        return $this->redact(implode("\n", $out));
    }

    private function loadEnvSecrets(string $path): void
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        $sensitiveKeyPattern = '/(KEY|SECRET|PASS|PWD|TOKEN|AUTH|CREDENTIAL|DSN)/i';
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($v !== '' && strlen($v) >= 4 && preg_match($sensitiveKeyPattern, $k)) {
                $this->envSecrets[] = $v;
            }
        }
    }
}
