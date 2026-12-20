import './theme-toggle';
import './app-shell';
import { createMathBridge } from './ai/math-bridge.js';

const mathBridge = createMathBridge();
window.polylifeRenderMath = mathBridge.render;
window.polylifeCancelMath = mathBridge.cancel;
