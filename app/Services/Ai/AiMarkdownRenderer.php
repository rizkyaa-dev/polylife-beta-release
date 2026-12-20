<?php

namespace App\Services\Ai;

use App\Services\Ai\Markdown\MathExtension;
use App\Services\Ai\Markdown\ReadableNumberExtension;
use Illuminate\Support\Str;

class AiMarkdownRenderer
{
    public function __construct(private readonly AiCodeArtifactRenderer $codeArtifactRenderer) {}

    public function render(?string $markdown, ?array $manifest = null): string
    {
        if ($markdown === null || $markdown === '') {
            return '';
        }

        $sanitized = $this->convertMarkdown($markdown);
        $sanitized = preg_replace('/(<table\b[^>]*>.*?<\/table>)/s', '<div class="ai-table-scroll" tabindex="0" role="region" aria-label="Tabel jawaban">$1</div>', $sanitized) ?? $sanitized;

        return $this->codeArtifactRenderer->decorate($sanitized, $manifest);
    }

    public function renderDocument(?string $markdown): string
    {
        if ($markdown === null || $markdown === '') {
            return '';
        }

        $sanitized = $this->convertMarkdown($markdown, [
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
        $sanitized = preg_replace('/(<table\b[^>]*>.*?<\/table>)/s', '<div class="catatan-table-scroll" tabindex="0" role="region" aria-label="Tabel catatan">$1</div>', $sanitized) ?? $sanitized;

        return preg_replace(
            '/<a\s+href="(https?:\/\/[^"]+)"(?![^>]*\btarget=)/i',
            '<a href="$1" target="_blank" rel="noopener noreferrer"',
            $sanitized
        ) ?? $sanitized;
    }

    private function convertMarkdown(string $markdown, array $extraOptions = []): string
    {
        $html = Str::markdown($markdown, array_merge([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 100,
        ], $extraOptions), [new MathExtension, new ReadableNumberExtension]);

        return strip_tags($html, '<p><br><strong><em><ul><ol><li><blockquote><pre><code><a><del><h1><h2><h3><h4><hr><table><thead><tbody><tr><th><td><span>');
    }
}
