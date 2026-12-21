<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use App\Services\Ai\Science\Routing\ScienceTierRouter;
use App\Services\Ai\Science\Tier1\PyodideContract;
use App\Services\Ai\Science\Tier2\ScienceSandboxClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScienceTierRouterAndContractsTest extends TestCase
{
    public function test_all_new_tiers_default_to_disabled(): void
    {
        $this->assertFalse(config('ai_science.tier0.enabled'));
        $this->assertFalse(config('ai_science.tier1.enabled'));
        $this->assertFalse(config('ai_science.tier2.enabled'));
    }

    public function test_router_selects_optimal_tier_without_double_billing(): void
    {
        config([
            'ai_science.tier0.enabled' => false,
            'ai_science.tier1.enabled' => false,
            'ai_science.tier2.enabled' => false,
            'services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true,
        ]);

        $router = app(ScienceTierRouter::class);
        $this->assertSame(
            ScienceExecutionTier::ClientScript,
            $router->select(['problem' => '2 + 2', 'expression' => '2 + 2'], hasClientRunner: true)
        );

        config(['ai_science.tier0.enabled' => true]);
        $this->assertSame(
            ScienceExecutionTier::Tier0Expression,
            $router->select(['problem' => '2 + 2', 'expression' => '2 + 2'], hasClientRunner: true)
        );

        config(['ai_science.tier1.enabled' => true]);
        $this->assertSame(
            ScienceExecutionTier::Tier1Pyodide,
            $router->select(['problem' => 'Solve stiff ODE'], hasClientRunner: true, clientSupportsPyodide: true)
        );
        $this->assertSame(
            ScienceExecutionTier::ClientScript,
            $router->select(['problem' => 'Solve stiff ODE'], hasClientRunner: true, clientSupportsPyodide: false)
        );

        config(['ai_science.tier2.enabled' => true]);
        $this->assertSame(
            ScienceExecutionTier::Tier2Sandbox,
            $router->select(['problem' => 'Solve PDE', 'python_code' => 'result = 1'], hasClientRunner: true)
        );
        $this->assertSame(
            ScienceExecutionTier::Tier2Sandbox,
            $router->select(['problem' => 'Mobile heavy solve', 'tier_hint' => 'heavy', 'python_code' => 'result = 1'], hasClientRunner: true)
        );
        $this->assertSame(
            ScienceExecutionTier::ClientScript,
            $router->select(['problem' => 'Mobile heavy solve', 'tier_hint' => 'heavy'], hasClientRunner: true)
        );
        $this->assertSame(
            ScienceExecutionTier::Unsupported,
            $router->select(['problem' => 'No client runner and no python_code'], hasClientRunner: false)
        );
    }

    public function test_pyodide_contract_validates_and_keeps_client_reported_only_trust(): void
    {
        config(['ai_science.tier1.enabled' => true]);
        $contract = app(PyodideContract::class);
        $program = $contract->validateProgram([
            'source' => 'def compute(inputs): return {"values": {"x": 42}, "checks": [{"name": "ok", "passed": True}]}',
            'inputs' => ['a' => 1],
            'packages' => ['numpy', 'sympy'],
            'checks' => ['ok'],
        ], ['x']);

        $result = $contract->receipt(['program' => $program], [
            'values' => ['x' => 42],
            'checks' => [['name' => 'ok', 'passed' => true]],
        ], null);

        $this->assertSame('client_computed', $result->status);
        $this->assertSame('client_reported_only', $result->verificationStatus);
        $this->assertSame(42, $result->values['x']);
    }

    public function test_tier2_sandbox_client_executes_via_http_adapter_when_enabled(): void
    {
        config([
            'ai_science.tier2.enabled' => true,
            'ai_science.tier2.url' => 'http://science-sandbox:8090',
            'ai_science.tier2.token' => 'test-secret',
        ]);
        Http::fake([
            'http://science-sandbox:8090/execute' => Http::response([
                'status' => 'computed',
                'values' => ['eigenvalues' => [1.0, 3.0]],
                'units' => ['eigenvalues' => '1'],
                'checks' => [['name' => 'trace_match', 'passed' => true, 'residual' => 0.0]],
                'artifacts' => [],
                'duration_ms' => 120,
                'backend_version' => 'python-sandbox-1',
            ], 200),
        ]);

        $result = app(ScienceSandboxClient::class)->execute([
            'code' => 'result = {"values": {"eigenvalues": [1.0, 3.0]}}',
            'inputs' => [],
        ]);

        $this->assertSame('computed', $result->status);
        $this->assertSame('server_sandbox_executed', $result->verificationStatus);
        $this->assertEquals([1.0, 3.0], $result->values['eigenvalues']);
        Http::assertSent(fn ($req) => $req->hasHeader('X-Sandbox-Token', 'test-secret')
            && str_contains($req->body(), '"inputs":{}'));

        $listResult = app(ScienceSandboxClient::class)->execute([
            'code' => 'result = 1',
            'inputs' => [1, 2],
        ]);
        $this->assertSame('invalid_arguments', $listResult->status);
    }
}
