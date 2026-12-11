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
