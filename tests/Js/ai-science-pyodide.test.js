import assert from 'node:assert/strict';
import test from 'node:test';
import { PYODIDE_CONTRACT_VERSION, validatePyodideProgram, validatePyodideResult } from '../../resources/js/ai/science/pyodide/contract.js';
import { PyodideRunner } from '../../resources/js/ai/science/pyodide/runner.js';

const validProgram = {
    version: PYODIDE_CONTRACT_VERSION,
    source: 'def compute(inputs): return {"values": {"y": 10}, "checks": [{"name": "ok", "passed": True}]}',
    inputs: { x: 5 },
    packages: ['numpy', 'sympy'],
    index_url: '/vendor/pyodide/',
    timeout_ms: 5000,
    output_names: ['y'],
};

test('validates Pyodide program contract and rejects disallowed packages', () => {
    assert.equal(validatePyodideProgram(validProgram), validProgram);
    assert.throws(() => validatePyodideProgram({ ...validProgram, packages: ['os'] }), /Disallowed/);
    assert.throws(() => validatePyodideProgram({ ...validProgram, version: 'wrong' }), /version/);
});

test('validates Pyodide result contract against expected output names', () => {
    const ok = { values: { y: 10 }, checks: [{ name: 'ok', passed: true }] };
    assert.equal(validatePyodideResult(ok, ['y']), ok);
    assert.throws(() => validatePyodideResult(ok, ['z']), /output names/);
});

test('PyodideRunner executes via worker factory and returns validated result', async () => {
    class FakeWorker {
        postMessage({ program }) {
            assert.equal(program.version, PYODIDE_CONTRACT_VERSION);
            queueMicrotask(() => {
                this.onmessage?.({
                    data: { result: { values: { y: 10 }, checks: [{ name: 'ok', passed: true }] } },
                });
            });
        }
        terminate() {
            this.terminated = true;
        }
    }

    const runner = new PyodideRunner({ workerFactory: () => new FakeWorker() });
    const result = await runner.run(validProgram);
    assert.deepEqual(result, { values: { y: 10 }, checks: [{ name: 'ok', passed: true }] });
});
