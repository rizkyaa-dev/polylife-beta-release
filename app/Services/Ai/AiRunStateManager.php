<?php

namespace App\Services\Ai;

use App\Models\AiChatRun;
use App\Models\AiScienceExecution;
use Illuminate\Support\Facades\DB;

final class AiRunStateManager
{
    public function __construct(
        private ?\App\Services\Ai\Subscription\AiUsageLedgerService $usageLedger = null
    ) {
        $this->usageLedger ??= app(\App\Services\Ai\Subscription\AiUsageLedgerService::class);
    }

    public function expire(AiChatRun|int $run): void
    {
        $runId = $run instanceof AiChatRun ? $run->id : $run;
        DB::transaction(function () use ($runId): void {
            $lockedRun = AiRunLock::find($runId);
            if (! $lockedRun || $lockedRun->status !== 'running'
                || ! $lockedRun->lease_expires_at?->isPast()) {
                return;
            }
            $this->transitionToFailed($lockedRun, 'run_lease_expired', true);
        }, 3);
    }

    public function expireStale(int $limit = 100): int
    {
        $leaseIds = AiChatRun::query()
            ->where('status', 'running')
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<=', now())
            ->oldest('lease_expires_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        foreach ($leaseIds as $runId) {
            $this->expire((int) $runId);
        }

        $timeoutCutoff = now()->subSeconds($this->workerStartTimeoutSeconds());
        $unclaimedIds = AiChatRun::query()
            ->where('status', 'running')
            ->whereNull('heartbeat_at')
            ->whereNull('science_execution_id')
            ->where(function ($query) use ($timeoutCutoff): void {
                $query->where(fn ($sub) => $sub->whereNotNull('started_at')->where('started_at', '<=', $timeoutCutoff))
                    ->orWhere(fn ($sub) => $sub->whereNotNull('last_dispatched_at')->where('last_dispatched_at', '<=', $timeoutCutoff));
            })
            ->oldest('id')
            ->limit(max(1, $limit))
            ->pluck('id');

        $timedOut = 0;
        foreach ($unclaimedIds as $runId) {
            if ($this->failIfWorkerDidNotStart((int) $runId)) {
                $timedOut++;
            }
        }

        return $leaseIds->count() + $timedOut;
    }

    public function fail(AiChatRun|int $run, string $errorCode, bool $retryable, ?int $durationMs = null, ?int $expectedAttempt = null, ?string $expectedClaimToken = null): void
    {
        $runId = $run instanceof AiChatRun ? $run->id : $run;

        DB::transaction(function () use ($runId, $errorCode, $retryable, $durationMs, $expectedAttempt, $expectedClaimToken): void {
            $lockedRun = AiRunLock::find($runId);
            if (! $lockedRun || $lockedRun->status !== 'running'
                || ($expectedAttempt !== null && $lockedRun->attempts !== $expectedAttempt)
                || ($expectedClaimToken !== null && $lockedRun->claim_token !== $expectedClaimToken)) {
                return;
            }

            $this->transitionToFailed($lockedRun, $errorCode, $retryable, $durationMs);
        }, 3);
    }

    public function workerStartTimeoutSeconds(): int
    {
        $configuredTimeout = max(30, (int) config('services.ai_worker_start_timeout_seconds', 300));

        return app()->environment('local') ? min(30, $configuredTimeout) : $configuredTimeout;
    }

    /**
     * Atomically fail a run that was dispatched but never claimed by a worker.
     * The heartbeat is checked again under a row lock to avoid racing a worker.
     */
    public function failIfWorkerDidNotStart(AiChatRun|int $run, bool $force = false): bool
    {
        $cutoff = now()->subSeconds($this->workerStartTimeoutSeconds());

        if (! $force && $run instanceof AiChatRun) {
            if ($run->status !== 'running'
                || $run->heartbeat_at !== null
                || $run->science_execution_id !== null
                || $run->last_dispatched_at === null) {
                return false;
            }

            $waitAnchor = $run->started_at !== null && $run->started_at->lessThan($run->last_dispatched_at)
                ? $run->started_at
                : $run->last_dispatched_at;
            if ($waitAnchor->isAfter($cutoff)) {
                return false;
            }
        }

        $runId = $run instanceof AiChatRun ? $run->id : $run;

        return DB::transaction(function () use ($runId, $cutoff, $force): bool {
            $lockedRun = AiRunLock::find($runId);

            if (! $lockedRun
                || $lockedRun->status !== 'running'
                || $lockedRun->heartbeat_at !== null
                || $lockedRun->science_execution_id !== null
                || $lockedRun->last_dispatched_at === null) {
                return false;
            }

            if (! $force) {
                $waitAnchor = $lockedRun->started_at !== null && $lockedRun->started_at->lessThan($lockedRun->last_dispatched_at)
                    ? $lockedRun->started_at
                    : $lockedRun->last_dispatched_at;
                if ($waitAnchor->isAfter($cutoff)) {
                    return false;
                }
            }

            $this->transitionToFailed($lockedRun, 'worker_start_timeout', true);

            return true;
        }, 3);
    }

    private function transitionToFailed(
        AiChatRun $run,
        string $errorCode,
        bool $retryable,
        ?int $durationMs = null
    ): void {
        $run->load(['session', 'branch', 'userMessage']);
        $run->userMessage?->update(['status' => 'failed', 'error_code' => $errorCode]);
        $run->steps()->where('status', 'running')->update(['status' => 'failed']);
        AiScienceExecution::query()->where('run_id', $run->id)->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->update(['status' => $errorCode === 'user_cancelled' ? 'cancelled' : 'failed', 'private_payload' => null]);

        $refundedNow = false;
        if ($retryable
            && (int) $run->total_tokens === 0
            && ! $run->usage_chat_refunded
            && $run->usage_daily_key !== null
            && $run->session?->user_id !== null
        ) {
            $this->usageLedger->refundChatStart(
                (int) $run->session->user_id,
                $run->usage_daily_key,
                $run->usage_cycle_key,
                $run->usage_window_keys
            );
            $refundedNow = true;
        }

        $run->update([
            'status' => 'failed',
            'duration_ms' => $durationMs,
            'error_code' => $errorCode,
            'retryable' => $retryable,
            'completed_at' => now(),
            'heartbeat_at' => now(),
            ...($refundedNow ? ['usage_chat_refunded' => true] : []),
            'lease_expires_at' => null,
        ]);

        if ($run->branch && $run->userMessage
            && (int) $run->branch->head_message_id === (int) $run->userMessage->id) {
            $run->branch->update(['head_message_id' => $run->userMessage->parent_message_id]);
        }
        if ($run->session && $run->previous_branch_id
            && (int) $run->session->active_branch_id === (int) $run->branch_id) {
            $run->session->update(['active_branch_id' => $run->previous_branch_id]);
        }
    }
}
