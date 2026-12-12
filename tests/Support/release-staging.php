<?php

use App\Models\AiChatRun;
use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\AiResetBank;
use App\Models\AiResetTicket;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use App\Services\Ai\Subscription\AiSubscriptionWebhookService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '13306'
    || ! in_array(getenv('DB_DATABASE'), ['polylife_staging', 'polylife_restore'], true)
    || getenv('DB_URL')) {
    throw new RuntimeException('Release rehearsal requires the isolated Actions database.');
}

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error::class.' at '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});

$email = 'release-fixture@example.invalid';
$order = 'POLYLIFE-RELEASE-FIXTURE';
$command = $argv[1] ?? '';
if ($command === 'seed-user') {
    User::factory()->create(['email' => $email]);
    exit;
}

$user = User::query()->where('email', $email)->firstOrFail();

switch ($command) {
    case 'enqueue':
        $mode = class_exists(AiEntitlementGuard::class)
            ? app(AiEntitlementGuard::class)->resolveRequestedMode($user, null)
            : ResponseMode::Default;
        $turn = app(AiAgentOrchestrator::class)->enqueue(
            $user,
            'Halo PolyBot.',
            responseMode: $mode,
        );
        echo $turn['run']->id;
        break;

    case 'run-status':
        echo AiChatRun::query()->findOrFail((int) ($argv[2] ?? 0))->status;
        break;

    case 'completed':
        $run = AiChatRun::query()->findOrFail((int) ($argv[2] ?? 0));
        if ($run->status !== 'completed' || $run->attempts !== 1
            || ! filled($run->assistantMessage?->content)) {
            throw new RuntimeException("Run {$run->id} did not complete exactly once ({$run->status}).");
        }
        break;

    case 'seed-billing':
        $plan = AiPlan::query()->where('code', 'pro')->firstOrFail();
        AiPaymentTransaction::query()->create([
            'order_id' => $order,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'provider' => 'midtrans',
            'amount_idr' => $plan->price_idr,
            'status' => 'pending',
        ]);
        AiResetBank::query()->create(['user_id' => $user->id, 'balance_tokens' => 10000]);
        AiResetTicket::query()->create([
            'user_id' => $user->id,
            'window_type' => 'five_hour',
            'status' => 'available',
            'token_cost' => 5000,
            'claimed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
        break;

    case 'settle':
    case 'refund-notification':
        $signatureSecret = config('services.midtrans.signature_secret_key');
        if (! is_string($signatureSecret) || $signatureSecret === '' || $signatureSecret === config('services.midtrans.server_key')) {
            throw new RuntimeException('Release rehearsal requires a separate Midtrans signature fixture.');
        }
        $transaction = AiPaymentTransaction::query()->where('order_id', $order)->firstOrFail();
        $amount = $transaction->amount_idr.'.00';
        $payload = [
            'order_id' => $order,
            'status_code' => '200',
            'gross_amount' => $amount,
            'transaction_status' => $command === 'settle' ? 'settlement' : 'refund',
            'payment_type' => 'qris',
            'signature_key' => hash('sha512', $order.'200'.$amount.$signatureSecret),
        ];
        if ($command === 'refund-notification') {
            echo json_encode($payload, JSON_THROW_ON_ERROR);
            break;
        }
        config(['services.midtrans.is_production' => false]);
        app(AiSubscriptionWebhookService::class)->handleNotification($payload);
        app(AiSubscriptionWebhookService::class)->handleNotification($payload);
        if ($transaction->fresh()->status !== 'paid'
            || UserAiSubscription::query()->where('payment_transaction_id', $transaction->id)
                ->where('status', 'active')->count() !== 1) {
            throw new RuntimeException('Fixture settlement did not grant exactly one active subscription.');
        }
        break;

    case 'refunded':
        $transaction = AiPaymentTransaction::query()->where('order_id', $order)->firstOrFail();
        if ($transaction->status !== 'refunded' || $transaction->subscription?->status !== 'cancelled') {
            throw new RuntimeException('The webhook did not apply the fixture refund.');
        }
        break;

    case 'daily-usage':
        echo (int) DB::table('ai_usage_ledgers')->where('user_id', $user->id)
            ->where('period_type', 'daily')->sum('total_tokens');
        break;

    case 'subscription-digest':
    case 'billing-digest':
        $rows = [];
        $tables = ['ai_payment_transactions', 'user_ai_subscriptions', 'ai_reset_banks', 'ai_reset_tickets'];
        if ($command === 'billing-digest') {
            $tables[] = 'ai_usage_ledgers';
        }
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->where('user_id', $user->id)->orderBy('id')->get();
            if ($rows[$table]->isEmpty()) {
                throw new RuntimeException("Fixture is missing {$table} data.");
            }
        }
        echo hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        break;

    default:
        throw new InvalidArgumentException('Unknown release rehearsal command.');
}
