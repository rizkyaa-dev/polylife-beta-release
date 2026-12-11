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

        let themeTransitionFrame;
        let pendingPreference = null;
        let persistenceInFlight = false;
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        const pauseThemeTransitions = () => {
            body.classList.add('theme-switching');
            window.cancelAnimationFrame(themeTransitionFrame);
            // Render the new palette before restoring component transitions.
            themeTransitionFrame = window.requestAnimationFrame(() => {
                themeTransitionFrame = window.requestAnimationFrame(() => {
                    body.classList.remove('theme-switching');
                });
            });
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

        const applyThemePreference = (mode, { localChange = false } = {}) => {
            const preference = normalizePreference(mode);
            const resolvedMode = preference === 'system'
                ? (mediaQuery.matches ? 'dark' : 'light')
                : preference;
            const isDark = resolvedMode === 'dark';

            if (root.classList.contains('dark') !== isDark) {
                pauseThemeTransitions();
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
                applyThemePreference(nextMode, { localChange: true });
                persistThemePreference(nextMode);
            });
        });

        window.addEventListener('profile-theme-updated', (event) => {
            const preference = event.detail?.theme;
            delete root.dataset.themeChangedLocally;
            applyThemePreference(preference);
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
        document.addEventListener('click', (event) => {
            if (event.target?.closest?.('[data-mobile-sidebar-open]')) {
                setMobileOpen(true);
            }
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

    let headerScrollController = null;

    const initHeaderScroll = () => {
        headerScrollController?.abort();
        headerScrollController = null;

        const header = document.getElementById('app-header');
        if (!header) {
            return;
        }

        headerScrollController = typeof AbortController === 'function' ? new AbortController() : null;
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

        const listenerOptions = headerScrollController
            ? { passive: true, signal: headerScrollController.signal }
            : { passive: true };

        window.addEventListener('scroll', () => {
            if (!ticking) {
                window.requestAnimationFrame(updateHeaderState);
                ticking = true;
            }
        }, listenerOptions);

        updateHeaderState();
    };

    const initSoftNavigation = () => {
        if (
            body.dataset.aiMode === '1'
            || typeof window.fetch !== 'function'
            || typeof window.DOMParser !== 'function'
            || typeof window.history?.pushState !== 'function'
        ) {
            return;
        }

        const sidebar = document.getElementById('app-sidebar');
        if (!sidebar || !sidebar.classList.contains('sidebar-mode-workspace')) {
            return;
        }

        const loadedModuleScripts = new Set(
            Array.from(document.querySelectorAll('script[type="module"][src]'))
                .map((script) => script.src)
                .filter(Boolean)
        );
        let activeController = null;

        const normalizePath = (urlString) => {
            try {
                const parsed = new URL(urlString, window.location.href);
                return parsed.pathname.replace(/\/+$/, '') || '/';
            } catch {
                return '';
            }
        };

        const syncPageStyles = (nextDoc) => {
            const head = document.head;
            const startMarker = head?.querySelector('meta[name="app-shell-styles-start"]');
            const endMarker = head?.querySelector('meta[name="app-shell-styles-end"]');
            const nextStart = nextDoc.head?.querySelector('meta[name="app-shell-styles-start"]');
            const nextEnd = nextDoc.head?.querySelector('meta[name="app-shell-styles-end"]');
            if (!head || !startMarker || !endMarker || !nextStart || !nextEnd) {
                return;
            }

            let cursor = startMarker.nextSibling;
            while (cursor && cursor !== endMarker) {
                const next = cursor.nextSibling;
                cursor.remove();
                cursor = next;
            }

            let incoming = nextStart.nextSibling;
            while (incoming && incoming !== nextEnd) {
                if (incoming.nodeType === 1) {
                    head.insertBefore(document.importNode(incoming, true), endMarker);
                }
                incoming = incoming.nextSibling;
            }
        };

        const syncSidebarState = (nextDoc) => {
            const nextSidebar = nextDoc.getElementById('app-sidebar');
            if (!nextSidebar) {
                return;
            }

            const nextLinksByPath = new Map();
            nextSidebar.querySelectorAll('a.sidebar-link[href]').forEach((link) => {
                nextLinksByPath.set(normalizePath(link.getAttribute('href') || ''), link);
            });

            sidebar.querySelectorAll('a.sidebar-link[href]').forEach((link) => {
                const match = nextLinksByPath.get(normalizePath(link.getAttribute('href') || ''));
                const isActive = match?.getAttribute('data-active') === 'true';
                link.setAttribute('data-active', isActive ? 'true' : 'false');
                if (isActive) {
                    link.setAttribute('aria-current', 'page');
                } else {
                    link.removeAttribute('aria-current');
                }
            });

            const currentAnnouncement = sidebar.querySelector('[data-announcement-link]');
            const nextAnnouncement = nextSidebar.querySelector('[data-announcement-link]');
            if (currentAnnouncement && nextAnnouncement) {
                currentAnnouncement.className = nextAnnouncement.className;
                const currentBadge = currentAnnouncement.querySelector('[data-announcement-badge]');
                const nextBadge = nextAnnouncement.querySelector('[data-announcement-badge]');
                if (nextBadge) {
                    if (currentBadge) {
                        currentBadge.textContent = nextBadge.textContent;
                    } else {
                        currentAnnouncement.appendChild(document.importNode(nextBadge, true));
                    }
                } else if (currentBadge) {
                    currentBadge.remove();
                }
            }
        };

        const runPageScripts = (nextDoc) => {
            const currentContainer = document.querySelector('[data-app-shell-page-scripts]');
            const nextContainer = nextDoc.querySelector('[data-app-shell-page-scripts]');
            if (!currentContainer || !nextContainer) {
                document.dispatchEvent(new CustomEvent('polylife:page-init'));
                return;
            }

            currentContainer.innerHTML = '';

            nextContainer.querySelectorAll('script').forEach((oldScript) => {
                const isModule = oldScript.type === 'module';
                const rawSrc = oldScript.getAttribute('src');

                if (rawSrc) {
                    let resolvedSrc = rawSrc;
                    try {
                        resolvedSrc = new URL(rawSrc, window.location.href).href;
                    } catch {
                        resolvedSrc = rawSrc;
                    }

                    if (isModule && loadedModuleScripts.has(resolvedSrc)) {
                        return;
                    }

                    const script = document.createElement('script');
                    Array.from(oldScript.attributes).forEach((attr) => {
                        script.setAttribute(attr.name, attr.value);
                    });
                    if (isModule) {
                        loadedModuleScripts.add(resolvedSrc);
                    }
                    currentContainer.appendChild(script);
                    return;
                }

                const script = document.createElement('script');
                Array.from(oldScript.attributes).forEach((attr) => {
                    script.setAttribute(attr.name, attr.value);
                });
                script.textContent = oldScript.textContent;
                currentContainer.appendChild(script);
            });

            document.dispatchEvent(new CustomEvent('polylife:page-init'));
        };

        const navigate = async (targetUrl, { pushHistory = true } = {}) => {
            if (activeController) {
                activeController.abort();
            }
            activeController = typeof AbortController === 'function' ? new AbortController() : null;
            const signal = activeController?.signal;

            const currentContent = document.querySelector('[data-app-shell-content]');
            if (!currentContent) {
                window.location.assign(targetUrl);
                return;
            }

            try {
                const response = await fetch(targetUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    signal,
                    headers: {
                        Accept: 'text/html',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (signal?.aborted) {
                    return;
                }

                const finalUrl = response.url || targetUrl;
                const parsedFinal = new URL(finalUrl, window.location.href);
                const contentType = response.headers.get('content-type') || '';

                if (
                    !response.ok
                    || parsedFinal.origin !== window.location.origin
                    || !contentType.includes('text/html')
                ) {
                    window.location.assign(finalUrl);
                    return;
                }

                const html = await response.text();
                if (signal?.aborted) {
                    return;
                }

                const nextDoc = new DOMParser().parseFromString(html, 'text/html');
                const nextContent = nextDoc.querySelector('[data-app-shell-content]');
                const nextSidebar = nextDoc.getElementById('app-sidebar');
                const nextBody = nextDoc.body;

                if (
                    !nextContent
                    || !nextSidebar
                    || !nextBody
                    || nextBody.dataset.aiMode !== body.dataset.aiMode
                    || nextBody.dataset.guestMode !== body.dataset.guestMode
                    || nextDoc.querySelector('[wire\\:id]')
                ) {
                    window.location.assign(finalUrl);
                    return;
                }

                document.dispatchEvent(new CustomEvent('polylife:before-swap'));

                const nextCsrf = nextDoc.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                const currentCsrf = document.querySelector('meta[name="csrf-token"]');
                if (nextCsrf && currentCsrf) {
                    currentCsrf.setAttribute('content', nextCsrf);
                }

                if (nextDoc.title) {
                    document.title = nextDoc.title;
                }

                syncPageStyles(nextDoc);
                currentContent.replaceWith(document.importNode(nextContent, true));
                syncSidebarState(nextDoc);
                bindThemeLogoutForms();
                initHeaderScroll();
                document.dispatchEvent(new Event('sidebar:close'));

                if (pushHistory) {
                    window.history.pushState({ appShellSoftNav: true }, '', finalUrl);
                }

                runPageScripts(nextDoc);

                if (parsedFinal.hash) {
                    const hashTarget = document.getElementById(parsedFinal.hash.slice(1));
                    if (hashTarget) {
                        hashTarget.scrollIntoView();
                        return;
                    }
                }
                window.scrollTo(0, 0);
            } catch (err) {
                if (err?.name === 'AbortError') {
                    return;
                }
                window.location.assign(targetUrl);
            }
        };

        sidebar.addEventListener('click', (event) => {
            if (
                event.defaultPrevented
                || event.button !== 0
                || event.metaKey
                || event.ctrlKey
                || event.shiftKey
                || event.altKey
            ) {
                return;
            }

            const link = event.target?.closest?.('a.sidebar-link[href], a[data-announcement-link][href]');
            if (!link || !sidebar.contains(link)) {
                return;
            }

            if (link.hasAttribute('download') || (link.target && link.target !== '_self')) {
                return;
            }

            const destination = new URL(link.href, window.location.href);
            if (destination.origin !== window.location.origin) {
                return;
            }

            if (
                destination.pathname === window.location.pathname
                && destination.search === window.location.search
            ) {
                return;
            }

            event.preventDefault();
            void navigate(destination.href, { pushHistory: true });
        });

        window.addEventListener('popstate', () => {
            if (body.dataset.aiMode === '1') {
                return;
            }
            void navigate(window.location.href, { pushHistory: false });
        });
    };

    initThemeController();
    bindThemeLogoutForms();
    document.addEventListener('livewire:navigated', bindThemeLogoutForms);
    initSidebar();
    initHeaderScroll();
    initSoftNavigation();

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
