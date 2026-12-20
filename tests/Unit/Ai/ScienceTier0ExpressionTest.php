<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Science\Tier0\DimensionVector;
use App\Services\Ai\Science\Tier0\Tier0ExpressionRunner;
use App\Services\Ai\Science\Tier0\UnitRegistry;
use Tests\TestCase;

class ScienceTier0ExpressionTest extends TestCase
{
    public function test_tier0_is_disabled_by_default(): void
    {
        config(['ai_science.tier0.enabled' => false]);
        $result = app(Tier0ExpressionRunner::class)->evaluate('2 + 3');
        $this->assertSame('unsupported', $result->status);
    }

    public function test_evaluates_scientific_expression_with_compound_units_and_conversion(): void
    {
        config(['ai_science.tier0.enabled' => true]);
        $runner = app(Tier0ExpressionRunner::class);

        $ke = $runner->evaluate('0.5 * 2 kg * (10 m/s)^2 to kJ');
        $this->assertSame('computed', $ke->status);
        $this->assertSame('server_evaluated_expression', $ke->verificationStatus);
        $this->assertEqualsWithDelta(0.1, $ke->values['value'], 1e-12);
        $this->assertSame('kJ', $ke->unit);

        $speed = $runner->evaluate('90 km/h to m/s');
        $this->assertEqualsWithDelta(25.0, $speed->values['value'], 1e-12);

        $tempK = $runner->evaluate('25 degC to K');
        $this->assertEqualsWithDelta(298.15, $tempK->values['value'], 1e-9);

        $tempF = $runner->evaluate('100 degC to degF');
        $this->assertEqualsWithDelta(212.0, $tempF->values['value'], 1e-9);

        $gas = $runner->evaluate('R * 300 K', targetUnit: 'kJ/mol');
        $this->assertSame('computed', $gas->status);
        $this->assertEqualsWithDelta(2.4943387854, $gas->values['value'], 1e-6);

        $gasTotal = $runner->evaluate('R * 300 K * 2 mol', targetUnit: 'kJ');
        $this->assertSame('computed', $gasTotal->status);
        $this->assertEqualsWithDelta(4.9886775708, $gasTotal->values['value'], 1e-6);

        $res = $runner->evaluate('10 V / (2 kohm)', targetUnit: 'mA');
        $this->assertEqualsWithDelta(5.0, $res->values['value'], 1e-12);

        $fact = $runner->evaluate('5! + sqrt(16) + log10(1000)');
        $this->assertEqualsWithDelta(127.0, $fact->values['value'], 1e-12);

        $vars = $runner->evaluate('m * c^2', ['m' => '1 g', 'c' => '299792458 m/s'], targetUnit: 'TJ');
        $this->assertEqualsWithDelta(89.87551787368176, $vars->values['value'], 1e-6);
    }

    public function test_rejects_incompatible_dimensions_and_non_dimensionless_transcendentals(): void
    {
        config(['ai_science.tier0.enabled' => true]);
        $runner = app(Tier0ExpressionRunner::class);

        $badAdd = $runner->evaluate('5 m + 3 s');
        $this->assertSame('invalid_arguments', $badAdd->status);

        $badSin = $runner->evaluate('sin(5 m)');
        $this->assertSame('invalid_arguments', $badSin->status);

        $badConvert = $runner->evaluate('10 m to s');
        $this->assertSame('invalid_arguments', $badConvert->status);

        $divZero = $runner->evaluate('10 / 0');
        $this->assertSame('invalid_arguments', $divZero->status);

        $units = new UnitRegistry;
        $force = $units->toQuantity(1, 'N');
        $this->assertTrue($force->dimension->equals(new DimensionVector([1, 1, -2, 0, 0, 0, 0])));
    }
}
