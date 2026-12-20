<?php

namespace App\Providers;

use App\Events\Security\UntrustedProxyHeadersDetected;
use App\Listeners\Auth\RevokeSessionsOnPasswordReset;
use App\Listeners\Security\LogUntrustedProxyHeaders;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\Providers\DeepSeekLlmClient;
use App\Services\Ai\Providers\GeminiLlmClient;
use App\Services\Ai\Providers\LmStudioLoadedModelClient;
use App\Services\Ai\Providers\MockLlmClient;
use App\Services\Ai\Providers\OpenAiLlmClient;
use App\Services\Ai\ResilientLlmClient;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mailer\Transport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\HolidayService::class);
        $this->app->scoped(\App\Support\Security\PushEndpointValidator::class);

        $this->app->bind(LlmClientInterface::class, function (): LlmClientInterface {
            if (app()->environment('testing')) {
                return new MockLlmClient;
            }

            $provider = strtolower(trim((string) config('services.ai_provider', 'gemini')));

            $client = match ($provider) {
                'openai' => new OpenAiLlmClient(
                    apiKey: $this->requiredAiKey('openai'),
                    model: (string) config('services.openai.model', 'gpt-4o-mini'),
                    baseUrl: (string) config('services.openai.base_url', 'https://api.openai.com/v1')
                ),
                'deepseek' => new DeepSeekLlmClient(
                    apiKey: $this->requiredAiKey('deepseek'),
                    model: (string) config('services.deepseek.model', 'deepseek-flash'),
                    baseUrl: (string) config('services.deepseek.base_url', 'https://api.deepseek.com')
                ),
                'gemini' => new GeminiLlmClient(
                    apiKey: $this->requiredAiKey('gemini'),
                    model: (string) config('services.gemini.model', 'gemini-2.5-flash')
                ),
                'lmstudio', 'vllm', 'ollama', 'openai-compatible' => $this->localAiClient($provider),
                'mock' => app()->environment('local')
                    ? new MockLlmClient
                    : throw new RuntimeException('AI_PROVIDER=mock hanya diizinkan pada environment local atau testing.'),
                default => throw new InvalidArgumentException("AI provider '{$provider}' tidak didukung."),
            };

            return $provider === 'mock'
                ? $client
                : new ResilientLlmClient($client, $provider);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerWriteRateLimiters();

        DB::whenQueryingForLongerThan(500, function (Connection $connection, $event): void {
            Log::warning('db.query.slow', [
                'connection' => $connection->getName(),
                'total_duration_ms' => round($connection->totalQueryDuration(), 2),
                'last_query_ms' => round((float) $event->time, 2),
                'sql' => mb_substr((string) $event->sql, 0, 300),
            ]);
        });

        if (! app()->isProduction() && ! app()->runningUnitTests()) {
            Model::preventLazyLoading();
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
                Log::warning('eloquent.lazy_loading', [
                    'model' => $model::class,
                    'relation' => $relation,
                ]);
            });
        }

        Event::listen(UntrustedProxyHeadersDetected::class, LogUntrustedProxyHeaders::class);
        Event::listen(PasswordReset::class, RevokeSessionsOnPasswordReset::class);

        RedirectIfAuthenticated::redirectUsing(function (Request $request): string {
            $user = $request->user();

            if ($user) {
                if (! $user->isActiveAccount()) {
                    return route('account.banned');
                }

                return route($user->defaultDashboardRouteName());
            }

            return route('workspace.home');
        });

        if (! app()->runningInConsole()) {
            $requestHost = request()->getHost();
            $isLocalHost = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true);
            $hotFile = public_path('hot');

            if (is_file($hotFile)) {
                $hotUrl = trim((string) file_get_contents($hotFile));
                $hotHost = parse_url($hotUrl, PHP_URL_HOST);

                if (! $isLocalHost && $hotHost && $hotHost !== $requestHost) {
                    Vite::useHotFile(storage_path('app/vite.hot'));
                }
            } elseif (! app()->environment('local')) {
                Vite::useHotFile(storage_path('app/vite.hot'));
            }

            if (! app()->environment('local')) {
                if (! app()->environment('testing')) {
                    $canonicalAppUrl = rtrim(trim((string) config('app.url')), '/');
                    if ($canonicalAppUrl !== '' && filter_var($canonicalAppUrl, FILTER_VALIDATE_URL) !== false) {
                        $canonicalHost = strtolower((string) parse_url($canonicalAppUrl, PHP_URL_HOST));
                        $normalizedRequestHost = strtolower(trim((string) $requestHost));
                        if ($canonicalHost !== '' && ($normalizedRequestHost === $canonicalHost || ! \App\Support\Security\ProxyTrustSettings::isTrustedHost($normalizedRequestHost))) {
                            URL::forceRootUrl($canonicalAppUrl);
                        }
                    }
                }

                URL::forceScheme('https');
            }
        }

        Mail::extend('mailtrap', function (array $config = []) {
            $dsn = $config['dsn'] ?? null;

            if (! $dsn) {
                $token = $config['token'] ?? null;

                if (! $token) {
                    throw new InvalidArgumentException('MAILTRAP_DSN or MAILTRAP_API_TOKEN must be set for the mailtrap mailer.');
                }

                $dsn = 'mailtrap+api://'.rawurlencode($token).'@default';
            }

            return Transport::fromDsn($dsn);
        });

        View::composer('*', function ($view) {
            $guestMode = request()->routeIs('guest.*');
            $view->with('guestMode', $guestMode);
        });
    }

    private function registerWriteRateLimiters(): void
    {
        RateLimiter::for('workspace-write', function (Request $request) {
            return Limit::perMinute(30)->by($this->writeLimiterKey($request, 'workspace-write'));
        });

        RateLimiter::for('api-write', function (Request $request) {
            return Limit::perMinute(30)->by($this->writeLimiterKey($request, 'api-write'));
        });

        RateLimiter::for('bulk-write', function (Request $request) {
            return Limit::perMinute(5)->by($this->writeLimiterKey($request, 'bulk-write'));
        });

        RateLimiter::for('ai-chat', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('services.ai_rate_limit_per_minute', 8)))
                ->by($this->writeLimiterKey($request, 'ai-chat'));
        });

        RateLimiter::for('ai-thinking-sync', function (Request $request) {
            return Limit::perMinute(60)->by($this->writeLimiterKey($request, 'ai-thinking-sync'));
        });
    }

    private function writeLimiterKey(Request $request, string $prefix): string
    {
        $userId = $request->user()?->getAuthIdentifier();
        $identifier = $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();

        return $prefix.':'.$identifier;
    }

    private function localAiClient(string $provider): OpenAiLlmClient
    {
        $baseUrl = trim((string) config('services.local_ai.base_url'));
        if ($baseUrl === '') {
            $baseUrl = (string) config("services.local_ai.default_base_urls.{$provider}");
        }
        $url = parse_url($baseUrl);
        if (! $url || ! in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
            || empty($url['host']) || array_intersect_key($url, array_flip(['user', 'pass', 'query', 'fragment']))) {
            throw new RuntimeException('AI_LOCAL_BASE_URL harus berupa URL dasar HTTP atau HTTPS yang valid.');
        }

        $model = trim((string) config('services.local_ai.model'));
        if ($model === '') {
            throw new RuntimeException('AI_LOCAL_MODEL harus berisi ID model yang disajikan oleh provider.');
        }

        $client = OpenAiLlmClient::class;
        if ($provider === 'lmstudio' && $model === 'auto') {
            if (! str_ends_with(rtrim($baseUrl, '/'), '/v1')) {
                throw new RuntimeException('Mode auto LM Studio membutuhkan AI_LOCAL_BASE_URL yang berakhir dengan /v1.');
            }

            $client = LmStudioLoadedModelClient::class;
        }

        return new $client(
            apiKey: trim((string) config('services.local_ai.api_key')),
            model: $model,
            baseUrl: $baseUrl,
            requiresApiKey: false,
            supportsStreaming: (bool) config('services.local_ai.streaming', true)
        );
    }

    private function requiredAiKey(string $provider): string
    {
        $key = (string) config("services.{$provider}.api_key", '');

        if ($key === '') {
            throw new RuntimeException(strtoupper($provider).'_API_KEY tidak dikonfigurasi.');
        }

        return $key;
    }
}
