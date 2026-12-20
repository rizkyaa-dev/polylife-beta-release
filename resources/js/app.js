import './theme-toggle';
import './app-shell';

let mathRendererModule;
let mathRendererLoaded;

window.polylifeRenderMath = async (container, options = {}) => {
    if (!container || !container.querySelector('[data-ai-math]:not([data-math-rendered])')) {
        return;
    }
    mathRendererModule ??= import('./ai/math-renderer.js')
        .then((mod) => {
            mathRendererLoaded = mod;
            return mod;
        })
        .catch((err) => {
            mathRendererModule = undefined;
            throw err;
        });
    const { renderMessageMath } = await mathRendererModule;
    await renderMessageMath(container, options);
};

window.polylifeCancelMath = (container) => {
    if (!container || !mathRendererLoaded?.cancelMessageMath) return;
    mathRendererLoaded.cancelMessageMath(container);
};
