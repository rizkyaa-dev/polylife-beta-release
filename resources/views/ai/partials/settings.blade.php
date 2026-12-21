<dialog class="ai-settings-dialog" data-ai-settings aria-labelledby="ai-settings-title" @if ($errors->any()) data-has-errors @endif>
    <div class="ai-settings-heading">
        <div><h2 id="ai-settings-title">Asisten, dengan gayamu.</h2><p>Atur nama dan cara asisten menjawab.</p></div>
        <button type="button" class="ai-icon-button" data-ai-settings-close aria-label="Tutup pengaturan"><x-ai.icon name="close" /></button>
    </div>
    <form action="{{ route('ai.settings.update') }}" method="POST" class="ai-settings-form">
        @csrf
        @if ($errors->any())
            <div class="ai-request-error" role="alert">{{ $errors->first() }}</div>
        @endif
        <label for="ai-assistant-name">Nama asisten</label>
        <input id="ai-assistant-name" name="assistant_name" value="{{ old('assistant_name', $assistant->assistant_name) }}" required maxlength="50">
        <fieldset>
            <legend>Gaya bicara</legend>
            <div class="ai-tone-options">
                @foreach (['friendly_peer' => ['Sahabat mahasiswa', 'Hangat dan suportif'], 'casual' => ['Santai', 'Akrab dan langsung'], 'formal' => ['Formal', 'Rapi dan terstruktur'], 'strict_coach' => ['Mentor disiplin', 'Tegas dan fokus']] as $tone => [$label, $description])
                    <label class="ai-tone-option">
                        <x-ai.square-radio name="personality_tone" :value="$tone" :checked="old('personality_tone', $assistant->personality_tone) === $tone" />
                        <span><strong>{{ $label }}</strong><span>{{ $description }}</span></span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        <fieldset data-ai-background-options>
            <legend>Latar percakapan</legend>
            <div class="ai-background-options">
                @foreach (['dots' => 'Dot Grid', 'grid' => 'Grid', 'plain' => 'Plain'] as $pattern => $label)
                    <label class="ai-tone-option">
                        <x-ai.square-radio name="chat_background" :value="$pattern" :checked="$pattern === 'dots'" />
                        <span class="ai-background-sample" data-pattern="{{ $pattern }}" aria-hidden="true"></span>
                        <strong>{{ $label }}</strong>
                    </label>
                @endforeach
            </div>
        </fieldset>
        @include('ai.partials.settings-mode')
        @if ($thinkingSupported)
            @php
                $settingsEffort = $effectiveThinkingEffort ?? $activeThinkingEffort;
                $settingsMaxRank = ($maxAllowedEffort ?? \App\Services\Ai\Enums\ThinkingEffort::Max)->rank();
            @endphp
            <fieldset>
                <legend>Thinking effort</legend>
                <p class="ai-field-help">Atur kedalaman penalaran asisten. Tingkat yang lebih tinggi dapat membutuhkan waktu lebih lama.</p>
                <div class="ai-settings-effort" data-ai-settings-effort>
                    <div class="ai-effort-heading"><strong data-ai-settings-effort-label>{{ ucfirst(old('thinking_effort', $settingsEffort->value)) }}</strong><x-ai.icon name="chevron-right" /></div>
                    <label class="sr-only" for="ai-settings-effort-slider">Tingkat penalaran: Off, Low, High, Max</label>
                    <input id="ai-settings-effort-slider" class="ai-effort-slider" type="range" min="0" max="{{ $settingsMaxRank }}" data-effort-stops="{{ $settingsMaxRank + 1 }}" step="1" value="{{ min($settingsMaxRank, (int) array_search(old('thinking_effort', $settingsEffort->value), array_column($thinkingEfforts, 'value'))) }}" aria-valuetext="{{ ucfirst(old('thinking_effort', $settingsEffort->value)) }}" data-ai-settings-effort-slider>
                <div class="ai-effort-options" hidden>
                    @foreach ($thinkingEfforts as $effort)
                        @if ($effort->rank() <= $settingsMaxRank)
                            <label class="ai-tone-option">
                                <input type="radio" name="thinking_effort" value="{{ $effort->value }}" @checked(old('thinking_effort', $settingsEffort->value) === $effort->value)>
                                <span><strong>{{ $effort->label() }}</strong><span>{{ $effort->description() }}</span></span>
                            </label>
                        @endif
                    @endforeach
                </div>
                </div>
            </fieldset>
        @else
            <input type="hidden" name="thinking_effort" value="{{ $activeThinkingEffort->value }}">
        @endif
        <label for="ai-instructions">Instruksi tambahan <span>(opsional)</span></label>
        <textarea id="ai-instructions" name="custom_instructions" rows="3" maxlength="2500" placeholder="Misalnya, jawab singkat dan gunakan bahasa Indonesia.">{{ old('custom_instructions', $assistant->custom_instructions) }}</textarea>
        <div class="ai-settings-actions">
            <button type="button" class="ai-button ai-button-quiet" data-ai-settings-close>Batal</button>
            <button type="submit" class="ai-button ai-button-primary">Simpan pengaturan</button>
        </div>
    </form>
</dialog>
