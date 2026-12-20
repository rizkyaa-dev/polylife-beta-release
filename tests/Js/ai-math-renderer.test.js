import test from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { renderExpression } from '../../resources/js/ai/math-expression.js';
import { cancelMessageMath, renderMessageMath } from '../../resources/js/ai/math-renderer.js';
import { createMathBridge } from '../../resources/js/ai/math-bridge.js';

registerHooks({
    load(url, context, nextLoad) {
        if (url.endsWith('.css')) {
            return { format: 'module', shortCircuit: true, source: '' };
        }
        return nextLoad(url, context);
    },
});

function expression(source, mode = 'inline') {
    return { textContent: source, innerHTML: '', dataset: { aiMath: mode }, classList: { add() {} } };
}

test('reactor equations render fractions, indices and accessible MathML', () => {
    const element = expression(String.raw`\varepsilon_p\frac{\partial C_{i,p}}{\partial t}=\frac{1}{r^2}\frac{\partial}{\partial r}\left(r^2D_{i,\mathrm{eff}}\frac{\partial C_{i,p}}{\partial r}\right)`, 'display');
    renderExpression(element);
    assert.equal(element.dataset.mathRendered, 'true');
    assert.match(element.innerHTML, /katex-display/);
    assert.match(element.innerHTML, /<math/);
    assert.match(element.innerHTML, /mfrac/);
});

test('invalid syntax falls back to original text without breaking the message', () => {
    const source = String.raw`\frac{broken`;
    const element = expression(source);
    renderExpression(element);
    assert.equal(element.dataset.mathRendered, 'error');
    assert.equal(element.textContent, source);
    assert.equal(element.innerHTML, '');
});

test('untrusted math cannot create links, images or HTML event handlers', () => {
    for (const source of [String.raw`\href{javascript:alert(1)}{click}`, String.raw`\includegraphics{https://example.com/pixel}`, String.raw`\htmlData{onclick=alert(1)}{x}`, String.raw`\text{<img src=x onerror=alert(1)>}`]) {
        const element = expression(source);
        renderExpression(element);
        assert.doesNotMatch(element.innerHTML, /<a\b|<img\b|\sonclick=/);
    }
});

test('recursive macros are bounded and definitions cannot leak to another formula', () => {
    const loop = expression(String.raw`\def\a{\a}\a`);
    renderExpression(loop);
    assert.equal(loop.dataset.mathRendered, 'error');
    const first = expression(String.raw`\gdef\custom{1}\custom`);
    renderExpression(first);
    const second = expression(String.raw`\custom`);
    renderExpression(second);
    assert.equal(second.dataset.mathRendered, 'error');
});

test('plain messages do not load the optional math engine', async () => {
    await renderMessageMath({ querySelectorAll: () => [] });
});

test('time-slicing yields between chunks and prioritizes viewport formulas', async () => {
    const order = [];
    const elements = Array.from({ length: 24 }, (_, idx) => {
        const isVisible = idx >= 18;
        const el = {
            textContent: `x_${idx}`,
            innerHTML: '',
            dataset: { aiMath: 'inline' },
            classList: { add() {} },
            getBoundingClientRect: () => ({
                top: isVisible ? 120 : 2400,
                bottom: isVisible ? 140 : 2420,
            }),
        };
        Object.defineProperty(el.dataset, 'mathRendered', {
            get() { return this._rendered; },
            set(value) {
                this._rendered = value;
                order.push(idx);
            },
            enumerable: true,
        });
        return el;
    });

    const prevWindow = globalThis.window;
    const prevRaf = globalThis.requestAnimationFrame;
    const prevScheduler = globalThis.scheduler;
    let yields = 0;

    globalThis.window = { innerHeight: 800 };
    globalThis.scheduler = undefined;
    globalThis.requestAnimationFrame = (cb) => {
        yields += 1;
        return setTimeout(cb, 0);
    };

    try {
        await renderMessageMath({ isConnected: true, querySelectorAll: () => elements }, { budgetMs: 0 });
    } finally {
        globalThis.window = prevWindow;
        globalThis.requestAnimationFrame = prevRaf;
        globalThis.scheduler = prevScheduler;
    }

    assert.equal(order.length, 24);
    assert.deepEqual(order.slice(0, 6), [18, 19, 20, 21, 22, 23]);
    assert.ok(yields > 0, `expected at least one frame yield, got ${yields}`);
});

test('cancelMessageMath and AbortSignal stop remaining queued expressions', async () => {
    const makeElements = () => Array.from({ length: 12 }, (_, idx) => ({
        textContent: `y_${idx}`,
        innerHTML: '',
        dataset: { aiMath: 'inline' },
        classList: { add() {} },
    }));

    const prevRaf = globalThis.requestAnimationFrame;
    const prevScheduler = globalThis.scheduler;
    globalThis.scheduler = undefined;

    try {
        // Test cancelMessageMath during yield
        const firstEls = makeElements();
        const firstContainer = { isConnected: true, querySelectorAll: () => firstEls };
        globalThis.requestAnimationFrame = (cb) => {
            cancelMessageMath(firstContainer);
            return setTimeout(cb, 0);
        };
        await renderMessageMath(firstContainer, { budgetMs: 0 });
        const renderedFirst = firstEls.filter((el) => el.dataset.mathRendered === 'true').length;
        assert.equal(renderedFirst, 1);

        // Test AbortSignal during yield
        const secondEls = makeElements();
        const ac = new AbortController();
        const secondContainer = { isConnected: true, querySelectorAll: () => secondEls };
        globalThis.requestAnimationFrame = (cb) => {
            ac.abort();
            return setTimeout(cb, 0);
        };
        await renderMessageMath(secondContainer, { budgetMs: 0, signal: ac.signal });
        const renderedSecond = secondEls.filter((el) => el.dataset.mathRendered === 'true').length;
        assert.equal(renderedSecond, 1);
    } finally {
        globalThis.requestAnimationFrame = prevRaf;
        globalThis.scheduler = prevScheduler;
    }
});

test('renderMessageMath skips detached elements even while container stays connected', async () => {
    const elements = Array.from({ length: 8 }, (_, idx) => ({
        textContent: `z_${idx}`,
        innerHTML: '',
        isConnected: true,
        dataset: { aiMath: 'inline' },
        classList: { add() {} },
    }));
    const container = { isConnected: true, querySelectorAll: () => elements };

    const prevRaf = globalThis.requestAnimationFrame;
    const prevScheduler = globalThis.scheduler;
    globalThis.scheduler = undefined;
    let yields = 0;
    globalThis.requestAnimationFrame = (cb) => {
        yields += 1;
        if (yields === 1) {
            for (const el of elements) el.isConnected = false;
        }
        return setTimeout(cb, 0);
    };

    try {
        await renderMessageMath(container, { budgetMs: 0 });
    } finally {
        globalThis.requestAnimationFrame = prevRaf;
        globalThis.scheduler = prevScheduler;
    }

    const rendered = elements.filter((el) => el.dataset.mathRendered === 'true').length;
    assert.equal(rendered, 1);
});

test('createMathBridge honors cancel called before lazy module resolves', async () => {
    let resolveLoad;
    let called = false;
    const bridge = createMathBridge(() => new Promise((resolve) => {
        resolveLoad = () => resolve({
            renderMessageMath: async () => { called = true; },
            cancelMessageMath: () => {},
        });
    }));

    const container = {
        isConnected: true,
        querySelector: () => ({ dataset: { aiMath: 'inline' } }),
    };

    const pending = bridge.render(container);
    bridge.cancel(container);
    resolveLoad();
    await pending;

    assert.equal(called, false);
});
