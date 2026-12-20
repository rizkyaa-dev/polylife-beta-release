import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import postcss from 'postcss';
import tailwindcss from 'tailwindcss';

const layout = readFileSync(new URL('../../resources/views/layouts/app.blade.php', import.meta.url), 'utf8');
const appShellJs = readFileSync(new URL('../../resources/js/app-shell.js', import.meta.url), 'utf8');
const appShellCss = readFileSync(new URL('../../resources/css/app-shell.css', import.meta.url), 'utf8');
const workspaceSidebarCss = readFileSync(new URL('../../resources/css/workspace-sidebar.css', import.meta.url), 'utf8');

const scriptMatches = [...layout.matchAll(/<script>\s*([\s\S]*?)<\/script>/g)];
assert.ok(scriptMatches.length >= 2, 'Expected theme and sidebar bootstrap scripts in layouts/app.blade.php');
const sidebarBootstrap = scriptMatches[1][1];

function createClassList(initial = []) {
    const classes = new Set(initial);
    return {
        add: (...names) => names.forEach((name) => classes.add(name)),
        remove: (...names) => names.forEach((name) => classes.delete(name)),
        contains: (name) => classes.has(name),
        toggle: (name, enabled) => {
            const shouldEnable = enabled === undefined ? !classes.has(name) : Boolean(enabled);
            if (shouldEnable) {
                classes.add(name);
            } else {
                classes.delete(name);
            }
            return shouldEnable;
        },
    };
}

test('the theme-switch guard survives Tailwind compilation for a runtime-only class', async () => {
    const result = await postcss([tailwindcss({
        content: [{ raw: '<button class="block" data-theme-toggle></button>', extension: 'html' }],
    })]).process(`@tailwind components;\n${appShellCss}`, { from: undefined });

    assert.ok(
        /body\.theme-switching \*::after\s*\{\s*transition:\s*none !important;/.test(result.css),
        'The compiled stylesheet must suspend transitions during the theme change.',
    );
});

test('switching theme guards the next paint and restores transitions after rapid toggles', () => {
    const root = { dataset: {}, classList: createClassList() };
    const body = { dataset: {}, classList: createClassList() };
    const frames = new Map();
    let nextFrameId = 0;
    const paint = () => {
        const callbacks = [...frames.values()];
        frames.clear();
        callbacks.forEach((callback) => callback());
    };
    let toggleTheme;
    const button = {
        setAttribute: () => {},
        addEventListener: (_, handler) => { toggleTheme = handler; },
    };
    const document = {
        body,
        documentElement: root,
        readyState: 'complete',
        querySelectorAll: selector => selector === '[data-theme-toggle]' ? [button] : [],
        querySelector: () => null,
        getElementById: () => null,
        addEventListener: () => {},
    };
    const window = {
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        requestAnimationFrame: (callback) => {
            frames.set(++nextFrameId, callback);
            return nextFrameId;
        },
        cancelAnimationFrame: (id) => frames.delete(id),
        addEventListener: () => {},
    };
    runInNewContext(appShellJs, {
        document,
        window,
        localStorage: { setItem: () => {} },
        setTimeout: () => 1,
        clearTimeout: () => {},
    });
    paint();
    paint();

    toggleTheme();
    assert.equal(root.classList.contains('dark'), true);
    assert.equal(body.classList.contains('theme-switching'), true);
    paint();

    toggleTheme();
    assert.equal(root.classList.contains('dark'), false);
    paint();
    assert.equal(body.classList.contains('theme-switching'), true);
    paint();
    assert.equal(body.classList.contains('theme-switching'), false);
});

test('head sidebar bootstrap sets app-shell-preload synchronously and app-shell.js releases it after two animation frames', () => {
    const root = {
        dataset: {},
        classList: createClassList(),
    };
    const body = {
        dataset: {},
        classList: createClassList(),
    };
    const domEvents = new Map();
    const rafQueue = [];

    const document = {
        body: null,
        documentElement: root,
        readyState: 'loading',
        querySelectorAll: () => [],
        querySelector: () => null,
        getElementById: () => null,
        addEventListener: (name, handler) => domEvents.set(name, handler),
    };

    const window = {
        matchMedia: () => ({ matches: true, addEventListener: () => {} }),
        requestAnimationFrame: (callback) => {
            rafQueue.push(callback);
            return rafQueue.length;
        },
        scrollY: 0,
        addEventListener: () => {},
    };

    const context = {
        document,
        window,
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
        console,
    };

    runInNewContext(sidebarBootstrap, context);
    assert.equal(root.classList.contains('app-shell-preload'), true);
    assert.match(appShellCss, /\.app-shell-preload\s+#app-sidebar\b/);

    document.body = body;
    runInNewContext(appShellJs, context);
    domEvents.get('DOMContentLoaded')();

    assert.equal(root.classList.contains('app-shell-preload'), true);
    assert.equal(rafQueue.length, 1);

    rafQueue.shift()();
    assert.equal(root.classList.contains('app-shell-preload'), true);
    assert.equal(rafQueue.length, 1);

    rafQueue.shift()();
    assert.equal(root.classList.contains('app-shell-preload'), false);
});

test('collapsed sidebar state applies from html.sidebar-collapsed without body:not(.sidebar-collapsed) specificity override', () => {
    const root = {
        dataset: {},
        classList: createClassList(),
    };
    const context = {
        document: {
            body: null,
            documentElement: root,
        },
        window: {
            matchMedia: () => ({ matches: true }),
        },
        localStorage: {
            getItem: (key) => (key === 'sidebar:collapsed' ? 'true' : null),
        },
        console,
    };

    runInNewContext(sidebarBootstrap, context);
    assert.equal(root.classList.contains('sidebar-collapsed'), true);

    assert.doesNotMatch(appShellCss, /body:not\(\.sidebar-collapsed\)/);
    assert.doesNotMatch(workspaceSidebarCss, /body:not\(\.sidebar-collapsed\)/);
    assert.match(appShellCss, /:root:not\(\.sidebar-collapsed\)/);
    assert.match(workspaceSidebarCss, /:root:not\(\.sidebar-collapsed\)/);
});

test('shared sidebar CSS suppresses avatar background flash and configures instant MPA view transitions', () => {
    assert.match(
        workspaceSidebarCss,
        /#app-sidebar\s+\.sidebar-user-avatar\[data-has-avatar="true"\][\s\S]*?background:\s*transparent;/
    );
    assert.match(
        workspaceSidebarCss,
        /#app-sidebar\s+\.sidebar-user-avatar:has\(>\s*img\)[\s\S]*?background:\s*transparent;/
    );
    assert.match(appShellCss, /@view-transition\s*\{[^}]*navigation:\s*auto;/);
    assert.equal((appShellCss.match(/@view-transition\b/g) ?? []).length, 1);
    assert.match(
        appShellCss,
        /::view-transition-group\(\*\)[\s\S]*?::view-transition-old\(\*\)[\s\S]*?::view-transition-new\(\*\)\s*\{[^}]*animation-duration:\s*0s;/
    );
});

test('workspace shell exposes persistent-sidebar soft-navigation markers and script lifecycle hooks', () => {
    const todolistView = readFileSync(new URL('../../resources/views/todolist/index.blade.php', import.meta.url), 'utf8');
    const jadwalView = readFileSync(new URL('../../resources/views/jadwal/index.blade.php', import.meta.url), 'utf8');
    const dashboardJs = readFileSync(new URL('../../resources/js/dashboard.js', import.meta.url), 'utf8');

    assert.match(layout, /<meta name="app-shell-styles-start">/);
    assert.match(layout, /<meta name="app-shell-styles-end">/);
    assert.match(layout, /data-app-shell-content/);
    assert.match(layout, /data-app-shell-page-scripts/);

    assert.match(appShellJs, /initSoftNavigation/);
    assert.match(appShellJs, /polylife:before-swap/);
    assert.match(appShellJs, /polylife:page-init/);
    assert.match(appShellJs, /data-app-shell-content/);

    assert.match(todolistView, /document\.readyState === 'loading'/);
    assert.match(jadwalView, /document\.readyState === 'loading'/);
    assert.match(jadwalView, /polylife:before-swap/);
    assert.match(dashboardJs, /polylife:before-swap/);
    assert.match(dashboardJs, /polylife:page-init/);
});

test('mobile sidebar nav scroll and padding rules exclude workspace-mode-switch', () => {
    const bareNavSelectors = appShellCss.match(/#app-sidebar\s+nav(?!:not\(\.workspace-mode-switch\))\b/g) ?? [];
    assert.deepEqual(bareNavSelectors, []);
    assert.equal((appShellCss.match(/#app-sidebar\s+nav:not\(\.workspace-mode-switch\)/g) ?? []).length, 2);
});

test('collapsed desktop sidebar handles shared footer controls, account block, and centered mode switch', () => {
    const workspaceModeSwitchCss = readFileSync(new URL('../../resources/css/workspace-mode-switch.css', import.meta.url), 'utf8');
    const aiResponsiveCss = readFileSync(new URL('../../resources/css/ai/responsive.css', import.meta.url), 'utf8');

    assert.match(
        appShellCss,
        /\.sidebar-collapsed\s+#app-sidebar\s+\.sidebar-footer\s*>\s*\.w-full\s*\{[^}]*display:\s*none;/
    );
    assert.match(
        appShellCss,
        /\.sidebar-collapsed\s+#app-sidebar\s+\.sidebar-footer-controls\s*\{[^}]*flex-direction:\s*column;[^}]*align-items:\s*center;/s
    );
    assert.doesNotMatch(
        appShellCss,
        /\.sidebar-collapsed\s+#app-sidebar\s+\.sidebar-footer-controls\s+button\b/
    );
    assert.match(
        appShellCss,
        /\.sidebar-collapsed\s+#app-sidebar\s+\.sidebar-footer-controls\s+:is\(a,\s*button\)/
    );
    assert.doesNotMatch(
        aiResponsiveCss,
        /\.sidebar-collapsed\s+#app-sidebar\s+\.sidebar-footer\s*>\s*\.w-full\b/
    );
    assert.doesNotMatch(
        aiResponsiveCss,
        /\.sidebar-collapsed\s+#app-sidebar\.sidebar-mode-ai\s+\.sidebar-footer-controls\s+button\b/
    );
    assert.match(
        workspaceModeSwitchCss,
        /\.sidebar-collapsed\s+\.workspace-mode-switch\s*\{[^}]*justify-content:\s*center;/s
    );
});

test('mobile sidebar backdrop stays aligned with the 1024px/1025px shell breakpoint', () => {
    assert.doesNotMatch(layout, /data-mobile-sidebar-backdrop[^>]*lg:hidden|lg:hidden[^>]*data-mobile-sidebar-backdrop/);
    assert.match(
        appShellCss,
        /@media\s*\(min-width:\s*1025px\)\s*\{[\s\S]*?\.sidebar-backdrop\s*\{[^}]*display:\s*none\s*!important;/
    );
});

test('responsive sidebars and overlays prevent clipping across mobile, short-height, and narrow desktop widths', () => {
    const aiResponsiveCss = readFileSync(new URL('../../resources/css/ai/responsive.css', import.meta.url), 'utf8');
    const aiConversationCss = readFileSync(new URL('../../resources/css/ai/conversation.css', import.meta.url), 'utf8');
    const adminSidebar = readFileSync(new URL('../../resources/views/layouts/components/admin-sidebar.blade.php', import.meta.url), 'utf8');
    const endminSidebar = readFileSync(new URL('../../resources/views/layouts/components/endmin-sidebar.blade.php', import.meta.url), 'utf8');
    const affiliationsView = readFileSync(new URL('../../resources/views/endmin/affiliations/index.blade.php', import.meta.url), 'utf8');

    assert.match(
        workspaceSidebarCss,
        /@media\s*\(max-width:\s*1024px\)\s*\{[\s\S]*?\.ai-mobile-sidebar-close\s*\{[^}]*env\(safe-area-inset-top\)/
    );
    assert.match(
        aiResponsiveCss,
        /@media\s*\(max-width:\s*1024px\)\s+and\s+\(max-height:\s*680px\)\s*\{[\s\S]*?#app-sidebar\.sidebar-mode-ai\s+\.sidebar-brand-wrapper\s*\{[^}]*margin-bottom:\s*\.?35rem/
    );
    assert.match(
        aiResponsiveCss,
        /@media\s*\(max-height:\s*650px\)\s*\{[\s\S]*?\.ai-token-popover:has\(\[data-ai-token-cost-latest\]\)/
    );
    assert.match(
        aiResponsiveCss,
        /@media\s*\(min-width:\s*1280px\)\s*\{[\s\S]*?\.ai-workspace\.has-code-preview\s*\{[^}]*padding-right:\s*min\(58vw,\s*62rem\)/
    );
    assert.match(
        aiConversationCss,
        /\.ai-message-edit-form\s*\{[^}]*max-width:\s*100%;/s
    );
    assert.match(
        affiliationsView,
        /@media\s*\(max-width:\s*1120px\)\s*\{\s*\.affiliation-review-actions\s*\{[^}]*grid-template-columns:\s*1fr;/s
    );
    for (const [name, source] of [['admin-sidebar', adminSidebar], ['endmin-sidebar', endminSidebar]]) {
        assert.match(source, /shrink-0[^>]*sidebar-brand-wrapper|sidebar-brand-wrapper[^>]*shrink-0/, `${name} brand wrapper needs shrink-0`);
        assert.match(source, /sidebar-footer[^>]*shrink-0/, `${name} footer needs shrink-0`);
        assert.match(source, /data-mobile-sidebar-close/, `${name} needs a mobile close button`);
    }
});

test('sticky rail grids use grid-cols-1 and min-w-0 aside so horizontal tab navs cannot blow out mobile layouts', () => {
    const profileView = readFileSync(new URL('../../resources/views/profile.blade.php', import.meta.url), 'utf8');
    const aiSubscriptionView = readFileSync(new URL('../../resources/views/ai-subscription/index.blade.php', import.meta.url), 'utf8');
    const endminAiSubscriptionsView = readFileSync(new URL('../../resources/views/endmin/ai-subscriptions/index.blade.php', import.meta.url), 'utf8');

    for (const [name, source] of [
        ['profile', profileView],
        ['ai-subscription', aiSubscriptionView],
        ['endmin/ai-subscriptions', endminAiSubscriptionsView],
    ]) {
        assert.match(source, /class="grid grid-cols-1 gap-6 lg:grid-cols-\[minmax\(0,1fr\)_\d+px\]/, `${name} rail grid needs grid-cols-1`);
        assert.match(source, /<aside class="min-w-0 lg:sticky lg:top-6 lg:order-2">/, `${name} aside rail needs min-w-0`);
    }
});
