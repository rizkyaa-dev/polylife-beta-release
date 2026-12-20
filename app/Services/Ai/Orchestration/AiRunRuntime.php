<?php

namespace App\Services\Ai\Orchestration;

use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Services\Ai\AiInferencePolicy;
use App\Services\Ai\AiTokenAccounting;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Exceptions\AiRunCancelledException;
use Closure;
use Throwable;

final class AiRunRuntime
{
    public function __construct(
        private readonly AiInferencePolicy $inferencePolicy,
        private readonly AiTokenAccounting $tokenAccounting,
    ) {}

    public function startStep(
        int $runId,
        int $sequence,
        string $kind,
        string $label,
        ?string $toolName = null
    ): AiChatRunStep {
        return AiChatRunStep::query()->create([
            'run_id' => $runId,
            'sequence' => $sequence,
            'kind' => $kind,
            'status' => 'running',
            'label' => $label,
            'tool_name' => $toolName,
        ]);
    }

    public function performModelCall(AiChatRunStep $step, callable $callback): mixed
    {
        $startedAt = microtime(true);

        try {
            $response = $callback();
            $publicMetadata = $step->fresh()->public_metadata ?? [];
            $step->update([
                'status' => 'completed',
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
                'public_metadata' => $publicMetadata,
            ]);

            return $response;
        } catch (Throwable $exception) {
            $step->update([
                'status' => 'failed',
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            throw $exception;
        }
    }

    public function observedOptions(
        LlmRequestOptions $options,
        AiChatRun $run,
        AiChatRunStep $step,
        int $attempt,
        ?Closure $replyObserver = null
    ): LlmRequestOptions {
        if ($replyObserver !== null) {
            $options = $options->withReplyObserver($replyObserver);
        }

        $billingSnapshot = $run->usage_daily_key !== null && $run->session?->user_id !== null
            ? [
                'user_id' => (int) $run->session->user_id,
                'usage_daily_key' => $run->usage_daily_key,
                'usage_cycle_key' => $run->usage_cycle_key,
                'usage_window_keys' => is_array($run->usage_window_keys) ? $run->usage_window_keys : null,
            ]
            : null;

        return $options
            ->withGuard(fn () => $this->ensureRunIsActive($run, $attempt))
            ->withUsageObserver(fn (?LlmTokenUsage $usage) => $this->tokenAccounting->record($run->id, $step->id, $attempt, $usage, $billingSnapshot));
    }

    public function requestOptions(
        ThinkingEffort $effort,
        float $deadlineAt,
        int $minimumOutputTokens = 0,
        bool $coding = false
    ): LlmRequestOptions {
        $requestDeadline = $deadlineAt - 5;
        $remaining = (int) floor($requestDeadline - hrtime(true) / 1_000_000_000);
        if ($remaining < 1) {
            throw AiProviderException::timeout();
        }

        $options = $this->inferencePolicy->requestOptions($effort, $remaining, $minimumOutputTokens, $coding);

        return $options->forAttempt($options->timeoutSeconds, $requestDeadline);
    }

    public function heartbeat(AiChatRun $run, float $deadlineAt): void
    {
        $remaining = max(5, (int) ceil($deadlineAt - hrtime(true) / 1_000_000_000));
        $run->update([
            'heartbeat_at' => now(),
            'lease_expires_at' => now()->addSeconds($remaining + 30),
        ]);
    }

    public function ensureRunIsActive(AiChatRun $run, ?int $expectedAttempt = null): void
    {
        $fresh = $run->fresh();
        if (! $fresh || $fresh->status !== 'running' || ($expectedAttempt !== null && $fresh->attempts !== $expectedAttempt)) {
            throw new AiRunCancelledException;
        }

        $run->setRawAttributes($fresh->getAttributes(), true);
    }

    public function elapsedMilliseconds(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
