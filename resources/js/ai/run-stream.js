// Each connection starts with a full status. Only text between snapshots is incremental.
export async function* runEvents(url, signal) {
    const response = await fetch(url + '/events', {
        signal, cache: 'no-store', headers: { Accept: 'text/event-stream' },
    });
    if (!response.ok || !response.headers.get('content-type')?.startsWith('text/event-stream')) {
        throw new Error('SSE unavailable');
    }
    const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
    let buffer = '';
    let status;
    try {
        while (true) {
            const { value, done } = await reader.read();
            if (done) throw new Error('SSE interrupted');
            buffer += value;
            let newline;
            while ((newline = buffer.indexOf('\n')) !== -1) {
                const line = buffer.slice(0, newline);
                buffer = buffer.slice(newline + 1);
                if (!line.startsWith('data:')) continue;
                const event = JSON.parse(line.slice(5));
                if (event.reconnect) return;
                if (event.status) {
                    status = event;
                } else {
                    const partial_reply = event.delta == null
                        ? event.partial_reply : (status.partial_reply ?? '') + event.delta;
                    status = { ...status, partial_reply };
                }
                yield status;
            }
        }
    } finally {
        await reader.cancel().catch(() => {});
    }
}

// Smooth bursty updates without queuing stale frames behind a fast answer.
export function replyAnimator(render) {
    let timer;
    let shown = '';
    let target = '';
    let finished;
    let deadline;
    function tick() {
        timer = null;
        const remaining = Array.from(target.slice(shown.length));
        const frames = finished ? Math.max(1, Math.ceil((deadline - Date.now()) / 22)) : 3;
        shown += remaining.slice(0, Math.ceil(remaining.length / frames)).join('');
        render(shown);
        if (shown !== target) timer = setTimeout(tick, 22);
        else finished?.();
    }
    return {
        update(text) {
            target = text;
            if (globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                clearTimeout(timer);
                timer = null;
                shown = target;
                render(text);
                return;
            }
            if (!text.startsWith(shown)) shown = '';
            if (!timer && shown !== target) tick();
        },
        finish(text) {
            // A fast run can complete before the first preview, or mid-animation.
            if (!text || !text.startsWith(shown) || shown === text || text.includes('```')
                || globalThis.document?.hidden || globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
            target = text;
            deadline = Date.now() + Math.min(440, (text.length - shown.length) * 12);
            return new Promise(resolve => {
                finished = resolve;
                if (!timer) tick();
            });
        },
        clear() {
            clearTimeout(timer);
            finished?.();
            finished = null;
            timer = null;
            shown = target = '';
        },
    };
}
