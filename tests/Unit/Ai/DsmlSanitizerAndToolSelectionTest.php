<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\AiSystemInstructionBuilder;
use App\Services\Ai\AiToolSelectionService;
use App\Services\Ai\Science\Tier0\Tier0ExpressionRunner;
use App\Services\Ai\Support\DsmlSanitizer;
use Tests\TestCase;

class DsmlSanitizerAndToolSelectionTest extends TestCase
{
    public function test_dsml_sanitizer_strips_full_and_orphan_markup_without_touching_normal_text(): void
    {
        $fullLeak = "<｜｜DSML｜｜ calls>\n<｜｜DSML｜｜ invoke name=\"delegate_science_problem\">\n<｜｜DSML｜｜ parameter name=\"problem\" string=\"true\">Hitung</｜｜DSML｜｜ parameter>\n</｜｜DSML｜｜ invoke>\n</｜｜DSML｜｜ calls>";
        $this->assertTrue(DsmlSanitizer::contains($fullLeak));
        $this->assertSame('', DsmlSanitizer::strip($fullLeak));

        $orphanLeak = "Penjelasan awal.\n\n<｜｜DSML｜｜ invoke name=\"delegate_science_problem\">\n<｜｜DSML｜｜ parameter name=\"python_code\">print(1)</｜｜DSML｜｜ parameter>\n</｜｜DSML｜｜ invoke>\n</｜｜DSML｜｜ calls>";
        $this->assertSame('Penjelasan awal.', DsmlSanitizer::strip($orphanLeak));

        $asciiLeak = 'Hasil: <||DSML|| calls><||DSML|| invoke name="foo"></||DSML|| invoke></||DSML|| calls> selesai.';
        $this->assertSame('Hasil:  selesai.', DsmlSanitizer::strip($asciiLeak));

        $normal = 'Persamaan \(f(x) = x^2\) dengan \(|x| < 5\).';
        $this->assertFalse(DsmlSanitizer::contains($normal));
        $this->assertSame($normal, DsmlSanitizer::strip($normal));
    }

    public function test_tool_selector_ignores_math_substrings_and_keeps_real_workspace_domains(): void
    {
        $selector = app(AiToolSelectionService::class);

        $this->assertSame([], $selector->matchingDomains(
            'Tentukan jalur terpendek dari A ke F dan periksa nilai eigen serta jam belajar dengan Rp150.000 di reaktor alir berpengaduk.',
            []
        ));
        $this->assertSame([], $selector->matchingDomains('Evaluasi t500 dan rp150 pada x20.', []));

        $this->assertContains('finance', $selector->matchingDomains('Catat pengeluaran 50 ribu rupiah hari ini', []));
        $this->assertContains('courses', $selector->matchingDomains('Buka overview KPL401', []));
        $this->assertContains('courses', $selector->matchingDomains('Cek jadwal IF-101', []));
        $this->assertContains('academic', $selector->matchingDomains('Berapa IPK semester ini?', []));
        $this->assertContains('tasks', $selector->matchingDomains('Buatkan rencana belajar untuk UTS', []));
    }

    public function test_tier0_error_hints_python_code_only_when_tier2_enabled(): void
    {
        config(['ai_science.tier0.enabled' => true, 'ai_science.tier2.enabled' => false]);
        $runner = app(Tier0ExpressionRunner::class);
        $withoutTier2 = $runner->evaluate('m = 2.5 * kg');
        $this->assertSame('invalid_arguments', $withoutTier2->status);
        $this->assertStringNotContainsString('python_code', (string) $withoutTier2->error);

        config(['ai_science.tier2.enabled' => true]);
        $withTier2 = $runner->evaluate('m = 2.5 * kg');
        $this->assertSame('invalid_arguments', $withTier2->status);
        $this->assertStringContainsString('python_code', (string) $withTier2->error);
    }

    public function test_final_answer_instruction_forbids_dsml_and_xml_tool_markup(): void
    {
        $instruction = app(AiSystemInstructionBuilder::class)->forFinalAnswer('BASE');
        $this->assertStringContainsString('DSML', $instruction);
        $this->assertStringContainsString('markup pemanggilan tool', $instruction);
    }
}
