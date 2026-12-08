<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\Subscription\AiSubscriptionWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransWebhookController extends Controller
{
    public function __construct(
        private readonly AiSubscriptionWebhookService $webhookService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $transaction = $this->webhookService->handleNotification($request->all(), verifySignature: true);

        return response()->json([
            'status' => 'ok',
            'order_id' => $transaction->order_id,
            'transaction_status' => $transaction->status,
        ]);
    }
}
