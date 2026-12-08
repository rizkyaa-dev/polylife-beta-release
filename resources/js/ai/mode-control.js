import { animateEffortSlider } from './effort-slider.js';

const MODES = ['default', 'eco'];
const LABELS = { default: 'Default', eco: 'Eco' };
const INITIAL_MODE = 'default';

const normalizeMode = value => MODES.includes(value) ? value : INITIAL_MODE;

// Each submission captures this preference before retries can change the UI.
export function initModeControl(root, storage) {
    const toggle = root.querySelector('[data-ai-eco-toggle]');
    const slider = root.querySelector('[data-ai-mode-slider]');
    if (!slider) return;

    const allowedModes = (root.dataset.allowedModes || 'default,eco')
        .split(',')
        .map(m => m.trim())
        .filter(m => MODES.includes(m));
    const effectiveAllowed = allowedModes.length ? allowedModes : ['eco'];
    const defaultOnlyLocked = !effectiveAllowed.includes('default');
    const normalizeAllowed = value => effectiveAllowed.includes(value) ? value : effectiveAllowed[0];

    const label = root.querySelector('[data-ai-mode-label]');
    const control = root.querySelector('[data-ai-settings-mode]');
    const dialog = root.querySelector('[data-ai-settings]');
    const form = slider.closest('form');
    const scope = root.dataset.modePreferenceScope;
    const key = scope ? `polylife.ai.mode.${scope}` : null;
    let current = normalizeAllowed(root.dataset.aiResponseMode || INITIAL_MODE);
    let paintedIndex = null;

    try {
        storage ??= globalThis.localStorage;
        if (key) {
            const stored = storage?.getItem(key);
            if (stored) current = normalizeAllowed(stored);
        }
    } catch {
        // Restricted browser storage must never prevent chat from loading.
    }

    const preview = mode => {
        const safeMode = normalizeAllowed(mode);
        const index = MODES.indexOf(safeMode);
        slider.value = String(index);
        animateEffortSlider(slider, paintedIndex, index, MODES.length);
        paintedIndex = index;
        slider.setAttribute('aria-valuetext', LABELS[safeMode]);
        label.textContent = defaultOnlyLocked ? `${LABELS[safeMode]} (Terkunci)` : LABELS[safeMode];
        control.dataset.mode = safeMode;
    };

    const paint = () => {
        root.dataset.aiResponseMode = current;
        if (toggle) {
            toggle.setAttribute('aria-pressed', String(current === 'eco'));
            toggle.disabled = defaultOnlyLocked;
            toggle.title = defaultOnlyLocked
                ? 'Mode Default khusus paket Plus/Pro'
                : (current === 'eco' ? 'Mode Eco · Gunakan Default' : 'Mode Default · Aktifkan Eco');
        }
        slider.disabled = defaultOnlyLocked;
        preview(current);
    };

    const commit = mode => {
        current = normalizeAllowed(mode);
        try {
            if (key) storage?.setItem(key, current);
        } catch {
            // Keep the selection usable for this page when persistence is unavailable.
        }
        paint();
    };

    toggle?.addEventListener('click', () => {
        if (!defaultOnlyLocked) commit(current === 'eco' ? 'default' : 'eco');
    });
    slider.addEventListener('input', () => preview(normalizeAllowed(MODES[Number(slider.value)])));
    form.addEventListener('submit', () => commit(MODES[Number(slider.value)]));
    dialog.addEventListener('close', () => preview(current));
    paint();
}
