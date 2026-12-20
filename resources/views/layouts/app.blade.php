<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="vapid-public-key" content="{{ config('services.webpush.public_key') }}">
    <title>PolyLife</title>
    @php
        $authUser = auth()->user();
        $authUser?->loadMissing('profile');
        $authUserProfile = $authUser?->profile;
        $profileThemePreference = $authUserProfile?->theme_preference;
        $themeStorageKey = $authUser ? 'theme:user:'.$authUser->id : 'theme';
        $themePreferenceUpdateUrl = $authUser ? route('profile.theme-preference.update') : null;
        $sidebarAvatarUrl = $authUserProfile?->avatar_url;
    @endphp
    <script>
        (function () {
            const storageKey = @json($themeStorageKey);
            const serverPreference = @json($profileThemePreference);
            const root = document.documentElement;
            try {
                const stored = localStorage.getItem(storageKey);
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                let resolvedTheme;

                if (serverPreference === 'dark' || serverPreference === 'light') {
                    resolvedTheme = serverPreference;
                } else if (serverPreference === 'system') {
                    resolvedTheme = prefersDark ? 'dark' : 'light';
                } else {
                    resolvedTheme = stored === 'dark' || stored === 'light'
                        ? stored
                        : (prefersDark ? 'dark' : 'light');
                }

                if (resolvedTheme === 'dark') {
                    root.classList.add('dark');
                } else {
                    root.classList.remove('dark');
                }
                root.dataset.theme = resolvedTheme;
                root.dataset.themePreference = serverPreference || 'local';
            } catch (err) {
                console.warn('Theme init issue', err);
            }
        })();
    </script>
    <script>
        (() => {
            const storageKey = 'sidebar:collapsed';
            const root = document.documentElement;
            root.classList.add('app-shell-preload');
            try {
                const isDesktop = window.matchMedia('(min-width: 1025px)').matches;
                const collapsed = isDesktop && localStorage.getItem(storageKey) === 'true';
                if (collapsed) {
                    root.classList.add('sidebar-collapsed');
                    if (document.body) {
                        document.body.classList.add('sidebar-collapsed');
                    }
                }
            } catch (err) {
                console.warn('Sidebar init issue', err);
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if ($sidebarAvatarUrl)
        <link rel="preload" as="image" href="{{ $sidebarAvatarUrl }}" fetchpriority="high">
    @endif
    @auth
        <x-navigation.workspace-mode-acceleration />
    @endauth
    <meta name="app-shell-styles-start">
    @stack('styles')
    <meta name="app-shell-styles-end">
</head>

<body class="app-shell antialiased bg-slate-100 text-slate-800 dark:bg-slate-950 dark:text-slate-100"
      data-theme-storage-key="{{ $themeStorageKey }}"
      data-theme-preference-update-url="{{ $themePreferenceUpdateUrl ?? '' }}"
      data-guest-mode="{{ $guestMode ? '1' : '0' }}" data-ai-mode="{{ ! $guestMode && request()->routeIs('ai.*', 'ai-subscription.*') ? '1' : '0' }}">
    <div id="app-shell" class="min-h-screen flex">
        @include($sidebarView ?? 'layouts.components.sidebar')
        <div class="sidebar-backdrop hidden" data-mobile-sidebar-backdrop></div>

        <div data-app-shell-content class="flex-1 min-w-0 flex flex-col w-full bg-gradient-to-br from-slate-50 via-white to-indigo-50/60 dark:from-slate-950 dark:via-slate-950 dark:to-slate-900">
            @hasSection('workspace_canvas')
                @yield('workspace_canvas')
            @else
            <header id="app-header" class="app-header border-b border-slate-100/80 bg-white/90 backdrop-blur-xl dark:border-slate-900/70 dark:bg-slate-950/70">
                <div class="max-w-7xl mx-auto px-4 py-3 sm:px-6 sm:py-4 grid grid-cols-1 gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-center md:gap-4">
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
                            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xl font-semibold leading-tight tracking-tight text-slate-900 sm:text-2xl sm:leading-snug dark:text-white">
                                <span class="min-w-0 break-words">
                                    @hasSection('page_title')
                                        @yield('page_title')
                                    @else
                                        @isset($header)
                                            {{ $header }}
                                        @else
                                            Dashboard
                                        @endisset
                                    @endif
                                </span>
                                @if($guestMode)
                                    <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-indigo-700 sm:px-3 sm:py-1 sm:text-xs dark:border-indigo-500/40 dark:bg-indigo-500/10 dark:text-indigo-100">
                                        Mode tamu
                                    </span>
                                @endif
                            </div>
                            <p class="text-[13px] leading-snug text-slate-500 sm:text-sm sm:leading-normal dark:text-slate-400 max-w-2xl">
                                @hasSection('page_description')
                                    @yield('page_description')
                                @else
                                    Satu workspace untuk jadwal, keuangan, tugas, dan catatan kampus.
                                @endif
                            </p>
                        </div>
                    </div>
                    @hasSection('page_actions')
                        <div class="flex items-center gap-2 flex-wrap justify-start md:justify-end">
                            @yield('page_actions')
                        </div>
                    @endif
                </div>

                @hasSection('page_toolbar')
                    <div class="border-t border-slate-100/70 dark:border-slate-900/60">
                        <div class="max-w-7xl mx-auto px-4 py-2.5 sm:px-6 sm:py-3">
                            <div class="page-toolbar">
                                @yield('page_toolbar')
                            </div>
                        </div>
                    </div>
                @endif
            </header>

            <main class="flex-1">
                <div class="px-4 py-6 sm:px-6 sm:py-8">
                    <div class="max-w-7xl mx-auto w-full">
                        <div class="page-stack">
                            @if (session('success'))
                                <div class="page-alert">
                                    <span class="page-alert-dot" aria-hidden="true"></span>
                                    <span>{{ session('success') }}</span>
                                </div>
                            @endif

                            @hasSection('content')
                                @yield('content')
                            @else
                                {{ $slot ?? '' }}
                            @endif
                        </div>
                    </div>
                </div>
            </main>
            @endif
        </div>
    </div>

    <div data-app-shell-page-scripts>
        @stack('scripts')
    </div>
</body>

</html>
