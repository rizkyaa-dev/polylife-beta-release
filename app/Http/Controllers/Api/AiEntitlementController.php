<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiResetBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiEntitlementController extends Controller
{
    public function show(
        Request $request,
        AiEntitlementResolver $resolver,
        AiResetBankService $resetBank,
    ): JsonResponse {
        $user = $request->user();
        $entitlement = $resolver->summaryFor($user);
        $payload = ['entitlement' => $entitlement];

        if ($request->query('include') === 'reset_bank') {
            $payload['reset_bank'] = $resetBank->summaryFor($user, $entitlement);
        }

        return response()->json($payload);
    }
}
