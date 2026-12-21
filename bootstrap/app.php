<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\EnsureGuestModeEnabled;
use App\Http\Middleware\EnsureWebUserIsActive;
use App\Http\Middleware\PreventBackHistory;
use App\Http\Middleware\PreventDuplicateWrite;
use App\Http\Middleware\RequestCorrelationMiddleware;
use App\Http\Middleware\SanitizeForwardedHeaders;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SuperAdminMiddleware;
use App\Http\Middleware\WorkspaceAccessMiddleware;
use App\Services\Ai\AiDataRetentionService;
use App\Services\Ai\AiRunDispatcher;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\Science\ScienceExecutionBroker;
use App\Services\ReminderPushService;
use App\Support\Security\ProxyTrustSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'super-admin' => SuperAdminMiddleware::class,
            'workspace-access' => WorkspaceAccessMiddleware::class,
            'active-account' => EnsureWebUserIsActive::class,
            'guest-mode' => EnsureGuestModeEnabled::class,
            'prevent-back-history' => PreventBackHistory::class,
            'prevent-duplicate-write' => PreventDuplicateWrite::class,
            'api-active' => EnsureApiUserIsActive::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
        $middleware->web(append: [
            EnsureWebUserIsActive::class,
            SecurityHeaders::class,
        ]);
        $middleware->authenticateSessions();
        $middleware->trustHosts();
        $middleware->replace(\Illuminate\Http\Middleware\TrustHosts::class, \App\Http\Middleware\TrustHosts::class);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustProxies::class);
        $middleware->prepend(SanitizeForwardedHeaders::class);
        $middleware->append(RequestCorrelationMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->call(function () {
            app(ScienceExecutionBroker::class)->recover();
        })->name('ai.science.recover')->everyMinute()->withoutOverlapping();
        $schedule->call(function () {
            app(ReminderPushService::class)->sendDueReminderPushes();
        })
            ->name('reminders.push.notifications')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->call(function () {
            app(AiRunStateManager::class)->expireStale();
        })
            ->name('ai.runs.expire-stale')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->call(function () {
            app(AiRunDispatcher::class)->redispatchOrphaned();
        })
            ->name('ai.runs.redispatch-orphaned')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->call(function () {
            app(\App\Services\Ai\Subscription\AiSubscriptionExpirationService::class)->expireDue();
        })
            ->name('ai.subscriptions.expire-due')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        $schedule->call(function () {
            app(AiDataRetentionService::class)->prune();
        })
            ->name('ai.data.prune-sensitive')
            ->dailyAt('03:30')
            ->withoutOverlapping();

        $schedule->command('sanctum:prune-expired --hours=24')
            ->dailyAt('03:45')
            ->withoutOverlapping();

        $schedule->call(function () {
            \App\Models\SyncOperation::query()
                ->where('created_at', '<', now()->subDays(30))
                ->limit(5000)
                ->delete();

            if (config('cache.default') === 'database') {
                \Illuminate\Support\Facades\DB::table((string) config('cache.stores.database.table', 'cache'))
                    ->where('expiration', '<=', now()->getTimestamp())
                    ->limit(5000)
                    ->delete();
            }
        })
            ->name('maintenance.prune-ephemeral-tables')
            ->dailyAt('04:00')
            ->withoutOverlapping();
    })
    ->create();
