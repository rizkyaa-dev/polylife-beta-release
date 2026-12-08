<header class="ai-topbar">
    <div class="ai-topbar-inner">
        <div class="ai-topbar-heading">
            <button type="button" class="ai-button ai-button-quiet mobile-nav-trigger" data-mobile-sidebar-open aria-label="Buka menu percakapan"><x-ai.icon name="menu" /></button>
            <div class="ai-assistant-title">
                <span class="ai-assistant-name"><span>{{ $assistant->assistant_name }}</span></span>
                <span class="ai-assistant-tone">{{ $assistant->personaLabel() }}</span>
            </div>
        </div>
        <div class="ai-topbar-actions">
            @php
                $badgePlan = $entitlement['plan_name'] ?? 'Free';
            @endphp
            <a href="{{ route('ai-subscription.index') }}" class="ai-plan-pill" data-ai-entitlement-badge title="Kelola langganan & kuota AI">
                <span data-ai-entitlement-plan>{{ $badgePlan }}</span>
            </a>
            <button type="button" class="ai-icon-button" data-ai-settings-open aria-label="Pengaturan asisten" title="Pengaturan asisten"><x-ai.icon name="settings" /></button>
        </div>
    </div>
</header>
