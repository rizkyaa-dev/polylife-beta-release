@php
    $isUser = $message->role === 'user';
    $revisions = $isUser ? collect($message->revisions ?? []) : collect();
    $revisionIndex = $revisions->search(fn ($revision) => (int) $revision->id === (int) ($message->id ?? 0));
    $revisionIndex = $revisionIndex === false ? 0 : $revisionIndex;
    $previousRevision = $revisionIndex > 0 ? $revisions->get($revisionIndex - 1) : null;
    $nextRevision = $revisionIndex < $revisions->count() - 1 ? $revisions->get($revisionIndex + 1) : null;
    $run = $isUser ? null : ($message->run ?? null);
    $hasProcess = $run && $run->steps->isNotEmpty();
    $stepLabels = $hasProcess ? \App\Services\Ai\Science\Client\ClientComputationPresenter::labels($run->steps) : [];
    $failedScriptCount = $hasProcess ? $run->steps->filter(fn ($step) => ($step->public_metadata['execution_mode'] ?? null) === 'client_script' && \App\Services\Ai\Science\Client\ClientComputationPresenter::status($step) === 'failed')->count() : 0;
    $scriptCount = $hasProcess ? \App\Services\Ai\Science\Client\ClientComputationPresenter::count($run->steps) : 0;
@endphp
<article class="ai-message ai-message-{{ $message->role }}"
    @unless ($isUser) data-reply-source="{{ $message->content }}" @endunless
    @if ($message->id ?? null) data-message-id="{{ $message->id }}" @endif
    @if ($message->branch_id ?? null) data-branch-id="{{ $message->branch_id }}" @endif
    @if ($message->created_at ?? null) data-message-time="{{ $message->created_at instanceof \DateTimeInterface ? $message->created_at->toIso8601String() : $message->created_at }}" @endif
    aria-label="{{ $isUser ? 'Pesan kamu' : 'Jawaban asisten' }}">
    @unless ($isUser)
        <div class="ai-message-mark {{ $hasProcess ? 'ai-message-mark-process' : '' }}"><x-ai.icon name="spark" /></div>
    @endunless
    <div class="ai-message-body">
        @unless ($isUser)
            @if ($hasProcess)
                <details class="ai-process" data-ai-process>
                    <summary><span>Proses AI · {{ max(1, (int) ceil(($run->duration_ms ?? 0) / 1000)) }} dtk{{ $scriptCount ? ' · '.$scriptCount.' skrip' : '' }}{{ $failedScriptCount ? ' · '.$failedScriptCount.' gagal' : '' }}</span><x-ai.icon name="chevron-down" /></summary>
                    <ol class="ai-process-steps">
                        @foreach ($run->steps as $step)
                            <li class="ai-process-step ai-process-step-{{ $step->kind }}" data-status="{{ \App\Services\Ai\Science\Client\ClientComputationPresenter::status($step) }}">
                                <span class="ai-process-step-mark">@if ($step->kind === 'tool_call')<x-ai.icon :name="($step->public_metadata['execution_mode'] ?? null) === 'client_script' ? 'terminal' : 'tool'" />@endif</span>
                                <div>
                                    <strong>{{ $stepLabels[$step->id] }}</strong>
                                    @php($localComputation = \App\Services\Ai\Science\Client\ClientComputationPresenter::details($step->private_payload))
                                    @if ($localComputation)
                                        <details class="ai-client-computation">
                                            <summary>{{ $localComputation['failure_message'] ? 'Skrip dan detail kegagalan' : 'Skrip dan hasil lokal · belum terverifikasi independen' }}</summary>
                                            @if ($localComputation['failure_message'])
                                                <p class="ai-client-computation-error" role="status">{{ $localComputation['failure_message'] }}</p>
                                            @endif
                                            <p class="ai-client-computation-description"><strong>Maksud perhitungan:</strong> {{ $localComputation['description'] }}</p>
                                            <pre>{{ $localComputation['source'] }}

Input:
{{ json_encode($localComputation['inputs'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}

Hasil:
{{ json_encode($localComputation['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                        </details>
                                    @endif
                                    <small>{{ $step->kind === 'tool_call' ? 'Aktivitas alat' : 'Pemrosesan AI' }}@if ($step->duration_ms !== null) · {{ max(1, (int) round($step->duration_ms / 1000)) }} dtk @endif · {{ \App\Services\Ai\Science\Client\ClientComputationPresenter::status($step) === 'failed' ? 'Gagal' : 'Selesai' }}</small>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </details>
            @endif
            <div class="ai-message-text" data-message-text>{!! app(\App\Services\Ai\AiMarkdownRenderer::class)->render($message->content, \App\Services\Ai\AiCodeArtifactManifest::forRun($run)) !!}</div>
        @else
            <div class="ai-user-message-content" data-ai-user-content>
                <div class="ai-message-text" data-message-text>{{ $message->content }}</div>
                <form class="ai-message-edit-form" data-ai-edit-form hidden>
                    <label for="ai-edit-{{ $message->id ?? 'template' }}"><x-ai.icon name="rename" /> Edit pesan</label>
                    <textarea id="ai-edit-{{ $message->id ?? 'template' }}" maxlength="{{ \App\Services\Ai\AiMessageLimits::MAX_CHARACTERS }}" rows="1" required data-ai-edit-input>{{ $message->content }}</textarea>
                    <p class="ai-message-edit-error" data-ai-edit-error hidden role="alert"></p>
                    <div class="ai-message-edit-actions">
                        <span class="ai-edit-hint">Shift + Enter untuk baris baru</span>
                        <button type="button" class="ai-button ai-button-quiet" data-ai-edit-cancel>Batal</button>
                        <button type="submit" class="ai-button ai-button-primary" data-ai-edit-save>Kirim ulang <x-ai.icon name="send" /></button>
                    </div>
                </form>
            </div>
        @endunless
        @php($copyLabel = $isUser ? 'Salin pesan' : 'Salin jawaban')
        <div class="ai-message-actions" data-ai-message-actions>
            <button type="button" class="ai-message-action" data-ai-copy-message aria-label="{{ $copyLabel }}" title="{{ $copyLabel }}">
                <x-ai.icon name="copy" />
                <span role="status" class="sr-only"></span>
            </button>
            @if ($isUser)
                <button type="button" class="ai-message-action" data-ai-edit-open aria-label="Edit pesan" title="Edit pesan"><x-ai.icon name="rename" /></button>
                <div class="ai-version-nav" data-ai-version-nav @if ($revisions->count() <= 1) hidden @endif>
                    <button type="button" data-ai-version-branch="{{ $previousRevision?->branch_id }}" aria-label="Tampilkan versi sebelumnya" @disabled(! $previousRevision)><x-ai.icon name="chevron-left" /></button>
                    <span data-ai-version-counter>{{ $revisions->isEmpty() ? '1 / 1' : ($revisionIndex + 1).' / '.$revisions->count() }}</span>
                    <button type="button" data-ai-version-branch="{{ $nextRevision?->branch_id }}" aria-label="Tampilkan versi berikutnya" @disabled(! $nextRevision)><x-ai.icon name="chevron-right" /></button>
                </div>
            @endif
        </div>
        @unless ($isUser)
            <div class="ai-proposals" data-message-proposals>
                @foreach ($message->tool_calls_json ?? [] as $proposal)
                    @include('ai.partials.proposal', ['proposal' => $proposal, 'state' => $proposalStates->get($proposal['action_id'])])
                @endforeach
            </div>
            <div class="ai-action-acknowledgements" data-action-acknowledgements aria-live="polite"></div>
        @endunless
    </div>
</article>
