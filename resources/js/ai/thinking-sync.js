export const THINKING_SYNC_DEBOUNCE_MS = 5000;

/**
 * Hybrid client-first preference sync for thinking_effort:
 * - Instant UI update + localStorage dirty record on every change (0ms).
 * - Coalesces rapid dragging via a background debounce timer (5s default).
 * - Bundles current effort with chat/edit submissions (cancelling stale timers).
 * - Flushes remaining dirty changes non-blockingly via sendBeacon on leave/hide.
 */
export function createThinkingSync({
    storageKey = null,
    initialValue,
    maxAllowedValues = [],
    syncUrl = '',
    getCsrfToken = () => '',
    sendPatch = async () => ({}),
    sendBeacon = () => false,
    onStatus = () => {},
    onSaved = () => {},
    onRevert = () => {},
    onError = () => {},
    storage = undefined,
    debounceMs = THINKING_SYNC_DEBOUNCE_MS,
    setTimer = (fn, ms) => globalThis.setTimeout(fn, ms),
    clearTimer = id => globalThis.clearTimeout(id),
    now = () => Date.now(),
} = {}) {
    const allowed = new Set(maxAllowedValues);
    const isAllowed = value => typeof value === 'string' && allowed.has(value);
    const resolvedStorage = (() => {
        if (storage !== undefined) return storage;
        try {
            return globalThis.localStorage ?? null;
        } catch {
            return null;
        }
    })();

    let lastSyncedValue = initialValue;
    let currentValue = initialValue;
    let timerId = null;
    let inFlight = false;
    let resyncRequested = false;
    let abortController = null;

    const readLocal = () => {
        if (!storageKey || !resolvedStorage) return null;
        try {
            const raw = resolvedStorage.getItem(storageKey);
            return raw ? JSON.parse(raw) : null;
        } catch {
            return null;
        }
    };

    const writeDirty = value => {
        if (!storageKey || !resolvedStorage) return;
        try {
            resolvedStorage.setItem(storageKey, JSON.stringify({
                value,
                dirty: true,
                updatedAt: now(),
            }));
        } catch {
            // Restricted browser storage must never block interaction.
        }
    };

    const clearStorage = () => {
        if (!storageKey || !resolvedStorage) return;
        try {
            resolvedStorage.removeItem(storageKey);
        } catch {
            // Ignore storage cleanup errors.
        }
    };

    const cancelTimer = () => {
        if (timerId === null) return;
        clearTimer(timerId);
        timerId = null;
    };

    const scheduleFlush = () => {
        cancelTimer();
        if (!syncUrl || currentValue === lastSyncedValue) return;
        timerId = setTimer(() => {
            timerId = null;
            void flush();
        }, debounceMs);
    };

    const abortInFlight = () => {
        if (!abortController) return;
        abortController.abort();
        abortController = null;
        inFlight = false;
    };

    // Restore only an unsynced local edit so cross-device server changes win on fresh load.
    const saved = readLocal();
    if (saved?.dirty === true && isAllowed(saved.value) && saved.value !== lastSyncedValue) {
        currentValue = saved.value;
        scheduleFlush();
    } else if (saved) {
        clearStorage();
    }

    const flush = async () => {
        cancelTimer();
        if (!syncUrl || currentValue === lastSyncedValue) return;
        if (inFlight) {
            resyncRequested = true;
            return;
        }

        const targetValue = currentValue;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        inFlight = true;
        resyncRequested = false;
        abortController = controller;

        try {
            const data = await sendPatch(syncUrl, targetValue, controller?.signal);
            if (abortController !== controller) return;
            const synced = isAllowed(data?.thinking_effort) ? data.thinking_effort : targetValue;
            lastSyncedValue = synced;
            if (currentValue === synced) {
                clearStorage();
                onSaved(data);
            } else {
                writeDirty(currentValue);
                resyncRequested = true;
            }
        } catch (error) {
            if (error?.name === 'AbortError' || abortController !== controller) return;
            if (error?.httpStatus === 403) {
                cancelTimer();
                resyncRequested = false;
                currentValue = lastSyncedValue;
                clearStorage();
                onRevert(lastSyncedValue, error.message);
            } else {
                writeDirty(currentValue);
                onError(error?.message || 'Pilihan penalaran belum tersinkron.');
            }
        } finally {
            if (abortController === controller) {
                abortController = null;
                inFlight = false;
                if (resyncRequested && currentValue !== lastSyncedValue) {
                    resyncRequested = false;
                    void flush();
                }
            }
        }
    };

    return {
        getValue: () => currentValue,
        getLastSyncedValue: () => lastSyncedValue,
        isDirty: () => currentValue !== lastSyncedValue,
        select(nextValue) {
            if (!isAllowed(nextValue)) return currentValue;
            currentValue = nextValue;
            if (currentValue === lastSyncedValue) {
                cancelTimer();
                resyncRequested = false;
                abortInFlight();
                clearStorage();
                onStatus('');
                return currentValue;
            }
            writeDirty(currentValue);
            onStatus('');
            scheduleFlush();
            return currentValue;
        },
        markSubmitted() {
            cancelTimer();
            resyncRequested = false;
            abortInFlight();
        },
        confirmSubmitted(sentValue) {
            if (isAllowed(sentValue)) {
                lastSyncedValue = sentValue;
            }
            if (currentValue === lastSyncedValue) {
                cancelTimer();
                clearStorage();
                onStatus('');
            } else {
                writeDirty(currentValue);
                scheduleFlush();
            }
        },
        restorePending() {
            if (currentValue !== lastSyncedValue) {
                writeDirty(currentValue);
                scheduleFlush();
            }
        },
        rejectEntitlement(message) {
            cancelTimer();
            resyncRequested = false;
            abortInFlight();
            currentValue = lastSyncedValue;
            clearStorage();
            onRevert(lastSyncedValue, message);
        },
        flush,
        flushBeacon() {
            if (!syncUrl || currentValue === lastSyncedValue) return false;
            cancelTimer();
            resyncRequested = false;
            abortInFlight();
            const sent = Boolean(sendBeacon(syncUrl, currentValue, getCsrfToken()));
            if (sent) {
                lastSyncedValue = currentValue;
                clearStorage();
            } else {
                writeDirty(currentValue);
            }
            return sent;
        },
        clearLocal() {
            cancelTimer();
            resyncRequested = false;
            abortInFlight();
            clearStorage();
        },
        dispose() {
            cancelTimer();
            resyncRequested = false;
        },
    };
}
