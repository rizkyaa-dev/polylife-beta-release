const initAppShell = () => {
    const body = document.body;
    if (!body || body.dataset.appShellInitialized === 'true') {
        return;
    }
    body.dataset.appShellInitialized = 'true';

    const root = document.documentElement;
    const storageKey = body.dataset.themeStorageKey || 'theme';
    const themePreferenceUpdateUrl = body.dataset.themePreferenceUpdateUrl || '';
    const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');

    const initThemeController = () => {
        const toggles = document.querySelectorAll('[data-theme-toggle]');
        if (!toggles.length) {
            return;
        }

        let dimTimer;
        let pendingPreference = null;
        let persistenceInFlight = false;
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        const triggerDim = () => {
            body.classList.add('theme-switching');
            clearTimeout(dimTimer);
            dimTimer = setTimeout(() => body.classList.remove('theme-switching'), 400);
        };

        const normalizePreference = (mode) => ['system', 'light', 'dark'].includes(mode) ? mode : 'system';
        const canPersistPreference = () => Boolean(themePreferenceUpdateUrl && csrfToken);

        const rememberLocalTheme = (preference) => {
            try {
                if (preference === 'system') {
                    localStorage.removeItem(storageKey);
                } else {
                    localStorage.setItem(storageKey, preference);
                }
            } catch (err) {
                console.warn('Theme persistence issue', err);
            }
        };

        const applyThemePreference = (mode, { dim = false, localChange = false } = {}) => {
            const preference = normalizePreference(mode);
            const resolvedMode = preference === 'system'
                ? (mediaQuery.matches ? 'dark' : 'light')
                : preference;
            const isDark = resolvedMode === 'dark';

            if (dim) {
                triggerDim();
            }

            root.classList.toggle('dark', isDark);
            root.dataset.theme = resolvedMode;
            root.dataset.themePreference = preference;
            rememberLocalTheme(preference);
            if (localChange) {
                root.dataset.themeChangedLocally = 'true';
            }

            toggles.forEach((btn) => btn.setAttribute('aria-pressed', isDark ? 'true' : 'false'));
        };

        const persistThemePreference = async (preference) => {
            if (!canPersistPreference()) {
                return;
            }

            pendingPreference = normalizePreference(preference);
            if (persistenceInFlight) {
                return;
            }

            persistenceInFlight = true;

            while (pendingPreference) {
                const preferenceToSave = pendingPreference;
                pendingPreference = null;

                try {
                    const response = await fetch(themePreferenceUpdateUrl, {
                        method: 'PATCH',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ theme_preference: preferenceToSave }),
                    });

                    if (!response.ok) {
                        throw new Error(`Theme preference update failed: ${response.status}`);
                    }

                    const data = await response.json().catch(() => ({}));
                    const savedPreference = normalizePreference(data.theme_preference || preferenceToSave);
                    if (root.dataset.themePreference === savedPreference) {
                        delete root.dataset.themeChangedLocally;
                    }
                } catch (err) {
                    root.dataset.themeChangedLocally = 'true';
                    console.warn('Theme preference sync issue', err);
                    if (pendingPreference) {
                        continue;
                    }
                    break;
                }
            }

            persistenceInFlight = false;
        };

        const flushThemePreference = () => {
            if (!canPersistPreference() || root.dataset.themeChangedLocally !== 'true') {
                return;
            }

            const preference = normalizePreference(root.dataset.themePreference);
            if (navigator.sendBeacon) {
                const payload = new FormData();
                payload.append('_token', csrfToken);
                payload.append('_method', 'PATCH');
                payload.append('theme_preference', preference);
                navigator.sendBeacon(themePreferenceUpdateUrl, payload);
            }
        };

        const currentMode = root.classList.contains('dark') ? 'dark' : 'light';
        toggles.forEach((btn) => btn.setAttribute('aria-pressed', currentMode === 'dark' ? 'true' : 'false'));

        toggles.forEach((btn) => {
            btn.addEventListener('click', () => {
                const nextMode = root.classList.contains('dark') ? 'light' : 'dark';
                applyThemePreference(nextMode, { dim: true, localChange: true });
                persistThemePreference(nextMode);
            });
        });

        window.addEventListener('profile-theme-updated', (event) => {
            const preference = event.detail?.theme;
            delete root.dataset.themeChangedLocally;
            applyThemePreference(preference, { dim: true });
        });

        const handleSystemThemeChange = () => {
            if (root.dataset.themePreference === 'system') {
                applyThemePreference('system');
            }
        };

        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleSystemThemeChange);
        } else if (typeof mediaQuery.addListener === 'function') {
            mediaQuery.addListener(handleSystemThemeChange);
        }

        window.addEventListener('pagehide', flushThemePreference);
    };

    const bindThemeLogoutForms = () => {
        document.querySelectorAll('[data-theme-logout-form]').forEach((form) => {
            if (form.dataset.themeLogoutBound === 'true') {
                return;
            }

            form.dataset.themeLogoutBound = 'true';
            form.addEventListener('submit', () => {
                const input = form.querySelector('[data-theme-logout-input]');
                if (!input) {
                    return;
                }

                const theme = root.dataset.theme;
                if (root.dataset.themeChangedLocally === 'true' && (theme === 'light' || theme === 'dark')) {
                    input.disabled = false;
                    input.value = theme;
                    return;
                }

                input.disabled = true;
                input.value = '';
            });
        });
    };

    const initSidebar = () => {
        const sidebarStorageKey = 'sidebar:collapsed';
        const toggles = document.querySelectorAll('[data-sidebar-toggle]');
        if (!toggles.length) {
            return;
        }

        const desktopQuery = window.matchMedia('(min-width: 1025px)');

        const readPreference = () => {
            try {
                return localStorage.getItem(sidebarStorageKey) === 'true';
            } catch {
                return false;
            }
        };

        const applyState = (collapsed, { persist = false } = {}) => {
            root.classList.toggle('sidebar-collapsed', collapsed);
            body.classList.toggle('sidebar-collapsed', collapsed);
            toggles.forEach((btn) => btn.setAttribute('aria-pressed', collapsed ? 'true' : 'false'));
            if (persist) {
                try {
                    localStorage.setItem(sidebarStorageKey, collapsed ? 'true' : 'false');
                } catch (err) {
                    console.warn('Sidebar persistence issue', err);
                }
            }
        };

        const setMobileOpen = (open) => {
            body.classList.toggle('sidebar-open', open);
            root.classList.toggle('sidebar-open', open);
            const backdrop = document.querySelector('[data-mobile-sidebar-backdrop]');
            if (backdrop) {
                backdrop.classList.toggle('hidden', !open);
            }
            const sidebar = document.getElementById('app-sidebar');
            if (sidebar) {
                sidebar.inert = !desktopQuery.matches && !open;
            }
            document.querySelectorAll('[data-mobile-sidebar-open]').forEach((button) => {
                button.setAttribute('aria-expanded', String(open));
            });
            if (open) {
                sidebar?.querySelector('[data-mobile-sidebar-close]')?.focus();
            }
        };

        const syncToViewport = () => {
            const collapsed = desktopQuery.matches
                ? (root.classList.contains('sidebar-collapsed') || readPreference())
                : false;
            applyState(collapsed, { persist: false });

            if (desktopQuery.matches) {
                setMobileOpen(false);
            } else {
                setMobileOpen(body.classList.contains('sidebar-open'));
            }
        };

        syncToViewport();

        toggles.forEach((btn) => {
            btn.addEventListener('click', () => {
                if (!desktopQuery.matches) {
                    return;
                }
                const next = !root.classList.contains('sidebar-collapsed');
                applyState(next, { persist: true });
            });
        });

        const mobileOpeners = document.querySelectorAll('[data-mobile-sidebar-open]');
        document.addEventListener('sidebar:close', () => setMobileOpen(false));
        document.querySelectorAll('[data-mobile-sidebar-close]').forEach((button) => {
            button.addEventListener('click', () => {
                setMobileOpen(false);
                mobileOpeners[0]?.focus();
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && body.classList.contains('sidebar-open')) {
                setMobileOpen(false);
                mobileOpeners[0]?.focus();
            }
            if (event.key === 'Tab' && body.classList.contains('sidebar-open')) {
                const controls = Array.from(document.querySelectorAll('#app-sidebar a[href], #app-sidebar button, #app-sidebar input'))
                    .filter((element) => !element.disabled && element.getClientRects().length > 0);
                const first = controls[0];
                const last = controls[controls.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        });
        mobileOpeners.forEach((btn) => {
            btn.addEventListener('click', () => setMobileOpen(true));
        });

        const backdrop = document.querySelector('[data-mobile-sidebar-backdrop]');
        if (backdrop) {
            backdrop.addEventListener('click', () => setMobileOpen(false));
        }

        if (typeof desktopQuery.addEventListener === 'function') {
            desktopQuery.addEventListener('change', syncToViewport);
        } else if (typeof desktopQuery.addListener === 'function') {
            desktopQuery.addListener(syncToViewport);
        }

        document.querySelectorAll('#app-sidebar a.sidebar-link').forEach((link) => {
            link.addEventListener('click', () => setMobileOpen(false));
        });
    };

    const initHeaderScroll = () => {
        const header = document.getElementById('app-header');
        if (!header) {
            return;
        }

        let lastY = window.scrollY || 0;
        let ticking = false;
        let hidden = false;

        const updateHeaderState = () => {
            const currentY = window.scrollY || 0;
            const delta = currentY - lastY;
            const scrolledPast = currentY > 12;

            if (delta > 6 && scrolledPast && !hidden) {
                header.classList.add('is-hidden');
                hidden = true;
            } else if (currentY <= 12 && hidden) {
                header.classList.remove('is-hidden');
                hidden = false;
            }

            header.classList.toggle('is-raised', scrolledPast && !hidden);
            lastY = currentY;
            ticking = false;
        };

        window.addEventListener('scroll', () => {
            if (!ticking) {
                window.requestAnimationFrame(updateHeaderState);
                ticking = true;
            }
        }, { passive: true });

        updateHeaderState();
    };

    initThemeController();
    bindThemeLogoutForms();
    document.addEventListener('livewire:navigated', bindThemeLogoutForms);
    initSidebar();
    initHeaderScroll();

    const releasePreload = () => root.classList.remove('app-shell-preload');
    if (typeof window.requestAnimationFrame === 'function') {
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(releasePreload);
        });
    } else {
        releasePreload();
    }
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAppShell, { once: true });
} else {
    initAppShell();
}
