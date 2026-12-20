export function createMathBridge(loadRenderer = () => import('./math-renderer.js')) {
    let modulePromise;
    let moduleLoaded;
    const generations = new WeakMap();

    const bump = (container) => {
        if (!container || typeof container !== 'object') return 0;
        const next = (generations.get(container) ?? 0) + 1;
        generations.set(container, next);
        return next;
    };

    const render = async (container, options = {}) => {
        if (!container || !container.querySelector('[data-ai-math]:not([data-math-rendered])')) {
            return;
        }
        const gen = bump(container);
        modulePromise ??= loadRenderer()
            .then((mod) => {
                moduleLoaded = mod;
                return mod;
            })
            .catch((err) => {
                modulePromise = undefined;
                throw err;
            });
        const { renderMessageMath } = await modulePromise;
        if (generations.get(container) !== gen || options.signal?.aborted || container.isConnected === false) {
            return;
        }
        await renderMessageMath(container, options);
    };

    const cancel = (container) => {
        if (!container || typeof container !== 'object') return;
        bump(container);
        moduleLoaded?.cancelMessageMath?.(container);
    };

    return { render, cancel };
}
