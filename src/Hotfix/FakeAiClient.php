<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

/**
 * Deterministic fake AI client for automated unit & integration tests (never calls network).
 */
class FakeAiClient implements AiClient
{
    private array $cannedResponse;
    private string $modelName;

    public function __construct(?array $cannedResponse = null, string $modelName = 'fake-ai-v1')
    {
        $this->modelName = $modelName;
        $this->cannedResponse = $cannedResponse ?? [
            'diagnosis'  => 'Missing null/key guard on array access causes uncaught warning.',
            'confidence' => 91,
            'files'      => [],
        ];
    }

    public function generatePatch(string $prompt): array
    {
        return $this->cannedResponse;
    }

    public function getModelName(): string
    {
        return $this->modelName;
    }
}
