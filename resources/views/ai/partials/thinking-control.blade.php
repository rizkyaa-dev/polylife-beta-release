@php
    $displayThinkingEffort = $effectiveThinkingEffort ?? $activeThinkingEffort;
    $maxThinkingRank = ($maxAllowedEffort ?? \App\Services\Ai\Enums\ThinkingEffort::Max)->rank();
    $allowedEffortLabels = collect($thinkingEfforts)
        ->filter(fn ($effort) => $effort->rank() <= $maxThinkingRank)
        ->map(fn ($effort) => $effort->label())
        ->implode(', ');
    $thinkingUpsellText = match (true) {
        $maxThinkingRank >= 3 => null,
        $maxThinkingRank === 2 => 'Penalaran Max tersedia di paket Pro.',
        default => 'Penalaran High tersedia di paket Plus, Max di paket Pro.',
    };
@endphp
<details class="ai-thinking-control" data-ai-thinking data-current-effort="{{ $displayThinkingEffort->value }}" data-max-effort-rank="{{ $maxThinkingRank }}">
    <summary aria-label="Atur tingkat thinking, saat ini {{ $displayThinkingEffort->label() }}" title="Atur kedalaman penalaran">
        <span>Penalaran</span>
        <strong data-ai-thinking-label>{{ $displayThinkingEffort->label() }}</strong>
        <x-ai.icon name="chevron-down" />
    </summary>
    <div class="ai-thinking-popover">
        <fieldset aria-describedby="ai-thinking-status">
            <legend class="sr-only">Kedalaman penalaran</legend>
            <div class="ai-thinking-mode-heading">
                @include('ai.partials.mode-control')
                <div class="ai-effort-heading"><strong data-ai-effort-preview>{{ $displayThinkingEffort->label() }}</strong><x-ai.icon name="chevron-right" /></div>
            </div>
            <label class="sr-only" for="ai-effort-slider">Tingkat penalaran: {{ $allowedEffortLabels }}</label>
            <input id="ai-effort-slider" class="ai-effort-slider" type="range" min="0" max="{{ $maxThinkingRank }}" data-effort-stops="{{ $maxThinkingRank + 1 }}" step="1" value="{{ min($maxThinkingRank, (int) array_search($displayThinkingEffort, $thinkingEfforts)) }}" aria-valuetext="{{ $displayThinkingEffort->label() }}" aria-describedby="ai-thinking-status" data-ai-effort-slider>
            <div class="ai-thinking-options" hidden>
                @foreach ($thinkingEfforts as $effort)
                    @if ($effort->rank() <= $maxThinkingRank)
                        <label>
                            <input type="radio" name="thinking_effort" value="{{ $effort->value }}" data-ai-thinking-option @checked($displayThinkingEffort === $effort)>
                            <span><strong>{{ $effort->label() }}</strong><small>{{ $effort->description() }}</small></span>
                        </label>
                    @endif
                @endforeach
            </div>
        </fieldset>
        @if ($thinkingUpsellText)
            <p class="ai-thinking-status">{{ $thinkingUpsellText }}</p>
        @endif
        <p id="ai-thinking-status" class="ai-thinking-status" data-ai-thinking-status role="status" aria-live="polite"></p>
    </div>
</details>
