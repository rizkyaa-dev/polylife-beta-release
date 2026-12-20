import test from 'node:test';
import assert from 'node:assert/strict';
import {
    PREVIEW_CSP,
    PREVIEW_FONT_CDNS,
    PREVIEW_SCRIPT_CDNS,
    PREVIEW_STYLE_CDNS,
    previewFragmentHref,
} from '../../resources/js/ai/code-artifacts.js';

test('preview fragments never resolve against the application URL', () => {
    for (const fragment of ['#menu', '#kontak', '#', '#bagian%20dua', '#kopi-☕']) {
        assert.equal(previewFragmentHref(fragment), `about:srcdoc${fragment}`);
    }
    assert.equal(previewFragmentHref('  #menu  '), 'about:srcdoc#menu');
});

test('non-fragment URLs and already explicit preview links are not rewritten', () => {
    for (const href of ['about:srcdoc#menu', 'https://example.com/', 'mailto:hello@example.com', '/menu', '']) {
        assert.equal(previewFragmentHref(href), href);
    }
});

test('preview CSP allows curated static HTTPS CDNs while keeping network isolation intact', () => {
    const directives = Object.fromEntries(
        PREVIEW_CSP.split(';').map(part => {
            const [name, ...values] = part.trim().split(/\s+/);
            return [name, values];
        })
    );

    assert.deepEqual(directives['default-src'], ["'none'"]);
    assert.deepEqual(directives['connect-src'], ["'none'"]);
    assert.deepEqual(directives['img-src'], ['data:', 'blob:']);
    assert.deepEqual(directives['media-src'], ['data:', 'blob:']);
    assert.deepEqual(directives['frame-src'], ["'none'"]);
    assert.deepEqual(directives['object-src'], ["'none'"]);
    assert.deepEqual(directives['form-action'], ["'none'"]);
    assert.deepEqual(directives['base-uri'], ["'none'"]);

    assert.match(directives['script-src'].join(' '), /'unsafe-inline'/);
    assert.ok(!directives['script-src'].includes("'unsafe-eval'"));
    for (const expected of ['https://unpkg.com', 'https://cdn.jsdelivr.net', 'https://cdnjs.cloudflare.com', 'https://esm.sh']) {
        assert.ok(directives['script-src'].includes(expected), `missing ${expected}`);
    }

    const forbidden = ['polyfill.io', 'raw.githubusercontent.com', 'gist.githubusercontent.com'];
    for (const list of [PREVIEW_SCRIPT_CDNS, PREVIEW_STYLE_CDNS, PREVIEW_FONT_CDNS]) {
        assert.equal(new Set(list).size, list.length, 'duplicate CDN origin');
        for (const origin of list) {
            assert.match(origin, /^https:\/\/[a-z0-9.-]+$/);
            for (const bad of forbidden) {
                assert.ok(!origin.includes(bad), `forbidden origin ${origin}`);
            }
        }
    }
});

test('preview CDN allowlist stays aligned with config/security.php', async () => {
    const { readFile } = await import('node:fs/promises');
    const securityPhp = await readFile(new URL('../../config/security.php', import.meta.url), 'utf8');
    const extractList = key => {
        const match = securityPhp.match(new RegExp(`'${key}'\\s*=>\\s*\\[([\\s\\S]*?)\\]`));
        assert.ok(match, `missing ${key} in config/security.php`);
        return [...match[1].matchAll(/'(https:\/\/[^']+)'/g)].map(item => item[1]);
    };

    assert.deepEqual(extractList('script_cdns'), PREVIEW_SCRIPT_CDNS);
    assert.deepEqual(extractList('style_cdns'), PREVIEW_STYLE_CDNS);
    assert.deepEqual(extractList('font_cdns'), PREVIEW_FONT_CDNS);
});
