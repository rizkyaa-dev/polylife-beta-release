<?php

namespace App\Services\Ai\Eco;

use App\Services\Ai\AiCodingDelegation;
use App\Services\Ai\AiToolSelectionService;
use App\Services\Ai\Science\AiScienceDelegation;

final class EcoToolSelector
{
    public const DISCOVER = 'discover_workspace_tools';

    public const RECALL = 'recall_conversation';

    private const MUTATION_PATTERN = '/\b(buat|buatkan|bikin|bikinkan|tambah|tambahkan|catat|catatkan|simpan|simpunkan|ubah|ubahkan|ganti|edit|update|pindah|pindahkan|hapus|arsip|arsipkan|pulih|pulihkan|restore|tandai|selesai|selesaikan|centang|atur|set|tunda|snooze|duplikat|salin|copy|ingatkan|pasang|revisi|koreksi|masukkan|record|create|add|save|change|move|delete|archive|mark|complete|schedule|remind)\b/iu';

    public function __construct(
        private readonly AiToolSelectionService $workspace,
        private readonly AiCodingDelegation $coding,
        private readonly AiScienceDelegation $science,
        private readonly EcoContextRelevance $relevance
    ) {}

    public function declarations(string $prompt, array $history, bool $compact = false, bool $includeCoding = true): array
    {
        $recentHistory = $this->relevance->isFollowUp($prompt) ? $history : [];
        $domains = $this->workspace->matchingDomains($prompt, $recentHistory);

        if (! $compact) {
            $base = $includeCoding
                ? $this->baseDeclarations()
                : array_values(array_filter(
                    $this->baseDeclarations(),
                    fn (array $tool): bool => ($tool['name'] ?? null) !== AiCodingDelegation::TOOL_NAME
                ));

            return [...$base, ...$this->sortedByName($this->workspace->forDomains($domains))];
        }

        $includeMutating = $this->hasMutationIntent($prompt, $recentHistory);

        return [...$this->compactBaseDeclarations(), ...$this->sortedByName($this->workspace->forDomains($domains, $includeMutating))];
    }

    public function discover(array $domains): array
    {
        return $this->workspace->forDomains($domains);
    }

    public function domainNames(): array
    {
        return $this->workspace->domainNames();
    }

    public function baseDeclarations(): array
    {
        return [$this->coding->declaration(), $this->science->declaration(), [
            'name' => self::DISCOVER,
            'description' => 'Make the PolyLife tools needed for this request available when they are not yet exposed. This does not read or modify workspace data.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['domains' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $this->workspace->domainNames()], 'minItems' => 1, 'maxItems' => 9]],
                'required' => ['domains'],
            ],
        ], [
            'name' => self::RECALL,
            'description' => 'Retrieve original conversation evidence on the current branch. Use before relying on shortened quotes, old constraints, artifacts or ambiguous references. Does not verify current workspace state.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'maxLength' => 500],
                    'message_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 4],
                ],
            ],
        ]];
    }

    /** @return list<array<string, mixed>> */
    public function compactBaseDeclarations(): array
    {
        // Coding delegation is disabled in Eco mode; expose only discover, recall, and science.
        return [
            [
                'name' => self::DISCOVER,
                'description' => 'Expose PolyLife tools for needed domains when missing.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['domains' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $this->workspace->domainNames()], 'minItems' => 1, 'maxItems' => 9]],
                    'required' => ['domains'],
                ],
            ],
            [
                'name' => self::RECALL,
                'description' => 'Fetch original conversation evidence or artifacts on this branch.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'maxLength' => 500],
                        'message_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 4],
                    ],
                ],
            ],
            $this->science->compactDeclaration(),
        ];
    }

    public function merge(array $current, array $additional): array
    {
        $byName = [];
        foreach ($current as $tool) {
            $byName[$tool['name']] = $tool;
        }
        foreach ($additional as $tool) {
            if (! array_key_exists($tool['name'], $byName)) {
                $byName[$tool['name']] = $tool;
            }
        }

        return array_values($byName);
    }

    private function hasMutationIntent(string $prompt, array $history): bool
    {
        $recent = collect($history)->where('role', 'user')->reverse()->take(2)->pluck('content')->implode(' ');

        return preg_match(self::MUTATION_PATTERN, trim($recent.' '.$prompt)) === 1;
    }

    /**
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    private function sortedByName(array $tools): array
    {
        usort($tools, static fn (array $a, array $b): int => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return $tools;
    }
}
