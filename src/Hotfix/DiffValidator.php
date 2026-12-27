<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

/**
 * Validates AI-generated patch JSON and unified diffs, enforces strict path/size bounds,
 * and applies unified diffs cleanly to temporary source trees.
 */
class DiffValidator
{
    public const MAX_FILES = 3;
    public const MAX_CHANGED_LINES = 80;

    private const FORBIDDEN_PATH_PREFIXES = [
        'vendor/',
        '.env',
        'config/',
        'migrations/',
        'database/',
        'keys/',
    ];

    private const FORBIDDEN_PATH_SUBSTRINGS = [
        'updateapplier',
        'otaupdateservice',
        'updatesigner',
        'spectratelemetrygateway',
        'hotfixservice',
    ];

    /**
     * Validate AI JSON response and return normalized structure:
     * ['valid' => bool, 'no_fix' => bool, 'reason' => string, 'files' => [...], 'lines_added' => int, 'lines_removed' => int]
     */
    public function validate(array $aiOutput): array
    {
        $files = $aiOutput['files'] ?? null;
        if (!is_array($files) || empty($files)) {
            return [
                'valid' => false,
                'no_fix' => true,
                'reason' => 'AI did not propose any file changes.',
                'files' => [],
                'lines_added' => 0,
                'lines_removed' => 0,
            ];
        }

        if (count($files) > self::MAX_FILES) {
            return [
                'valid' => false,
                'no_fix' => true,
                'reason' => 'too large for an automatic hotfix',
                'files' => [],
                'lines_added' => 0,
                'lines_removed' => 0,
            ];
        }

        $totalAdded = 0;
        $totalRemoved = 0;
        $normalizedFiles = [];

        foreach ($files as $entry) {
            if (!is_array($entry)) {
                return ['valid' => false, 'no_fix' => false, 'reason' => 'Malformed file patch entry.', 'files' => [], 'lines_added' => 0, 'lines_removed' => 0];
            }

            $rawPath = trim((string)($entry['path'] ?? ''));
            $diff = (string)($entry['unified_diff'] ?? ($entry['diff'] ?? ($entry['patch'] ?? '')));
            $diff = trim($diff);
            if (str_starts_with($diff, '```')) {
                $diff = trim((string)preg_replace('/^```[a-zA-Z0-9_-]*\s*|\s*```$/s', '', $diff));
            }
            $diff = (string)preg_replace('/^(?:---\s+[^\r\n]+\r?\n\+\+\+\s+[^\r\n]+\r?\n)/', '', $diff);

            $pathError = $this->validateRelativePath($rawPath);
            if ($pathError !== null) {
                return ['valid' => false, 'no_fix' => false, 'reason' => $pathError, 'files' => [], 'lines_added' => 0, 'lines_removed' => 0];
            }

            if ($diff === '') {
                continue;
            }

            if (!preg_match('/^@@\s+-(\d+)(?:,(\d+))?\s+\+(\d+)(?:,(\d+))?\s+@@/m', $diff)) {
                return ['valid' => false, 'no_fix' => false, 'reason' => "Invalid or missing unified diff hunks for {$rawPath}.", 'files' => [], 'lines_added' => 0, 'lines_removed' => 0];
            }

            [$added, $removed] = $this->countDiffLines($diff);
            $totalAdded += $added;
            $totalRemoved += $removed;

            $cleanPath = (string)preg_replace('#^(?:\./)+#', '', str_replace('\\', '/', $rawPath));
            $normalizedFiles[] = [
                'path' => $cleanPath,
                'unified_diff' => $diff,
                'added' => $added,
                'removed' => $removed,
            ];
        }

        if (empty($normalizedFiles)) {
            return [
                'valid' => false,
                'no_fix' => true,
                'reason' => 'No code changes needed (issue may already be resolved in source).',
                'files' => [],
                'lines_added' => 0,
                'lines_removed' => 0,
            ];
        }

        if (($totalAdded + $totalRemoved) > self::MAX_CHANGED_LINES) {
            return [
                'valid' => false,
                'no_fix' => true,
                'reason' => 'too large for an automatic hotfix',
                'files' => [],
                'lines_added' => $totalAdded,
                'lines_removed' => $totalRemoved,
            ];
        }

        return [
            'valid' => true,
            'no_fix' => false,
            'reason' => '',
            'files' => $normalizedFiles,
            'lines_added' => $totalAdded,
            'lines_removed' => $totalRemoved,
        ];
    }

    public function validateRelativePath(string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0")) {
            return 'Patch file path cannot be empty.';
        }

        $norm = str_replace('\\', '/', $path);
        if (str_starts_with($norm, '/') || preg_match('/^[A-Za-z]:\//', $norm)) {
            return "Absolute path rejected: {$path}";
        }

        $segments = explode('/', $norm);
        foreach ($segments as $seg) {
            if ($seg === '..') {
                return "Path traversal (..) rejected: {$path}";
            }
        }

        $lower = strtolower((string)preg_replace('#^(?:\./)+#', '', $norm));
        foreach (self::FORBIDDEN_PATH_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix) || str_contains($lower, '/' . $prefix)) {
                return "Forbidden target path rejected: {$path}";
            }
        }
        foreach (self::FORBIDDEN_PATH_SUBSTRINGS as $sub) {
            if (str_contains($lower, $sub)) {
                return "Cannot patch update/hotfix mechanism file: {$path}";
            }
        }

        return null;
    }

    /**
     * @return array{0:int,1:int} [added, removed]
     */
    public function countDiffLines(string $diff): array
    {
        $added = 0;
        $removed = 0;
        $inHunk = false;
        foreach (preg_split('/\r\n|\r|\n/', $diff) ?: [] as $line) {
            if (str_starts_with($line, '@@')) {
                $inHunk = true;
                continue;
            }
            if (!$inHunk) {
                continue;
            }
            if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
                $added++;
            } elseif (str_starts_with($line, '-') && !str_starts_with($line, '---')) {
                $removed++;
            }
        }
        return [$added, $removed];
    }

    /**
     * Apply a unified diff onto a file inside a temporary directory.
     *
     * @throws \RuntimeException If hunk context fails to match.
     */
    public function applyUnifiedDiffToFile(string $targetFile, string $unifiedDiff): void
    {
        if (!is_file($targetFile)) {
            throw new \RuntimeException("Target file does not exist in release source: {$targetFile}");
        }

        $originalRaw = (string)file_get_contents($targetFile);
        $eol = str_contains($originalRaw, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\r|\n/', $originalRaw);
        if (!is_array($lines)) {
            $lines = [];
        }

        $diffLines = preg_split('/\r\n|\r|\n/', $unifiedDiff) ?: [];
        $hunks = [];
        $currentHunk = null;

        foreach ($diffLines as $dLine) {
            if (preg_match('/^@@\s+-(\d+)(?:,(\d+))?\s+\+(\d+)(?:,(\d+))?\s+@@/', $dLine, $m)) {
                if ($currentHunk !== null) {
                    $hunks[] = $currentHunk;
                }
                $currentHunk = [
                    'oldStart' => (int)$m[1],
                    'lines' => [],
                ];
                continue;
            }
            if ($currentHunk !== null) {
                $currentHunk['lines'][] = $dLine;
            }
        }
        if ($currentHunk !== null) {
            $hunks[] = $currentHunk;
        }

        if (empty($hunks)) {
            throw new \RuntimeException('No valid hunks found in unified diff.');
        }

        $offset = 0;
        foreach ($hunks as $hunk) {
            $baseIdx = max(0, $hunk['oldStart'] - 1 + $offset);
            $matched = $this->matchHunkAt($lines, $baseIdx, $hunk['lines']);
            if ($matched === null) {
                // Search +/- 25 lines in case LLM line numbers were slightly off
                for ($delta = 1; $delta <= 25; $delta++) {
                    if ($baseIdx - $delta >= 0) {
                        $tryUp = $this->matchHunkAt($lines, $baseIdx - $delta, $hunk['lines']);
                        if ($tryUp !== null) {
                            $baseIdx -= $delta;
                            $matched = $tryUp;
                            break;
                        }
                    }
                    $tryDown = $this->matchHunkAt($lines, $baseIdx + $delta, $hunk['lines']);
                    if ($tryDown !== null) {
                        $baseIdx += $delta;
                        $matched = $tryDown;
                        break;
                    }
                }
            }
            if ($matched === null) {
                throw new \RuntimeException("Diff context mismatch near line " . ($baseIdx + 1));
            }

            [$oldConsumed, $newChunk] = $matched;
            array_splice($lines, $baseIdx, $oldConsumed, $newChunk);
            $offset += count($newChunk) - $oldConsumed;
        }

        file_put_contents($targetFile, implode($eol, $lines));
    }

    /**
     * @return array{0:int,1:string[]}|null
     */
    private function matchHunkAt(array $lines, int $idx, array $hunkLines): ?array
    {
        $newChunk = [];
        $oldConsumed = 0;

        foreach ($hunkLines as $hLine) {
            if ($hLine === '') {
                continue;
            }
            $prefix = $hLine[0];
            $content = substr($hLine, 1);

            if ($prefix === ' ') {
                if (!isset($lines[$idx + $oldConsumed]) || rtrim($lines[$idx + $oldConsumed]) !== rtrim($content)) {
                    return null;
                }
                $newChunk[] = $lines[$idx + $oldConsumed];
                $oldConsumed++;
            } elseif ($prefix === '-') {
                if (!isset($lines[$idx + $oldConsumed]) || rtrim($lines[$idx + $oldConsumed]) !== rtrim($content)) {
                    return null;
                }
                $oldConsumed++;
            } elseif ($prefix === '+') {
                $newChunk[] = $content;
            }
        }

        return [$oldConsumed, $newChunk];
    }
}
