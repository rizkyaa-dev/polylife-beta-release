import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const layout = readFileSync(new URL('../../resources/views/layouts/app.blade.php', import.meta.url), 'utf8');
const themeModule = readFileSync(new URL('../../resources/js/theme-toggle.js', import.meta.url), 'utf8');
const bootstrap = layout.match(/<script>\s*([\s\S]*?)<\/script>/)[1];
const bodyThemeKey = layout.match(/data-theme-storage-key="([^"]*)"/)?.[1];
const scopedKey = 'theme:user:fixture';

function loadTheme({ key = scopedKey, preference = null, stored = {}, systemDark = false } = {}) {
    const classes = new Set();
    const root = {
        dataset: {},
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            toggle: (name, enabled) => enabled ? classes.add(name) : classes.delete(name),
        },
    };
    const events = new Map();
    const localStorage = { getItem: (name) => stored[name] ?? null };
    const mediaQuery = { matches: systemDark, addEventListener: (_, handler) => events.set('system', handler) };
    const document = {
        body: { dataset: { themeStorageKey: bodyThemeKey?.replace('{{ $themeStorageKey }}', key) } },
        documentElement: root,
        readyState: 'loading',
        getElementById: () => null,
        addEventListener: (name, handler) => events.set(name, handler),
    };
    const context = { document, localStorage, window: { localStorage, matchMedia: () => mediaQuery } };
    runInNewContext(bootstrap
        .replace('@json($themeStorageKey)', JSON.stringify(key))
        .replace('@json($profileThemePreference)', JSON.stringify(preference)), context);
    const initial = root.dataset.theme;
    runInNewContext(themeModule, context);
    events.get('DOMContentLoaded')();

    return {
        initial,
        theme: () => root.dataset.theme,
        isDark: () => classes.has('dark'),
        navigate: () => events.get('livewire:navigated')(),
        changeSystem: (matches) => events.get('system')({ matches }),
    };
}

test('account dark theme survives initialization and navigation with a light guest preference', () => {
    const browser = loadTheme({ stored: { [scopedKey]: 'dark', theme: 'light' } });
    assert.equal(browser.initial, 'dark');
    assert.equal(browser.theme(), 'dark');
    browser.navigate();
    assert.equal(browser.isDark(), true);
});

test('account without a saved preference follows the system instead of the guest preference', () => {
    const browser = loadTheme({ stored: { theme: 'dark' } });
    assert.equal(browser.initial, 'light');
    assert.equal(browser.theme(), 'light');
    browser.changeSystem(true);
    assert.equal(browser.isDark(), true);
});

test('an account with a local selection keeps it when the system theme changes', () => {
    const browser = loadTheme({ stored: { [scopedKey]: 'dark' } });
    browser.changeSystem(false);
    assert.equal(browser.isDark(), true);
});

test('guest preferences and explicit profile preferences still take effect', () => {
    assert.equal(loadTheme({ key: 'theme', stored: { theme: 'dark' } }).theme(), 'dark');
    assert.equal(loadTheme({ preference: 'light', stored: { [scopedKey]: 'dark' } }).theme(), 'light');
    const browser = loadTheme({ preference: 'system', stored: { [scopedKey]: 'dark' } });
    assert.equal(browser.theme(), 'light');
    browser.changeSystem(true);
    assert.equal(browser.isDark(), true);
});
