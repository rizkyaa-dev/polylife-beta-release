<?php

namespace Tests\Unit\Ai;

use App\Models\AiChatRunStep;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\Contracts\ScienceRuntime;
use App\Services\Ai\Science\ScienceContractStore;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScienceContractStoreTest extends TestCase
{
    public function test_server_evaluated_tier0_and_tier2_contracts_are_reusable_while_client_scripts_are_not(): void
    {
        $store = app(ScienceContractStore::class);

        $tier0Step = new AiChatRunStep;
        $tier0Step->forceFill([
            'id' => 77,
            'tool_name' => AiScienceDelegation::TOOL_NAME,
            'status' => 'completed',
            'private_payload' => [
                'status' => 'computed',
                'tier' => 'tier0_expression',
                'version' => ScienceRuntime::VERSION,
                'model_verification' => 'server_executed',
                'result' => [
                    'status' => 'computed',
                    'values' => ['value' => 100.0],
                    'verification' => ['status' => 'server_evaluated_expression'],
                ],
            ],
        ]);

        $contract = $store->resolve(77, collect([77 => $tier0Step]));
        $this->assertSame('tier0_expression', $contract['tier']);
        $this->assertSame('server_evaluated_expression', $contract['reference_result']['verification']['status']);

        $tier2Step = new AiChatRunStep;
        $tier2Step->forceFill([
            'id' => 78,
            'tool_name' => AiScienceDelegation::TOOL_NAME,
            'status' => 'completed',
            'private_payload' => [
                'status' => 'computed',
                'tier' => 'tier2_sandbox',
                'version' => ScienceRuntime::VERSION,
                'model_verification' => 'server_executed',
                'result' => [
                    'status' => 'computed',
                    'values' => ['x' => 1.0],
                    'verification' => ['status' => 'server_sandbox_executed'],
                ],
            ],
        ]);
        $this->assertTrue($store->isUsable($tier2Step));

        $clientStep = new AiChatRunStep;
        $clientStep->forceFill([
            'id' => 79,
            'tool_name' => AiScienceDelegation::TOOL_NAME,
            'status' => 'completed',
            'private_payload' => [
                'status' => 'client_computed',
                'tier' => 'client_script',
                'result' => [
                    'status' => 'client_computed',
                    'values' => ['V' => 0.03],
                    'verification' => ['status' => 'client_reported_only'],
                ],
            ],
        ]);
        $this->assertFalse($store->isUsable($clientStep));

        $this->expectException(ValidationException::class);
        $store->resolve(79, collect([79 => $clientStep]));
    }
}
