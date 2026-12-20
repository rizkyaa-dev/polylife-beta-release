import test from 'node:test';
import assert from 'node:assert/strict';

import { PendingAiTurn } from '../../resources/js/ai/turn-recovery.js';

test('PendingAiTurn includes welcome_prompt_key only when starting a new session', () => {
    const newSessionTurn = new PendingAiTurn('req-1', 'iya', null, null, 'default', 'low', 'fresh_task');
    assert.deepEqual(newSessionTurn.payload(), {
        message: 'iya',
        session_id: null,
        request_id: 'req-1',
        thinking_effort: 'low',
        welcome_prompt_key: 'fresh_task',
    });

    const existingSessionTurn = new PendingAiTurn('req-2', 'iya', 42, null, 'default', 'low', 'fresh_task');
    assert.equal('welcome_prompt_key' in existingSessionTurn.payload(), false);
    assert.equal(existingSessionTurn.welcomePromptKey, null);
});
