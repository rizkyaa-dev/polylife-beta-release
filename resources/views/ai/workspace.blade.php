@extends('layouts.app')

@push('styles')
    @vite(['resources/css/ai-workspace.css'])
@endpush

@push('scripts')
    @vite(['resources/js/ai/workspace.js'])
@endpush

@section('workspace_canvas')
@php
    $hasMessages = $currentSession && ($currentSession->messages->isNotEmpty() || $activeRun);
    $displayName = auth()->user()->profile?->display_name ?: auth()->user()->name;
    $proposalStates = $currentSession?->proposals->keyBy('action_id') ?? collect();
    $activeThinkingEffort = $assistant->thinking_effort ?? \App\Services\Ai\Enums\ThinkingEffort::High;
    $subscriptionEnforced = (bool) config('ai_subscription.enforced', true);
    $entitlement = $aiEntitlement ?? ['plan_code' => 'free', 'plan_name' => 'Free', 'allowed_modes' => ['eco'], 'default_mode' => 'eco', 'max_thinking_effort' => 'low', 'bypass_limits' => false, 'five_hour_token_limit' => null, 'five_hour_tokens_remaining' => null, 'weekly_token_limit' => null, 'weekly_tokens_remaining' => null, 'monthly_token_limit' => 60000, 'monthly_tokens_remaining' => 60000];
    $defaultMode = $subscriptionEnforced ? ($entitlement['default_mode'] ?? 'eco') : 'default';
    $allowedModes = $subscriptionEnforced ? ($entitlement['allowed_modes'] ?? ['eco']) : ['default', 'eco'];
    $maxAllowedEffort = $subscriptionEnforced
        ? (\App\Services\Ai\Enums\ThinkingEffort::tryFrom((string) ($entitlement['max_thinking_effort'] ?? 'low')) ?? \App\Services\Ai\Enums\ThinkingEffort::Low)
        : \App\Services\Ai\Enums\ThinkingEffort::Max;
    $effectiveThinkingEffort = $activeThinkingEffort->clampTo($maxAllowedEffort);
@endphp
<main class="ai-workspace {{ $hasMessages ? 'has-messages' : '' }}" data-ai-workspace
    data-ai-response-mode="{{ $defaultMode }}"
    data-ai-thinking-effort="{{ $effectiveThinkingEffort->value }}"
    data-allowed-modes="{{ implode(',', $allowedModes) }}"
    data-max-thinking-effort="{{ $maxAllowedEffort->value }}"
    data-subscription-url="{{ route('ai-subscription.index') }}"
    data-mode-preference-scope="{{ $assistant->user_id }}"
    data-science-kernel-enabled="{{ $scienceKernelEnabled ? 'true' : 'false' }}"
    data-science-client-auto-execute="{{ $scienceClientAutoExecute ? 'true' : 'false' }}"
    @if ($scienceCacheScope) data-science-cache-scope="{{ $scienceCacheScope }}" @endif
    @if (! $hasMessages && ($welcomePromptKey ?? null) && $welcomePromptKey !== \App\Services\Ai\AiWelcomeGreetingService::DEFAULT_KEY) data-ai-welcome-key="{{ $welcomePromptKey }}" @endif
    data-session-id="{{ $currentSession?->id }}"
    data-active-run-id="{{ $activeRun?->id }}"
    data-active-run-prompt="{{ $activeRun?->userMessage?->content }}"
    data-active-run-message-id="{{ $activeRun?->user_message_id }}"
    data-chat-url="{{ route('ai.chat') }}"
    data-run-url-template="{{ route('ai.runs.show', ['run' => '__RUN__']) }}"
    data-cancel-run-url-template="{{ route('ai.runs.cancel', ['run' => '__RUN__']) }}"
    data-edit-url-template="{{ route('ai.messages.edit', ['message' => '__MESSAGE__']) }}"
    data-activate-branch-url-template="{{ route('ai.branches.activate', ['branch' => '__BRANCH__']) }}"
    data-messages-url-template="{{ route('ai.sessions.messages', ['session' => '__SESSION__']) }}"
    data-thinking-url="{{ route('ai.settings.thinking.update') }}"
    data-workspace-url="{{ route('ai.workspace') }}"
    data-confirm-url="{{ route('ai.action.confirm') }}"
    data-reject-url="{{ route('ai.action.reject') }}">
    @include('ai.partials.header')
    @if (session('success'))
        <p class="ai-notice" role="status">{{ session('success') }}</p>
    @endif
    <div class="ai-chat-stage">
        @include('ai.partials.welcome')
        <div class="ai-messages-wrap">
            <nav class="ai-turn-nav" data-ai-turn-nav aria-label="Navigasi percakapan" hidden>
                <div class="ai-turn-nav-track" data-ai-turn-track></div>
                <div class="ai-turn-tooltip" data-ai-turn-tooltip role="tooltip" hidden>
                    <p class="ai-turn-tooltip-title" data-ai-turn-tooltip-title></p>
                    <p class="ai-turn-tooltip-excerpt" data-ai-turn-tooltip-excerpt hidden></p>
                    <div class="ai-turn-tooltip-meta">
                        <span data-ai-turn-tooltip-index></span>
                        <span data-ai-turn-tooltip-time></span>
                    </div>
                </div>
            </nav>
            <section class="ai-messages" data-ai-messages aria-label="Isi percakapan" role="log" aria-live="polite" aria-relevant="additions" tabindex="0" @unless ($hasMessages) hidden @endunless>
                <div class="ai-messages-inner" data-ai-message-list>
                    @if ($hasEarlierMessages)
                        <button type="button" class="ai-load-earlier" data-ai-load-earlier>Muat percakapan sebelumnya</button>
                    @endif
                    @foreach ($currentSession?->messages ?? [] as $message)
                        @if (in_array($message->role, ['user', 'assistant']))
                            @include('ai.partials.message', ['message' => $message])
                        @endif
                    @endforeach
                    @if ($activeRun?->userMessage)
                        @include('ai.partials.message', ['message' => $activeRun->userMessage])
                        <article class="ai-message ai-message-assistant ai-thinking-indicator" data-ai-thinking-indicator aria-label="Asisten sedang memproses permintaan" aria-live="polite">
                            <div class="ai-message-mark"><x-ai.icon name="spark" /></div>
                            <div class="ai-message-body"><span data-ai-thinking-copy>Memproses permintaan</span><span class="ai-thinking-dots" aria-hidden="true"><i></i><i></i><i></i></span></div>
                        </article>
                    @endif
                </div>
            </section>
        </div>
        <div class="ai-compose-area">
            <div class="ai-request-error" data-ai-error hidden role="alert"><span data-ai-error-text></span><a class="ai-upgrade-link" data-ai-upgrade-link href="{{ route('ai-subscription.index') }}" hidden>Lihat Paket AI</a><button type="button" data-ai-retry>Coba lagi</button></div>
            @include('ai.partials.composer')
            @include('ai.partials.suggestions')
            <p class="ai-composer-note">AI bisa keliru. Periksa jawabannya.</p>
        </div>
    </div>
    @include('ai.partials.settings')
    <template data-ai-user-template>@include('ai.partials.message', ['message' => (object) ['id' => null, 'branch_id' => null, 'role' => 'user', 'content' => '', 'tool_calls_json' => [], 'revisions' => collect()]])</template>
    <template data-ai-assistant-template>@include('ai.partials.message', ['message' => (object) ['id' => null, 'branch_id' => null, 'role' => 'assistant', 'content' => '', 'tool_calls_json' => [], 'run' => null]])</template>
    <template data-ai-thinking-template>
        <article class="ai-message ai-message-assistant ai-thinking-indicator" data-ai-thinking-indicator aria-label="Asisten sedang memproses permintaan" aria-live="polite">
            <div class="ai-message-mark"><x-ai.icon name="spark" /></div>
            <div class="ai-message-body"><span data-ai-thinking-copy>Memproses permintaan</span><span class="ai-thinking-dots" aria-hidden="true"><i></i><i></i><i></i></span></div>
        </article>
    </template>
    <template data-ai-tool-icon-template><x-ai.icon name="tool" /></template>
    <template data-ai-terminal-icon-template><x-ai.icon name="terminal" /></template>
    <template data-ai-proposal-template>@include('ai.partials.proposal', ['proposal' => [], 'state' => null])</template>
    @include('ai.partials.code-preview')
</main>
@endsection
