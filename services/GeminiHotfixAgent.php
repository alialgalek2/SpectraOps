<?php
declare(strict_types=1);

namespace App\Services;

use ZipArchive;
use RuntimeException;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use FilesystemIterator;

class GeminiHotfixAgent {
    private string $apiKey;
    private string $model;
    private string $apiEndpoint;
    private string $codebasesRoot;
    private string $updatesOutputDir;

    public function __construct(string $apiKey, string $codebasesRoot, string $updatesOutputDir, string $model = '') {
        $this->apiKey = $apiKey;
        $this->model = $model !== '' ? $model : (getenv('HOTFIX_GROQ_MODEL') ?: (getenv('DEFAULT_GROQ_MODEL') ?: 'openai/gpt-oss-120b'));
        $base = rtrim((string)(getenv('GROQ_BASE_URL') ?: 'https://api.groq.com/openai/v1'), '/');
        $this->apiEndpoint = "{$base}/chat/completions";
        $this->codebasesRoot = rtrim($codebasesRoot, DIRECTORY_SEPARATOR);
        $this->updatesOutputDir = rtrim($updatesOutputDir, DIRECTORY_SEPARATOR);

        if (!is_dir($this->updatesOutputDir)) {
            mkdir($this->updatesOutputDir, 0755, true);
        }
    }

    public function generateFix(string $productSlug, string $errorMessage, string $filePath, ?string $stackTrace, string $currentVersion): array {
        $relativeFilePath = ltrim($filePath, '/\\');
        $productDir = $this->codebasesRoot . DIRECTORY_SEPARATOR . $productSlug;
        $absoluteFilePath = $productDir . DIRECTORY_SEPARATOR . $relativeFilePath;

        $sourceCode = "";
        if (file_exists($absoluteFilePath) && is_readable($absoluteFilePath)) {
            $sourceCode = file_get_contents($absoluteFilePath);
        } else {
            // First attempt: glob search for basename
            $baseName = basename($relativeFilePath);
            $foundFiles = glob($productDir . DIRECTORY_SEPARATOR . "**" . DIRECTORY_SEPARATOR . $baseName);
            if (!empty($foundFiles)) {
                $absoluteFilePath = $foundFiles[0];
                $relativeFilePath = substr($absoluteFilePath, strlen($productDir . DIRECTORY_SEPARATOR));
                $sourceCode = file_get_contents($absoluteFilePath);
            }

            // Fallback: Recursive directory search (needed when PHP glob doesn't support recursive ** on Windows)
            if (empty($sourceCode) && is_dir($productDir)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($productDir, FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $item) {
                    if ($item->isFile() && $item->getFilename() === $baseName) {
                        $absoluteFilePath = $item->getPathname();
                        $relativeFilePath = ltrim(substr($absoluteFilePath, strlen($productDir)), '/\\');
                        $sourceCode = file_get_contents($absoluteFilePath);
                        break;
                    }
                }
            }
        }

        $isSynthesizedFromScratch = false;
        if (empty($sourceCode)) {
            $isSynthesizedFromScratch = true;
            $sourceCode = "// [File '{$relativeFilePath}' was not found in baseline codebase - Synthesized by Gemini]\n";
            $prompt = "You are an expert PHP and systems engineer. A production runtime incident occurred in an application.\n\n"
                    . "PRODUCT: {$productSlug}\n"
                    . "ERROR: {$errorMessage}\n"
                    . "STACK TRACE:\n{$stackTrace}\n"
                    . "TARGET FILE PATH: {$relativeFilePath}\n\n"
                    . "CONTEXT: This source file ({$relativeFilePath}) was not found in the baseline repository. You must synthesize a complete, robust, production-ready PHP implementation from scratch to resolve this error and fulfill the application requirements.\n\n"
                    . "REQUIREMENTS:\n"
                    . "1. Identify the root cause and why this error occurred.\n"
                    . "2. Synthesize a complete, robust, production-ready PHP implementation for {$relativeFilePath} that resolves the incident and provides safe fallbacks/handling.\n"
                    . "3. Provide the COMPLETE PHP code for the entire file ({$relativeFilePath}) without placeholders.\n"
                    . "4. Ensure backward compatibility and zero syntax errors.";
        } else {
            $prompt = "You are an expert PHP and systems engineer. Fix the following runtime issue in a production system.\n\n"
                    . "PRODUCT: {$productSlug}\n"
                    . "ERROR: {$errorMessage}\n"
                    . "STACK TRACE:\n{$stackTrace}\n"
                    . "FILE PATH: {$relativeFilePath}\n\n"
                    . "SOURCE CODE:\n```php\n{$sourceCode}\n```\n\n"
                    . "REQUIREMENTS:\n"
                    . "1. Identify the root cause.\n"
                    . "2. Provide a concise explanation of what broke and how to fix it.\n"
                    . "3. Provide the COMPLETE, corrected PHP code for the entire file without placeholders.\n"
                    . "4. Ensure backward compatibility and zero breaking changes.";
        }

        $messages = [
            [
                'role' => 'system',
                'content' => 'Return a strict JSON object with keys: root_cause (string), fix_summary (string), suggested_version (string), fixed_file_path (string), corrected_code (string).',
            ],
            [
                'role' => 'user',
                'content' => $prompt,
            ],
        ];

        $parsedFix = null;
        $modelUsed = $this->model;

        // Route via Unified Smart Router + API Key Vault first
        try {
            require_once dirname(__DIR__) . '/src/Database.php';
            require_once dirname(__DIR__) . '/src/Services/SmartRouterService.php';
            $pdo = \FleetHub\Database::getConnection();
            $router = new \FleetHub\Services\SmartRouterService($pdo);
            $routed = $router->route($messages, null, true, 'primary', 'hotfix_diagnose', $this->model);
            $rawRouted = (string)($routed['data']['choices'][0]['message']['content'] ?? '');
            if (str_starts_with(trim($rawRouted), '```')) {
                $rawRouted = (string)preg_replace('/^```(?:json)?\s*|\s*```$/s', '', trim($rawRouted));
            }
            $decRouted = json_decode(trim($rawRouted), true);
            if (is_array($decRouted) && !empty($decRouted['corrected_code'])) {
                $parsedFix = $decRouted;
                $modelUsed = (string)($routed['provider'] . '/' . $routed['model']);
            }
        } catch (\Throwable $routerErr) {
            if ($this->apiKey === '' || $this->apiKey === 'YOUR_API_KEY') {
                throw $routerErr;
            }
        }

        if ($parsedFix === null) {
        $buildPayload = static function (string $modelName) use ($messages): string {
            return (string)json_encode([
                'model' => $modelName,
                'temperature' => 0.2,
                'response_format' => ['type' => 'json_object'],
                'messages' => $messages,
            ], JSON_UNESCAPED_SLASHES);
        };

        $curlOptions = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $buildPayload($this->model),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => 30
        ];

        // Resolve CA bundle for Windows / XAMPP environments
        $caBundle = ini_get('curl.cainfo');
        if (!$caBundle || !file_exists($caBundle)) {
            $knownBundles = [
                'C:/xampp/apache/bin/curl-ca-bundle.crt',
                'C:/xampp/php/extras/ssl/cacert.pem',
                'C:/xampp/php/cacert.pem'
            ];
            $bundleFound = false;
            foreach ($knownBundles as $candidate) {
                if (file_exists($candidate)) {
                    $curlOptions[CURLOPT_CAINFO] = $candidate;
                    $bundleFound = true;
                    break;
                }
            }
            if (!$bundleFound && (getenv('APP_ENV') === 'local' || DIRECTORY_SEPARATOR === '\\')) {
                $curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
            }
        }

        $maxRetries = 2;
        $attempt = 0;
        $response = null;
        $httpCode = 0;
        $curlErr = '';
        $modelUsed = $this->model;

        while ($attempt < $maxRetries) {
            $attempt++;
            $ch = curl_init($this->apiEndpoint);
            curl_setopt_array($ch, $curlOptions);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            unset($ch);

            if ($httpCode === 200 && $response) {
                break;
            }

            // If 503 (high demand) or 429 (rate limit), back off briefly and retry once
            if (($httpCode === 503 || $httpCode === 429) && $attempt < $maxRetries) {
                sleep(1);
                continue;
            }

            break;
        }

        if ($httpCode !== 200 || !$response) {
            // High-demand resilience: failover through active Groq models
            $fallbackChain = ['openai/gpt-oss-120b', 'openai/gpt-oss-20b', 'qwen/qwen3.8-27b', 'llama-3.3-70b-versatile'];

            foreach ($fallbackChain as $companion) {
                if ($companion === $this->model) {
                    continue;
                }

                $fallbackOpts = $curlOptions;
                $fallbackOpts[CURLOPT_POSTFIELDS] = $buildPayload($companion);
                $chFallback = curl_init($this->apiEndpoint);
                curl_setopt_array($chFallback, $fallbackOpts);
                $fallbackRes = curl_exec($chFallback);
                $fallbackCode = curl_getinfo($chFallback, CURLINFO_HTTP_CODE);
                $fallbackErr = curl_error($chFallback);
                unset($chFallback);

                if ($fallbackCode === 200 && $fallbackRes) {
                    $response = $fallbackRes;
                    $httpCode = 200;
                    $modelUsed = $companion;
                    break;
                }
            }

            if ($httpCode !== 200 || !$response) {
                throw new RuntimeException("Groq API call failed (HTTP {$httpCode}): " . ($curlErr !== '' ? "cURL Error: {$curlErr}" : (string)$response));
            }
        }

        $resJson = json_decode((string)$response, true);
        $rawContent = $resJson['choices'][0]['message']['content'] ?? null;
        $parsedFix = json_decode((string)$rawContent, true);

        if (!is_array($parsedFix) || empty($parsedFix['corrected_code'])) {
            throw new RuntimeException("AI provider returned invalid or unparseable structured response.");
        }
        }

        $correctedCode = $parsedFix['corrected_code'];
        $cleanRelPath = str_replace('\\', '/', ltrim($parsedFix['fixed_file_path'] ?: $relativeFilePath, '/\\'));

        // Calculate next patch version (e.g. 2.5.0 -> 2.5.1)
        $semverParts = explode('.', $currentVersion);
        if (count($semverParts) === 3) {
            $semverParts[2] = (string)((int)$semverParts[2] + 1);
            $newVersion = implode('.', $semverParts);
        } else {
            $newVersion = $parsedFix['suggested_version'] ?: ($currentVersion . '-patch');
        }

        $zipFilename = "ai_patch_{$productSlug}_v{$newVersion}_" . time() . ".zip";
        $zipPath = $this->updatesOutputDir . DIRECTORY_SEPARATOR . $zipFilename;

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Failed to initialize zip archive at: {$zipPath}");
        }
        $zip->addFromString($cleanRelPath, $correctedCode);
        $zip->close();

        return [
            'root_cause'       => $parsedFix['root_cause'] ?? '',
            'fix_summary'      => $parsedFix['fix_summary'] ?? '',
            'explanation'      => $parsedFix['fix_summary'] ?? ($parsedFix['root_cause'] ?? ''),
            'new_version'      => $newVersion,
            'fixed_file_path'  => $cleanRelPath,
            'target_file'      => $cleanRelPath,
            'original_code'    => $sourceCode,
            'corrected_code'   => $correctedCode,
            'patched_content'  => $correctedCode,
            'semver_bump'      => 'patch',
            'package_filename' => $zipFilename,
            'package_checksum' => hash_file('sha256', $zipPath),
            'model_used'       => $modelUsed
        ];
    }
}

// Namespace alias for cross-namespace compatibility
if (!class_exists(\FleetHub\Services\GeminiHotfixAgent::class, false)) {
    class_alias(GeminiHotfixAgent::class, \FleetHub\Services\GeminiHotfixAgent::class);
}
