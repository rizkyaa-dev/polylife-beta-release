import test from 'node:test';
import assert from 'node:assert/strict';
import { observeAiRun } from '../../resources/js/ai/run-observer.js';
import { runEvents, replyAnimator } from '../../resources/js/ai/run-stream.js';

test('SSE decodes split characters, reconnects from a snapshot and falls back on the same run', async t => {
    const chunks = [
        'data: {"status":"running","partial_reply":"Halo"}\n\ndata: {"delta":" 🌏"}\n\ndata: {"reconnect":true}\n\n',
        'data: {"status":"running","partial_reply":"Halo 🌏!"}\n\n',
    ];
    const urls = [];
    t.mock.method(globalThis, 'fetch', async url => {
        urls.push(url);
        const bytes = new TextEncoder().encode(chunks.shift());
        return new Response(new ReadableStream({
            start(controller) {
                for (const byte of bytes) controller.enqueue(Uint8Array.of(byte));
                controller.close();
            },
        }), {headers: {'Content-Type':'text/event-stream'}});
    });
    const previews = [];
    const answer = await observeAiRun('/runs/1', {
        stream: runEvents, onProgress: data => previews.push(data.partial_reply),
        read: async url => { urls.push(url); return {status:'success',reply:'Final'}; },
    });
    assert.deepEqual(urls, ['/runs/1/events', '/runs/1/events', '/runs/1']);
    assert.deepEqual(previews, ['Halo', 'Halo 🌏', 'Halo 🌏!']);
    assert.equal(answer.reply, 'Final');
});

test('preview reveals text progressively and clears pending frames on cancellation', async () => {
    const frames = [];
    const animator = replyAnimator(value => frames.push(value));
    animator.update('🌏abcdef');
    assert.equal(frames[0], '🌏ab');
    animator.clear();
    await new Promise(resolve => setTimeout(resolve, 55));
    assert.equal(frames.length, 1);
});

test('fast replies and unfinished previews animate before the final markup replaces them', async () => {
    const frames = [];
    const animator = replyAnimator(text => frames.push(text));
    for (const prefix of ['', 'Halo']) {
        if (prefix) animator.update(prefix);
        await animator.finish('Halo dunia');
        assert.ok(frames.length > 1);
        assert.equal(frames.at(-1), 'Halo dunia');
        assert.ok(frames.every(frame => 'Halo dunia'.startsWith(frame)));
        animator.clear();
        frames.length = 0;
    }
});

test('SSE and polling wait for the last preview before returning the completed reply', async () => {
    const result = { status: 'success', reply: 'Selesai' };
    for (const stream of [null, async function* () { yield result; }]) {
        let rendered = false;
        await observeAiRun('/runs/1', {
            stream, read: async () => result,
            onStatus: async () => {
                await new Promise(resolve => setTimeout(resolve, 10));
                rendered = true;
            },
        });
        assert.equal(rendered, true);
    }
});
