let renderer;
const containerGenerations = new WeakMap();

const SYNC_PRIORITY_THRESHOLD = 16;
const FRAME_BUDGET_MS = 8;
const VIEWPORT_MARGIN_PX = 240;

const isObjectTarget = (container) => container !== null && typeof container === 'object';

const nextGeneration = (container) => {
    if (!isObjectTarget(container)) return 0;
    const gen = (containerGenerations.get(container) ?? 0) + 1;
    containerGenerations.set(container, gen);
    return gen;
};

const isStale = (container, generation, signal) => {
    if (signal?.aborted) return true;
    if (isObjectTarget(container) && containerGenerations.get(container) !== generation) return true;
    if (container && container.isConnected === false) return true;
    return false;
};

const nowMs = () => (typeof performance !== 'undefined' && typeof performance.now === 'function'
    ? performance.now()
    : Date.now());

const yieldToMain = () => {
    if (typeof globalThis.scheduler?.yield === 'function') {
        return globalThis.scheduler.yield();
    }
    const isHidden = typeof document !== 'undefined' && document.visibilityState === 'hidden';
    if (!isHidden && typeof globalThis.requestAnimationFrame === 'function') {
        return new Promise((resolve) => globalThis.requestAnimationFrame(() => resolve()));
    }
    return new Promise((resolve) => setTimeout(resolve, 0));
};

const prioritizeViewport = (expressions) => {
    if (
        expressions.length <= SYNC_PRIORITY_THRESHOLD
        || typeof globalThis.window === 'undefined'
        || typeof globalThis.window.innerHeight !== 'number'
    ) {
        return expressions;
    }

    const viewportHeight = globalThis.window.innerHeight;
    const minTop = -VIEWPORT_MARGIN_PX;
    const maxTop = viewportHeight + VIEWPORT_MARGIN_PX;
    const visible = [];
    const deferred = [];

    for (const element of expressions) {
        if (typeof element?.getBoundingClientRect !== 'function') {
            deferred.push(element);
            continue;
        }
        const rect = element.getBoundingClientRect();
        if (rect.top <= maxTop && rect.bottom >= minTop) {
            visible.push(element);
        } else {
            deferred.push(element);
        }
    }

    return visible.length > 0 && deferred.length > 0 ? visible.concat(deferred) : expressions;
};

export function cancelMessageMath(container) {
    if (!isObjectTarget(container)) return;
    nextGeneration(container);
}

export async function renderMessageMath(container, options = {}) {
    if (!container || typeof container.querySelectorAll !== 'function') return;
    const expressions = [...container.querySelectorAll('[data-ai-math]:not([data-math-rendered])')];
    if (!expressions.length) return;

    const { signal, budgetMs = FRAME_BUDGET_MS } = options;
    const generation = nextGeneration(container);
    if (isStale(container, generation, signal)) return;

    try {
        // Load local code and fonts only for messages containing mathematics.
        renderer ??= import('./math-engine.js');
        const { renderExpression } = await renderer;
        if (isStale(container, generation, signal)) return;

        const queue = prioritizeViewport(expressions);
        let chunkStart = nowMs();

        for (let i = 0; i < queue.length; i += 1) {
            if (isStale(container, generation, signal)) return;

            const element = queue[i];
            if (!element || element.isConnected === false || element.dataset?.mathRendered) continue;
            renderExpression(element);

            if (i + 1 < queue.length && nowMs() - chunkStart >= budgetMs) {
                await yieldToMain();
                chunkStart = nowMs();
            }
        }
    } catch {
        renderer = undefined; // Allow a later message to retry a failed asset load.
        // Escaped source remains readable; optional rendering must not break chat.
    }
}
