@extends('layouts.app')

@section('workspace_canvas')
<header id="app-header" class="app-header border-b border-slate-100/80 bg-white/90 backdrop-blur-xl dark:border-slate-900/70 dark:bg-slate-950/70">
    <div class="w-full px-4 py-3 sm:px-6 sm:py-4 grid grid-cols-1 gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-center md:gap-4">
        <div class="min-w-0 flex items-center gap-3">
            <button type="button"
                class="mobile-nav-trigger inline-flex h-11 w-11 shrink-0 translate-y-1 items-center justify-center rounded-2xl border border-slate-200/80 bg-white text-slate-600 shadow-sm transition hover:border-indigo-200 hover:text-indigo-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-200 dark:hover:border-indigo-500/60"
                aria-label="Buka menu"
                data-mobile-sidebar-open>
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 6h16M4 12h16M4 18h16" />
                </svg>
            </button>
            <div class="min-w-0 flex-1 space-y-0.5 sm:space-y-1">
                <div class="text-xl font-semibold leading-tight tracking-tight text-slate-900 sm:text-2xl sm:leading-snug dark:text-white break-words">
                    Profil
                </div>
                <p class="text-[13px] leading-snug text-slate-500 sm:text-sm sm:leading-normal dark:text-slate-400 max-w-2xl">
                    Kelola informasi akun, afiliasi, langganan AI, dan keamanan.
                </p>
            </div>
        </div>
    </div>
</header>

<main class="flex-1">
    <div class="w-full px-4 py-5 sm:px-6 sm:py-6">
        <div class="page-stack">
            @if (session('success'))
                <div class="page-alert">
                    <span class="page-alert-dot" aria-hidden="true"></span>
                    <span>{{ session('success') }}</span>
                </div>
            @endif
@php
    $user = auth()->user();
    $profile = $user?->profile;
    $displayName = trim((string) ($profile?->display_name ?: $user?->name));
    $displayName = $displayName !== '' ? $displayName : 'Pengguna';
    $avatarUrl = $profile?->avatar_url;
    $initial = mb_strtoupper(mb_substr($displayName, 0, 1));
    $hasVerifiedAffiliation = $user?->affiliation_status === 'verified'
        && (filled($user?->affiliation_template_id) || filled($user?->affiliation_name));
    $affiliationStatusLabel = match (true) {
        $hasVerifiedAffiliation => 'Terverifikasi',
        $user?->affiliation_status === 'rejected' => 'Ditolak',
        default => 'Menunggu review',
    };
    $affiliationTextClass = match (true) {
        $hasVerifiedAffiliation => 'text-emerald-600 dark:text-emerald-300',
        $user?->affiliation_status === 'rejected' => 'text-rose-600 dark:text-rose-300',
        default => 'text-amber-600 dark:text-amber-300',
    };

    $aiEntitlement = $user
        ? app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($user)
        : ['plan_name' => 'Free', 'source_label' => 'Paket Gratis', 'bypass_limits' => false, 'allowed_modes' => ['eco'], 'max_thinking_effort_label' => 'Low', 'five_hour_token_limit' => null, 'five_hour_tokens_used' => 0, 'five_hour_resets_at' => null, 'weekly_token_limit' => null, 'weekly_tokens_used' => 0, 'weekly_resets_at' => null, 'monthly_token_limit' => 60000, 'monthly_tokens_used' => 0, 'monthly_resets_at' => null, 'ends_at' => null];
    $isUnlimitedAi = (bool) ($aiEntitlement['bypass_limits'] ?? false);
    $fiveHourLimit = $aiEntitlement['five_hour_token_limit'] ?? null;
    $fiveHourUsed = (int) ($aiEntitlement['five_hour_tokens_used'] ?? 0);
    $fiveHourResetsAt = !empty($aiEntitlement['five_hour_resets_at']) ? \Illuminate\Support\Carbon::parse($aiEntitlement['five_hour_resets_at'])->timezone('Asia/Jakarta') : null;
    $weeklyLimit = $aiEntitlement['weekly_token_limit'] ?? null;
    $weeklyUsed = (int) ($aiEntitlement['weekly_tokens_used'] ?? 0);
    $weeklyResetsAt = !empty($aiEntitlement['weekly_resets_at']) ? \Illuminate\Support\Carbon::parse($aiEntitlement['weekly_resets_at'])->timezone('Asia/Jakarta') : null;
    $monthlyLimit = $aiEntitlement['monthly_token_limit'] ?? ($aiEntitlement['cycle_token_limit'] ?? null);
    $monthlyUsed = (int) ($aiEntitlement['monthly_tokens_used'] ?? ($aiEntitlement['cycle_tokens_used'] ?? 0));
    $monthlyResetsAt = !empty($aiEntitlement['monthly_resets_at']) ? \Illuminate\Support\Carbon::parse($aiEntitlement['monthly_resets_at'])->timezone('Asia/Jakarta') : null;
    $aiEndsAt = !empty($aiEntitlement['ends_at']) ? \Illuminate\Support\Carbon::parse($aiEntitlement['ends_at'])->timezone('Asia/Jakarta') : null;
@endphp

<div data-profile-page
     class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_276px] xl:grid-cols-[minmax(0,1fr)_288px] lg:items-start"
     x-data="{
        validTabs: ['profil', 'afiliasi', 'langganan', 'keamanan'],
        tab: 'profil',
        init() {
            const requested = new URLSearchParams(window.location.search).get('tab');
            if (this.validTabs.includes(requested)) {
                this.tab = requested;
            }
        },
        setTab(next) {
            if (!this.validTabs.includes(next)) return;
            this.tab = next;
            const url = new URL(window.location.href);
            url.searchParams.set('tab', next);
            window.history.replaceState(null, '', url);
        }
     }">

    {{-- Kolom Kanan (Desktop): Rail Pengaturan Terpadu (Ringkasan Akun + Navigasi) --}}
    <aside class="min-w-0 lg:sticky lg:top-6 lg:order-2">
        <div class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <section class="p-5">
                <div class="flex items-center gap-3.5">
                    <div class="grid h-14 w-14 shrink-0 place-items-center overflow-hidden rounded-2xl border border-indigo-100 bg-indigo-50 text-lg font-bold text-indigo-700 shadow-sm dark:border-indigo-500/20 dark:bg-indigo-500/10 dark:text-indigo-100"
                         data-profile-avatar-frame
                         data-profile-avatar-initial="{{ $initial }}"
                         data-profile-avatar-alt="Foto profil {{ $displayName }}">
                        @if ($avatarUrl)
                            <img src="{{ $avatarUrl }}" alt="Foto profil {{ $displayName }}" class="h-full w-full object-cover">
                        @else
                            <div class="grid h-full w-full place-items-center">{{ $initial }}</div>
                        @endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <h2 class="truncate text-base font-bold text-gray-900 dark:text-slate-100" data-profile-display-name>{{ $displayName }}</h2>
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                {{ $user->roleLabel() }}
                            </span>
                        </div>
                        <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-slate-400">{{ $user->email }}</p>
                    </div>
                </div>

                <div class="mt-4 space-y-1.5 border-t border-gray-100 pt-3.5 text-xs dark:border-slate-800">
                    <button type="button"
                            @click="setTab('afiliasi')"
                            class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                        <span class="text-gray-500 dark:text-slate-400">Afiliasi</span>
                        <span class="font-semibold {{ $affiliationTextClass }}">{{ $affiliationStatusLabel }}</span>
                    </button>
                    <button type="button"
                            @click="setTab('langganan')"
                            class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                        <span class="text-gray-500 dark:text-slate-400">Paket AI</span>
                        <span class="font-semibold text-indigo-600 dark:text-indigo-300">{{ $aiEntitlement['plan_name'] }}</span>
                    </button>
                </div>
            </section>

            <nav class="flex max-w-full gap-1.5 overflow-x-auto border-t border-gray-100 p-2.5 lg:flex-col dark:border-slate-800"
                 role="tablist"
                 aria-label="Bagian pengaturan profil">
            @foreach ([
                'profil' => [
                    'label' => 'Profil & Preferensi',
                    'desc' => 'Identitas, tema, jadwal libur',
                    'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" />',
                ],
                'afiliasi' => [
                    'label' => 'Afiliasi Kampus',
                    'desc' => 'Status & pengajuan verifikasi',
                    'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M4.26 10.147a60.436 60.436 0 00-.491 6.347A48.627 48.627 0 0112 20.904a48.627 48.627 0 018.232-4.41 60.46 60.46 0 00-.491-6.347m-15.482 0a50.57 50.57 0 00-2.658-.813A59.905 59.905 0 0112 3.493a59.902 59.902 0 0110.399 5.84c-.896.248-1.783.52-2.658.814m-15.482 0A50.697 50.697 0 0112 13.489a50.702 50.702 0 017.74-3.342" />',
                ],
                'langganan' => [
                    'label' => 'Langganan AI',
                    'desc' => 'Paket, kuota token & upgrade',
                    'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />',
                ],
                'keamanan' => [
                    'label' => 'Keamanan Akun',
                    'desc' => 'Password & penghapusan akun',
                    'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />',
                ],
            ] as $key => $item)
                <button type="button"
                        role="tab"
                        data-profile-tab="{{ $key }}"
                        @click="setTab('{{ $key }}')"
                        :aria-selected="tab === '{{ $key }}' ? 'true' : 'false'"
                        :class="tab === '{{ $key }}'
                            ? 'bg-indigo-600 text-white shadow-sm dark:bg-indigo-500'
                            : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-800/70 dark:hover:text-white'"
                        class="flex shrink-0 items-center gap-3 rounded-xl px-3.5 py-2.5 text-left transition lg:w-full">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 opacity-90" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        {!! $item['icon'] !!}
                    </svg>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold leading-tight">{{ $item['label'] }}</span>
                        <span class="hidden text-[11px] opacity-80 lg:block">{{ $item['desc'] }}</span>
                    </span>
                </button>
            @endforeach
            </nav>
        </div>
    </aside>

    {{-- Kolom Kiri (Desktop): Konten Tab Aktif --}}
    <div class="min-w-0 lg:order-1">
        {{-- Tab 1: Profil --}}
        <div x-show="tab === 'profil'" role="tabpanel">
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6 dark:border-slate-800 dark:bg-slate-900">
                <livewire:profile.update-profile-details-form />
            </div>
        </div>

        {{-- Tab 2: Afiliasi --}}
        <div x-show="tab === 'afiliasi'" x-cloak role="tabpanel">
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6 dark:border-slate-800 dark:bg-slate-900">
                <livewire:profile.update-affiliation-request-form />
            </div>
        </div>

        {{-- Tab 3: Langganan AI --}}
        <div x-show="tab === 'langganan'" x-cloak role="tabpanel">
            <section class="space-y-5 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6 dark:border-slate-800 dark:bg-slate-900">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-indigo-500 dark:text-indigo-300">Langganan AI</p>
                        <h2 class="mt-0.5 text-xl font-semibold text-gray-900 dark:text-slate-100">Paket {{ $aiEntitlement['plan_name'] }}</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-slate-400">
                            {{ $aiEntitlement['source_label'] }}
                            @if ($aiEndsAt)
                                · Berlaku s/d {{ $aiEndsAt->format('d M Y H:i') }} WIB
                            @endif
                        </p>
                    </div>
                    <a href="{{ route('ai-subscription.index') }}"
                       class="inline-flex items-center justify-center rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 dark:bg-indigo-500 dark:hover:bg-indigo-400">
                        Kelola & Upgrade Paket AI
                    </a>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="rounded-2xl border border-gray-100 bg-gray-50/80 p-4 dark:border-slate-800 dark:bg-slate-800/40">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-slate-400">Kuota Pemakaian</p>
                        @if ($isUnlimitedAi)
                            <p class="mt-2 text-lg font-bold text-gray-900 dark:text-slate-100">Tanpa batas</p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-slate-400">Bypass aktif oleh Super Admin</p>
                        @else
                            @php
                                $activeBuckets = array_values(array_filter([
                                    $fiveHourLimit !== null ? ['label' => '5 Jam', 'used' => $fiveHourUsed, 'limit' => $fiveHourLimit, 'resetsAt' => $fiveHourResetsAt, 'barClass' => 'bg-indigo-500', 'format' => 'H:i'] : null,
                                    $weeklyLimit !== null ? ['label' => 'Mingguan', 'used' => $weeklyUsed, 'limit' => $weeklyLimit, 'resetsAt' => $weeklyResetsAt, 'barClass' => 'bg-sky-500', 'format' => 'd M H:i'] : null,
                                    $monthlyLimit !== null ? ['label' => 'Bulanan', 'used' => $monthlyUsed, 'limit' => $monthlyLimit, 'resetsAt' => $monthlyResetsAt, 'barClass' => 'bg-emerald-500', 'format' => 'd M H:i'] : null,
                                ]));
                            @endphp
                            @if ($activeBuckets === [])
                                <p class="mt-2 text-lg font-bold text-gray-900 dark:text-slate-100">Aktif</p>
                            @else
                                <div class="mt-2.5 space-y-3">
                                    @foreach ($activeBuckets as $bucket)
                                        @php $pct = min(100, (int) round(($bucket['used'] / max(1, $bucket['limit'])) * 100)); @endphp
                                        <div>
                                            <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-0.5 text-xs">
                                                <span class="font-semibold text-gray-700 dark:text-slate-200">{{ $bucket['label'] }}</span>
                                                <span class="tabular-nums text-gray-600 dark:text-slate-300">{{ number_format($bucket['used'], 0, ',', '.') }} / {{ number_format($bucket['limit'], 0, ',', '.') }}</span>
                                            </div>
                                            <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-slate-700">
                                                <div class="h-full rounded-full {{ $bucket['barClass'] }}" style="width: {{ $pct }}%"></div>
                                            </div>
                                            <p class="mt-1 text-[11px] text-gray-500 dark:text-slate-400">
                                                Sisa {{ number_format(max(0, $bucket['limit'] - $bucket['used']), 0, ',', '.') }} token
                                                · {{ $bucket['resetsAt'] ? 'Reset '.$bucket['resetsAt']->format($bucket['format']).' WIB' : 'Mulai saat chat pertama' }}
                                            </p>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                    </div>

                    <div class="rounded-2xl border border-gray-100 bg-gray-50/80 p-4 dark:border-slate-800 dark:bg-slate-800/40">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-slate-400">Fitur AI Tersedia</p>
                        <p class="mt-2 text-sm text-gray-700 dark:text-slate-200">
                            Mode AI: <strong>{{ collect($aiEntitlement['allowed_modes'])->map(fn ($m) => ucfirst($m))->implode(' & ') }}</strong>
                        </p>
                        <p class="mt-1 text-sm text-gray-700 dark:text-slate-200">
                            Thinking Maksimal: <strong>{{ $aiEntitlement['max_thinking_effort_label'] }}</strong>
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-slate-400">
                            Bobot token: In {{ rtrim(rtrim(number_format((float) ($aiEntitlement['input_token_weight'] ?? 0.5), 2, ',', ''), '0'), ',') }}&times; · Out {{ rtrim(rtrim(number_format((float) ($aiEntitlement['output_token_weight'] ?? 2.0), 2, ',', ''), '0'), ',') }}&times;
                        </p>
                    </div>
                </div>
            </section>
        </div>

        {{-- Tab 4: Keamanan --}}
        <div x-show="tab === 'keamanan'" x-cloak role="tabpanel">
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)] xl:items-start">
                <div class="min-w-0 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6 dark:border-slate-800 dark:bg-slate-900">
                    <livewire:profile.update-password-form />
                </div>

                <div class="min-w-0 rounded-2xl border border-rose-100 bg-white p-5 shadow-sm sm:p-6 dark:border-rose-500/30 dark:bg-slate-900">
                    <livewire:profile.delete-user-form />
                </div>
            </div>
        </div>
    </div>
</div>
        </div>
    </div>
</main>
@endsection
