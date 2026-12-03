<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;
use ZipArchive;

/**
 * Cloud File Upload & Autonomous AI File Rearrangement Service:
 * - Safe extension/MIME validation, SHA-256 indexing, text preview extraction
 * - Rearranges/renames uploaded files into storage/commander_organized/<folder>/
 * - Exports transformed CSV/JSON/Markdown artifacts
 */
class CommanderFileService
{
    private PDO $pdo;
    private string $storageRoot;

    private const ALLOWED_EXT = [
        'csv', 'json', 'txt', 'md', 'log', 'html', 'xml',
        'pdf', 'docx', 'xlsx', 'png', 'jpg', 'jpeg', 'webp', 'gif',
    ];

    public function __construct(PDO $pdo, ?string $storageRoot = null)
    {
        $this->pdo = $pdo;
        $this->storageRoot = rtrim($storageRoot ?? (dirname(__DIR__, 2) . '/storage'), '/\\');
    }

    public function uploadAndIndexFile(array $uploadedFile, string $logicalFolder = 'inbox'): array
    {
        $origName = basename((string)($uploadedFile['name'] ?? ''));
        $tmpPath = (string)($uploadedFile['tmp_name'] ?? '');
        if ($origName === '' || $tmpPath === '' || !is_file($tmpPath)) {
            throw new RuntimeException('No valid file provided.', 400);
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXT, true)) {
            throw new RuntimeException("Unsupported file extension: .{$ext}", 400);
        }

        $size = (int)filesize($tmpPath);
        if ($size <= 0 || $size > 15 * 1024 * 1024) {
            throw new RuntimeException('File must be between 1 byte and 15 MB.', 400);
        }

        $folder = $this->sanitizeFolder($logicalFolder);
        $uploadDir = $this->storageRoot . '/commander_uploads';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $origName);
        $storedRel = 'commander_uploads/' . bin2hex(random_bytes(8)) . '_' . $safeBase;
        $destPath = $this->storageRoot . '/' . $storedRel;

        $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $destPath) : @copy($tmpPath, $destPath);
        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded file.', 500);
        }

        $mime = trim((string)($uploadedFile['type'] ?? ''));
        if ($mime === '' && function_exists('mime_content_type')) {
            $mime = (string)@mime_content_type($destPath);
        }
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }

        $sha256 = hash_file('sha256', $destPath) ?: '';
        [$summary, $preview] = $this->extractPreview($destPath, $ext, $origName, $size);
        $now = $this->nowExpr();

        $this->pdo->prepare("
            INSERT INTO ai_commander_files
            (original_name, stored_path, logical_folder, mime_type, file_size_bytes, sha256_hash, extracted_summary, extracted_preview, ai_tags_json, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'uploaded', {$now}, {$now})
        ")->execute([
            substr($origName, 0, 255),
            $storedRel,
            $folder,
            substr($mime, 0, 120),
            $size,
            $sha256,
            $summary,
            $preview,
            json_encode([$ext, $folder], JSON_UNESCAPED_UNICODE),
        ]);

        return [
            'ok'                => true,
            'file_id'           => (int)$this->pdo->lastInsertId(),
            'original_name'     => $origName,
            'logical_folder'    => $folder,
            'file_size_bytes'   => $size,
            'sha256_hash'       => $sha256,
            'extracted_summary' => $summary,
            'extracted_preview' => $preview,
            'status'            => 'uploaded',
        ];
    }

    public function listFiles(int $limit = 40, ?string $folder = null): array
    {
        $limit = max(1, min(100, $limit));
        if ($folder !== null && trim($folder) !== '') {
            $st = $this->pdo->prepare("SELECT id, original_name, logical_folder, mime_type, file_size_bytes, extracted_summary, status, organized_path, created_at FROM ai_commander_files WHERE logical_folder = ? ORDER BY id DESC LIMIT {$limit}");
            $st->execute([$this->sanitizeFolder($folder)]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        }
        return $this->pdo->query("SELECT id, original_name, logical_folder, mime_type, file_size_bytes, extracted_summary, status, organized_path, created_at FROM ai_commander_files ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function rearrangeFiles(array $fileIds, string $targetFolder, string $renamePattern = '', ?string $notes = null): array
    {
        $folder = $this->sanitizeFolder($targetFolder);
        $orgDir = $this->storageRoot . '/commander_organized/' . $folder;
        if (!is_dir($orgDir)) {
            @mkdir($orgDir, 0755, true);
        }

        $moved = [];
        $now = $this->nowExpr();
        foreach ($fileIds as $rawId) {
            $fid = (int)$rawId;
            if ($fid <= 0) continue;
            $st = $this->pdo->prepare("SELECT * FROM ai_commander_files WHERE id = ? LIMIT 1");
            $st->execute([$fid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;

            $srcRel = (string)($row['organized_path'] ?: $row['stored_path']);
            $srcAbs = $this->storageRoot . '/' . ltrim($srcRel, '/\\');
            if (!is_file($srcAbs)) continue;

            $ext = strtolower(pathinfo((string)$row['original_name'], PATHINFO_EXTENSION));
            $baseSlug = trim((string)preg_replace('/[^a-z0-9]+/i', '_', pathinfo((string)$row['original_name'], PATHINFO_FILENAME)), '_');
            if ($renamePattern !== '') {
                $newName = strtr($renamePattern, [
                    '{date}' => gmdate('Y-m-d'),
                    '{slug}' => $baseSlug ?: 'file',
                    '{id}'   => (string)$fid,
                    '{ext}'  => $ext ?: 'bin',
                ]);
                $newName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $newName);
            } else {
                $newName = $fid . '_' . preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string)$row['original_name']);
            }

            $orgRel = 'commander_organized/' . $folder . '/' . $newName;
            $orgAbs = $this->storageRoot . '/' . $orgRel;
            if ($srcAbs !== $orgAbs) {
                @copy($srcAbs, $orgAbs);
            }

            $tags = json_decode((string)($row['ai_tags_json'] ?? '[]'), true) ?: [];
            if (!in_array($folder, $tags, true)) $tags[] = $folder;
            $summary = (string)($row['extracted_summary'] ?? '');
            if ($notes !== null && trim($notes) !== '') {
                $summary = trim($summary . ' | ' . trim($notes));
            }

            $this->pdo->prepare("
                UPDATE ai_commander_files
                SET organized_path = ?, logical_folder = ?, ai_tags_json = ?, extracted_summary = ?, status = 'rearranged', updated_at = {$now}
                WHERE id = ?
            ")->execute([$orgRel, $folder, json_encode($tags, JSON_UNESCAPED_UNICODE), $summary, $fid]);

            $moved[] = ['file_id' => $fid, 'organized_path' => $orgRel, 'logical_folder' => $folder];
        }

        return ['ok' => true, 'rearranged_count' => count($moved), 'target_folder' => $folder, 'files' => $moved];
    }

    public function exportTransformedArtifact(string $filename, string $content, string $folder = 'exports'): array
    {
        $cleanFolder = $this->sanitizeFolder($folder);
        $cleanName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', basename(trim($filename)));
        if ($cleanName === '') {
            $cleanName = 'artifact_' . gmdate('Ymd_His') . '.txt';
        }
        $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION)) ?: 'txt';

        $dir = $this->storageRoot . '/commander_organized/' . $cleanFolder;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $rel = 'commander_organized/' . $cleanFolder . '/' . $cleanName;
        $abs = $this->storageRoot . '/' . $rel;
        if (file_put_contents($abs, $content) === false) {
            throw new RuntimeException('Failed to write transformed artifact.', 500);
        }

        $size = (int)filesize($abs);
        $sha = hash_file('sha256', $abs) ?: '';
        $mime = match ($ext) {
            'csv'  => 'text/csv',
            'json' => 'application/json',
            'md'   => 'text/markdown',
            default => 'text/plain',
        };
        $preview = mb_substr($content, 0, 4000);
        $summary = "Exported {$ext} artifact ({$size} bytes) to {$cleanFolder}/{$cleanName}";
        $now = $this->nowExpr();

        $this->pdo->prepare("
            INSERT INTO ai_commander_files
            (original_name, stored_path, organized_path, logical_folder, mime_type, file_size_bytes, sha256_hash, extracted_summary, extracted_preview, ai_tags_json, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'rearranged', {$now}, {$now})
        ")->execute([
            $cleanName, $rel, $rel, $cleanFolder, $mime, $size, $sha, $summary, $preview,
            json_encode(['export', $cleanFolder, $ext], JSON_UNESCAPED_UNICODE),
        ]);

        return [
            'ok'             => true,
            'file_id'        => (int)$this->pdo->lastInsertId(),
            'filename'       => $cleanName,
            'organized_path' => $rel,
            'file_size_bytes'=> $size,
        ];
    }

    public function resolveDownload(int $fileId): ?array
    {
        $st = $this->pdo->prepare("SELECT id, original_name, stored_path, organized_path, mime_type FROM ai_commander_files WHERE id = ? LIMIT 1");
        $st->execute([$fileId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $rel = (string)($row['organized_path'] ?: $row['stored_path']);
        $abs = realpath($this->storageRoot . '/' . ltrim($rel, '/\\'));
        $allowedUp = realpath($this->storageRoot . '/commander_uploads');
        $allowedOrg = realpath($this->storageRoot . '/commander_organized');
        if ($abs === false || !is_file($abs)) return null;

        $inUp = $allowedUp !== false && str_starts_with($abs, $allowedUp);
        $inOrg = $allowedOrg !== false && str_starts_with($abs, $allowedOrg);
        if (!$inUp && !$inOrg) return null;

        $row['abs_path'] = $abs;
        return $row;
    }

    private function extractPreview(string $absPath, string $ext, string $origName, int $size): array
    {
        if (in_array($ext, ['txt', 'md', 'csv', 'json', 'log', 'html', 'xml'], true)) {
            $raw = (string)@file_get_contents($absPath, false, null, 0, 8192);
            $clean = trim(strip_tags($raw));
            $lines = count(explode("\n", $raw));
            return ["Text/{$ext} file ({$lines} lines, {$size} bytes)", mb_substr($clean, 0, 4000)];
        }
        if (in_array($ext, ['docx', 'xlsx'], true) && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($absPath) === true) {
                $xmlName = $ext === 'docx' ? 'word/document.xml' : 'xl/sharedStrings.xml';
                $xml = (string)$zip->getFromName($xmlName);
                $zip->close();
                $txt = trim(preg_replace('/\s+/', ' ', strip_tags($xml)));
                return ["Office {$ext} document ({$size} bytes)", mb_substr($txt, 0, 4000)];
            }
        }
        if ($ext === 'pdf') {
            $txt = '';
            if (function_exists('shell_exec')) {
                $out = @shell_exec('pdftotext ' . escapeshellarg($absPath) . ' - 2>/dev/null');
                if (is_string($out) && trim($out) !== '') {
                    $txt = trim($out);
                }
            }
            if ($txt === '') {
                $raw = (string)@file_get_contents($absPath, false, null, 0, 65536);
                preg_match_all('/\(([^\)]{3,200})\)/', $raw, $m);
                $txt = trim(implode(' ', $m[1] ?? []));
            }
            $summary = $txt !== ''
                ? "PDF document ({$size} bytes)"
                : "PDF document ({$size} bytes) — no extractable text (possibly scanned image PDF)";
            return [$summary, mb_substr($txt, 0, 4000)];
        }
        return ["Binary/{$ext} asset: {$origName} ({$size} bytes)", ''];
    }

    private function sanitizeFolder(string $folder): string
    {
        $clean = strtolower(trim((string)preg_replace('/[^a-z0-9_-]+/i', '_', $folder), '_'));
        return $clean !== '' ? substr($clean, 0, 120) : 'inbox';
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
