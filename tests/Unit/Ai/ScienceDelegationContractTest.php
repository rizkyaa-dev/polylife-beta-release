<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\ScienceTaskPolicy;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScienceDelegationContractTest extends TestCase
{
    public function test_main_cannot_bind_invented_output_names_absent_from_original_problem(): void
    {
        $this->expectException(ValidationException::class);
        (new AiScienceDelegation)->request(['problem' => 'Analyze steady state and transient response.',
            'output_names' => ['C1_ss_mgL', 'C2_ss_mgL', 'time_to_95pct_min']],
            'Analyze two reactors. Report concentrations C1 and C2 and the time to reach 95%.');
    }

    public function test_output_name_must_be_a_complete_literal_identifier_not_a_substring(): void
    {
        $this->expectException(ValidationException::class);
        (new AiScienceDelegation)->request(['problem' => 'Compute volume.', 'output_names' => ['V']], 'Compute V1 from the supplied dimensions.');
    }

    public function test_explicit_user_names_and_user_required_method_are_preserved(): void
    {
        $original = 'Use RK4. Return C2_final and target_met_at_0.08. Do not use an analytical substitute.';
        $request = (new AiScienceDelegation)->request(['problem' => 'Solve the original task.',
            'output_names' => ['C2_final', 'target_met_at_0.08']], $original);
        $this->assertSame($original, $request['original_problem']);
        $this->assertSame(['C2_final', 'target_met_at_0.08'], $request['output_names']);
    }

    public function test_exact_full_problem_copies_are_referenced_without_losing_original_facts(): void
    {
        $original = "Compute both stages.\nQ=0.4 m3/min. Preserve tolerance 0.00001.";
        $request = (new AiScienceDelegation)->request(['problem' => $original, 'context' => $original, 'output_names' => []], $original);
        $this->assertSame($original, $request['original_problem']);
        $this->assertNotSame($original, $request['problem']);
        $this->assertArrayNotHasKey('context', $request);
    }

    public function test_stage_brief_and_prior_result_remain_distinct_from_original_scope(): void
    {
        $request = (new AiScienceDelegation)->request(['problem' => 'Only compute the design stage.',
            'context' => 'Prior client-reported C2=40.1929 mg/L; unverified.', 'output_names' => []],
            'Compute steady state, transient response and design.');
        $this->assertSame('Only compute the design stage.', $request['problem']);
        $this->assertSame('Prior client-reported C2=40.1929 mg/L; unverified.', $request['context']);
    }

    public function test_backend_original_overrides_model_supplied_original_before_name_validation(): void
    {
        $this->expectException(ValidationException::class);
        (new AiScienceDelegation)->request(['problem' => 'Compute volume.', 'original_problem' => 'Return fabricated_key',
            'output_names' => ['fabricated_key']], 'Compute the volume.');
    }

    public function test_both_modes_publish_the_same_brief_ownership_contract(): void
    {
        $origTier0 = config('ai_science.tier0.enabled');
        $origTier2 = config('ai_science.tier2.enabled');
        config(['ai_science.tier0.enabled' => false, 'ai_science.tier2.enabled' => false]);
        try {
            $delegation = new AiScienceDelegation;
            foreach ([$delegation->instruction(), $delegation->ecoInstruction()] as $instruction) {
                $this->assertSame(1, substr_count($instruction, '[SCOPE-ONLY SCIENCE BRIEF]'));
                $this->assertStringContainsString('the science agent derives equations', $instruction);
                $this->assertStringContainsString('never force a script count', $instruction);
            }
            $schema = $delegation->declaration()['parameters'];
            $this->assertStringContainsString('never invent output names', $schema['properties']['output_names']['description']);
        } finally {
            config(['ai_science.tier0.enabled' => $origTier0, 'ai_science.tier2.enabled' => $origTier2]);
        }
    }

    public function test_follow_up_keeps_output_names_from_authenticated_prior_user_messages(): void
    {
        $delegation = new AiScienceDelegation;
        $request = $delegation->request(['problem' => 'Repeat the previous calculation with the updated tolerance.',
            'output_names' => ['C2_final']], 'Use tolerance 1e-6 this time.', ['Return C2_final for the reactor.']);
        $this->assertSame(['C2_final'], $request['output_names']);
        $this->assertSame($request, $delegation->request($request));
    }

    public function test_model_context_cannot_authorize_an_invented_output_key(): void
    {
        $this->expectException(ValidationException::class);
        (new AiScienceDelegation)->request(['problem' => 'Calculate the result.', 'context' => 'User asked for invented_name.',
            'output_names' => ['invented_name']], 'Calculate the result.');
    }

    public function test_a_separate_software_request_must_come_from_the_current_user_message(): void
    {
        $this->expectException(ValidationException::class);
        (new AiScienceDelegation)->request([
            'problem' => 'Compute the volume.', 'context' => 'Build a Python CLI', 'software_request' => 'Build a Python CLI',
        ], 'Tulis dan jalankan skrip untuk menghitung volume.', ['Build a Python CLI']);
    }

    public function test_eco_modes_lazy_load_science_presentation_without_duplicating_sections(): void
    {
        $delegation = new AiScienceDelegation;
        $answerPolicy = ScienceTaskPolicy::ANSWER_INSTRUCTION;

        $this->assertSame(0, substr_count($delegation->compactEcoInstruction(), '[SCIENCE ANSWER PRESENTATION]'));
        $this->assertSame(0, substr_count($delegation->ecoInstruction(), '[SCIENCE ANSWER PRESENTATION]'));

        $promotedWithScience = $delegation->ecoInstruction().$delegation->ecoEvidenceInstruction(includeAnswerPolicy: false);
        $this->assertSame(1, substr_count($promotedWithScience, '[SCIENCE ANSWER PRESENTATION]'));
        $this->assertSame(1, substr_count($promotedWithScience, $answerPolicy));

        $ecoWithScience = $delegation->compactEcoInstruction().$delegation->ecoEvidenceInstruction(includeAnswerPolicy: true);
        $this->assertSame(1, substr_count($ecoWithScience, '[SCIENCE ANSWER PRESENTATION]'));
        $this->assertSame(1, substr_count($ecoWithScience, $answerPolicy));
    }

    public function test_compact_and_full_schemas_keep_output_names_optional_and_self_describing(): void
    {
        $delegation = new AiScienceDelegation;

        foreach ([
            'full' => $delegation->declaration()['parameters'],
            'compact' => $delegation->compactDeclaration()['parameters'],
        ] as $mode => $schema) {
            $this->assertSame(['problem'], $schema['required'], "{$mode} schema should match sometimes validation on output_names.");
            $this->assertNotEmpty($schema['properties']['output_names']['description'] ?? null, "{$mode} schema must describe output_names verbatim rule.");
            $this->assertStringContainsString('verbatim', $schema['properties']['output_names']['description']);
            $this->assertStringContainsString('never invent', $schema['properties']['output_names']['description']);
            $this->assertNotEmpty($schema['properties']['software_request']['description'] ?? null, "{$mode} schema must describe software_request rule.");
            $this->assertStringContainsString('quote', strtolower($schema['properties']['software_request']['description']));
        }

        $request = $delegation->request(['problem' => 'Hitung energi kinetik.'], 'hitung saja!');
        $this->assertArrayNotHasKey('output_names', $request);
    }

    public function test_compact_science_declaration_and_instruction_forbid_unsolicited_recomputation(): void
    {
        $delegation = new AiScienceDelegation;
        $compactDesc = strtolower($delegation->compactDeclaration()['description']);
        $this->assertStringContainsString('capability questions', $compactDesc);
        $this->assertStringContainsString('already-computed', $compactDesc);

        $originalTier2 = config('ai_science.tier2.enabled');
        try {
            config(['ai_science.tier2.enabled' => false]);
            $localCompact = strtolower($delegation->compactEcoInstruction());
            $this->assertStringContainsString('do not call for concepts, capability questions', $localCompact);
            $this->assertStringContainsString('already-computed results', $localCompact);

            config(['ai_science.tier2.enabled' => true]);
            $tier2Compact = strtolower($delegation->compactEcoInstruction());
            $this->assertStringContainsString('concepts, capability questions', $tier2Compact);
            $this->assertStringContainsString('already-computed results', $tier2Compact);
        } finally {
            config(['ai_science.tier2.enabled' => $originalTier2]);
        }
    }

    public function test_enabled_server_tiers_expose_variables_and_align_execution_instructions(): void
    {
        $delegation = new AiScienceDelegation;
        $origTier0 = config('ai_science.tier0.enabled');
        $origTier2 = config('ai_science.tier2.enabled');

        try {
            config(['ai_science.tier0.enabled' => false, 'ai_science.tier2.enabled' => true]);
            foreach ([$delegation->declaration()['parameters']['properties'], $delegation->compactDeclaration()['parameters']['properties']] as $props) {
                $this->assertArrayHasKey('python_code', $props);
                $this->assertArrayHasKey('tier_hint', $props);
                $this->assertArrayHasKey('variables', $props);
                $this->assertArrayNotHasKey('expression', $props);
                $this->assertArrayNotHasKey('target_unit', $props);
            }
            foreach ([$delegation->instruction(), $delegation->ecoInstruction()] as $instruction) {
                $this->assertStringContainsString('[SCIENCE EXECUTION BRIEF]', $instruction);
                $this->assertStringContainsString('python_code', $instruction);
                $this->assertStringNotContainsString('Do not prescribe a derived model', $instruction);
            }

            config(['ai_science.tier0.enabled' => true, 'ai_science.tier2.enabled' => false]);
            $tier0Props = $delegation->declaration()['parameters']['properties'];
            $this->assertArrayHasKey('expression', $tier0Props);
            $this->assertArrayHasKey('target_unit', $tier0Props);
            $this->assertArrayHasKey('variables', $tier0Props);
            $this->assertArrayNotHasKey('python_code', $tier0Props);
            $this->assertStringContainsString('supply expression', $delegation->instruction());

            config(['ai_science.tier0.enabled' => true, 'ai_science.tier2.enabled' => true]);
            $bothProps = $delegation->declaration()['parameters']['properties'];
            foreach (['expression', 'target_unit', 'python_code', 'tier_hint', 'variables'] as $key) {
                $this->assertArrayHasKey($key, $bothProps);
            }
            $compactBothProps = $delegation->compactDeclaration()['parameters']['properties'];
            $this->assertStringContainsString('result=', $compactBothProps['python_code']['description']);
            $this->assertStringContainsString('compute(inputs)', $compactBothProps['python_code']['description']);
            $this->assertStringContainsString('no = or ;', $compactBothProps['expression']['description']);
            $this->assertNotEmpty($compactBothProps['target_unit']['description'] ?? null);
            $this->assertNotEmpty($compactBothProps['variables']['description'] ?? null);
        } finally {
            config(['ai_science.tier0.enabled' => $origTier0, 'ai_science.tier2.enabled' => $origTier2]);
        }
    }
}
