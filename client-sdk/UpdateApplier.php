<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use ZipArchive;

class UpdateApplier {
    /**
     * Production Public Key embedded into the Client SDK at deploy time.
     * Never fetched over the wire at runtime.
     */
    private string $trustedPublicKey = <<<PEM
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAvbUHw3Ps/jmqccT/DnXR
1deQoP25UXUUGK1YTmObehlWDklPOGknAEITicOZmz4uSrx3mZRHiBSRvmQ9lyZH
oekrQWIFuqn9NWCVaEEs0wCBbsbvrYdoGg8RSeuylNaqFwm9gRKKXR+u08sdQm2P
Nh/sOFyJKaRlhRnwszFqjilOTen6HQsrPzUUTqYtZ2gQtt4iTllH0R/VCase0glg
/WnhfPFzwOoHv7JHwUttuBaOsMv4A+7NyQkknwZ3JJW0E6kdYHAe4qWm0sblJDm9
xFNBSn7XZWWfKmqlLXLySptCyiT9pWdxXSCnNTGlxqKcwTE+oZEv1SsgERRnm6LZ
mwIDAQAB
-----END PUBLIC KEY-----
PEM;

    private string $appRoot;

    public function __construct(?string $appRoot = null, ?string $customPublicKey = null) {
        $this->appRoot = $appRoot ?? dirname(__DIR__);
        if ($customPublicKey !== null) {
            $this->trustedPublicKey = $customPublicKey;
        }
    }

    /**
     * Verify cryptographic signature against a checksum using embedded public key.
     */
    public function verifyChecksumSignature(string $checksum, string $signatureBase64): bool {
        $signature = base64_decode($signatureBase64, true);
        if ($signature === false || trim($checksum) === '') {
            return false;
        }
        $sigVerified = openssl_verify($checksum, $signature, $this->trustedPublicKey, OPENSSL_ALGO_SHA256);
        return $sigVerified === 1;
    }

    /**
     * Verify cryptographic signature of a local file package using embedded public key.
     */
    public function verifyPackage(string $filePath, string $signatureBase64): bool {
        if (!file_exists($filePath)) {
            return false;
        }
        $checksum = hash_file('sha256', $filePath);
        return $this->verifyChecksumSignature($checksum, $signatureBase64);
    }

    /**
     * Download an update package, verify cryptographic signature and checksum, and apply.
     * 
     * @param string $downloadUrl
     * @param string $expectedChecksum SHA-256 checksum of the package
     * @param string $signatureBase64 Cryptographic signature of the expected checksum
     * @return array [success => bool, message => string]
     */
    public function applyUpdate(string $downloadUrl, string $expectedChecksum, string $signatureBase64): array {
        // 1. Verify Cryptographic Signature of Checksum BEFORE touching filesystem
        $signature = base64_decode($signatureBase64, true);
        if ($signature === false) {
            $this->logSecurityAlert("Failed to decode base64 signature for package update: {$downloadUrl}");
            return ['success' => false, 'error' => 'Invalid update signature encoding'];
        }

        $sigVerified = openssl_verify($expectedChecksum, $signature, $this->trustedPublicKey, OPENSSL_ALGO_SHA256);
        if ($sigVerified !== 1) {
            $this->logSecurityAlert("Cryptographic signature verification FAILED for update checksum [{$expectedChecksum}] from [{$downloadUrl}]!");
            return ['success' => false, 'error' => 'Cryptographic signature verification failed. Update package rejected.'];
        }

        // 2. Download package to temporary file
        $tempFile = tempnam(sys_get_temp_dir(), 'update_pkg_');
        if (!$tempFile) {
            return ['success' => false, 'error' => 'Unable to create temporary file for update'];
        }

        $ch = curl_init($downloadUrl);
        $fp = fopen($tempFile, 'wb');
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);

        $execResult = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if (!$execResult || $httpCode < 200 || $httpCode >= 300) {
            @unlink($tempFile);
            return ['success' => false, 'error' => "Failed to download update package (HTTP {$httpCode})"];
        }

        // 3. Compute and verify SHA-256 Checksum of downloaded file
        $actualChecksum = hash_file('sha256', $tempFile);
        if (!hash_equals($expectedChecksum, (string)$actualChecksum)) {
            @unlink($tempFile);
            $this->logSecurityAlert("Checksum mismatch on downloaded update package: expected {$expectedChecksum}, got {$actualChecksum}");
            return ['success' => false, 'error' => 'Downloaded file integrity check failed (SHA-256 checksum mismatch)'];
        }

        // 4. Safely extract archive
        if (!class_exists('ZipArchive')) {
            @unlink($tempFile);
            return ['success' => false, 'error' => 'ZipArchive extension required to unpack release'];
        }

        $zip = new ZipArchive();
        if ($zip->open($tempFile) !== true) {
            @unlink($tempFile);
            return ['success' => false, 'error' => 'Failed to open downloaded update zip archive'];
        }

        $archiveError = $this->validateArchive($zip);
        if ($archiveError !== null) {
            $zip->close();
            @unlink($tempFile);
            $this->logSecurityAlert("Rejected unsafe update archive: {$archiveError}");
            return ['success' => false, 'error' => 'Unsafe update archive rejected: ' . $archiveError];
        }

        // The archive has been authenticated and path-validated before it can
        // write into the application directory.
        $zip->extractTo($this->appRoot);
        $zip->close();
        @unlink($tempFile);

        return [
            'success' => true,
            'message' => 'Update downloaded, cryptographically verified, and applied successfully.',
            'checksum' => $actualChecksum
        ];
    }

    /**
     * Download and apply a targeted AI hotfix package with manifest validation,
     * file backup, php -l verification, automatic restore on failure, and idempotency.
     */
    public function applyHotfix(
        string $downloadUrl,
        string $expectedChecksum,
        string $signatureBase64,
        int $hotfixId,
        string $bearerToken = ''
    ): array {
        if ($this->isHotfixApplied($hotfixId)) {
            return [
                'success'         => true,
                'already_applied' => true,
                'hotfix_id'       => $hotfixId,
                'hotfix_state'    => 'applied',
                'message'         => "Hotfix #{$hotfixId} is already applied.",
            ];
        }

        if (!$this->verifyChecksumSignature($expectedChecksum, $signatureBase64)) {
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Cryptographic signature verification failed.',
            ];
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'hf_pkg_');
        if (!$tempFile) {
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Unable to create temporary file.',
            ];
        }

        $ch = curl_init($downloadUrl);
        $fp = fopen($tempFile, 'wb');
        $headers = ['Accept: application/zip'];
        if ($bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $bearerToken;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_HEADER         => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $execResult = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        fclose($fp);

        if (!$execResult || $httpCode < 200 || $httpCode >= 300) {
            @unlink($tempFile);
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => "Failed to download hotfix (HTTP {$httpCode}).",
            ];
        }

        try {
            return $this->applyHotfixFromArchive($tempFile, $expectedChecksum, $signatureBase64, $hotfixId);
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * Verify and apply a local hotfix zip archive (used by applyHotfix and tests).
     */
    public function applyHotfixFromArchive(
        string $zipPath,
        string $expectedChecksum,
        string $signatureBase64,
        int $hotfixId
    ): array {
        if ($this->isHotfixApplied($hotfixId)) {
            return [
                'success'         => true,
                'already_applied' => true,
                'hotfix_id'       => $hotfixId,
                'hotfix_state'    => 'applied',
                'message'         => "Hotfix #{$hotfixId} is already applied.",
            ];
        }

        if (!is_file($zipPath) || !$this->verifyChecksumSignature($expectedChecksum, $signatureBase64)) {
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Invalid hotfix signature or missing archive.',
            ];
        }

        $actualChecksum = (string)hash_file('sha256', $zipPath);
        if (!hash_equals($expectedChecksum, $actualChecksum)) {
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'SHA-256 checksum mismatch.',
            ];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Unable to open hotfix archive.',
            ];
        }

        $archiveError = $this->validateArchive($zip);
        if ($archiveError !== null) {
            $zip->close();
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Unsafe hotfix archive: ' . $archiveError,
            ];
        }

        $manifestRaw = $zip->getFromName('hotfix_manifest.json');
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (!is_array($manifest) || empty($manifest['files']) || !is_array($manifest['files'])) {
            $zip->close();
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'apply_failed',
                'error'        => 'Missing or invalid hotfix_manifest.json.',
            ];
        }

        // Reject any zip entry not listed in manifest['files'] (except hotfix_manifest.json)
        $expectedFiles = $manifest['files'];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = str_replace('\\', '/', (string)$zip->getNameIndex($i));
            if ($entryName === 'hotfix_manifest.json') {
                continue;
            }
            if (!array_key_exists($entryName, $expectedFiles)) {
                $zip->close();
                return [
                    'success'      => false,
                    'hotfix_id'    => $hotfixId,
                    'hotfix_state' => 'apply_failed',
                    'error'        => "Unlisted zip entry rejected: {$entryName}",
                ];
            }
        }

        // Verify each file's hash & path containment before touching disk
        $appRootReal = realpath($this->appRoot) ?: $this->appRoot;
        $stagedContents = [];
        foreach ($expectedFiles as $relPath => $expectedFileHash) {
            $norm = ltrim(str_replace('\\', '/', (string)$relPath), './');
            if ($norm === '' || str_starts_with($norm, '/') || preg_match('/^[A-Za-z]:\//', $norm) || in_array('..', explode('/', $norm), true)) {
                $zip->close();
                return [
                    'success'      => false,
                    'hotfix_id'    => $hotfixId,
                    'hotfix_state' => 'apply_failed',
                    'error'        => "Invalid manifest path: {$relPath}",
                ];
            }
            $content = $zip->getFromName((string)$relPath);
            if ($content === false || !hash_equals((string)$expectedFileHash, hash('sha256', $content))) {
                $zip->close();
                return [
                    'success'      => false,
                    'hotfix_id'    => $hotfixId,
                    'hotfix_state' => 'apply_failed',
                    'error'        => "Manifest file hash mismatch for {$relPath}",
                ];
            }
            $stagedContents[$norm] = $content;
        }
        $zip->close();

        // Backup existing files and apply replacements
        $backupDir = rtrim($appRootReal, '/\\') . '/storage/cache/hotfix_backups/hotfix_' . $hotfixId;
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0750, true);
        }

        $backups = [];
        $appliedPaths = [];
        $phpBin = PHP_BINARY ?: 'php';

        try {
            foreach ($stagedContents as $norm => $content) {
                $dest = rtrim($appRootReal, '/\\') . '/' . $norm;
                $destDir = dirname($dest);
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0755, true);
                }
                $parentReal = realpath($destDir);
                if ($parentReal === false || !str_starts_with(str_replace('\\', '/', $parentReal), str_replace('\\', '/', $appRootReal))) {
                    throw new RuntimeException("Path escapes appRoot: {$norm}");
                }

                $existed = is_file($dest);
                $backupFile = $backupDir . '/' . str_replace('/', '__', $norm) . '.bak';
                if ($existed) {
                    @copy($dest, $backupFile);
                }
                $backups[] = ['dest' => $dest, 'existed' => $existed, 'backup' => $backupFile];

                if (@file_put_contents($dest, $content) === false) {
                    throw new RuntimeException("Failed to write {$norm}");
                }
                $appliedPaths[] = $dest;

                if (str_ends_with(strtolower($dest), '.php')) {
                    $out = [];
                    $code = 0;
                    @exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($dest) . ' 2>&1', $out, $code);
                    if ($code !== 0) {
                        throw new RuntimeException("Syntax check failed for {$norm}: " . implode(' ', $out));
                    }
                }
            }
        } catch (\Throwable $e) {
            // Restore backups
            foreach ($backups as $b) {
                if ($b['existed'] && is_file($b['backup'])) {
                    @copy($b['backup'], $b['dest']);
                } elseif (!$b['existed'] && is_file($b['dest'])) {
                    @unlink($b['dest']);
                }
            }
            return [
                'success'      => false,
                'hotfix_id'    => $hotfixId,
                'hotfix_state' => 'reverted',
                'error'        => $e->getMessage(),
            ];
        }

        $this->markHotfixApplied($hotfixId);

        return [
            'success'      => true,
            'hotfix_id'    => $hotfixId,
            'hotfix_state' => 'applied',
            'files'        => array_keys($stagedContents),
            'checksum'     => $actualChecksum,
        ];
    }

    private function isHotfixApplied(int $hotfixId): bool
    {
        $stateFile = rtrim($this->appRoot, '/\\') . '/storage/cache/spectra_applied_hotfixes.json';
        if (!is_file($stateFile)) {
            return false;
        }
        $data = json_decode((string)file_get_contents($stateFile), true);
        return is_array($data) && (($data[(string)$hotfixId] ?? '') === 'applied');
    }

    private function markHotfixApplied(int $hotfixId): void
    {
        $cacheDir = rtrim($this->appRoot, '/\\') . '/storage/cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        $stateFile = $cacheDir . '/spectra_applied_hotfixes.json';
        $data = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
        $data[(string)$hotfixId] = 'applied';
        @file_put_contents($stateFile, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private function logSecurityAlert(string $msg): void {
        error_log("[SECURITY ALERT][UpdateApplier] " . $msg);
    }

    private function validateArchive(ZipArchive $zip): ?string {
        $maxEntries = 5000;
        $maxUncompressedBytes = 512 * 1024 * 1024;
        if ($zip->numFiles > $maxEntries) {
            return 'archive contains too many files';
        }

        $totalBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string)($stat['name'] ?? '');
            $normalName = str_replace('\\', '/', $name);
            if ($normalName === '' || str_starts_with($normalName, '/') || preg_match('/^[A-Za-z]:\//', $normalName) || in_array('..', explode('/', $normalName), true)) {
                return 'archive contains an absolute or traversal path';
            }
            $totalBytes += (int)($stat['size'] ?? 0);
            if ($totalBytes > $maxUncompressedBytes) {
                return 'archive exceeds the 512 MB extraction limit';
            }

            if (method_exists($zip, 'getExternalAttributesIndex')) {
                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                    $fileType = ($attributes >> 16) & 0170000;
                    if ($fileType === 0120000) {
                        return 'archive contains a symbolic link';
                    }
                }
            }
        }
        return null;
    }
}
