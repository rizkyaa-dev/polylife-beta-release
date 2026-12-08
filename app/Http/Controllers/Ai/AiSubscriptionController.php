<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiChatSession;
use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\UserAiAssistant;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiResetBankService;
use App\Services\Ai\Subscription\AiSubscriptionCheckoutService;
use App\Services\Ai\Subscription\AiSubscriptionSchema;
use App\Services\Ai\Subscription\AiSubscriptionWebhookService;
use App\Services\Ai\Subscription\MidtransSnapClient;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class AiSubscriptionController extends Controller
{
    public function __construct(
        private readonly AiEntitlementResolver $entitlementResolver,
        private readonly AiResetBankService $resetBankService,
        private readonly AiSubscriptionCheckoutService $checkoutService,
        private readonly AiSubscriptionWebhookService $webhookService,
        private readonly MidtransSnapClient $snapClient,
    ) {}

    public function index(Request $request): View
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');
        AiPlan::ensureDefaults();
        $user = $request->user();

        $entitlement = $this->entitlementResolver->summaryFor($user);
        $plans = AiPlan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->orderBy('sort_order')
            ->orderBy('price_idr')
            ->get();

        $transactions = AiPaymentTransaction::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(20)
            ->get();

        $activeSubscription = $user->aiSubscriptions()
            ->with('plan')
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->orderByDesc('ends_at')
            ->first();

        $sessions = AiChatSession::query()
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->latest('id')
            ->limit(15)
            ->get();

        $assistant = UserAiAssistant::query()->firstOrNew(
            ['user_id' => $user->id],
            [
                'assistant_name' => 'PolyBot',
                'personality_tone' => 'friendly_peer',
            ]
        );

        return view('ai-subscription.index', [
            'entitlement' => $entitlement,
            'resetBank' => $this->resetBankService->summaryFor($user, $entitlement),
            'plans' => $plans,
            'transactions' => $transactions,
            'activeSubscription' => $activeSubscription,
            'sessions' => $sessions,
            'currentSession' => null,
            'assistant' => $assistant,
            'midtransConfigured' => $this->snapClient->isConfigured(),
            'midtransClientKey' => $this->snapClient->clientKey(),
            'midtransSnapJsUrl' => $this->snapClient->snapJsUrl(),
            'highlightedOrderId' => $request->query('order_id'),
        ]);
    }

    public function claimReset(Request $request): RedirectResponse
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');

        $validated = $request->validate([
            'window_type' => ['required', Rule::in(['five_hour', 'weekly', 'monthly'])],
        ]);

        try {
            $ticket = $this->resetBankService->claimCheckpoint($request->user(), $validated['window_type']);
            $label = match ($ticket->window_type) {
                'five_hour' => 'Reset 5 Jam (berlaku 7 hari)',
                'weekly' => 'Reset Mingguan (berlaku 1 bulan)',
                default => 'Reset Bulanan (berlaku 3 bulan)',
            };

            return redirect()
                ->route('ai-subscription.index', ['tab' => 'kuota'])
                ->with('success', "Tiket {$label} berhasil diklaim ke Usage limit resets.");
        } catch (DomainException $exception) {
            return redirect()
                ->route('ai-subscription.index', ['tab' => 'kuota'])
                ->with('error', $exception->getMessage());
        }
    }

    public function useReset(Request $request): RedirectResponse
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');

        $validated = $request->validate([
            'window_type' => ['required', Rule::in(['five_hour', 'weekly', 'monthly'])],
        ]);

        try {
            $ticket = $this->resetBankService->useTicket($request->user(), $validated['window_type']);
            $label = match ($ticket->window_type) {
                'five_hour' => '5 Jam',
                'weekly' => 'Mingguan',
                default => 'Bulanan',
            };

            return redirect()
                ->route('ai-subscription.index', ['tab' => 'kuota'])
                ->with('success', "Kuota {$label} berhasil di-reset ke 100%.");
        } catch (DomainException $exception) {
            return redirect()
                ->route('ai-subscription.index', ['tab' => 'kuota'])
                ->with('error', $exception->getMessage());
        }
    }

    public function checkout(Request $request): JsonResponse
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');
        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
        ]);

        $plan = AiPlan::query()
            ->where('code', $validated['plan_code'])
            ->where('is_active', true)
            ->where('is_public', true)
            ->firstOrFail();

        try {
            $transaction = $this->checkoutService->createCheckout($request->user(), $plan);

            return response()->json([
                'status' => 'success',
                'order_id' => $transaction->order_id,
                'snap_token' => $transaction->snap_token,
                'redirect_url' => $transaction->snap_redirect_url,
                'amount_idr' => $transaction->amount_idr,
                'sync_url' => route('ai-subscription.sync', ['orderId' => $transaction->order_id]),
            ], 201);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage() ?: 'Transaksi pembayaran belum dapat dibuat.',
            ], $this->snapClient->isConfigured() ? 422 : 503);
        }
    }

    public function sync(Request $request, string $orderId): JsonResponse
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');
        try {
            $transaction = $this->webhookService->syncTransactionStatus($request->user(), $orderId);

            return response()->json([
                'status' => 'success',
                'transaction_status' => $transaction->status,
                'order_id' => $transaction->order_id,
                'entitlement' => $this->entitlementResolver->summaryFor($request->user()),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Status pembayaran belum dapat diperbarui saat ini.',
            ], 422);
        }
    }
}
