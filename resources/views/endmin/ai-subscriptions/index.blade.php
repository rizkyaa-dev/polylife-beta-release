{{-- resources/views/endmin/ai-subscriptions/index.blade.php --}}
@extends('layouts.app')

@section('workspace_canvas')
@php
    $validTabs = ['plans', 'roles', 'affiliations', 'grants'];
    $requestedTab = (string) request()->query('tab', '');
    $hasUserDirectoryQuery = request()->hasAny(['users_page', 'subs_page', 'q', 'role', 'sub_status', 'affiliation', 'usage_state', 'per_page']);
    $initialTab = $hasUserDirectoryQuery
        ? 'grants'
        : (in_array($requestedTab, $validTabs, true) ? $requestedTab : 'plans');

    $hasActiveUserFilter = ($userFilters['q'] ?? '') !== ''
        || ($userFilters['role'] ?? 'all') !== 'all'
        || ($userFilters['sub_status'] ?? 'all') !== 'all'
        || ($userFilters['affiliation'] ?? 'all') !== 'all'
        || ($userFilters['usage_state'] ?? 'all') !== 'all'
        || (int) ($userFilters['per_page'] ?? 15) !== 15;

    $navTabs = [
        'plans' => [
            'label' => 'Paket AI',
            'desc' => 'Harga, kuota token & mode',
            'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />',
        ],
        'roles' => [
            'label' => 'Hak Khusus Role',
            'desc' => 'Super Admin, Admin & User',
            'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />',
        ],
        'affiliations' => [
            'label' => 'Afiliasi Kampus',
            'desc' => 'Aturan kampus terverifikasi',
            'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M4.26 10.147a60.436 60.436 0 00-.491 6.347A48.627 48.627 0 0112 20.904a48.627 48.627 0 018.232-4.41 60.46 60.46 0 00-.491-6.347m-15.482 0a50.57 50.57 0 00-2.658-.813A59.905 59.905 0 0112 3.493a59.902 59.902 0 0110.399 5.84c-.896.248-1.783.52-2.658.814m-15.482 0A50.697 50.697 0 0112 13.489a50.702 50.702 0 017.74-3.342" />',
        ],
        'grants' => [
            'label' => 'Aktivasi & Langganan',
            'desc' => 'Reset kuota, gift & bulk',
            'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5z" />',
        ],
    ];

    $inputClass = 'mt-1.5 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-indigo-400 focus:ring focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/30';
    $readonlyInputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-slate-100/80 px-3 py-2 text-sm text-slate-500 cursor-not-allowed dark:border-slate-800 dark:bg-slate-900/50 dark:text-slate-400';
    $compactInputClass = 'mt-1.5 w-full rounded-xl border border-slate-300 bg-white px-2 py-2 text-xs tabular-nums text-slate-800 focus:border-indigo-400 focus:ring focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/30';
@endphp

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
                    Manajemen Langganan AI
                </div>
                <p class="text-[13px] leading-snug text-slate-500 sm:text-sm sm:leading-normal dark:text-slate-400 max-w-2xl">
                    Atur paket harga, kuota token, hak khusus role, afiliasi kampus terverifikasi, dan aktivasi manual.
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

            @if ($errors->any())
                <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200">
                    {{ $errors->first() }}
                </div>
            @endif

            <div data-endmin-ai-subscriptions
                 data-initial-tab="{{ $initialTab }}"
                 class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_276px] xl:grid-cols-[minmax(0,1fr)_288px] lg:items-start">

                {{-- Kolom Kanan (Desktop): Rail Ringkasan KPI + Navigasi Tab --}}
                <aside class="min-w-0 lg:sticky lg:top-6 lg:order-2">
                    <div class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
                        <section class="p-5">
                            <div class="flex items-center gap-3.5">
                                <div class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl border border-indigo-100 bg-indigo-50 text-indigo-600 shadow-sm dark:border-indigo-500/20 dark:bg-indigo-500/10 dark:text-indigo-200">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                    </svg>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <h2 class="truncate text-base font-bold text-gray-900 dark:text-slate-100">Langganan AI</h2>
                                        <span class="rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-200">
                                            Super Admin
                                        </span>
                                    </div>
                                    <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-slate-400">Ringkasan &amp; kontrol paket</p>
                                </div>
                            </div>

                            <div class="mt-4 space-y-1.5 border-t border-gray-100 pt-3.5 text-xs dark:border-slate-800">
                                <button type="button"
                                        data-endmin-ai-tab-jump="grants"
                                        class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                                    <span class="text-gray-500 dark:text-slate-400">Langganan Aktif</span>
                                    <span class="font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $stats['active_subscriptions'] }}</span>
                                </button>
                                <button type="button"
                                        data-endmin-ai-tab-jump="grants"
                                        class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                                    <span class="text-gray-500 dark:text-slate-400">Pendapatan Paid</span>
                                    <span class="font-semibold tabular-nums text-emerald-600 dark:text-emerald-300">Rp {{ number_format($stats['paid_revenue_idr'], 0, ',', '.') }}</span>
                                </button>
                                <button type="button"
                                        data-endmin-ai-tab-jump="plans"
                                        class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                                    <span class="text-gray-500 dark:text-slate-400">Token Harian</span>
                                    <span class="font-semibold tabular-nums text-sky-600 dark:text-sky-300">{{ number_format($stats['total_tokens_daily'], 0, ',', '.') }}</span>
                                </button>
                                <button type="button"
                                        data-endmin-ai-tab-jump="affiliations"
                                        class="flex w-full items-center justify-between rounded-xl px-2 py-1.5 text-left transition hover:bg-slate-50 dark:hover:bg-slate-800/60">
                                    <span class="text-gray-500 dark:text-slate-400">Aturan Afiliasi</span>
                                    <span class="font-semibold tabular-nums text-indigo-600 dark:text-indigo-300">{{ $stats['affiliation_rules'] }} aktif</span>
                                </button>
                            </div>
                        </section>

                        <nav class="flex gap-1.5 overflow-x-auto border-t border-gray-100 p-2.5 lg:flex-col dark:border-slate-800"
                             role="tablist"
                             aria-label="Bagian manajemen langganan AI">
                            @foreach ($navTabs as $key => $item)
                                @php $isSelected = $initialTab === $key; @endphp
                                <button type="button"
                                        role="tab"
                                        data-endmin-ai-tab="{{ $key }}"
                                        aria-selected="{{ $isSelected ? 'true' : 'false' }}"
                                        class="flex shrink-0 items-center gap-3 rounded-xl px-3.5 py-2.5 text-left transition lg:w-full {{ $isSelected ? 'bg-indigo-600 text-white shadow-sm dark:bg-indigo-500' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-800/70 dark:hover:text-white' }}">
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
                    {{-- Tab 1: Konfigurasi Paket AI --}}
                    <div role="tabpanel" data-endmin-ai-panel="plans" @if ($initialTab !== 'plans') hidden @endif>
                        <section class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                            <div class="mb-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-200">Konfigurasi Paket AI</h3>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">Kosongkan batas token untuk kuota tanpa batas (&infin;). Mengubah Tok/Bulan otomatis menyesuaikan Tok/Minggu (&frac14;) dan Tok/5 Jam (&frac15; mingguan).</p>
                            </div>

                            <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                                @foreach ($plans as $plan)
                                    @php $isFree = $plan->code === 'free'; @endphp
                                    <form method="POST"
                                          action="{{ route('endmin.ai-subscriptions.plans.update', $plan) }}"
                                          data-plan-form="{{ $plan->code }}"
                                          class="flex flex-col gap-4 rounded-2xl border border-slate-200/80 bg-slate-50/40 p-5 dark:border-slate-800 dark:bg-slate-950/40">
                                        @csrf
                                        @method('PATCH')

                                        <div class="flex items-center justify-between gap-2">
                                            <span class="inline-flex items-center rounded-lg bg-indigo-50 px-2.5 py-1 font-mono text-xs font-bold uppercase tracking-wider text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-300">
                                                {{ $plan->code }}
                                            </span>
                                            <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 dark:text-slate-300">
                                                <input type="checkbox"
                                                       name="is_active"
                                                       value="1"
                                                       class="endmin-checkbox disabled:cursor-not-allowed disabled:opacity-50"
                                                       @checked($plan->is_active)
                                                       @disabled($isFree)>
                                                <span>Aktif</span>
                                            </label>
                                        </div>

                                        <div>
                                            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Nama Paket</label>
                                            <input type="text" name="name" value="{{ $plan->name }}" required class="{{ $inputClass }}">
                                        </div>

                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Harga (IDR)</label>
                                                <input type="text"
                                                       inputmode="numeric"
                                                       autocomplete="off"
                                                       data-thousands-input
                                                       name="price_idr"
                                                       value="{{ number_format($plan->price_idr, 0, ',', '.') }}"
                                                       @readonly($isFree)
                                                       class="{{ $isFree ? $readonlyInputClass : $inputClass }}">
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Durasi (Hari)</label>
                                                <input type="number"
                                                       name="duration_days"
                                                       value="{{ $plan->duration_days }}"
                                                       min="0"
                                                       @readonly($isFree)
                                                       class="{{ $isFree ? $readonlyInputClass : $inputClass }}">
                                            </div>
                                        </div>

                                        <div class="grid grid-cols-[0.86fr_1.02fr_1.12fr] gap-2">
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Tok/5 Jam</label>
                                                <input type="text" inputmode="numeric" autocomplete="off" data-thousands-input name="five_hour_token_limit" value="{{ $plan->five_hour_token_limit !== null ? number_format($plan->five_hour_token_limit, 0, ',', '.') : '' }}" placeholder="∞" class="{{ $compactInputClass }} !px-2">
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Tok/Minggu</label>
                                                <input type="text" inputmode="numeric" autocomplete="off" data-thousands-input name="weekly_token_limit" value="{{ $plan->weekly_token_limit !== null ? number_format($plan->weekly_token_limit, 0, ',', '.') : '' }}" placeholder="∞" class="{{ $compactInputClass }} !px-2">
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Tok/Bulan</label>
                                                <input type="text" inputmode="numeric" autocomplete="off" data-thousands-input name="monthly_token_limit" value="{{ $plan->monthly_token_limit !== null ? number_format($plan->monthly_token_limit, 0, ',', '.') : '' }}" placeholder="∞" class="{{ $compactInputClass }} !px-2">
                                            </div>
                                        </div>

                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Bobot Token In (&times;)</label>
                                                <input type="number"
                                                       name="input_token_weight"
                                                       value="{{ rtrim(rtrim(number_format((float) ($plan->input_token_weight ?? 0.5), 2, '.', ''), '0'), '.') }}"
                                                       step="0.05"
                                                       min="0.05"
                                                       max="20"
                                                       required
                                                       class="{{ $inputClass }} tabular-nums">
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Bobot Token Out (&times;)</label>
                                                <input type="number"
                                                       name="output_token_weight"
                                                       value="{{ rtrim(rtrim(number_format((float) ($plan->output_token_weight ?? 2.0), 2, '.', ''), '0'), '.') }}"
                                                       step="0.05"
                                                       min="0.05"
                                                       max="20"
                                                       required
                                                       class="{{ $inputClass }} tabular-nums">
                                            </div>
                                        </div>

                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Maks Thinking</label>
                                                <select name="max_thinking_effort" class="{{ $inputClass }}">
                                                    @foreach ($thinkingEfforts as $effort)
                                                        <option value="{{ $effort->value }}" @selected($plan->max_thinking_effort === $effort->value)>{{ $effort->label() }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Mode Diizinkan</label>
                                                <div class="mt-1.5 flex min-h-[38px] items-center gap-4 text-xs font-medium text-slate-700 dark:text-slate-200">
                                                    @foreach ($responseModes as $mode)
                                                        <label class="inline-flex items-center gap-1.5">
                                                            <input type="checkbox"
                                                                   name="allowed_modes[]"
                                                                   value="{{ $mode->value }}"
                                                                   class="endmin-checkbox"
                                                                   @checked(in_array($mode->value, $plan->normalizedAllowedModes(), true))>
                                                            <span>{{ ucfirst($mode->value) }}</span>
                                                        </label>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>

                                        <div class="mt-auto space-y-3 border-t border-slate-200/70 pt-4 dark:border-slate-800">
                                            <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 dark:text-slate-300">
                                                <input type="checkbox"
                                                       name="is_public"
                                                       value="1"
                                                       class="endmin-checkbox disabled:cursor-not-allowed disabled:opacity-50"
                                                       @checked($plan->is_public)
                                                       @disabled($isFree)>
                                                <span>Tampilkan di halaman user</span>
                                            </label>
                                            <button type="submit"
                                                    class="w-full rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-indigo-500 dark:bg-indigo-500 dark:hover:bg-indigo-400">
                                                Simpan Paket {{ $plan->name }}
                                            </button>
                                        </div>
                                    </form>
                                @endforeach
                            </div>
                        </section>
                    </div>

                    {{-- Tab 2: Hak Khusus Role --}}
                    <div role="tabpanel" data-endmin-ai-panel="roles" @if ($initialTab !== 'roles') hidden @endif>
                        <section class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                            <div class="mb-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-200">Hak Khusus Role (Super Admin Only)</h3>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">Override paket atau kuota AI berdasarkan role akun.</p>
                            </div>

                            <div class="space-y-4">
                                @foreach (['super_admin' => 'Super Admin', 'admin' => 'Admin', 'user' => 'User Biasa'] as $roleKey => $roleLabel)
                                    @php $rule = $roleRules->get($roleKey); @endphp
                                    <form method="POST"
                                          action="{{ route('endmin.ai-subscriptions.roles.update', $roleKey) }}"
                                          class="space-y-3 rounded-xl border border-slate-200/80 bg-slate-50/40 p-4 dark:border-slate-800 dark:bg-slate-950/40">
                                        @csrf
                                        @method('PUT')

                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <div class="flex items-center gap-2">
                                                <strong class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ $roleLabel }}</strong>
                                                @if ($rule?->is_active)
                                                    <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">Aktif</span>
                                                @else
                                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500 dark:bg-slate-800 dark:text-slate-400">Nonaktif</span>
                                                @endif
                                            </div>

                                            <div class="flex items-center gap-4 text-xs font-medium text-slate-600 dark:text-slate-300">
                                                <label class="inline-flex items-center gap-1.5">
                                                    <input type="checkbox" name="is_active" value="1" class="endmin-checkbox" @checked($rule?->is_active)>
                                                    <span>Aktif</span>
                                                </label>
                                                <label class="inline-flex items-center gap-1.5">
                                                    <input type="checkbox" name="bypass_limits" value="1" class="endmin-checkbox" @checked($rule?->bypass_limits)>
                                                    <span>Bypass Unlimited</span>
                                                </label>
                                            </div>
                                        </div>

                                        <div class="grid gap-3 sm:grid-cols-[12rem_minmax(0,1fr)]">
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Paket</label>
                                                <select name="plan_id" class="{{ $inputClass }}">
                                                    <option value="">Tanpa paket role</option>
                                                    @foreach ($plans as $plan)
                                                        <option value="{{ $plan->id }}" @selected($rule?->plan_id === $plan->id)>{{ $plan->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Catatan</label>
                                                <input type="text"
                                                       name="notes"
                                                       value="{{ $rule?->notes }}"
                                                       placeholder="Catatan aturan role..."
                                                       class="{{ $inputClass }}">
                                            </div>
                                        </div>

                                        <div class="flex justify-end">
                                            <button type="submit"
                                                    class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white transition hover:bg-slate-700 dark:bg-indigo-600 dark:hover:bg-indigo-500">
                                                Simpan Role {{ $roleLabel }}
                                            </button>
                                        </div>
                                    </form>
                                @endforeach
                            </div>
                        </section>
                    </div>

                    {{-- Tab 3: Hak Khusus Afiliasi Terverifikasi --}}
                    <div role="tabpanel" data-endmin-ai-panel="affiliations" @if ($initialTab !== 'affiliations') hidden @endif>
                        <section class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                            <div class="mb-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-200">Hak Khusus Afiliasi Terverifikasi</h3>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">Berikan akses paket AI otomatis untuk user dengan afiliasi kampus terverifikasi.</p>
                            </div>

                            <form method="POST"
                                  action="{{ route('endmin.ai-subscriptions.affiliations.store') }}"
                                  class="mb-5 space-y-3 rounded-xl border border-slate-200/80 bg-slate-50/40 p-4 dark:border-slate-800 dark:bg-slate-950/40">
                                @csrf

                                <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_11rem]">
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Afiliasi Kampus</label>
                                        <select name="affiliation_template_id" required class="{{ $inputClass }}">
                                            <option value="">Pilih Afiliasi Kampus...</option>
                                            @foreach ($affiliationTemplates as $tpl)
                                                <option value="{{ $tpl->id }}">
                                                    {{ $tpl->affiliation_name }}@if ($tpl->affiliation_type) ({{ ucfirst($tpl->affiliation_type) }})@endif
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Paket AI</label>
                                        <select name="plan_id" required class="{{ $inputClass }}">
                                            @foreach ($plans as $plan)
                                                <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>

                                <div class="grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Override Token / Bulan</label>
                                        <input type="text"
                                               inputmode="numeric"
                                               autocomplete="off"
                                               data-thousands-input
                                               name="custom_monthly_token_limit"
                                               placeholder="Opsional (ikuti paket)"
                                               class="{{ $inputClass }}">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Catatan</label>
                                        <input type="text"
                                               name="notes"
                                               placeholder="Catatan sponsor / kampus"
                                               class="{{ $inputClass }}">
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                                    <div class="flex flex-wrap items-center gap-4 text-xs font-medium text-slate-600 dark:text-slate-300">
                                        <label class="inline-flex items-center gap-1.5">
                                            <input type="checkbox" name="is_active" value="1" checked class="endmin-checkbox">
                                            <span>Aktifkan</span>
                                        </label>
                                        <label class="inline-flex items-center gap-1.5">
                                            <input type="checkbox" name="bypass_limits" value="1" class="endmin-checkbox">
                                            <span>Bypass Unlimited</span>
                                        </label>
                                    </div>
                                    <button type="submit"
                                            class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-semibold text-white transition hover:bg-indigo-500 dark:bg-indigo-500 dark:hover:bg-indigo-400">
                                        Simpan Afiliasi
                                    </button>
                                </div>
                            </form>

                            <div class="space-y-2.5">
                                @forelse ($affiliationRules as $affRule)
                                    <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200/80 px-4 py-3 text-xs dark:border-slate-800">
                                        <div class="min-w-0 space-y-1">
                                            <p class="font-semibold text-slate-900 dark:text-slate-100">
                                                {{ $affRule->affiliationTemplate?->affiliation_name ?? 'Afiliasi #'.$affRule->affiliation_template_id }}
                                            </p>
                                            <div class="flex flex-wrap items-center gap-2 text-slate-500 dark:text-slate-400">
                                                <span class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-200">
                                                    Paket: {{ $affRule->plan?->name ?? '-' }}
                                                </span>
                                                @if ($affRule->bypass_limits)
                                                    <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">
                                                        Bypass Unlimited
                                                    </span>
                                                @endif
                                                @if ($affRule->custom_monthly_token_limit ?? $affRule->custom_cycle_token_limit)
                                                    <span>Limit: {{ number_format($affRule->custom_monthly_token_limit ?? $affRule->custom_cycle_token_limit, 0, ',', '.') }} tok/bln</span>
                                                @endif
                                                @if ($affRule->notes)
                                                    <span class="truncate">{{ $affRule->notes }}</span>
                                                @endif
                                            </div>
                                        </div>
                                        <form method="POST" action="{{ route('endmin.ai-subscriptions.affiliations.destroy', $affRule) }}" class="shrink-0">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit"
                                                    class="inline-flex items-center rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-semibold text-rose-600 transition hover:bg-rose-50 dark:border-rose-500/30 dark:text-rose-300 dark:hover:bg-rose-500/10">
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                @empty
                                    <div class="rounded-xl border border-dashed border-slate-200 px-4 py-6 text-center text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                        Belum ada aturan afiliasi AI.
                                    </div>
                                @endforelse
                            </div>
                        </section>
                    </div>

                    {{-- Tab 4: Aktivasi Manual, Reset Kuota & Direktori Pengguna --}}
                    <div role="tabpanel" data-endmin-ai-panel="grants" @if ($initialTab !== 'grants') hidden @endif>
                        <section class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                            <div class="mb-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-200">Aktivasi Manual, Gift Paket &amp; Reset Kuota</h3>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">Gift paket ke pengguna (termasuk yang belum langganan), reset kuota token 5 jam / mingguan / bulanan ke 100%, atau jalankan proses massal terfilter.</p>
                            </div>

                            {{-- Quick Gift / Aktivasi 1 User --}}
                            <form method="POST"
                                  action="{{ route('endmin.ai-subscriptions.grants.store') }}"
                                  class="mb-5 grid gap-3 rounded-xl border border-slate-200/80 bg-slate-50/40 p-4 sm:grid-cols-[minmax(0,1fr)_10rem_8.5rem_auto] sm:items-end dark:border-slate-800 dark:bg-slate-950/40">
                                @csrf
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Email atau ID User (Gift / Aktivasi Cepat)</label>
                                    <input type="text"
                                           name="user_identifier"
                                           data-quick-grant-input
                                           required
                                           placeholder="user@kampus.ac.id atau ID"
                                           class="{{ $inputClass }}">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Paket</label>
                                    <select name="plan_id" required class="{{ $inputClass }}">
                                        @foreach ($plans->where('code', '!=', 'free') as $plan)
                                            <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Durasi (Hari)</label>
                                    <input type="number"
                                           name="duration_days"
                                           value="30"
                                           min="1"
                                           required
                                           placeholder="30"
                                           class="{{ $inputClass }}">
                                </div>
                                <button type="submit"
                                        class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-indigo-500 dark:bg-indigo-500 dark:hover:bg-indigo-400">
                                    Aktifkan Manual
                                </button>
                            </form>

                            {{-- Filter Fleksibel --}}
                            <form method="GET"
                                  action="{{ route('endmin.ai-subscriptions.index') }}"
                                  class="mb-4 rounded-xl border border-slate-200/80 bg-slate-50/30 p-3.5 dark:border-slate-800 dark:bg-slate-950/30">
                                <input type="hidden" name="tab" value="grants">
                                <div class="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                                    <div class="sm:col-span-2 lg:col-span-1">
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Cari User</label>
                                        <input type="text"
                                               name="q"
                                               value="{{ $userFilters['q'] }}"
                                               placeholder="Nama, email, atau ID..."
                                               class="{{ $compactInputClass }} !px-2.5">
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Role</label>
                                        <select name="role" class="{{ $compactInputClass }} !px-2.5">
                                            <option value="all" @selected($userFilters['role'] === 'all')>Semua Role</option>
                                            <option value="user" @selected($userFilters['role'] === 'user')>User Biasa</option>
                                            <option value="admin" @selected($userFilters['role'] === 'admin')>Admin</option>
                                            <option value="super_admin" @selected($userFilters['role'] === 'super_admin')>Super Admin</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Status Langganan</label>
                                        <select name="sub_status" class="{{ $compactInputClass }} !px-2.5">
                                            <option value="all" @selected($userFilters['sub_status'] === 'all')>Semua Status</option>
                                            <option value="unsubscribed" @selected($userFilters['sub_status'] === 'unsubscribed')>Belum Langganan</option>
                                            <option value="subscribed" @selected($userFilters['sub_status'] === 'subscribed')>Langganan Aktif</option>
                                            @foreach ($plans->where('code', '!=', 'free') as $plan)
                                                <option value="plan:{{ $plan->id }}" @selected($userFilters['sub_status'] === 'plan:'.$plan->id)>Paket {{ $plan->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Afiliasi</label>
                                        <select name="affiliation" class="{{ $compactInputClass }} !px-2.5">
                                            <option value="all" @selected($userFilters['affiliation'] === 'all')>Semua Afiliasi</option>
                                            <option value="verified" @selected($userFilters['affiliation'] === 'verified')>Terverifikasi</option>
                                            <option value="none" @selected($userFilters['affiliation'] === 'none')>Tanpa Afiliasi</option>
                                            @foreach ($affiliationTemplates as $tpl)
                                                <option value="{{ $tpl->id }}" @selected($userFilters['affiliation'] === (string) $tpl->id)>{{ $tpl->affiliation_name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Pemakaian Kuota</label>
                                        <select name="usage_state" class="{{ $compactInputClass }} !px-2.5">
                                            <option value="all" @selected($userFilters['usage_state'] === 'all')>Semua Pemakaian</option>
                                            <option value="has_active" @selected($userFilters['usage_state'] === 'has_active')>Ada Pemakaian Aktif</option>
                                            <option value="no_active" @selected($userFilters['usage_state'] === 'no_active')>Belum Ada Pemakaian</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Per Halaman</label>
                                        <select name="per_page" class="{{ $compactInputClass }} !px-2.5">
                                            @foreach ([15, 25, 50] as $size)
                                                <option value="{{ $size }}" @selected((int) $userFilters['per_page'] === $size)>{{ $size }} / hal</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-xs text-slate-500 dark:text-slate-400">
                                        Ditemukan <strong class="tabular-nums text-slate-700 dark:text-slate-200">{{ number_format($usersPaginator->total(), 0, ',', '.') }}</strong> pengguna
                                    </p>
                                    <div class="flex items-center gap-2">
                                        @if ($hasActiveUserFilter)
                                            <a href="{{ route('endmin.ai-subscriptions.index', ['tab' => 'grants']) }}"
                                               class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 transition hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800">
                                                Reset Filter
                                            </a>
                                        @endif
                                        <button type="submit"
                                                class="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white transition hover:bg-slate-700 dark:bg-indigo-600 dark:hover:bg-indigo-500">
                                            Terapkan Filter
                                        </button>
                                    </div>
                                </div>
                            </form>

                            {{-- Toolbar Proses Massal (Bulk Reset & Bulk Gift) --}}
                            <div data-bulk-toolbar class="mb-5 space-y-3 rounded-xl border border-indigo-200/70 bg-indigo-50/40 p-4 dark:border-indigo-500/20 dark:bg-indigo-950/20">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="text-xs font-semibold text-slate-700 dark:text-slate-200">
                                        Proses Massal:
                                        <span data-bulk-count class="rounded-full bg-indigo-100 px-2 py-0.5 tabular-nums text-indigo-700 dark:bg-indigo-500/20 dark:text-indigo-200">0</span>
                                        <span class="text-slate-500 dark:text-slate-400">baris dipilih</span>
                                    </div>
                                    <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-200">
                                        <input type="checkbox"
                                               data-bulk-apply-filtered
                                               class="endmin-checkbox">
                                        <span>Terapkan ke semua <strong class="tabular-nums">{{ number_format($usersPaginator->total(), 0, ',', '.') }}</strong> hasil filter</span>
                                    </label>
                                </div>

                                <div class="space-y-3">
                                    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                        {{-- Bulk Free Reset (Gift Tiket Manual) --}}
                                        <form method="POST"
                                              action="{{ route('endmin.ai-subscriptions.users.bulk-gift-reset') }}"
                                              data-bulk-form
                                              data-bulk-action-label="kirim gift tiket reset (manual oleh user)"
                                              class="flex flex-col gap-2.5 rounded-xl border border-slate-200/80 bg-white/80 p-3 dark:border-slate-800 dark:bg-slate-900/70">
                                            @csrf
                                            <input type="hidden" name="target_scope" value="selected" data-bulk-scope-input>
                                            <input type="hidden" name="q" value="{{ $userFilters['q'] }}">
                                            <input type="hidden" name="role" value="{{ $userFilters['role'] }}">
                                            <input type="hidden" name="sub_status" value="{{ $userFilters['sub_status'] }}">
                                            <input type="hidden" name="affiliation" value="{{ $userFilters['affiliation'] }}">
                                            <input type="hidden" name="usage_state" value="{{ $userFilters['usage_state'] }}">
                                            <div data-bulk-ids-container class="hidden"></div>

                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">Bulk Free Reset (Gift Tiket)</span>
                                                <span class="inline-flex items-center rounded-md bg-violet-50 px-2 py-0.5 text-[10px] font-semibold text-violet-700 dark:bg-violet-500/15 dark:text-violet-300">Dipakai manual</span>
                                            </div>
                                            <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                                                <div class="min-w-0 flex-1">
                                                    <select name="window" aria-label="Pilih window gift tiket reset" class="{{ $compactInputClass }} w-full !px-2.5">
                                                        <option value="both">5 Jam + Mingguan</option>
                                                        <option value="five_hour">5 Jam (masa aktif 7 hari)</option>
                                                        <option value="weekly">Mingguan (masa aktif 30 hari)</option>
                                                    </select>
                                                </div>
                                                <button type="submit"
                                                        class="w-full shrink-0 rounded-lg border border-violet-300 bg-violet-50 px-3.5 py-2 text-xs font-semibold text-violet-800 transition hover:bg-violet-100 dark:border-violet-500/40 dark:bg-violet-500/15 dark:text-violet-200 dark:hover:bg-violet-500/25 sm:w-auto">
                                                    Gift Reset
                                                </button>
                                            </div>
                                        </form>

                                        {{-- Reset Kuota (Reset Langsung 1 Tombol) --}}
                                        <form method="POST"
                                              action="{{ route('endmin.ai-subscriptions.users.bulk-reset-quota') }}"
                                              data-bulk-form
                                              data-bulk-action-label="reset kuota aktif mulai hari ini"
                                              class="flex flex-col gap-2.5 rounded-xl border border-slate-200/80 bg-white/80 p-3 dark:border-slate-800 dark:bg-slate-900/70">
                                            @csrf
                                            <input type="hidden" name="target_scope" value="selected" data-bulk-scope-input>
                                            <input type="hidden" name="q" value="{{ $userFilters['q'] }}">
                                            <input type="hidden" name="role" value="{{ $userFilters['role'] }}">
                                            <input type="hidden" name="sub_status" value="{{ $userFilters['sub_status'] }}">
                                            <input type="hidden" name="affiliation" value="{{ $userFilters['affiliation'] }}">
                                            <input type="hidden" name="usage_state" value="{{ $userFilters['usage_state'] }}">
                                            <input type="hidden" name="window" value="auto">
                                            <div data-bulk-ids-container class="hidden"></div>

                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">Reset Kuota</span>
                                                <span class="inline-flex items-center rounded-md bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-300">Reset langsung</span>
                                            </div>
                                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                                <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
                                                    Reset 5 Jam &amp; Mingguan mulai hari ini (Free: Bulanan).
                                                </p>
                                                <button type="submit"
                                                        class="w-full shrink-0 rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2 text-xs font-semibold text-amber-800 transition hover:bg-amber-100 dark:border-amber-500/40 dark:bg-amber-500/15 dark:text-amber-200 dark:hover:bg-amber-500/25 sm:w-auto">
                                                    Reset Kuota
                                                </button>
                                            </div>
                                        </form>
                                    </div>

                                    {{-- Bulk Gift Paket --}}
                                    <form method="POST"
                                          action="{{ route('endmin.ai-subscriptions.users.bulk-gift') }}"
                                          data-bulk-form
                                          data-bulk-action-label="gift paket AI"
                                          class="flex flex-col gap-2.5 rounded-xl border border-slate-200/80 bg-white/80 p-3 dark:border-slate-800 dark:bg-slate-900/70">
                                        @csrf
                                        <input type="hidden" name="target_scope" value="selected" data-bulk-scope-input>
                                        <input type="hidden" name="q" value="{{ $userFilters['q'] }}">
                                        <input type="hidden" name="role" value="{{ $userFilters['role'] }}">
                                        <input type="hidden" name="sub_status" value="{{ $userFilters['sub_status'] }}">
                                        <input type="hidden" name="affiliation" value="{{ $userFilters['affiliation'] }}">
                                        <input type="hidden" name="usage_state" value="{{ $userFilters['usage_state'] }}">
                                        <div data-bulk-ids-container class="hidden"></div>

                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">Bulk Gift Paket</span>
                                            <span class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300">Langganan gratis</span>
                                        </div>
                                        <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                                            <div class="min-w-0 flex-1">
                                                <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Paket</label>
                                                <select name="plan_id" required class="{{ $compactInputClass }} w-full !px-2.5">
                                                    @foreach ($plans->where('code', '!=', 'free') as $plan)
                                                        <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="flex items-end gap-2 sm:contents">
                                                <div class="w-24 shrink-0 sm:w-20">
                                                    <label class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">Hari</label>
                                                    <input type="number" name="duration_days" value="30" min="1" max="3650" required class="{{ $compactInputClass }} w-full !px-2.5">
                                                </div>
                                                <label class="inline-flex h-[38px] shrink-0 items-center gap-1.5 whitespace-nowrap text-[11px] font-medium text-slate-600 dark:text-slate-300">
                                                    <input type="checkbox" name="only_unsubscribed" value="1" class="endmin-checkbox">
                                                    <span>Lewati aktif</span>
                                                </label>
                                            </div>
                                            <button type="submit"
                                                    class="w-full shrink-0 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white transition hover:bg-indigo-500 dark:bg-indigo-500 dark:hover:bg-indigo-400 sm:w-auto">
                                                Gift Paket
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            {{-- Tabel Direktori User (Paginated) --}}
                            <div class="overflow-x-auto">
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="border-b border-gray-100 text-left text-xs uppercase tracking-wide text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                            <th class="w-11 py-3 pl-2 pr-3">
                                                <input type="checkbox" data-bulk-select-all aria-label="Pilih semua pengguna di halaman ini" class="endmin-checkbox">
                                            </th>
                                            <th class="py-3 pr-4">Pengguna</th>
                                            <th class="py-3 pr-4">Paket / Langganan</th>
                                            <th class="py-3 pr-4">Pemakaian Aktif</th>
                                            <th class="py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-slate-800">
                                        @forelse ($usersPaginator as $dirUser)
                                            @php
                                                $activeSub = $activeSubsByUser->get($dirUser->id);
                                                $usageSummary = $activeUsageSummaryByUser[$dirUser->id] ?? [
                                                    'bypass_limits' => false,
                                                    'has_any_usage' => false,
                                                    'windows' => [],
                                                ];
                                                $windows = $usageSummary['windows'];
                                                $fiveHour = $windows['five_hour'] ?? ['used' => 0, 'limit' => null, 'percent' => 0, 'percent_label' => '0%'];
                                                $weekly = $windows['weekly'] ?? ['used' => 0, 'limit' => null, 'percent' => 0, 'percent_label' => '0%'];
                                                $monthly = $windows['monthly'] ?? ['used' => 0, 'limit' => null, 'percent' => 0, 'percent_label' => '0%'];
                                            @endphp
                                            <tr class="align-top">
                                                <td class="py-3 pl-2 pr-3 pt-3.5">
                                                    <input type="checkbox"
                                                           value="{{ $dirUser->id }}"
                                                           data-bulk-checkbox
                                                           aria-label="Pilih {{ $dirUser->email }}"
                                                           class="endmin-checkbox">
                                                </td>
                                                <td class="py-3 pr-4">
                                                    <div class="font-medium text-slate-900 dark:text-slate-100">{{ $dirUser->name }}</div>
                                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ $dirUser->email }} <span class="text-slate-400">#{{ $dirUser->id }}</span></div>
                                                    <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px]">
                                                        <span class="rounded-full bg-slate-100 px-2 py-0.5 font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                                            {{ $dirUser->roleLabel() }}
                                                        </span>
                                                        @if ($dirUser->hasVerifiedAffiliation())
                                                            <span class="rounded-full bg-emerald-50 px-2 py-0.5 font-medium text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">
                                                                {{ $dirUser->affiliationTemplate?->affiliation_name ?? $dirUser->affiliation_name }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="py-3 pr-4">
                                                    @if ($activeSub)
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            <span class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-200">
                                                                {{ $activeSub->plan?->name ?? '-' }}
                                                            </span>
                                                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                                                {{ $activeSub->source }}
                                                            </span>
                                                        </div>
                                                        <div class="mt-1 text-[11px] tabular-nums text-slate-500 dark:text-slate-400">
                                                            s/d {{ $activeSub->ends_at?->timezone('Asia/Jakarta')->format('d M Y H:i') }} WIB
                                                        </div>
                                                    @else
                                                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                                                            Belum Langganan
                                                        </span>
                                                    @endif
                                                </td>
                                                <td class="py-3 pr-4 text-xs">
                                                    @if ($usageSummary['bypass_limits'])
                                                        <span class="inline-flex items-center rounded-md bg-emerald-50 px-2 py-0.5 font-medium text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">
                                                            Bypass (&infin;)
                                                        </span>
                                                    @elseif ($usageSummary['has_any_usage'])
                                                        <div class="flex flex-wrap gap-1.5 tabular-nums">
                                                            @if ($fiveHour['used'] > 0)
                                                                @php
                                                                    $fiveHourFull = ($fiveHour['percent'] ?? 0) >= 100;
                                                                    $fiveHourLimitText = $fiveHour['limit'] !== null ? number_format($fiveHour['limit'], 0, ',', '.') : '∞';
                                                                @endphp
                                                                <span title="{{ number_format($fiveHour['used'], 0, ',', '.') }} / {{ $fiveHourLimitText }} token"
                                                                      class="rounded-md px-2 py-0.5 font-medium {{ $fiveHourFull ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-200' : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-200' }}">
                                                                    5j: {{ $fiveHour['percent_label'] }}
                                                                </span>
                                                            @endif
                                                            @if ($weekly['used'] > 0)
                                                                @php
                                                                    $weeklyFull = ($weekly['percent'] ?? 0) >= 100;
                                                                    $weeklyLimitText = $weekly['limit'] !== null ? number_format($weekly['limit'], 0, ',', '.') : '∞';
                                                                @endphp
                                                                <span title="{{ number_format($weekly['used'], 0, ',', '.') }} / {{ $weeklyLimitText }} token"
                                                                      class="rounded-md px-2 py-0.5 font-medium {{ $weeklyFull ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-200' : 'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-200' }}">
                                                                    Mgg: {{ $weekly['percent_label'] }}
                                                                </span>
                                                            @endif
                                                            @if ($monthly['used'] > 0)
                                                                @php
                                                                    $monthlyFull = ($monthly['percent'] ?? 0) >= 100;
                                                                    $monthlyLimitText = $monthly['limit'] !== null ? number_format($monthly['limit'], 0, ',', '.') : '∞';
                                                                @endphp
                                                                <span title="{{ number_format($monthly['used'], 0, ',', '.') }} / {{ $monthlyLimitText }} token"
                                                                      class="rounded-md px-2 py-0.5 font-medium {{ $monthlyFull ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-200' : 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-200' }}">
                                                                    Bln: {{ $monthly['percent_label'] }}
                                                                </span>
                                                            @endif
                                                        </div>
                                                    @else
                                                        <span class="text-slate-400 dark:text-slate-500">0%</span>
                                                    @endif
                                                </td>
                                                <td class="py-3 text-right">
                                                    <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                        <form method="POST" action="{{ route('endmin.ai-subscriptions.users.reset-quota', $dirUser) }}">
                                                            @csrf
                                                            <input type="hidden" name="window" value="all">
                                                            <button type="submit"
                                                                    class="inline-flex items-center rounded-lg border border-amber-200 px-2.5 py-1 text-xs font-semibold text-amber-700 transition hover:bg-amber-50 dark:border-amber-500/30 dark:text-amber-300 dark:hover:bg-amber-500/10">
                                                                Reset
                                                            </button>
                                                        </form>
                                                        <button type="button"
                                                                data-quick-gift-email="{{ $dirUser->email }}"
                                                                class="inline-flex items-center rounded-lg border border-indigo-200 px-2.5 py-1 text-xs font-semibold text-indigo-700 transition hover:bg-indigo-50 dark:border-indigo-500/30 dark:text-indigo-300 dark:hover:bg-indigo-500/10">
                                                            Gift
                                                        </button>
                                                        @if ($activeSub)
                                                            <form method="POST" action="{{ route('endmin.ai-subscriptions.grants.revoke', $activeSub) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <button type="submit"
                                                                        class="inline-flex items-center rounded-lg border border-rose-200 px-2.5 py-1 text-xs font-semibold text-rose-600 transition hover:bg-rose-50 dark:border-rose-500/30 dark:text-rose-300 dark:hover:bg-rose-500/10">
                                                                    Cabut
                                                                </button>
                                                            </form>
                                                        @endif
                                                    </div>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5" class="py-8 text-center text-xs text-slate-500 dark:text-slate-400">
                                                    Tidak ada pengguna yang cocok dengan filter.
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500 dark:text-slate-400">
                                <span>
                                    @if ($usersPaginator->total() > 0)
                                        Menampilkan {{ number_format($usersPaginator->firstItem(), 0, ',', '.') }}&ndash;{{ number_format($usersPaginator->lastItem(), 0, ',', '.') }} dari {{ number_format($usersPaginator->total(), 0, ',', '.') }} pengguna
                                    @else
                                        0 pengguna
                                    @endif
                                </span>
                                <div>{{ $usersPaginator->links() }}</div>
                            </div>
                        </section>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
<script>
(() => {
    const STORAGE_KEY = 'endmin:ai-subscriptions:tab';
    const VALID_TABS = ['plans', 'roles', 'affiliations', 'grants'];
    const ACTIVE_CLASSES = ['bg-indigo-600', 'text-white', 'shadow-sm', 'dark:bg-indigo-500'];
    const INACTIVE_CLASSES = ['text-slate-600', 'hover:bg-slate-100', 'hover:text-slate-900', 'dark:text-slate-300', 'dark:hover:bg-slate-800/70', 'dark:hover:text-white'];

    const initEndminAiTabs = () => {
        const root = document.querySelector('[data-endmin-ai-subscriptions]');
        if (!root || root.dataset.tabsInitialized === 'true') {
            return;
        }
        root.dataset.tabsInitialized = 'true';

        const tabButtons = [...root.querySelectorAll('[data-endmin-ai-tab]')];
        const jumpButtons = [...root.querySelectorAll('[data-endmin-ai-tab-jump]')];
        const panels = [...root.querySelectorAll('[data-endmin-ai-panel]')];

        const resolveInitialTab = () => {
            const params = new URLSearchParams(window.location.search);
            const grantParams = ['users_page', 'subs_page', 'q', 'role', 'sub_status', 'affiliation', 'usage_state', 'per_page'];
            if (grantParams.some((key) => params.has(key))) {
                return 'grants';
            }
            const queryTab = params.get('tab');
            if (VALID_TABS.includes(queryTab)) {
                return queryTab;
            }
            try {
                const stored = window.sessionStorage.getItem(STORAGE_KEY);
                if (VALID_TABS.includes(stored)) {
                    return stored;
                }
            } catch {
                // Ignore storage restrictions.
            }
            const fallback = root.dataset.initialTab;
            return VALID_TABS.includes(fallback) ? fallback : 'plans';
        };

        const setTab = (next, syncUrl = true) => {
            if (!VALID_TABS.includes(next)) {
                return;
            }

            tabButtons.forEach((button) => {
                const active = button.dataset.endminAiTab === next;
                button.setAttribute('aria-selected', active ? 'true' : 'false');
                ACTIVE_CLASSES.forEach((cls) => button.classList.toggle(cls, active));
                INACTIVE_CLASSES.forEach((cls) => button.classList.toggle(cls, !active));
            });

            panels.forEach((panel) => {
                panel.hidden = panel.dataset.endminAiPanel !== next;
            });

            try {
                window.sessionStorage.setItem(STORAGE_KEY, next);
            } catch {
                // Ignore storage restrictions.
            }

            if (syncUrl) {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', next);
                window.history.replaceState(null, '', url);
            }
        };

        tabButtons.forEach((button) => {
            button.addEventListener('click', () => setTab(button.dataset.endminAiTab, true));
        });

        jumpButtons.forEach((button) => {
            button.addEventListener('click', () => setTab(button.dataset.endminAiTabJump, true));
        });

        setTab(resolveInitialTab(), false);

        const formatThousands = (raw) => {
            const digits = String(raw || '').replace(/\D/g, '');
            return digits === '' ? '' : digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        };

        root.querySelectorAll('[data-thousands-input]').forEach((input) => {
            if (input.readOnly) {
                return;
            }
            input.addEventListener('input', () => {
                const start = input.selectionStart ?? input.value.length;
                const digitsBefore = input.value.slice(0, start).replace(/\D/g, '').length;
                const formatted = formatThousands(input.value);
                input.value = formatted;

                let pos = 0;
                let seenDigits = 0;
                while (pos < formatted.length && seenDigits < digitsBefore) {
                    if (/\d/.test(formatted[pos])) {
                        seenDigits += 1;
                    }
                    pos += 1;
                }
                input.setSelectionRange(pos, pos);
            });
        });

        root.querySelectorAll('[data-plan-form]').forEach((form) => {
            const planCode = form.dataset.planForm || '';
            const monthlyInput = form.querySelector('[name="monthly_token_limit"]');
            const weeklyInput = form.querySelector('[name="weekly_token_limit"]');
            const fiveHourInput = form.querySelector('[name="five_hour_token_limit"]');

            if (!monthlyInput) {
                return;
            }

            monthlyInput.addEventListener('input', () => {
                const digits = monthlyInput.value.replace(/\D/g, '');
                if (digits === '') {
                    return;
                }

                const monthly = parseInt(digits, 10);
                if (!Number.isFinite(monthly) || monthly <= 0) {
                    return;
                }

                const weekly = Math.max(1000, Math.round(monthly / 4));
                if (weeklyInput && (planCode !== 'free' || weeklyInput.value.trim() !== '')) {
                    weeklyInput.value = formatThousands(weekly);
                }

                if (fiveHourInput && (planCode === 'plus' || fiveHourInput.value.trim() !== '')) {
                    fiveHourInput.value = formatThousands(Math.max(1000, Math.round(weekly / 3)));
                }
            });

            if (weeklyInput) {
                weeklyInput.addEventListener('input', () => {
                    const digits = weeklyInput.value.replace(/\D/g, '');
                    if (digits === '') {
                        return;
                    }

                    const weekly = parseInt(digits, 10);
                    if (!Number.isFinite(weekly) || weekly <= 0) {
                        return;
                    }

                    if (fiveHourInput && (planCode === 'plus' || fiveHourInput.value.trim() !== '')) {
                        fiveHourInput.value = formatThousands(Math.max(1000, Math.round(weekly / 3)));
                    }
                });
            }
        });

        root.querySelectorAll('[data-quick-gift-email]').forEach((button) => {
            button.addEventListener('click', () => {
                const targetInput = root.querySelector('[data-quick-grant-input]');
                if (!targetInput) {
                    return;
                }
                targetInput.value = button.dataset.quickGiftEmail || '';
                targetInput.focus();
                targetInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        });

        const bulkToolbar = root.querySelector('[data-bulk-toolbar]');
        if (bulkToolbar) {
            const selectAll = root.querySelector('[data-bulk-select-all]');
            const rowCheckboxes = [...root.querySelectorAll('[data-bulk-checkbox]')];
            const countEl = bulkToolbar.querySelector('[data-bulk-count]');
            const applyFilteredCheckbox = bulkToolbar.querySelector('[data-bulk-apply-filtered]');

            const getSelectedIds = () => rowCheckboxes.filter((cb) => cb.checked).map((cb) => cb.value);

            const syncBulkUi = () => {
                const selectedIds = getSelectedIds();
                if (countEl) {
                    countEl.textContent = String(selectedIds.length);
                }
                if (selectAll) {
                    selectAll.checked = rowCheckboxes.length > 0 && selectedIds.length === rowCheckboxes.length;
                    selectAll.indeterminate = selectedIds.length > 0 && selectedIds.length < rowCheckboxes.length;
                }
            };

            if (selectAll) {
                selectAll.addEventListener('change', () => {
                    rowCheckboxes.forEach((cb) => {
                        cb.checked = selectAll.checked;
                    });
                    syncBulkUi();
                });
            }

            rowCheckboxes.forEach((cb) => cb.addEventListener('change', syncBulkUi));
            syncBulkUi();

            bulkToolbar.querySelectorAll('[data-bulk-form]').forEach((form) => {
                form.addEventListener('submit', (event) => {
                    const useFiltered = Boolean(applyFilteredCheckbox && applyFilteredCheckbox.checked);
                    const selectedIds = getSelectedIds();

                    if (!useFiltered && selectedIds.length === 0) {
                        event.preventDefault();
                        window.alert('Pilih minimal 1 pengguna atau centang "Terapkan ke semua hasil filter".');
                        return;
                    }

                    const actionLabel = form.dataset.bulkActionLabel || 'proses massal';
                    const targetLabel = useFiltered
                        ? 'semua pengguna yang cocok dengan filter saat ini'
                        : `${selectedIds.length} pengguna terpilih`;

                    if (!window.confirm(`Yakin ingin menjalankan ${actionLabel} untuk ${targetLabel}?`)) {
                        event.preventDefault();
                        return;
                    }

                    const scopeInput = form.querySelector('[data-bulk-scope-input]');
                    const idsContainer = form.querySelector('[data-bulk-ids-container]');
                    if (scopeInput) {
                        scopeInput.value = useFiltered ? 'filtered' : 'selected';
                    }
                    if (idsContainer) {
                        idsContainer.innerHTML = '';
                        if (!useFiltered) {
                            selectedIds.forEach((id) => {
                                const hidden = document.createElement('input');
                                hidden.type = 'hidden';
                                hidden.name = 'user_ids[]';
                                hidden.value = id;
                                idsContainer.appendChild(hidden);
                            });
                        }
                    }
                });
            });
        }

        root.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', () => {
                form.querySelectorAll('[data-thousands-input]').forEach((input) => {
                    input.value = input.value.replace(/\./g, '');
                });
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initEndminAiTabs, { once: true });
    } else {
        initEndminAiTabs();
    }

    document.addEventListener('polylife:page-init', initEndminAiTabs);
})();
</script>
@endpush
