<?php

namespace App\Services\Ai;

use App\Services\Ai\Design\AiDesignIntentResolver;
use App\Services\Ai\DTOs\AiCodingBrief;
use App\Services\Ai\DTOs\AiCodingRoute;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiProviderException;
use Illuminate\Support\Facades\Log;

final class AiCodeGenerationAgent
{
    public function __construct(
        private readonly LlmInference $llmClient,
        private readonly AiCodingPromptBuilder $promptBuilder,
        private readonly AiDesignIntentResolver $designs,
        private readonly AiCodingArtifactValidator $artifacts
    ) {}

    public function generate(
        string $prompt,
        AiCodingBrief $brief,
        AiCodingRoute $route,
        LlmRequestOptions $options,
        ?string $sourceArtifact = null,
        ?array $scienceContract = null
    ): LlmResponse {
        if ($route->language !== $brief->language) {
            throw AiProviderException::invalidCodingResponse();
        }
        $designPlan = $this->designs->resolve($brief, $sourceArtifact !== null);
        if ($designPlan !== null) {
            // The coder needs decisions/tokens, not duplicated intent, static checklists, or arithmetic audits.
            unset($designPlan['version'], $designPlan['provenance'], $designPlan['review'], $designPlan['render_verification']);
            if ($brief->designIntent !== null) {
                unset($designPlan['intent']);
            }
            if ($designPlan['tokens'] !== null) {
                unset($designPlan['tokens']['verification']);
                if (! $designPlan['tokens']['palette_selected']) {
                    unset($designPlan['tokens']['colors']);
                }
            }
        }
        $payload = json_encode(array_filter([
            'coding_brief' => $brief->toArray(),
            'file_languages' => $this->artifacts->fileLanguages($brief),
            'original_request' => $prompt,
            'source_artifact' => $sourceArtifact,
            'design_plan' => $designPlan,
            'science_contract' => $scienceContract,
        ], static fn (mixed $value): bool => $value !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $systemInstruction = $this->promptBuilder->build($brief, $route, $sourceArtifact !== null, $scienceContract !== null);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            ($options->ensureActive)?->__invoke();
            $attemptOptions = $this->optionsForAttempt($options, $attempt);
            $response = $this->llmClient->chat(
                [new LlmMessage(role: 'user', content: "<delegated_coding_request>\n{$payload}\n</delegated_coding_request>")],
                [],
                $systemInstruction,
                $attemptOptions
            );

            if ($response->isTruncated()) {
                throw AiProviderException::truncated();
            }
            ($options->ensureActive)?->__invoke();
            $errors = $this->artifacts->errors($response, $brief);
            if ($errors === []) {
                return $response;
            }
            Log::warning('ai.coding.artifact_validation_failed', [
                'attempt' => $attempt + 1,
                'language' => $brief->language,
                'file_count' => count($brief->files),
                'errors' => array_keys($errors),
            ]);
            if ($attempt === 0) {
                // Repair within the same deadline and isolated envelope, never renew it.
                $envelope = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
                $previousArtifact = mb_strcut((string) $response->content, 0, 120000, 'UTF-8');
                unset($envelope['design_plan']);
                if (isset($envelope['source_artifact'])
                    && ! isset($errors['artifact'])
                    && mb_strlen($previousArtifact) >= (int) floor(mb_strlen((string) $sourceArtifact) * 0.5)) {
                    unset($envelope['source_artifact']);
                }
                $envelope['validation_feedback'] = $errors;
                $envelope['previous_artifact'] = $previousArtifact;
                $payload = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        throw AiProviderException::invalidCodingResponse();
    }

    private function optionsForAttempt(LlmRequestOptions $options, int $attempt): LlmRequestOptions
    {
        if ($attempt === 0) {
            return $options;
        }

        $repairOptions = $options->withThinkingEffort($options->thinkingEffort->clampTo(ThinkingEffort::High));
        if ($repairOptions->deadlineAt === null) {
            return $repairOptions;
        }

        $remaining = (int) floor($repairOptions->deadlineAt - hrtime(true) / 1_000_000_000);
        if ($remaining < 1) {
            throw AiProviderException::timeout();
        }

        return $repairOptions->forAttempt(
            min($repairOptions->timeoutSeconds ?? $remaining, $remaining),
            $repairOptions->deadlineAt
        );
    }
}
