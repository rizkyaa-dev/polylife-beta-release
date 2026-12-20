import { PYODIDE_LIMITS, validatePyodideProgram, validatePyodideResult } from './contract.js';

export class PyodideRunner {
    constructor({ workerFactory = () => new Worker(new URL('./worker.js', import.meta.url), { type: 'module' }) } = {}) {
        this.workerFactory = workerFactory;
        this.active = null;
    }

    run(program, { signal } = {}) {
        validatePyodideProgram(program);
        if (this.active) {
            throw Object.assign(new Error('Pyodide runner is busy.'), { code: 'unavailable' });
        }

        const wallMs = Number.isInteger(program.timeout_ms)
            ? Math.max(1000, Math.min(60000, program.timeout_ms))
            : PYODIDE_LIMITS.wallMs;

        return new Promise((resolve, reject) => {
            if (signal?.aborted) {
                reject(Object.assign(new Error('Cancelled.'), { code: 'cancelled' }));
                return;
            }

            let worker;
            let settled = false;

            const finish = (failure, result) => {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                signal?.removeEventListener('abort', abort);
                worker?.terminate();
                if (worker) {
                    worker.onmessage = null;
                    worker.onerror = null;
                    worker.onmessageerror = null;
                }
                this.active = null;
                if (failure) {
                    reject(Object.assign(new Error('Pyodide execution stopped.'), { code: failure }));
                } else {
                    resolve(result);
                }
            };

            const abort = () => finish('cancelled');
            const timer = setTimeout(() => finish('timeout'), wallMs);
            this.active = { abort };
            signal?.addEventListener('abort', abort, { once: true });

            try {
                worker = this.workerFactory();
            } catch {
                finish('unavailable');
                return;
            }

            worker.onerror = () => finish('execution_failed');
            worker.onmessageerror = () => finish('invalid_input');
            worker.onmessage = ({ data }) => {
                if (settled) return;
                if (!data || typeof data !== 'object') {
                    finish('invalid_input');
                    return;
                }
                if (data.failure) {
                    finish(String(data.failure));
                    return;
                }
                try {
                    finish(null, validatePyodideResult(data.result, program.output_names));
                } catch {
                    finish('invalid_input');
                }
            };

            try {
                worker.postMessage({ program });
            } catch {
                finish('execution_failed');
            }
        });
    }

    dispose() {
        this.active?.abort();
    }
}
