<section class="ai-welcome" data-ai-welcome @if ($hasMessages) hidden @endif aria-labelledby="ai-greeting">
    <h1 id="ai-greeting">Halo, <span>{{ $displayName }}.</span><br>{{ $welcomePrompt ?? \App\Services\Ai\AiWelcomeGreetingService::DEFAULT_PROMPT }}</h1>
</section>
