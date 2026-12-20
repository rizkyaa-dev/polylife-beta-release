import assert from 'node:assert/strict';
import test from 'node:test';
import { ScienceCoordinator } from '../../resources/js/ai/science/coordinator.js';

const origin = 'https://polylife.test';
const offer = { id: 7, claim_url: `${origin}/science/7/claim` };
const clientClaim = {
    id: 7,
    attempt: 1,
    token: 't'.repeat(48),
    execution_mode: 'client_script',
    auto_execute: true,
    program: {
        version: 'client-js-1',
        source: 'function compute(inputs) { return { values: { answer: 4 }, checks: [{ name: "ok", passed: true }] }; }',
        inputs: {},
        checks: ['ok'],
        hash: 'a'.repeat(64),
    },
    submit_url: `${origin}/science/7/submit`,
};
const clientResult = { values: { answer: 4 }, checks: [{ name: 'ok', passed: true }] };
const flush = () => new Promise(resolve => setImmediate(resolve));

test('refuses unknown legacy registered execution modes without starting a runner', async () => {
    const submissions = [];
    const legacyClaim = { id: 7, attempt: 1, token: 't'.repeat(48), solver: 'linear_system', submit_url: `${origin}/science/7/submit` };
    const coordinator = new ScienceCoordinator({
        origin,
        clientId: 'client-one',
        post: async (url, body) => {
            if (url.endsWith('/claim')) return legacyClaim;
            submissions.push(body);
            return { status: 'accepted' };
        },
        clientRunnerFactory: () => { throw new Error('Must not run.'); },
    });
    await coordinator.process(offer, new AbortController().signal);
    assert.deepEqual(submissions, [{ attempt: 1, token: legacyClaim.token, failure: 'unavailable' }]);
});

test('refuses pyodide_script when tier1Enabled is false', async () => {
    const submissions = [];
    const pyClaim = {
        id: 7,
        attempt: 1,
        token: 't'.repeat(48),
        execution_mode: 'pyodide_script',
        auto_execute: true,
        program: {
            version: 'pyodide-1',
            source: 'def compute(inputs): return {"values": {"x": 1}, "checks": [{"name": "ok", "passed": True}]}',
            inputs: {},
            index_url: '/vendor/pyodide/',
        },
        submit_url: `${origin}/science/7/submit`,
    };
    const coordinator = new ScienceCoordinator({
        origin,
        clientId: 'client-one',
        tier1Enabled: false,
        post: async (url, body) => {
            if (url.endsWith('/claim')) return pyClaim;
            submissions.push(body);
            return { status: 'accepted' };
        },
        pyodideRunnerFactory: () => { throw new Error('Pyodide must not load when disabled.'); },
    });
    await coordinator.process(offer, new AbortController().signal);
    assert.deepEqual(submissions, [{ attempt: 1, token: pyClaim.token, failure: 'unavailable' }]);
});

test('executes client_script once and ignores duplicate offers after acceptance', async () => {
    const requests = [];
    let runs = 0;
    const coordinator = new ScienceCoordinator({
        origin,
        clientId: 'client-one',
        autoExecute: true,
        post: async (url, body) => {
            requests.push({ url, body });
            return url.endsWith('/claim') ? clientClaim : { status: 'accepted' };
        },
        clientRunnerFactory: async () => ({
            run: async () => { runs++; return clientResult; },
            dispose() {},
        }),
    });
    coordinator.observe(offer);
    coordinator.observe(offer);
    await flush();
    await flush();
    coordinator.observe(offer);
    await flush();
    assert.equal(requests.length, 2);
    assert.equal(runs, 1);
    assert.deepEqual(requests[1].body, { attempt: 1, token: clientClaim.token, result: clientResult });
});

test('executes pyodide_script when tier1Enabled is true', async () => {
    const requests = [];
    const pyClaim = {
        id: 7,
        attempt: 1,
        token: 't'.repeat(48),
        execution_mode: 'pyodide_script',
        auto_execute: true,
        program: {
            version: 'pyodide-1',
            source: 'def compute(inputs): return {"values": {"x": 2}, "checks": [{"name": "ok", "passed": True}]}',
            inputs: {},
            index_url: '/vendor/pyodide/',
        },
        submit_url: `${origin}/science/7/submit`,
    };
    const pyResult = { values: { x: 2 }, checks: [{ name: 'ok', passed: true }] };
    const coordinator = new ScienceCoordinator({
        origin,
        clientId: 'client-one',
        tier1Enabled: true,
        autoExecute: true,
        post: async (url, body) => {
            requests.push({ url, body });
            return url.endsWith('/claim') ? pyClaim : { status: 'accepted' };
        },
        pyodideRunnerFactory: async () => ({
            run: async () => pyResult,
            dispose() {},
        }),
    });
    await coordinator.process(offer, new AbortController().signal);
    assert.deepEqual(requests[1].body, { attempt: 1, token: pyClaim.token, result: pyResult });
});

test('lost callback acceptance replays identical submission without recomputing', async () => {
    const requests = [];
    let runs = 0;
    const coordinator = new ScienceCoordinator({
        origin,
        clientId: 'client-one',
        autoExecute: true,
        post: async (url, body) => {
            requests.push({ url, body });
            if (requests.length === 2) throw new Error('Network lost.');
            return url.endsWith('/claim') ? clientClaim : { status: 'accepted' };
        },
        clientRunnerFactory: async () => ({
            run: async () => { runs++; return clientResult; },
            dispose() {},
        }),
    });
    coordinator.observe(offer);
    await flush();
    await flush();
    assert.ok(coordinator.pendingSubmission);
    coordinator.observe(offer);
    await flush();
    await flush();
    assert.equal(requests.length, 3);
    assert.equal(runs, 1);
    assert.equal(coordinator.pendingSubmission, null);
});
