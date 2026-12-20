import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildTurnRailModel,
    nextVisibleCount,
    formatTurnTime,
    extractMessagePreview,
    createTurnNavigator,
} from '../../resources/js/ai/turn-navigator.js';

test('buildTurnRailModel hides no pills when turns fit within visible count', () => {
    const model = buildTurnRailModel(10, 14);
    assert.deepEqual(model.pills, []);
    assert.equal(model.dots.length, 10);
    assert.equal(model.dots[0], 0);
    assert.equal(model.dots[9], 9);
    assert.equal(model.hiddenCount, 0);
});

test('buildTurnRailModel groups older turns into capped pills above newest dots', () => {
    const model30 = buildTurnRailModel(30, 14, { pillBatch: 8, maxPills: 3 });
    assert.equal(model30.pills.length, 2);
    assert.deepEqual(model30.pills, [
        { index: 0, start: 0, end: 7, count: 8 },
        { index: 1, start: 8, end: 15, count: 8 },
    ]);
    assert.equal(model30.dots.length, 14);
    assert.equal(model30.dots[0], 16);
    assert.equal(model30.dots[13], 29);

    const model53 = buildTurnRailModel(53, 14, { pillBatch: 8, maxPills: 3 });
    assert.equal(model53.pills.length, 3);
    assert.equal(model53.pills[0].start, 0);
    assert.equal(model53.pills[2].end, 38);
    assert.equal(model53.pills.reduce((sum, pill) => sum + pill.count, 0), 39);
    assert.equal(model53.dots[0], 39);
    assert.equal(model53.dots[13], 52);
});

test('nextVisibleCount opens one batch and absorbs 1-2 leftover turns', () => {
    assert.equal(nextVisibleCount(30, 14, 8), 22);
    assert.equal(nextVisibleCount(24, 14, 8), 24);
    assert.equal(nextVisibleCount(23, 14, 8), 23);
    assert.equal(nextVisibleCount(22, 14, 8), 22);
    assert.equal(nextVisibleCount(25, 14, 8), 22);
});

test('formatTurnTime formats today as HH:mm and older days with short date', () => {
    const now = new Date('2026-12-20T15:30:00');
    const sameDay = formatTurnTime('2026-12-20T14:26:00', now);
    assert.equal(sameDay, '14:26');

    const older = formatTurnTime('2026-12-18T09:05:00', now);
    assert.match(older, /18/);
    assert.match(older, /09:05/);

    assert.equal(formatTurnTime(''), '');
    assert.equal(formatTurnTime('not-a-date'), '');
});

test('extractMessagePreview strips katex-mathml and code toolbars and truncates cleanly', () => {
    const removed = [];
    const el = {
        textContent: 'ignored',
        querySelectorAll: () => [],
        cloneNode() {
            return {
                textContent: 'Hasil   integral   22 dengan rumus',
                querySelectorAll(selector) {
                    assert.match(selector, /\.katex-mathml/);
                    assert.match(selector, /\.ai-code-toolbar/);
                    return [{ remove: () => removed.push(true) }];
                },
            };
        },
    };
    assert.equal(extractMessagePreview(el, 20), 'Hasil integral 22 d…');
    assert.equal(removed.length, 1);
});

function createFakeNode(tag = 'div') {
    const attrs = new Map();
    const classes = new Set();
    const listeners = new Map();
    const children = [];
    const dataset = {};
    const style = {};

    const node = {
        tagName: tag.toUpperCase(),
        children,
        dataset,
        style,
        hidden: false,
        textContent: '',
        offsetHeight: 90,
        offsetWidth: 100,
        scrollTop: 0,
        scrollHeight: 1200,
        clientHeight: 400,
        parentElement: null,
        classList: {
            add: (...names) => names.forEach(n => classes.add(n)),
            remove: (...names) => names.forEach(n => classes.delete(n)),
            contains: name => classes.has(name),
            toggle: (name, force) => {
                const next = force === undefined ? !classes.has(name) : Boolean(force);
                if (next) classes.add(name);
                else classes.delete(name);
                return next;
            },
        },
        set className(value) {
            classes.clear();
            value.split(/\s+/).filter(Boolean).forEach(n => classes.add(n));
        },
        get className() {
            return [...classes].join(' ');
        },
        setAttribute: (name, value) => attrs.set(name, String(value)),
        getAttribute: name => attrs.get(name) ?? null,
        removeAttribute: name => attrs.delete(name),
        append: (...items) => {
            for (const item of items) {
                if (item?.isFragment) {
                    for (const child of item.children) {
                        child.parentElement = node;
                        children.push(child);
                    }
                } else if (item) {
                    item.parentElement = node;
                    children.push(item);
                }
            }
        },
        replaceChildren: (...items) => {
            children.length = 0;
            node.append(...items);
        },
        contains: target => target === node || children.some(c => c.contains?.(target)),
        closest: selector => {
            const match = sel => {
                if (sel.startsWith('.')) return classes.has(sel.slice(1));
                if (sel.startsWith('[data-')) {
                    const key = sel.slice(6, -1).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    return key in dataset;
                }
                return false;
            };
            let current = node;
            while (current) {
                if (match(selector)) return current;
                current = current.parentElement;
            }
            return null;
        },
        querySelector: selector => node.querySelectorAll(selector)[0] ?? null,
        querySelectorAll: selector => {
            const cleaned = selector.replace(/^:scope\s*>\s*/, '');
            const isDirect = selector.startsWith(':scope >');
            const matches = candidate => {
                if (cleaned.startsWith('.ai-turn-dot[data-turn-index="')) {
                    const wanted = cleaned.match(/"(\d+)"/)?.[1];
                    return candidate.classList.contains('ai-turn-dot') && candidate.dataset.turnIndex === wanted;
                }
                if (cleaned.startsWith('.')) return candidate.classList.contains(cleaned.slice(1));
                if (cleaned.startsWith('[data-')) {
                    const attr = cleaned.slice(1, -1);
                    const key = attr.replace(/^data-/, '').replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    return key in candidate.dataset || candidate.getAttribute(attr) !== null;
                }
                return false;
            };
            const pool = isDirect ? children : [];
            if (!isDirect) {
                const walk = current => {
                    for (const child of current.children) {
                        pool.push(child);
                        walk(child);
                    }
                };
                walk(node);
            }
            return pool.filter(matches);
        },
        addEventListener: (name, handler) => {
            const list = listeners.get(name) ?? [];
            list.push(handler);
            listeners.set(name, list);
        },
        removeEventListener: (name, handler) => {
            const list = listeners.get(name) ?? [];
            listeners.set(name, list.filter(fn => fn !== handler));
        },
        dispatch: (name, event = {}) => {
            const payload = { target: node, ...event };
            for (const handler of listeners.get(name) ?? []) handler(payload);
        },
        focus() {},
        getBoundingClientRect: () => ({
            top: Number(dataset.rectTop ?? 0),
            bottom: Number(dataset.rectTop ?? 0) + 120,
            left: 0,
            right: 22,
            height: 22,
            width: 22,
        }),
    };
    return node;
}

test('createTurnNavigator expands pills upward, populates hover tooltip, and fast-scrolls on dot click', t => {
    const savedDoc = globalThis.document;
    const savedMatchMedia = globalThis.matchMedia;
    const savedRaf = globalThis.requestAnimationFrame;
    const savedPerf = globalThis.performance;

    globalThis.document = {
        createElement: tag => createFakeNode(tag),
        createDocumentFragment: () => {
            const children = [];
            return { isFragment: true, children, append: item => children.push(item) };
        },
    };
    globalThis.matchMedia = () => ({ matches: true });
    globalThis.requestAnimationFrame = undefined;
    globalThis.performance = { now: () => 0 };

    t.after(() => {
        globalThis.document = savedDoc;
        globalThis.matchMedia = savedMatchMedia;
        globalThis.requestAnimationFrame = savedRaf;
        globalThis.performance = savedPerf;
    });

    const stage = createFakeNode('div');
    stage.dataset.rectTop = '0';
    stage.getBoundingClientRect = () => ({ top: 0, bottom: 600, left: 0, right: 1000, height: 600, width: 1000 });

    const nav = createFakeNode('nav');
    const track = createFakeNode('div');
    track.setAttribute('data-ai-turn-track', '');
    const tooltip = createFakeNode('div');
    tooltip.setAttribute('data-ai-turn-tooltip', '');
    tooltip.hidden = true;
    const tooltipTitle = createFakeNode('p');
    tooltipTitle.setAttribute('data-ai-turn-tooltip-title', '');
    const tooltipExcerpt = createFakeNode('p');
    tooltipExcerpt.setAttribute('data-ai-turn-tooltip-excerpt', '');
    const tooltipIndex = createFakeNode('span');
    tooltipIndex.setAttribute('data-ai-turn-tooltip-index', '');
    const tooltipTime = createFakeNode('span');
    tooltipTime.setAttribute('data-ai-turn-tooltip-time', '');

    tooltip.append(tooltipTitle, tooltipExcerpt, tooltipIndex, tooltipTime);
    nav.append(track, tooltip);
    stage.append(nav);

    const viewport = createFakeNode('section');
    viewport.scrollHeight = 4000;
    viewport.clientHeight = 400;
    viewport.scrollTop = 3600;
    const list = createFakeNode('div');

    for (let i = 0; i < 30; i++) {
        const user = createFakeNode('article');
        user.className = 'ai-message ai-message-user';
        user.dataset.messageTime = '2026-12-20T14:26:00';
        user.dataset.rectTop = String(i * 120);
        const userText = createFakeNode('div');
        userText.setAttribute('data-message-text', '');
        userText.textContent = `Pertanyaan nomor ${i + 1}`;
        user.append(userText);

        const assistant = createFakeNode('article');
        assistant.className = 'ai-message ai-message-assistant';
        const replyText = createFakeNode('div');
        replyText.setAttribute('data-message-text', '');
        replyText.textContent = `Jawaban ringkas untuk pesan ${i + 1}`;
        assistant.append(replyText);

        list.append(user, assistant);
    }

    const controller = createTurnNavigator({ nav, viewport, list, initialVisible: 14, pillBatch: 8, maxPills: 3 });

    // Initial state: 2 pills at top + 14 dots (indices 16..29).
    const initialPills = track.querySelectorAll('.ai-turn-pill');
    const initialDots = track.querySelectorAll('.ai-turn-dot');
    assert.equal(nav.hidden, false);
    assert.equal(initialPills.length, 2);
    assert.equal(initialDots.length, 14);
    assert.equal(initialDots[0].dataset.turnIndex, '16');
    assert.equal(initialDots[13].dataset.turnIndex, '29');

    // Hovering a dot shows title, reply excerpt, index, and time.
    track.dispatch('pointerover', { target: initialDots[2] });
    assert.equal(tooltip.hidden, false);
    assert.equal(tooltipTitle.textContent, 'Pertanyaan nomor 19');
    assert.equal(tooltipExcerpt.textContent, 'Jawaban ringkas untuk pesan 19');
    assert.equal(tooltipIndex.textContent, '19 dari 30');
    assert.match(tooltipTime.textContent, /\d{2}:\d{2}/);

    // Clicking a dot jumps scrollTop to that turn message.
    track.dispatch('click', { target: initialDots[0] });
    assert.equal(viewport.scrollTop, Math.min(3600, Math.max(0, 3600 + 16 * 120 - 16)));
    assert.equal(initialDots[0].classList.contains('is-active'), true);

    // Clicking a pill opens 8 dots right at the top of the dots list (8..15 above 16..29).
    track.dispatch('click', { target: initialPills[0] });
    const afterPills = track.querySelectorAll('.ai-turn-pill');
    const afterDots = track.querySelectorAll('.ai-turn-dot');
    assert.equal(afterPills.length, 1);
    assert.equal(afterDots.length, 22);
    assert.equal(afterDots[0].dataset.turnIndex, '8');
    assert.equal(afterDots[7].dataset.turnIndex, '15');
    assert.equal(afterDots[8].dataset.turnIndex, '16');
    assert.equal(afterDots[0].dataset.turnDotNew, '');
    assert.equal(afterDots[8].dataset.turnDotNew, undefined);

    // Clicking the last pill opens the remaining 8 dots (0..7) at the very top.
    track.dispatch('click', { target: afterPills[0] });
    assert.equal(track.querySelectorAll('.ai-turn-pill').length, 0);
    assert.equal(track.querySelectorAll('.ai-turn-dot').length, 30);
    assert.equal(track.querySelectorAll('.ai-turn-dot')[0].dataset.turnIndex, '0');

    controller.dispose();
});

test('createTurnNavigator stays hidden until at least 3 turns exist', t => {
    const savedDoc = globalThis.document;
    const savedMatchMedia = globalThis.matchMedia;
    globalThis.document = {
        createElement: tag => createFakeNode(tag),
        createDocumentFragment: () => {
            const children = [];
            return { isFragment: true, children, append: item => children.push(item) };
        },
    };
    globalThis.matchMedia = () => ({ matches: true });
    t.after(() => {
        globalThis.document = savedDoc;
        globalThis.matchMedia = savedMatchMedia;
    });

    const nav = createFakeNode('nav');
    const track = createFakeNode('div');
    track.setAttribute('data-ai-turn-track', '');
    const tooltip = createFakeNode('div');
    tooltip.setAttribute('data-ai-turn-tooltip', '');
    tooltip.hidden = true;
    const title = createFakeNode('p');
    title.setAttribute('data-ai-turn-tooltip-title', '');
    const excerpt = createFakeNode('p');
    excerpt.setAttribute('data-ai-turn-tooltip-excerpt', '');
    const indexEl = createFakeNode('span');
    indexEl.setAttribute('data-ai-turn-tooltip-index', '');
    const timeEl = createFakeNode('span');
    timeEl.setAttribute('data-ai-turn-tooltip-time', '');
    tooltip.append(title, excerpt, indexEl, timeEl);
    nav.append(track, tooltip);

    const viewport = createFakeNode('section');
    const list = createFakeNode('div');
    const addTurn = n => {
        const user = createFakeNode('article');
        user.className = 'ai-message ai-message-user';
        const txt = createFakeNode('div');
        txt.setAttribute('data-message-text', '');
        txt.textContent = `Pesan ${n}`;
        user.append(txt);
        list.append(user);
    };

    addTurn(1);
    const controller = createTurnNavigator({ nav, viewport, list });
    assert.equal(nav.hidden, true);
    assert.equal(track.querySelectorAll('.ai-turn-dot').length, 0);

    addTurn(2);
    controller.refresh();
    assert.equal(nav.hidden, true);
    assert.equal(track.querySelectorAll('.ai-turn-dot').length, 0);

    addTurn(3);
    controller.refresh();
    assert.equal(nav.hidden, false);
    assert.equal(track.querySelectorAll('.ai-turn-dot').length, 3);

    controller.dispose();
});
