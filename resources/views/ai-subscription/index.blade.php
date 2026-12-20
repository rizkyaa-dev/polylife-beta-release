@extends('layouts.app')

@push('styles')
    @vite(['resources/css/ai-workspace.css'])
@endpush

@push('scripts')
    @if ($midtransConfigured)
        <script src="{{ $midtransSnapJsUrl }}" data-client-key="{{ $midtransClientKey }}"></script>
    @endif
    @vite(['resources/js/ai-subscription.js'])
@endpush

@section('workspace_canvas')
@php
    $isUnlimited = (bool) ($entitlement['bypass_limits'] ?? false);
    $fiveHourLimit = $entitlement['five_hour_token_limit'] ?? null;
    $fiveHourUsed = (int) ($entitlement['five_hour_tokens_used'] ?? 0);
    $fiveHourResetsAt = !empty($entitlement['five_hour_resets_at']) ? \Illuminate\Support\Carbon::parse($entitlement['five_hour_resets_at'])->timezone('Asia/Jakarta') : null;
    $weeklyLimit = $entitlement['weekly_token_limit'] ?? null;
    $weeklyUsed = (int) ($entitlement['weekly_tokens_used'] ?? 0);
    $weeklyResetsAt = !empty($entitlement['weekly_resets_at']) ? \Illuminate\Support\Carbon::parse($entitlement['weekly_resets_at'])->timezone('Asia/Jakarta') : null;
    $monthlyLimit = $entitlement['monthly_token_limit'] ?? ($entitlement['cycle_token_limit'] ?? null);
    $monthlyUsed = (int) ($entitlement['monthly_tokens_used'] ?? ($entitlement['cycle_tokens_used'] ?? 0));
    $monthlyResetsAt = !empty($entitlement['monthly_resets_at']) ? \Illuminate\Support\Carbon::parse($entitlement['monthly_resets_at'])->timezone('Asia/Jakarta') : null;
    $endsAt = !empty($entitlement['ends_at']) ? \Illuminate\Support\Carbon::parse($entitlement['ends_at'])->timezone('Asia/Jakarta') : null;

    $allowedModesLabel = collect($entitlement['allowed_modes'] ?? ['eco'])->map(fn ($m) => ucfirst($m))->implode(' & ');

    $primaryQuota = collect([
        ['label' => 'Kuota 5 Jam', 'limit' => $fiveHourLimit, 'used' => $fiveHourUsed],
        ['label' => 'Kuota Mingguan', 'limit' => $weeklyLimit, 'used' => $weeklyUsed],
        ['label' => 'Kuota Bulanan', 'limit' => $monthlyLimit, 'used' => $monthlyUsed],
    ])->first(fn ($q) => $q['limit'] !== null);

    if ($isUnlimited) {
        $primaryQuotaLabel = 'Kuota AI';
        $primaryQuotaValue = 'Tanpa batas';
    } elseif ($primaryQuota !== null) {
        $usedPct = min(100, (int) round(($primaryQuota['used'] / max(1, $primaryQuota['limit'])) * 100));
        $primaryQuotaLabel = $primaryQuota['label'];
        $primaryQuotaValue = 'Sisa '.max(0, 100 - $usedPct).'%';
    } else {
        $primaryQuotaLabel = 'Kuota AI';
        $primaryQuotaValue = 'Aktif';
    }

    $pendingTxCount = $transactions->where('status', 'pending')->count();
    $assistantName = $assistant->assistant_name ?? 'PolyBot';
    $validTabs = ['paket', 'kuota', 'riwayat'];
    $requestedTab = (string) request()->query('tab', '');
    $initialTab = in_array($requestedTab, $validTabs, true)
        ? $requestedTab
        : (filled($highlightedOrderId ?? null) ? 'riwayat' : 'paket');
@endphp

<main class="ai-sub-shell" data-ai-subscription-page data-workspace-url="{{ route('ai.workspace') }}">
    <header class="ai-sub-topbar">
        <div class="ai-sub-topbar-inner">
            <div class="ai-sub-topbar-heading">
                <button type="button" class="ai-button ai-button-quiet mobile-nav-trigger" data-mobile-sidebar-open aria-label="Buka menu percakapan">
                    <x-ai.icon name="menu" />
                </button>
                <div class="min-w-0">
                    <h1 class="ai-sub-topbar-title">Langganan AI</h1>
                    <p class="ai-sub-topbar-subtitle">
                        Kelola paket {{ $assistantName }}, sisa kuota, dan riwayat pembayaran Midtrans.
                    </p>
                </div>
            </div>
            <a href="{{ route('ai.workspace') }}" class="ai-sub-back-link">
                <x-ai.icon name="chevron-left" class="h-4 w-4" />
                <span>Kembali ke Chat</span>
            </a>
        </div>
    </header>

    <div class="ai-sub-main">
        <div class="space-y-5">
            @if (session('success'))
                <div class="ai-sub-alert ai-sub-alert-success" role="status">{{ session('success') }}</div>
            @endif
            @if (session('error'))
                <div class="ai-sub-alert ai-sub-alert-error" role="alert">{{ session('error') }}</div>
            @endif
            <div data-subscription-alert hidden class="ai-sub-alert" role="alert"></div>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_280px] xl:grid-cols-[minmax(0,1fr)_296px] lg:items-start">

                {{-- Kolom Kanan (Desktop): Rail Ringkasan & Navigasi Tab --}}
                <aside class="min-w-0 lg:sticky lg:top-6 lg:order-2">
                    <div class="ai-sub-rail-card">
                        <section class="ai-sub-rail-header">
                            <div class="flex items-center gap-3.5">
                                <div class="ai-sub-rail-badge-icon">
                                    <x-ai.icon name="spark" class="h-6 w-6" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <h2 class="truncate text-base font-bold">Paket {{ $entitlement['plan_name'] }}</h2>
                                        <span class="ai-sub-pill ai-sub-pill-accent text-[10px]">
                                            {{ $entitlement['source_label'] }}
                                        </span>
                                    </div>
                                    <p class="mt-0.5 truncate text-xs ai-sub-muted">
                                        @if ($endsAt)
                                            Berlaku s/d {{ $endsAt->format('d M Y H:i') }} WIB
                                        @else
                                            Status aktif
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <div class="ai-sub-rail-summary">
                                <button type="button" data-ai-subscription-jump="kuota" class="ai-sub-rail-item">
                                    <span class="ai-sub-rail-item-label">Mode AI</span>
                                    <span class="ai-sub-rail-item-value">{{ $allowedModesLabel }}</span>
                                </button>
                                <button type="button" data-ai-subscription-jump="kuota" class="ai-sub-rail-item">
                                    <span class="ai-sub-rail-item-label">Thinking Maksimal</span>
                                    <span class="ai-sub-rail-item-value">{{ $entitlement['max_thinking_effort_label'] }}</span>
                                </button>
                                <button type="button" data-ai-subscription-jump="kuota" class="ai-sub-rail-item">
                                    <span class="ai-sub-rail-item-label">{{ $primaryQuotaLabel }}</span>
                                    <span class="ai-sub-rail-item-value">{{ $primaryQuotaValue }}</span>
                                </button>
                                <button type="button" data-ai-subscription-jump="riwayat" class="ai-sub-rail-item">
                                    <span class="ai-sub-rail-item-label">Transaksi</span>
                                    <span class="ai-sub-rail-item-value">
                                        {{ $transactions->count() }} riwayat
                                        @if ($pendingTxCount > 0)
                                            · {{ $pendingTxCount }} pending
                                        @endif
                                    </span>
                                </button>
                            </div>
                        </section>

                        <nav class="ai-sub-rail-nav" role="tablist" aria-label="Menu langganan AI">
                            @foreach ([
                                'paket' => [
                                    'label' => 'Paket AI',
                                    'desc' => 'Pilih & upgrade paket',
                                    'icon' => 'spark',
                                ],
                                'kuota' => [
                                    'label' => 'Kuota Pemakaian',
                                    'desc' => 'Sisa kuota sesi, mingguan & bulanan',
                                    'icon' => 'tokens',
                                ],
                                'riwayat' => [
                                    'label' => 'Riwayat Transaksi',
                                    'desc' => 'Status & pembayaran Midtrans',
                                    'icon' => 'wallet',
                                ],
                            ] as $key => $item)
                                <button type="button"
                                        role="tab"
                                        data-ai-subscription-tab="{{ $key }}"
                                        aria-selected="{{ $initialTab === $key ? 'true' : 'false' }}"
                                        class="ai-sub-rail-tab {{ $initialTab === $key ? 'is-active' : '' }}">
                                    <x-ai.icon :name="$item['icon']" class="h-5 w-5 shrink-0 opacity-90" />
                                    <span class="min-w-0">
                                        <span class="ai-sub-rail-tab-title">{{ $item['label'] }}</span>
                                        <span class="ai-sub-rail-tab-desc">{{ $item['desc'] }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </nav>
                    </div>
                </aside>

                {{-- Kolom Kiri (Desktop): Konten Tab Aktif --}}
                <div class="min-w-0 space-y-5 lg:order-1">
                    {{-- Tab 1: Paket AI --}}
                    <div data-ai-subscription-panel="paket" role="tabpanel" class="space-y-5" @if ($initialTab !== 'paket') hidden @endif>
                        @unless ($midtransConfigured)
                            <div class="ai-sub-alert ai-sub-alert-warning">
                                Pembayaran Midtrans belum dikonfigurasi oleh admin. Paket berbayar tetap dapat diaktifkan secara manual oleh Super Admin.
                            </div>
                        @endunless

                        <section class="ai-sub-panel p-5 sm:p-6 space-y-5">
                            <div class="ai-sub-panel-header">
                                <div>
                                    <p class="ai-sub-eyebrow">Pilihan Paket</p>
                                    <h2 class="ai-sub-heading">Paket {{ $assistantName }}</h2>
                                    <p class="mt-1 text-sm ai-sub-muted">
                                        Pilih paket sesuai kebutuhan mode AI, kapasitas thinking, dan kenyamanan pemakaian.
                                    </p>
                                </div>
                                <span class="ai-sub-pill ai-sub-pill-accent">
                                    Aktif: {{ $entitlement['plan_name'] }}
                                </span>
                            </div>

                            <div class="grid gap-4 md:grid-cols-3">
                                @foreach ($plans as $plan)
                                    @php
                                        $isCurrent = $entitlement['plan_code'] === $plan->code;
                                        $modes = collect($plan->normalizedAllowedModes())->map(fn ($m) => ucfirst($m))->implode(' & ');
                                    @endphp
                                    <article class="ai-sub-plan-card {{ $isCurrent ? 'is-current' : '' }}">
                                        <div class="space-y-3">
                                            <div class="flex items-center justify-between gap-2">
                                                <h3 class="text-lg font-bold">{{ $plan->name }}</h3>
                                                @if ($isCurrent)
                                                    <span class="ai-sub-pill ai-sub-pill-accent">Aktif</span>
                                                @endif
                                            </div>
                                            <p class="text-2xl font-extrabold">
                                                @if ($plan->price_idr <= 0)
                                                    Gratis
                                                @else
                                                    Rp {{ number_format($plan->price_idr, 0, ',', '.') }}
                                                    <span class="text-xs font-normal ai-sub-muted">/ {{ $plan->duration_days }} hari</span>
                                                @endif
                                            </p>
                                            @if ($plan->description)
                                                <p class="text-sm ai-sub-muted">{{ $plan->description }}</p>
                                            @endif
                                            <ul class="ai-sub-plan-features">
                                                <li>Mode AI: <strong>{{ $modes }}</strong></li>
                                                <li>Thinking Maksimal: <strong>{{ $plan->maxThinkingEffortEnum()->label() }}</strong></li>
                                                <li>Sesi 5 Jam: <strong>{{ $plan->five_hour_token_limit !== null ? 'Batas sesi 5 jam' : 'Tanpa batas sesi' }}</strong></li>
                                                <li>Kuota Mingguan: <strong>{{ $plan->weekly_token_limit !== null ? 'Reset tiap 7 hari' : 'Tanpa batas mingguan' }}</strong></li>
                                                <li>Kuota Bulanan: <strong>{{ $plan->monthly_token_limit !== null ? 'Reset tiap 30 hari' : 'Tanpa batas bulanan' }}</strong></li>
                                            </ul>
                                        </div>

                                        <div class="mt-5">
                                            @if ($plan->price_idr <= 0)
                                                <button type="button" disabled class="ai-sub-cta">
                                                    {{ $isCurrent ? 'Paket Default Aktif' : 'Paket Bawaan' }}
                                                </button>
                                            @else
                                                <button type="button"
                                                    data-checkout-plan="{{ $plan->code }}"
                                                    data-checkout-url="{{ route('ai-subscription.checkout') }}"
                                                    @disabled(! $midtransConfigured)
                                                    class="ai-sub-cta">
                                                    {{ $isCurrent ? 'Perpanjang '.$plan->name : 'Pilih '.$plan->name }}
                                                </button>
                                            @endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        </section>
                    </div>

                    {{-- Tab 2: Kuota Pemakaian --}}
                    <div data-ai-subscription-panel="kuota" role="tabpanel" class="space-y-5" @if ($initialTab !== 'kuota') hidden @endif>
                        <section class="ai-sub-panel p-5 sm:p-6 space-y-4">
                            <div class="ai-sub-panel-header">
                                <div>
                                    <p class="ai-sub-eyebrow">Pemakaian Kuota</p>
                                    <h2 class="ai-sub-heading">{{ $weeklyLimit !== null ? 'Kuota Sesi & Mingguan' : 'Kuota Sesi, Mingguan & Bulanan' }}</h2>
                                    @if ($weeklyLimit !== null)
                                        <p class="mt-1 text-xs ai-sub-muted">Kuota utama diperbarui setiap 7 hari (estimasi bulanan mengikuti 4&times; siklus mingguan).</p>
                                    @endif
                                </div>
                                <span class="ai-sub-pill">Paket {{ $entitlement['plan_name'] }}</span>
                            </div>

                            @php
                                $quotaBuckets = [
                                    ['title' => 'Batas Sesi 5 Jam', 'limit' => $fiveHourLimit, 'used' => $fiveHourUsed, 'resetsAt' => $fiveHourResetsAt, 'barClass' => '', 'emptyDesc' => 'Bebas burst tanpa batas 5 jam', 'resetFormat' => 'H:i'],
                                    ['title' => 'Batas Mingguan (7 Hari)', 'limit' => $weeklyLimit, 'used' => $weeklyUsed, 'resetsAt' => $weeklyResetsAt, 'barClass' => 'is-accent', 'emptyDesc' => 'Tidak memakai batas mingguan', 'resetFormat' => 'd M Y H:i'],
                                ];
                                if ($weeklyLimit === null) {
                                    $quotaBuckets[] = ['title' => 'Batas Bulanan (30 Hari)', 'limit' => $monthlyLimit, 'used' => $monthlyUsed, 'resetsAt' => $monthlyResetsAt, 'barClass' => 'is-eco', 'emptyDesc' => 'Tidak memakai batas bulanan', 'resetFormat' => 'd M Y H:i'];
                                }
                            @endphp
                            <div class="grid gap-4 {{ count($quotaBuckets) === 2 ? 'md:grid-cols-2' : 'md:grid-cols-3' }}">
                                @foreach ($quotaBuckets as $bucket)
                                    <div class="ai-sub-quota-card">
                                        <p class="text-xs font-semibold uppercase tracking-wide ai-sub-muted">{{ $bucket['title'] }}</p>
                                        @if ($isUnlimited)
                                            <p class="mt-2 text-2xl font-bold">Tanpa batas</p>
                                            <p class="mt-1 text-xs ai-sub-muted">Bypass aktif oleh Super Admin</p>
                                        @elseif ($bucket['limit'] === null)
                                            <p class="mt-2 text-2xl font-bold">∞</p>
                                            <p class="mt-1 text-xs ai-sub-muted">{{ $bucket['emptyDesc'] }}</p>
                                        @else
                                            @php
                                                $pct = min(100, (int) round(($bucket['used'] / max(1, $bucket['limit'])) * 100));
                                                $remainingPct = max(0, 100 - $pct);
                                            @endphp
                                            <div class="mt-2 flex items-baseline justify-between gap-2">
                                                <p class="text-xl font-bold tabular-nums">Sisa {{ $remainingPct }}%</p>
                                                <span class="text-xs font-semibold ai-sub-muted">Terpakai {{ $pct }}%</span>
                                            </div>
                                            <div class="ai-sub-progress-track">
                                                <div class="ai-sub-progress-bar {{ $bucket['barClass'] }}" style="width: {{ $pct }}%"></div>
                                            </div>
                                            <p class="mt-2 text-xs ai-sub-muted">
                                                {{ $bucket['resetsAt'] ? 'Reset '.$bucket['resetsAt']->format($bucket['resetFormat']).' WIB' : 'Mulai saat chat pertama' }}
                                            </p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </section>

                        @if (($resetBank['enabled'] ?? false) === true)
                            @php
                                $checkpoints = $resetBank['checkpoints'] ?? [];
                                $checkpointCount = max(1, count($checkpoints));
                                $highestClaimable = $resetBank['highest_claimable'] ?? null;
                                $nextCheckpoint = $resetBank['next_checkpoint'] ?? null;
                                $claimTarget = $highestClaimable ?? $nextCheckpoint ?? ($checkpoints[0] ?? null);
                            @endphp
                            <section class="ai-sub-panel p-5 sm:p-6 space-y-4">
                                <div class="ai-sub-panel-header">
                                    <div>
                                        <p class="ai-sub-eyebrow">Bank Reset</p>
                                        <h2 class="ai-sub-heading">Tabungan Sisa Kuota &amp; Checkpoint</h2>
                                    </div>
                                    <button type="button"
                                            class="ai-sub-pill ai-sub-pill-accent ai-sub-pill-btn"
                                            data-bank-terms-open
                                            aria-haspopup="dialog">
                                        S&amp;K
                                    </button>
                                </div>

                                <div class="ai-sub-quota-card space-y-3">
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <div>
                                            @if ($highestClaimable !== null)
                                                <p class="text-sm font-semibold">
                                                    Siap diklaim: <span class="text-[var(--ai-accent)]" data-bank-status-label>{{ $highestClaimable['title'] }}</span>
                                                </p>
                                                <p class="text-xs ai-sub-muted">
                                                    @if ($nextCheckpoint !== null)
                                                        Menuju {{ $nextCheckpoint['title'] }} ({{ $nextCheckpoint['progress_pct'] }}%)
                                                    @else
                                                        Semua checkpoint tercapai
                                                    @endif
                                                </p>
                                            @elseif ($nextCheckpoint !== null)
                                                <p class="text-sm font-semibold">
                                                    Menuju {{ $nextCheckpoint['title'] }} · <span class="tabular-nums">{{ $nextCheckpoint['progress_pct'] }}%</span>
                                                </p>
                                                <p class="text-xs ai-sub-muted">
                                                    @if (!empty($resetBank['five_hour_cooldown_label']))
                                                        Tiket 5 Jam baru bisa diklaim lagi {{ $resetBank['five_hour_cooldown_label'] }} (maks. 1× / 7 hari)
                                                    @else
                                                        Klaim aktif saat sekat mencapai 100%
                                                    @endif
                                                </p>
                                            @endif
                                        </div>

                                        @if ($claimTarget !== null)
                                            <form method="POST" action="{{ route('ai-subscription.reset-bank.claim') }}" class="shrink-0">
                                                @csrf
                                                <input type="hidden" name="window_type" value="{{ $claimTarget['window_type'] }}" data-bank-claim-input>
                                                <button type="submit"
                                                        class="ai-sub-cta !w-auto px-5"
                                                        data-bank-claim-btn
                                                        @disabled($highestClaimable === null)>
                                                    Klaim
                                                </button>
                                            </form>
                                        @endif
                                    </div>

                                    <div class="ai-sub-bank-track" style="grid-template-columns: repeat({{ $checkpointCount }}, minmax(0, 1fr));" aria-label="Progress checkpoint Bank Reset">
                                        @foreach ($checkpoints as $cp)
                                            <div class="ai-sub-bank-seg" title="{{ $cp['title'] }}: {{ $cp['progress_pct'] }}%">
                                                <div class="ai-sub-bank-seg-fill {{ ($cp['reached'] ?? $cp['can_claim']) ? 'is-reached' : '' }}" style="width: {{ $cp['segment_fill_pct'] }}%"></div>
                                            </div>
                                        @endforeach
                                    </div>

                                    <div class="ai-sub-bank-markers sm:grid-cols-{{ $checkpointCount }}" style="grid-template-columns: repeat({{ $checkpointCount }}, minmax(0, 1fr));">
                                        @foreach ($checkpoints as $cp)
                                            @php
                                                $isReached = (bool) ($cp['reached'] ?? $cp['can_claim']);
                                                $isSelected = $highestClaimable !== null && $highestClaimable['window_type'] === $cp['window_type'];
                                            @endphp
                                            <button type="button"
                                                    class="ai-sub-bank-marker {{ $cp['can_claim'] ? 'is-reached' : '' }} {{ $isSelected ? 'is-selected' : '' }}"
                                                    @if ($cp['can_claim'])
                                                        data-bank-checkpoint-select="{{ $cp['window_type'] }}"
                                                        data-bank-checkpoint-title="{{ $cp['title'] }}"
                                                    @else
                                                        disabled
                                                    @endif>
                                                <div class="flex items-center justify-between gap-1.5">
                                                    <span class="text-xs font-bold">{{ $cp['label'] }}</span>
                                                    @if (!empty($cp['cooldown_until_label']) && $isReached)
                                                        <span class="text-[11px] font-semibold ai-sub-muted" title="Tersedia lagi {{ $cp['cooldown_until_label'] }}">1×/7 hari</span>
                                                    @else
                                                        <span class="text-[11px] font-semibold {{ $isReached ? 'text-emerald-400' : 'ai-sub-muted' }}">
                                                            {{ $isReached ? 'Tercapai' : $cp['progress_pct'].'%' }}
                                                        </span>
                                                    @endif
                                                </div>
                                                <p class="mt-0.5 text-[11px] ai-sub-muted">{{ $cp['ttl_label'] }}</p>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            </section>

                            <section class="ai-sub-panel p-5 sm:p-6 space-y-4">
                                <div>
                                    <h2 class="ai-sub-heading">Usage limit resets</h2>
                                    <p class="mt-1 text-sm ai-sub-muted">
                                        Gunakan tiket reset untuk mengembalikan kuota 5 jam, mingguan, atau bulanan ke 100%. Tiket kedaluwarsa mengembalikan 20% ke bank.
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ai-line)] pb-3">
                                    <div class="ai-sub-seg-tabs" role="tablist" aria-label="Usage limit resets">
                                        <button type="button"
                                                role="tab"
                                                data-reset-view-tab="available"
                                                aria-selected="{{ ($resetBank['available_total'] ?? 0) > 0 ? 'true' : 'false' }}"
                                                class="ai-sub-seg-tab {{ ($resetBank['available_total'] ?? 0) > 0 ? 'is-active' : '' }}">
                                            <span>Tersedia</span>
                                            <span class="ml-1 font-bold">{{ $resetBank['available_total'] ?? 0 }}</span>
                                        </button>
                                        <button type="button"
                                                role="tab"
                                                data-reset-view-tab="history"
                                                aria-selected="{{ ($resetBank['available_total'] ?? 0) === 0 ? 'true' : 'false' }}"
                                                class="ai-sub-seg-tab {{ ($resetBank['available_total'] ?? 0) === 0 ? 'is-active' : '' }}">
                                            Riwayat
                                        </button>
                                    </div>
                                    <span class="text-xs ai-sub-muted">30 hari terakhir</span>
                                </div>

                                <div data-reset-view-panel="available" @if (($resetBank['available_total'] ?? 0) === 0) hidden @endif>
                                    @if (empty($resetBank['available_tickets']))
                                        <p class="py-4 text-sm ai-sub-muted">Belum ada tiket reset tersedia. Klaim dari Bank Reset Otomatis saat checkpoint mencapai 100%.</p>
                                    @else
                                        <div class="divide-y divide-[var(--ai-line)]">
                                            @foreach ($resetBank['available_tickets'] as $ticket)
                                                <div class="ai-sub-ticket-row">
                                                    <div>
                                                        <div class="flex flex-wrap items-center gap-2">
                                                            <p class="text-sm font-semibold">{{ $ticket['title'] }}</p>
                                                            @if (! empty($ticket['is_gift']))
                                                                <span class="ai-sub-pill">Gift</span>
                                                            @endif
                                                        </div>
                                                        <p class="text-xs ai-sub-muted">Kedaluwarsa {{ $ticket['expires_at_label'] }}</p>
                                                    </div>
                                                    <form method="POST" action="{{ route('ai-subscription.reset-bank.use') }}">
                                                        @csrf
                                                        <input type="hidden" name="window_type" value="{{ $ticket['window_type'] }}">
                                                        <button type="submit"
                                                                class="ai-sub-cta-secondary"
                                                                @disabled(! $ticket['can_use'])
                                                                title="{{ $ticket['can_use'] ? 'Reset kuota ke 100%' : 'Kuota masih 100%' }}">
                                                            {{ $ticket['can_use'] ? 'Gunakan Reset' : 'Kuota 100%' }}
                                                        </button>
                                                    </form>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>

                                <div data-reset-view-panel="history" @if (($resetBank['available_total'] ?? 0) > 0) hidden @endif>
                                    @if (empty($resetBank['history']))
                                        <p class="py-4 text-sm ai-sub-muted">Belum ada riwayat reset dalam 30 hari terakhir.</p>
                                    @else
                                        <div class="divide-y divide-[var(--ai-line)]">
                                            @foreach ($resetBank['history'] as $item)
                                                <div class="ai-sub-history-row">
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <span class="text-sm font-semibold">{{ $item['title'] }}</span>
                                                        @if (!empty($item['window_label']))
                                                            <span class="ai-sub-pill text-[11px]">{{ $item['window_label'] }}</span>
                                                        @endif
                                                    </div>
                                                    <div class="text-right text-xs">
                                                        <p class="font-semibold">{{ $item['date_label'] }}</p>
                                                        <p class="ai-sub-muted">{{ $item['time_label'] }}</p>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            </section>
                        @endif
                    </div>

                    {{-- Tab 3: Riwayat Transaksi --}}
                    <div data-ai-subscription-panel="riwayat" role="tabpanel" @if ($initialTab !== 'riwayat') hidden @endif>
                        <section class="ai-sub-panel p-5 sm:p-6 space-y-4">
                            <div class="ai-sub-panel-header">
                                <div>
                                    <p class="ai-sub-eyebrow">Pembayaran</p>
                                    <h2 class="ai-sub-heading">Riwayat Transaksi AI</h2>
                                </div>
                                <span class="ai-sub-pill">{{ $transactions->count() }} transaksi</span>
                            </div>

                            <div class="ai-sub-table-wrap">
                                <table class="ai-sub-table">
                                    <thead>
                                        <tr>
                                            <th>Order ID</th>
                                            <th>Paket</th>
                                            <th>Nominal</th>
                                            <th>Status</th>
                                            <th>Tanggal</th>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($transactions as $tx)
                                            @php
                                                $isGift = $tx->provider === 'endmin_gift';
                                            @endphp
                                            <tr class="{{ $highlightedOrderId === $tx->order_id ? 'is-highlighted' : '' }}">
                                                <td class="font-mono text-xs">{{ $tx->order_id }}</td>
                                                <td class="font-medium">{{ $tx->plan?->name ?? '-' }}</td>
                                                <td class="tabular-nums">Rp {{ number_format($tx->amount_idr, 0, ',', '.') }}</td>
                                                <td>
                                                    <span class="ai-sub-pill
                                                        {{ $isGift ? 'ai-sub-pill-accent'
                                                            : ($tx->status === 'paid' ? 'ai-sub-pill-success'
                                                            : ($tx->status === 'pending' ? 'ai-sub-pill-warning' : '')) }}">
                                                        {{ $isGift ? 'GIFT' : strtoupper($tx->status) }}
                                                    </span>
                                                </td>
                                                <td class="text-xs ai-sub-muted">{{ $tx->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i') }}</td>
                                                <td class="space-x-2">
                                                    @if ($isGift)
                                                        <span class="text-xs ai-sub-muted">Gift Admin</span>
                                                    @elseif ($tx->status === 'pending' && $midtransConfigured)
                                                        <button type="button"
                                                            data-sync-order="{{ $tx->order_id }}"
                                                            data-sync-url="{{ route('ai-subscription.sync', ['orderId' => $tx->order_id]) }}"
                                                            class="ai-sub-cta-secondary">
                                                            Cek Status
                                                        </button>
                                                        @if ($tx->snap_redirect_url)
                                                            <a href="{{ $tx->snap_redirect_url }}" target="_blank" rel="noopener noreferrer"
                                                               class="ai-sub-cta-secondary">
                                                                Bayar
                                                            </a>
                                                        @endif
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="6" class="py-6 text-center ai-sub-muted">Belum ada transaksi langganan AI.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="ai-sub-modal-backdrop" data-bank-terms-modal hidden role="dialog" aria-modal="true" aria-labelledby="ai-bank-terms-title">
        <div class="ai-sub-modal-card space-y-4">
            <div class="flex items-start justify-between gap-3 border-b border-[var(--ai-line)] pb-3">
                <div>
                    <p class="ai-sub-eyebrow">Penjelasan Singkat</p>
                    <h3 id="ai-bank-terms-title" class="ai-sub-heading">Syarat &amp; Ketentuan Bank Reset</h3>
                </div>
                <button type="button" class="ai-sub-modal-close" data-bank-terms-close aria-label="Tutup popup">
                    <x-ai.icon name="close" class="h-5 w-5" />
                </button>
            </div>

            <div class="space-y-3 text-sm leading-relaxed">
                <div class="ai-sub-quota-card space-y-1">
                    <p class="font-bold">1. Apa itu Bank Reset?</p>
                    <p class="text-xs ai-sub-muted">
                        Anggap saja seperti celengan kuota. Kalau masa kuotamu habis dan masih ada sisa, sebagian sisanya bisa otomatis masuk ke celengan ini. Nanti kalau sudah penuh sampai garis sekat, bisa ditukar jadi tiket reset.
                    </p>
                </div>

                <div class="ai-sub-quota-card space-y-1">
                    <p class="font-bold">2. Dari mana tabungan masuk?</p>
                    <p class="text-xs ai-sub-muted">
                        Untuk paket <strong>Plus</strong> dan <strong>Pro</strong>, tabungan dihitung dari jendela <strong>Mingguan (7 hari)</strong>. Untuk paket <strong>Free</strong>, tabungan dihitung dari jendela <strong>Bulanan (30 hari)</strong>. Jendela 5 jam tidak dihitung ke celengan.
                    </p>
                </div>

                <div class="ai-sub-quota-card space-y-1">
                    <p class="font-bold">3. Berapa banyak yang masuk?</p>
                    <ul class="list-disc pl-4 space-y-1 text-xs ai-sub-muted">
                        <li>Kalau minggu/bulan itu <strong>sempat dipakai</strong> dan saat waktunya habis masih ada <strong>sisa lebih dari 20%</strong>, maka <strong>80% dari sisanya</strong> masuk ke celengan.</li>
                        <li>Kalau selama 1 minggu/bulan penuh <strong>tidak dipakai sama sekali (masih utuh 100%)</strong>, yang masuk ke celengan adalah <strong>40%</strong>.</li>
                        <li>Kalau sisanya tinggal <strong>20% atau kurang</strong>, atau kamu habis pakai fitur reset manual, tidak ada yang masuk ke celengan.</li>
                        <li>Celengan punya batas penuh maksimal setara 1× kuota bulanan paketmu supaya tidak menumpuk tanpa batas.</li>
                    </ul>
                </div>

                <div class="ai-sub-quota-card space-y-1">
                    <p class="font-bold">4. Cara Klaim &amp; Memakai Tiket</p>
                    <p class="text-xs ai-sub-muted">
                        Di bar progres ada garis sekat (<strong>5 Jam</strong>, <strong>Mingguan</strong>, <strong>Bulanan</strong>). Makin ke kanan sekatnya makin besar. Tiket <strong>Reset 5 Jam</strong> bisa diklaim maksimal <strong>1× setiap 7 hari</strong> sebagai penyelamat darurat, sedangkan tiket <strong>Mingguan</strong> dan <strong>Bulanan</strong> bisa diklaim kapan saja begitu sekatnya penuh 100%. Setelah diklaim, tiket masuk ke <strong>Usage limit resets</strong> dan bisa dipakai saat kuota jendela tersebut sedang berkurang untuk mengembalikannya ke 100%.
                    </p>
                </div>

                <div class="ai-sub-quota-card space-y-1">
                    <p class="font-bold">5. Masa Berlaku Tiket &amp; Jika Kedaluwarsa</p>
                    <ul class="list-disc pl-4 space-y-1 text-xs ai-sub-muted">
                        <li><strong>Tiket Reset 5 Jam</strong>: berlaku <strong>7 hari</strong> setelah diklaim.</li>
                        <li><strong>Tiket Reset Mingguan</strong>: berlaku <strong>1 bulan (30 hari)</strong> setelah diklaim.</li>
                        <li><strong>Tiket Reset Bulanan</strong>: berlaku <strong>3 bulan (90 hari)</strong> setelah diklaim.</li>
                        <li>Kalau tiket keburu kedaluwarsa sebelum dipakai, tiket hangus tapi <strong>20% nilainya dikembalikan lagi ke celengan</strong>.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</main>
@endsection
