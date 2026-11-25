<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

interface AiClient
{
    /**
     * Send a redacted diagnostic prompt to the AI model and return decoded JSON:
     * ['diagnosis' => string, 'confidence' => int, 'files' => [['path' => string, 'unified_diff' => string]]]
     */
    public function generatePatch(string $prompt): array;

    public function getModelName(): string;
}
