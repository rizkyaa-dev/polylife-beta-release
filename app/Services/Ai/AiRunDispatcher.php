<?php

namespace App\Services\Ai;

use App\Jobs\ProcessAiChatRun;
use App\Models\AiChatRun;
use App\Services\Ai\Enums\ThinkingEffort;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AiRunDispatcher
{
    public function __construct(private readonly ?AiRunStateManager $stateManager = null) {}
    public function dispatch(int $runId, ThinkingEffort $effort = ThinkingEffort::High): void
    {
        $connection = $this->connection();
        $connections = (array) config('queue.connections', []);

        if ($connection === '' || ! array_key_exists($connection, $connections)) {
            throw new InvalidArgumentException("Koneksi queue AI '{$connection}' tidak valid.");
        }

        ProcessAiChatRun::dispatch($runId)
            ->onConnection($connection)
            ->onQueue($this->queueFor($effort))
            ->afterCommit();

        AiChatRun::query()->whereKey($runId)->update([
            'last_dispatched_at' => now(),
            'dispatch_attempts' => DB::raw('dispatch_attempts + 1'),
        ]);
    }

    public function redispatchOrphaned(int $limit = 100): int
    {
        $cutoff = now()->subSeconds(max(30, (int) config('services.ai_redispatch_after_seconds', 120)));
        $maxDispatchAttempts = max(1, (int) config('services.ai_max_dispatch_attempts', 3));
        $stateManager = $this->stateManager ?? app(AiRunStateManager::class);

        $runs = AiChatRun::query()
            ->where('status', 'running')
            ->whereNull('heartbeat_at')
            ->whereNull('science_execution_id')
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('last_dispatched_at')
                    ->orWhere('last_dispatched_at', '<=', $cutoff);
            })
            ->with('session.user.aiAssistant')
            ->oldest('id')
            ->limit(max(1, $limit))
            ->get();

        $redispatched = 0;

        foreach ($runs as $run) {
            if ($stateManager->failIfWorkerDidNotStart($run)) {
                continue;
            }

            if ((int) $run->dispatch_attempts >= $maxDispatchAttempts) {
                $stateManager->failIfWorkerDidNotStart($run, force: true);

                continue;
            }

            $shouldDispatch = DB::transaction(function () use ($run, $maxDispatchAttempts): bool {
                $lockedRun = AiRunLock::find($run->id);

                return $lockedRun !== null
                    && $lockedRun->status === 'running'
                    && $lockedRun->heartbeat_at === null
                    && $lockedRun->science_execution_id === null
                    && (int) $lockedRun->dispatch_attempts < $maxDispatchAttempts;
            }, 3);

            if (! $shouldDispatch) {
                continue;
            }

            $this->dispatch($run->id, $this->effortForRun($run));
            $redispatched++;
        }

        return $redispatched;
    }

    public function effortForRun(AiChatRun $run, ?\App\Models\User $user = null): ThinkingEffort
    {
        $user ??= $run->session?->user;
        $assistant = $user === null
            ? null
            : ($user->relationLoaded('aiAssistant')
                ? $user->getRelation('aiAssistant')
                : $user->aiAssistant()->first());
        $rawEffort = $assistant?->thinking_effort;
        $effort = $rawEffort instanceof ThinkingEffort
            ? $rawEffort
            : (ThinkingEffort::tryFrom((string) $rawEffort) ?? ThinkingEffort::High);

        if ($user !== null) {
            $effort = app(\App\Services\Ai\Subscription\AiEntitlementGuard::class)->clampThinkingEffort($user, $effort);
        }

        $policy = \App\Services\Ai\Eco\EcoContextPolicy::fromArray($run->context_policy);
        $isEco = $run->response_mode === \App\Services\Ai\Enums\ResponseMode::Eco->value
            || ($policy !== null && $policy->instructionProfile === \App\Services\Ai\Eco\EcoContextPolicy::COMPACT_INSTRUCTIONS);
        if ($isEco) {
            $effort = $effort->clampTo(ThinkingEffort::ecoRootCap());
        }

        return $effort;
    }

    private function queueFor(ThinkingEffort $effort): string
    {
        return match ($effort) {
            ThinkingEffort::Off, ThinkingEffort::Low => (string) config('services.ai_fast_queue', 'ai-fast'),
            ThinkingEffort::High, ThinkingEffort::Max => (string) config('services.ai_heavy_queue', 'ai-heavy'),
        };
    }

    /** Long inference must never run inside the HTTP request lifecycle. */
    public function connection(): string
    {
        $configured = trim((string) config('services.ai_queue_connection'));
        $connection = $configured !== '' ? $configured
            : (app()->environment('local') ? 'database' : trim((string) config('queue.default')));
        if (! array_key_exists($connection, (array) config('queue.connections'))) {
            throw new InvalidArgumentException("Koneksi queue AI '{$connection}' tidak valid.");
        }
        if (! app()->environment('testing') && ! in_array(config("queue.connections.{$connection}.driver"), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            throw new InvalidArgumentException('AI membutuhkan queue persisten dengan worker terpisah; sync/deferred/background tidak didukung.');
        }

        return $connection;
    }
}
