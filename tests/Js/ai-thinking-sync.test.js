import test from 'node:test';
import assert from 'node:assert/strict';
import { createThinkingSync } from '../../resources/js/ai/thinking-sync.js';

function createFakeStorage(initial = {}) {
    const map = new Map(Object.entries(initial));
    return {
        getItem: key => (map.has(key) ? map.get(key) : null),
        setItem: (key, value) => map.set(key, String(value)),
        removeItem: key => map.delete(key),
    };
}

function createFakeTimers() {
    let nextId = 1;
    const tasks = new Map();
    return {
        setTimer(fn, ms) {
            const id = nextId++;
            tasks.set(id, { fn, ms });
            return id;
        },
        clearTimer(id) {
            tasks.delete(id);
        },
        pendingCount: () => tasks.size,
        runAll() {
            const entries = [...tasks.entries()];
            tasks.clear();
            for (const [, task] of entries) task.fn();
        },
        lastDelay() {
            const values = [...tasks.values()];
            return values.length ? values[values.length - 1].ms : null;
        },
    };
}

test('rapid back-and-forth dragging back to synced value triggers zero HTTP calls', async () => {
    const timers = createFakeTimers();
    const storage = createFakeStorage();
    const calls = [];
    const sync = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'high',
        maxAllowedValues: ['off', 'low', 'high', 'max'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage,
        debounceMs: 5000,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
        sendPatch: async (url, value) => {
            calls.push({ url, value });
            return { thinking_effort: value };
        },
    });

    sync.select('low');
    sync.select('off');
    sync.select('high');

    assert.equal(sync.getValue(), 'high');
    assert.equal(sync.isDirty(), false);
    assert.equal(timers.pendingCount(), 0);
    assert.equal(storage.getItem('polylife.ai.thinking.1'), null);
    timers.runAll();
    assert.equal(calls.length, 0);
});

test('idle debounce coalesces multiple changes into one background PATCH', async () => {
    const timers = createFakeTimers();
    const storage = createFakeStorage();
    const calls = [];
    let savedLabel = null;
    const sync = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'high',
        maxAllowedValues: ['off', 'low', 'high'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage,
        debounceMs: 5000,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
        sendPatch: async (_url, value) => {
            calls.push(value);
            return { thinking_effort: value, label: 'Off' };
        },
        onSaved: data => { savedLabel = data.label; },
    });

    sync.select('low');
    sync.select('off');
    assert.equal(timers.lastDelay(), 5000);
    assert.equal(calls.length, 0);
    assert.equal(JSON.parse(storage.getItem('polylife.ai.thinking.1')).dirty, true);

    timers.runAll();
    await Promise.resolve();
    await Promise.resolve();

    assert.deepEqual(calls, ['off']);
    assert.equal(sync.isDirty(), false);
    assert.equal(savedLabel, 'Off');
    assert.equal(storage.getItem('polylife.ai.thinking.1'), null);
});

test('prompt submission cancels stale debounce and confirms synced value', async () => {
    const timers = createFakeTimers();
    const storage = createFakeStorage();
    const calls = [];
    const sync = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'high',
        maxAllowedValues: ['off', 'low', 'high'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage,
        debounceMs: 5000,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
        sendPatch: async (_url, value) => {
            calls.push(value);
            return { thinking_effort: value };
        },
    });

    sync.select('low');
    assert.equal(timers.pendingCount(), 1);
    sync.markSubmitted();
    assert.equal(timers.pendingCount(), 0);
    sync.confirmSubmitted('low');

    assert.equal(sync.isDirty(), false);
    assert.equal(sync.getLastSyncedValue(), 'low');
    assert.equal(storage.getItem('polylife.ai.thinking.1'), null);
    assert.equal(calls.length, 0);
});

test('flushBeacon sends dirty value once on leave and avoids duplicate beacons', () => {
    const timers = createFakeTimers();
    const storage = createFakeStorage();
    const beacons = [];
    const sync = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'high',
        maxAllowedValues: ['off', 'low', 'high'],
        syncUrl: '/workspace/ai/settings/thinking',
        getCsrfToken: () => 'csrf-123',
        storage,
        debounceMs: 5000,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
        sendBeacon: (url, value, token) => {
            beacons.push({ url, value, token });
            return true;
        },
    });

    sync.select('off');
    assert.equal(sync.flushBeacon(), true);
    assert.equal(sync.flushBeacon(), false);
    assert.deepEqual(beacons, [{ url: '/workspace/ai/settings/thinking', value: 'off', token: 'csrf-123' }]);
    assert.equal(timers.pendingCount(), 0);
    assert.equal(storage.getItem('polylife.ai.thinking.1'), null);
});

test('403 entitlement rejection reverts selection to server value and transient errors keep dirty state', async () => {
    const timers = createFakeTimers();
    const storage = createFakeStorage();
    let reverted = null;
    let mode = '429';
    const errors = [];
    const sync = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'low',
        maxAllowedValues: ['off', 'low', 'high'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage,
        debounceMs: 5000,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
        sendPatch: async () => {
            const err = new Error(mode === '403' ? 'Max khusus Pro' : 'Server sibuk');
            err.httpStatus = mode === '403' ? 403 : 429;
            throw err;
        },
        onRevert: (fallback, message) => { reverted = { fallback, message }; },
        onError: message => errors.push(message),
    });

    sync.select('high');
    await sync.flush();
    assert.equal(sync.getValue(), 'high');
    assert.equal(sync.isDirty(), true);
    assert.deepEqual(errors, ['Server sibuk']);
    assert.equal(JSON.parse(storage.getItem('polylife.ai.thinking.1')).dirty, true);

    mode = '403';
    await sync.flush();
    assert.equal(sync.getValue(), 'low');
    assert.equal(sync.isDirty(), false);
    assert.deepEqual(reverted, { fallback: 'low', message: 'Max khusus Pro' });
    assert.equal(storage.getItem('polylife.ai.thinking.1'), null);
});

test('fresh load restores only allowed dirty localStorage edits and clears stale/disallowed entries', () => {
    const timers = createFakeTimers();
    const dirtyAllowed = createFakeStorage({
        'polylife.ai.thinking.1': JSON.stringify({ value: 'off', dirty: true, updatedAt: 1 }),
    });
    const syncAllowed = createThinkingSync({
        storageKey: 'polylife.ai.thinking.1',
        initialValue: 'low',
        maxAllowedValues: ['off', 'low'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage: dirtyAllowed,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
    });
    assert.equal(syncAllowed.getValue(), 'off');
    assert.equal(syncAllowed.isDirty(), true);
    assert.equal(timers.pendingCount(), 1);

    const dirtyDisallowed = createFakeStorage({
        'polylife.ai.thinking.2': JSON.stringify({ value: 'max', dirty: true, updatedAt: 1 }),
    });
    const syncDisallowed = createThinkingSync({
        storageKey: 'polylife.ai.thinking.2',
        initialValue: 'low',
        maxAllowedValues: ['off', 'low'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage: dirtyDisallowed,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
    });
    assert.equal(syncDisallowed.getValue(), 'low');
    assert.equal(dirtyDisallowed.getItem('polylife.ai.thinking.2'), null);

    const cleanCache = createFakeStorage({
        'polylife.ai.thinking.3': JSON.stringify({ value: 'off', dirty: false, updatedAt: 1 }),
    });
    const syncClean = createThinkingSync({
        storageKey: 'polylife.ai.thinking.3',
        initialValue: 'low',
        maxAllowedValues: ['off', 'low'],
        syncUrl: '/workspace/ai/settings/thinking',
        storage: cleanCache,
        setTimer: timers.setTimer,
        clearTimer: timers.clearTimer,
    });
    assert.equal(syncClean.getValue(), 'low');
    assert.equal(cleanCache.getItem('polylife.ai.thinking.3'), null);
});
