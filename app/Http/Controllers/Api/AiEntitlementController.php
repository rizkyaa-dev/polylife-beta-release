<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiEntitlementController extends Controller
{
    public function show(Request $request, AiEntitlementResolver $resolver): JsonResponse
    {
        return response()->json([
            'entitlement' => $resolver->summaryFor($request->user()),
        ]);
    }
}
