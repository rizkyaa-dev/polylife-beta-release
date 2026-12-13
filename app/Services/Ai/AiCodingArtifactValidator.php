<?php

namespace App\Services\Ai;

use App\Services\Ai\Design\AiDesignArtifactEvaluator;
use App\Services\Ai\DTOs\AiCodingBrief;
use App\Services\Ai\DTOs\LlmResponse;

/** Structural acceptance only; generated code is never executed on the server. */
final class AiCodingArtifactValidator
{
    private const ALIASES = [
        'htm' => 'html', 'js' => 'javascript', 'node' => 'javascript', 'nodejs' => 'javascript',
        'ts' => 'typescript', 'py' => 'python', 'sh' => 'bash', 'shell' => 'bash', 'zsh' => 'bash',
        'cs' => 'csharp', 'c#' => 'csharp', 'c++' => 'cpp', 'rs' => 'rust', 'md' => 'markdown', 'txt' => 'text',
    ];

    private const LANGUAGES = [
        'html', 'css', 'javascript', 'typescript', 'php', 'python', 'java', 'csharp', 'cpp', 'c',
        'go', 'rust', 'dart', 'sql', 'bash', 'json', 'xml', 'svg', 'markdown', 'text',
    ];

    public function __construct(private readonly AiDesignArtifactEvaluator $designs, private readonly AiCodeFenceParser $fences = new AiCodeFenceParser) {}

    /** @return list<?string> Unknown extensions still require a label, chosen by the coder. */
    public function fileLanguages(AiCodingBrief $brief): array
    {
        return array_map(static function (string $file): ?string {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $language = self::ALIASES[$extension] ?? $extension;

            return in_array($language, self::LANGUAGES, true) ? $language : null;
        }, $brief->files);
    }

    public function errors(LlmResponse $response, AiCodingBrief $brief): array
    {
        $source = $response->content ?? '';
        if ($response->hasToolCalls() || blank($source) || strlen($source) > 180000) {
            return ['artifact' => 'Return bounded source files without tool calls.'];
        }
        $parsed = $this->fences->parse($source);
        $blocks = $parsed['blocks'];
        if (! $parsed['complete']) {
            return ['files' => 'Detected an unclosed or prematurely closed fenced block. Return one complete, closed, language-labelled fenced block per requested file. If a Markdown file (such as README.md) contains inner ``` code examples, wrap its outer file block in 4 backticks (````markdown) or tildes (~~~markdown).'];
        }
        if ($blocks === [] || count($blocks) !== count($brief->files)) {
            return ['files' => sprintf('Expected exactly %d fenced block(s) matching brief.files in order, found %d. Do not add extra fenced blocks in the explanation, and wrap Markdown files containing inner ``` examples in 4 backticks (````markdown) or tildes (~~~markdown).', count($brief->files), count($blocks))];
        }
        $languages = $this->fileLanguages($brief);
        foreach ($blocks as $index => $block) {
            if ($block['language'] === '' || blank($block['source'])) {
                return ['files' => 'Each source file needs a language label and nonempty contents.'];
            }
            $expectedLanguage = $languages[$index];
            $actualLanguage = self::ALIASES[$block['language']] ?? $block['language'];
            if ($expectedLanguage !== null && $actualLanguage !== $expectedLanguage) {
                return ['language' => sprintf('Block %d needs the label %s. Follow file_languages in order.', $index + 1, $expectedLanguage)];
            }
            if (in_array($block['language'], ['html', 'htm'], true)
                && preg_match('/<!doctype\s+html|<html\b/i', $block['source'])
                && ! preg_match('/<\/html\s*>/i', $block['source'])) {
                return ['html' => 'Complete the HTML document envelope.'];
            }
        }
        $report = $this->designs->evaluate($source);
        $errors = [];
        foreach ($report['checks'] ?? [] as $name => $check) {
            if ($check['status'] === 'fail') {
                $errors[$name] = 'Correct the detected static HTML defect (count: '.$check['count'].').';
            }
        }

        return $errors;
    }
}
