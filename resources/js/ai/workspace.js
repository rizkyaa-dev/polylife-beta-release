import { copyText } from './clipboard.js';
import { tokenDisplay } from './token-usage.js';
import { initTokenCost } from './token-cost.js';
import { initModeControl } from './mode-control.js';
import { animateEffortSlider } from './effort-slider.js';
import { createThinkingSync } from './thinking-sync.js';
import { createConversationScroller } from './conversation-scroller.js';
import { createTurnNavigator } from './turn-navigator.js';
import { postJson, sendJson } from './transport';
import { initHistory } from './history';
import { initProposals, createProposal } from './proposals';
import { initCodeArtifacts } from './code-artifacts';
import { runWhenPageIsActive } from '../support/page-activation';
import { PendingAiTurn, isDefinitiveFailure } from './turn-recovery';
import { PendingAiTurns } from './pending-turns.js';
import { observeAiRun } from './run-observer';
import { replyAnimator } from './run-stream.js';
import { ScienceCoordinator } from './science/coordinator.js';
import { renderMessageMath } from './math-renderer.js';
import { requestClientApproval } from './science/client/approval.js';

runWhenPageIsActive(() => {
    const root = document.querySelector('[data-ai-workspace]');
    if (root) initWorkspace(root);
});

function createRequestId() {
    if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, character => {
        const random = Math.floor(Math.random() * 16);
        const value = character === 'x' ? random : (random & 0x3) | 0x8;

        return value.toString(16);
    });
}

function initWorkspace(root) {
    const input = root.querySelector('[data-ai-input]');
    const form = root.querySelector('[data-ai-form]');
    const send = root.querySelector('[data-ai-send]');
    const messages = root.querySelector('[data-ai-messages]');
    const list = root.querySelector('[data-ai-message-list]');
    const scroller = createConversationScroller(messages, list);
    const turnNavigator = createTurnNavigator({
        nav: root.querySelector('[data-ai-turn-nav]'),
        viewport: messages,
        list,
    });
    void renderMessageMath(list).then(() => {
        scroller.refresh();
        turnNavigator.refresh();
    });
    const error = root.querySelector('[data-ai-error]');
    const errorText = error.querySelector('[data-ai-error-text]');
    const upgradeLink = error.querySelector('[data-ai-upgrade-link]');
    const sendIcon = send.querySelector('[data-ai-send-icon]');
    const stopIcon = send.querySelector('[data-ai-stop-icon]');
    const history = initHistory(root.dataset.workspaceUrl);
    const thinking = initThinkingControl(root);
    initSettingsEffortSlider(root);
    initModeControl(root);
    triggerComposerIntroGlow(form);
    const tokenCounter = initTokenCounter(root, input);
    const formatQuotaCountdown = iso => {
        if (!iso) return 'Mulai saat chat pertama';
        const d = new Date(iso);
        if (Number.isNaN(d.getTime())) return 'Mulai saat chat pertama';
        const diffSec = Math.max(0, Math.floor((d.getTime() - Date.now()) / 1000));
        if (diffSec < 60) return 'Reset sebentar lagi';
        const totalMin = Math.floor(diffSec / 60);
        const days = Math.floor(totalMin / 1440);
        const hours = Math.floor((totalMin % 1440) / 60);
        const minutes = totalMin % 60;
        if (days > 0) return hours > 0 ? `Reset dalam ${days} hari ${hours} jam` : `Reset dalam ${days} hari`;
        if (hours > 0) return minutes > 0 ? `Reset dalam ${hours} jam ${minutes} mnt` : `Reset dalam ${hours} jam`;
        return `Reset dalam ${minutes} mnt`;
    };
    const updateEntitlementBadge = entitlement => {
        if (!entitlement) return;
        const planEl = root.querySelector('[data-ai-entitlement-plan]');
        const quotaPlanEl = root.querySelector('[data-ai-quota-plan]');
        if (planEl) planEl.textContent = entitlement.plan_name ?? 'Free';
        if (quotaPlanEl) quotaPlanEl.textContent = entitlement.plan_name ?? 'Free';

        const pillTrigger = root.querySelector('[data-ai-token-trigger]');
        const pillText = root.querySelector('[data-ai-quota-pill-text]');
        const ringEl = root.querySelector('[data-ai-quota-ring-progress]');

        if (entitlement.bypass_limits) {
            if (pillText) pillText.textContent = 'Unlimited';
            if (pillTrigger) pillTrigger.dataset.quotaTone = 'normal';
            return;
        }

        const hasWeeklyGate = entitlement.weekly_token_limit != null && Number(entitlement.weekly_token_limit) > 0;
        const bucketSpecs = [
            { key: 'five_hour', limit: entitlement.five_hour_token_limit, used: entitlement.five_hour_tokens_used ?? 0, resetAt: entitlement.five_hour_resets_at },
            { key: 'weekly', limit: entitlement.weekly_token_limit, used: entitlement.weekly_tokens_used ?? 0, resetAt: entitlement.weekly_resets_at },
            ...(!hasWeeklyGate ? [{ key: 'monthly', limit: entitlement.monthly_token_limit, used: entitlement.monthly_tokens_used ?? 0, resetAt: entitlement.monthly_resets_at }] : []),
        ].filter(b => b.limit != null && Number(b.limit) > 0);

        let primary = null;
        for (const b of bucketSpecs) {
            const limit = Number(b.limit);
            const used = Math.max(0, Number(b.used));
            const usedPct = Math.min(100, Math.round((used / limit) * 100));
            const remainingPct = Math.max(0, 100 - usedPct);
            const tone = remainingPct < 10 ? 'danger' : (remainingPct < 25 ? 'warn' : 'normal');
            b.remainingPct = remainingPct;
            b.tone = tone;

            const bucketEl = root.querySelector(`[data-ai-quota-bucket="${b.key}"]`);
            if (bucketEl) {
                bucketEl.dataset.quotaTone = tone;
                const pctEl = bucketEl.querySelector('[data-ai-quota-pct]');
                const itemRingEl = bucketEl.querySelector('[data-ai-quota-item-ring]');
                const resetEl = bucketEl.querySelector('[data-ai-quota-reset]');
                if (pctEl) pctEl.textContent = `${remainingPct}% tersisa`;
                if (itemRingEl) itemRingEl.setAttribute('stroke-dashoffset', (47.12 * (1 - remainingPct / 100)).toFixed(2));
                if (resetEl) resetEl.textContent = formatQuotaCountdown(b.resetAt);
            }

            if (!primary) {
                primary = b;
            }
        }

        if (primary) {
            if (pillText) pillText.textContent = `${primary.remainingPct}%`;
            if (ringEl) {
                ringEl.setAttribute('stroke-dashoffset', (43.98 * (1 - primary.remainingPct / 100)).toFixed(2));
            }
            if (pillTrigger) {
                pillTrigger.dataset.quotaTone = primary.tone;
            }
        }
    };
    const onRunStatus = data => {
        tokenCounter.update(data.run?.tokens, data.session_tokens);
        updateEntitlementBadge(data.entitlement);
    };
    let sessionId = Number(root.dataset.sessionId) || null;
    let busy = false;
    let stopping = false;
    const pendingTurns = new PendingAiTurns();
    const showError = (message, exception = null) => {
        errorText.textContent = message;
        if (upgradeLink) {
            const needsUpgrade = exception && (exception.httpStatus === 402 || exception.httpStatus === 403);
            upgradeLink.hidden = !needsUpgrade;
            if (needsUpgrade && exception.upgradeUrl) upgradeLink.href = exception.upgradeUrl;
        }
        if (exception?.entitlement) updateEntitlementBadge(exception.entitlement);
        error.hidden = false;
    };
    const hideError = () => {
        error.hidden = true;
        errorText.textContent = '';
        if (upgradeLink) upgradeLink.hidden = true;
    };
    const showThinking = () => {
        const existing = list.querySelector('[data-ai-thinking-indicator]');
        if (existing) return existing;
        const indicator = root.querySelector('[data-ai-thinking-template]').content.firstElementChild.cloneNode(true);
        list.append(indicator);
        scroller.refresh();
        return indicator;
    };
    const removeThinking = () => list.querySelector('[data-ai-thinking-indicator]')?.remove();
    root.querySelector('[data-ai-retry]')?.addEventListener('click', () => {
        if (!busy && input.value.trim()) form.requestSubmit();
    });

    let resizeRaf = 0;
    const applyResize = () => {
        resizeRaf = 0;
        const activeRunId = pendingTurns.activeRunId;
        input.style.height = 'auto';
        input.style.height = `${input.scrollHeight}px`;
        const processing = busy || activeRunId !== null;
        const canStop = activeRunId !== null && !stopping;
        send.disabled = processing ? !canStop : !input.value.trim();
        sendIcon.hidden = processing;
        stopIcon.hidden = !processing;
        send.setAttribute('aria-label', processing ? 'Hentikan respons' : 'Kirim pesan');
        send.title = processing ? 'Hentikan respons' : 'Kirim pesan';
        scroller.refresh();
    };
    const resize = () => {
        if (typeof window.requestAnimationFrame !== 'function') {
            applyResize();
            return;
        }
        if (resizeRaf) return;
        resizeRaf = window.requestAnimationFrame(applyResize);
    };
    send.addEventListener('click', async event => {
        const activeRunId = pendingTurns.activeRunId;
        if (!busy && activeRunId === null) return;
        event.preventDefault();
        if (!activeRunId || stopping) return;

        stopping = true;
        resize();
        try {
            const url = root.dataset.cancelRunUrlTemplate.replace('__RUN__', activeRunId);
            const cancellingRunId = activeRunId;
            const outcome = await postJson(url, {});
            // Completion can win the cancellation race; retain its recoverable reply.
            if (!['cancelled', 'failed'].includes(outcome.run_status)) return;
            const cancelled = pendingTurns.cancel(cancellingRunId);
            for (const { owner, turn } of cancelled) {
                const editError = owner.querySelector('[data-ai-edit-error]');
                if (editError) editError.hidden = true;
                if (!busy) {
                    turn.message?.remove();
                    turnNavigator.refresh();
                }
            }
            root.dispatchEvent(new CustomEvent('ai:run-cancelled', { detail: { runId: cancellingRunId } }));
            if (!busy) {
                hideError();
            }
        } catch (exception) {
            showError(exception.message);
        } finally {
            stopping = false;
            resize();
        }
    });
    input.addEventListener('input', resize);
    input.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && window.matchMedia('(pointer: fine)').matches) {
            event.preventDefault();
            if (!busy && input.value.trim()) form.requestSubmit();
        }
    });
    root.querySelectorAll('[data-ai-prompt]').forEach(button => {
        button.addEventListener('click', () => {
            input.value = button.dataset.aiPrompt;
            resize();
            input.focus();
        });
    });
    const scrollToLatest = scroller.scrollToLatest;
    const appendMessage = (role, content, proposals = [], safeHtml = null, metadata = {}) => {
        if (metadata.id) {
            const existing = list.querySelector(`[data-message-id="${metadata.id}"]`);
            if (existing) return existing;
        }
        const message = root.querySelector(`[data-ai-${role}-template]`).content.firstElementChild.cloneNode(true);
        const text = message.querySelector('[data-message-text]');
        if (role === 'assistant' && safeHtml !== null) {
            text.innerHTML = safeHtml;
        } else {
            text.textContent = content;
        }
        if (metadata.id) setMessageIdentity(message, metadata.id);
        if (metadata.branchId) message.dataset.branchId = metadata.branchId;
        if (metadata.preview) message.dataset.aiReplyPreview = '';
        else message.dataset.messageTime = metadata.createdAt ?? new Date().toISOString();
        if (role === 'assistant' && !metadata.preview) message.dataset.replySource = content;
        if (role === 'assistant' && metadata.run) appendProcess(message, metadata.run);
        proposals.forEach(proposal => message.querySelector('[data-message-proposals]').append(createProposal(root, proposal)));
        list.append(message);
        if (role === 'assistant' && !metadata.preview) {
            void renderMessageMath(message).then(() => {
                scroller.refresh();
                turnNavigator.refresh();
            });
        }
        if (!metadata.preview) turnNavigator.refresh();
        scroller.refresh();
        return message;
    };

    let replyPreview = null;
    const animatePreview = replyAnimator(text => {
        if (!replyPreview) {
            removeThinking();
            replyPreview = appendMessage('assistant', text, [], null, { preview: true });
        } else {
            replyPreview.querySelector('[data-message-text]').textContent = text;
            scroller.refresh();
        }
    });
    const clearReplyPreview = () => {
        animatePreview.clear();
        replyPreview?.remove();
        replyPreview = null;
    };
    const onComposerRunStatus = async data => {
        onRunStatus(data);
        if (data.status === 'success' && (data.run_id ?? data.run?.id) === pendingTurns.activeRunId) {
            await animatePreview.finish(data.reply);
        }
        if (data.status !== 'running' || data.run_id !== pendingTurns.activeRunId) {
            clearReplyPreview();
            return;
        }

        if (typeof data.partial_reply !== 'string' || !data.partial_reply) {
            if (replyPreview) {
                clearReplyPreview();
                showThinking();
            }
            return;
        }

        animatePreview.update(data.partial_reply);
    };

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const prompt = input.value.trim();
        if (busy || stopping || !prompt) return;
        if (pendingTurns.isBlocked(form)) {
            showError('Masih ada pengiriman yang belum selesai. Periksa atau batalkan pengiriman tersebut terlebih dahulu. Draft tetap tersedia.');
            return;
        }
        let retryRequest = pendingTurns.get(form);
        if (retryRequest && retryRequest.prompt !== prompt) {
            showError('Pengiriman sebelumnya belum diketahui hasilnya. Pulihkan percakapan dengan memuat ulang sebelum mengirim pesan berbeda. Draft tetap tersedia.');
            return;
        }
        retryRequest ??= new PendingAiTurn(
            createRequestId(),
            prompt,
            sessionId,
            null,
            root.dataset.aiResponseMode,
            thinking.getValue(),
            sessionId === null ? (root.dataset.aiWelcomeKey || null) : null
        );
        pendingTurns.set(form, retryRequest);
        busy = true;
        hideError();
        root.classList.add('has-messages');
        root.querySelector('[data-ai-welcome]').hidden = true;
        root.querySelector('[data-ai-suggestions]').hidden = true;
        messages.hidden = false;
        const userMessage = retryRequest.message?.isConnected ? retryRequest.message : appendMessage('user', prompt);
        retryRequest.message = userMessage;
        showThinking();
        input.value = '';
        input.readOnly = true;
        form.setAttribute('aria-busy', 'true');
        resize();
        scrollToLatest();
        try {
            thinking.markSubmitted();
            const data = await retryRequest.reconcile(payload => postJson(root.dataset.chatUrl,
                { ...payload, stream_reply: true, science_client: typeof Worker === 'function' && Boolean(globalThis.crypto?.randomUUID) }));
            thinking.confirmSubmitted(retryRequest.thinkingEffort);
            sessionId = data.session_id;
            root.dataset.sessionId = sessionId;
            delete root.dataset.aiWelcomeKey;
            history.update(sessionId, prompt.slice(0, 60));
            const acceptedUrl = new URL(root.dataset.workspaceUrl);
            acceptedUrl.searchParams.set('session', sessionId);
            window.history.replaceState(null, '', acceptedUrl);
            if (data.user_message) {
                setMessageIdentity(userMessage, data.user_message.id);
                userMessage.dataset.branchId = data.user_message.branch_id;
            }
            resize();
            const completed = await waitForRun(root, data.run_id, onComposerRunStatus);
            removeThinking();
            appendMessage('assistant', completed.reply, completed.proposals ?? [], completed.reply_html ?? null, {
                id: completed.assistant_message?.id,
                branchId: completed.active_branch_id,
                run: completed.run,
            });
            history.update(sessionId, prompt.slice(0, 60));
            const url = new URL(root.dataset.workspaceUrl);
            url.searchParams.set('session', sessionId);
            window.history.replaceState(null, '', url);
            pendingTurns.delete(form);
        } catch (exception) {
            clearReplyPreview();
            removeThinking();
            if (exception?.code === 'thinking_effort_not_allowed') {
                thinking.rejectEntitlement(exception.message);
            } else {
                thinking.restorePending();
            }
            if (isDefinitiveFailure(exception, Boolean(retryRequest?.accepted || retryRequest?.uncertain))) {
                pendingTurns.delete(form);
                userMessage.remove();
                turnNavigator.refresh();
            }
            input.value = prompt;
            if (exception.name !== 'AbortError') {
                showError((exception instanceof TypeError ? 'Koneksi terputus. Periksa jaringanmu.' : exception.message) + ' Draft tetap tersedia.', exception);
            }
        } finally {
            busy = false;
            input.readOnly = false;
            form.setAttribute('aria-busy', 'false');
            resize();
            if (window.matchMedia('(pointer: fine)').matches) input.focus({ preventScroll: true });
            scroller.refresh();
        }
    });

    function beginEdit(message, prompt) {
        // Keep the original nodes, including drafts and proposal state, until the new branch succeeds.
        const previous = document.createDocumentFragment();
        const oldScroll = messages.scrollTop;
        while (message.nextElementSibling) previous.append(message.nextElementSibling);
        previous.prepend(message);
        const revised = appendMessage('user', prompt);
        showThinking();
        scrollToLatest();
        return {
            complete(data) {
                const user = data.user_message;
                setMessageIdentity(revised, user.id);
                revised.dataset.branchId = user.branch_id;
                const nav = revised.querySelector('[data-ai-version-nav]');
                nav.hidden = user.revision_count <= 1;
                nav.querySelector('[data-ai-version-counter]').textContent = user.revision_index + ' / ' + user.revision_count;
                const index = user.revision_index - 1;
                nav.querySelectorAll('[data-ai-version-branch]').forEach((button, i) => {
                    const branch = user.versions[index + (i === 0 ? -1 : 1)]?.branch_id;
                    button.dataset.aiVersionBranch = branch ?? '';
                    button.disabled = !branch;
                });
                removeThinking();
                appendMessage('assistant', data.reply, data.proposals ?? [], data.reply_html ?? null, {
                    id: data.assistant_message.id, branchId: data.active_branch_id, run: data.run,
                });
            },
            restore() {
                clearReplyPreview();
                removeThinking();
                revised.remove();
                scroller.preservePosition(() => list.append(previous));
                messages.scrollTop = oldScroll;
                turnNavigator.refresh();
            },
        };
    }

    initMessageInteractions(root, {
        isBusy: owner => busy || stopping || pendingTurns.isBlocked(owner),
        setBusy: value => { busy = value; resize(); },
        refresh: resize,
        onRunStatus: onComposerRunStatus,
        beginEdit,
        pendingTurns,
        thinking,
        getSessionId: () => sessionId,
    });
    initEarlierMessages(root, list, scroller, () => turnNavigator.refresh());

    const dialog = root.querySelector('[data-ai-settings]');
    const backgrounds = root.querySelector('[data-ai-background-options]');
    if (backgrounds) {
        const key = 'polylife.ai.background.' + root.dataset.modePreferenceScope;
        let saved = root.dataset.aiBackground;
        try {
            const stored = localStorage.getItem(key);
            if (['dots', 'grid', 'plain'].includes(stored)) saved = stored;
        } catch { /* Use the default in restricted browsers. */ }
        const restoreBackground = () => {
            root.dataset.aiBackground = saved;
            backgrounds.querySelector('input[value="' + saved + '"]').checked = true;
        };
        restoreBackground();
        backgrounds.addEventListener('change', event => {
            root.dataset.aiBackground = event.target.value;
        });
        backgrounds.form.addEventListener('submit', () => {
            saved = root.dataset.aiBackground;
            try {
                localStorage.setItem(key, saved);
            } catch { /* Keep the settings form usable when storage is blocked. */ }
        });
        dialog.addEventListener('close', restoreBackground);
    }
    let opener;
    document.querySelectorAll('[data-ai-settings-open]').forEach(button => {
        button.addEventListener('click', () => {
            opener = button;
            document.dispatchEvent(new Event('sidebar:close'));
            dialog.showModal();
        });
    });
    dialog.querySelectorAll('[data-ai-settings-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', event => {
        const bounds = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom)) dialog.close();
    });
    dialog.addEventListener('close', () => {
        const sidebarOpen = document.body.classList.contains('sidebar-open');
        const hiddenInSidebar = opener?.closest('#app-sidebar') && !window.matchMedia('(min-width: 1025px)').matches && !sidebarOpen;
        const target = opener && !hiddenInSidebar ? opener : root.querySelector('[data-ai-settings-open]');
        target?.focus({ preventScroll: true });
    });
    if (dialog.hasAttribute('data-has-errors')) dialog.showModal();
    initProposals(root, {
        onConfirmed: (acknowledgement, card) => {
            const container = card.closest('.ai-message-body')?.querySelector('[data-action-acknowledgements]');
            if (!container) return;

            const continuation = document.createElement('p');
            continuation.className = 'ai-action-acknowledgement';
            continuation.textContent = acknowledgement;
            container.append(continuation);
            scroller.refresh();
        },
    });
    initCodeArtifacts(root);
    resize();
    scrollToLatest();

    const resumedRunId = Number(root.dataset.activeRunId) || null;
    if (resumedRunId) {
        void resumeActiveRun(resumedRunId);
    }

    async function resumeActiveRun(runId) {
        const pendingMessage = root.dataset.activeRunMessageId
            ? list.querySelector(`[data-message-id="${root.dataset.activeRunMessageId}"]`)
            : null;
        const pendingPrompt = root.dataset.activeRunPrompt ?? '';
        const retryRequest = new PendingAiTurn(null, pendingPrompt, sessionId, { run_id: runId, session_id: sessionId });
        retryRequest.message = pendingMessage;
        pendingTurns.set(form, retryRequest);
        busy = true;
        input.readOnly = true;
        form.setAttribute('aria-busy', 'true');
        showThinking();
        resize();
        scrollToLatest();

        try {
            const completed = await waitForRun(root, runId, onComposerRunStatus);
            removeThinking();
            appendMessage('assistant', completed.reply, completed.proposals ?? [], completed.reply_html ?? null, {
                id: completed.assistant_message?.id,
                branchId: completed.active_branch_id,
                run: completed.run,
            });
            pendingTurns.delete(form);
        } catch (exception) {
            clearReplyPreview();
            removeThinking();
            if (isDefinitiveFailure(exception, true)) {
                pendingTurns.delete(form);
                pendingMessage?.remove();
                turnNavigator.refresh();
            }
            input.value = pendingPrompt;
            if (exception.name !== 'AbortError') {
                showError(`${exception.message} Draft tetap tersedia.`);
            }
        } finally {
            busy = false;
            input.readOnly = false;
            form.setAttribute('aria-busy', 'false');
            resize();
            scroller.refresh();
        }
    }
}

function setMessageIdentity(message, id) {
    message.dataset.messageId = id;
    const input = message.querySelector('[data-ai-edit-input]');
    const label = message.querySelector('label[for]');
    if (input && label) {
        input.id = `ai-edit-${id}`;
        label.htmlFor = input.id;
    }
}

function appendProcess(message, run) {
    if (!run?.steps?.length) return;

    message.querySelector('.ai-message-mark')?.classList.add('ai-message-mark-process');

    const details = document.createElement('details');
    details.className = 'ai-process';
    details.dataset.aiProcess = '';
    const seconds = Math.max(1, Math.ceil((run.duration_ms ?? 0) / 1000));
    details.innerHTML = `<summary><span></span><svg class="ai-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></summary><ol class="ai-process-steps"></ol>`;
    const scriptCount = run.steps.filter(step => step.execution_mode === 'client_script').length;
    const failedScriptCount = run.steps.filter(step => step.execution_mode === 'client_script' && step.status === 'failed').length;
    details.querySelector('summary span').textContent = `Proses AI · ${seconds} dtk${scriptCount ? ` · ${scriptCount} skrip` : ''}${failedScriptCount ? ` · ${failedScriptCount} gagal` : ''}`;
    const steps = details.querySelector('ol');
    run.steps.forEach(step => {
        const item = document.createElement('li');
        item.className = `ai-process-step ai-process-step-${step.kind}`;
        item.dataset.status = step.status;
        const mark = document.createElement('span');
        mark.className = 'ai-process-step-mark';
        if (step.kind === 'tool_call') {
            const selector = step.execution_mode === 'client_script' ? '[data-ai-terminal-icon-template]' : '[data-ai-tool-icon-template]';
            const icon = message.closest('[data-ai-workspace]')?.querySelector(selector)
                ?? document.querySelector(selector);
            if (icon) mark.append(icon.content.firstElementChild.cloneNode(true));
        }
        const copy = document.createElement('div');
        const label = document.createElement('strong');
        label.textContent = step.label;
        copy.append(label);
        if (step.client_computation) {
            const detail = document.createElement('details');
            detail.className = 'ai-client-computation';
            const summary = document.createElement('summary');
            summary.textContent = step.client_computation.failure_message
                ? 'Skrip dan detail kegagalan' : 'Skrip dan hasil lokal · belum terverifikasi independen';
            const code = document.createElement('pre');
            code.textContent = `${step.client_computation.source}\n\nInput:\n${JSON.stringify(step.client_computation.inputs, null, 2)}\n\nHasil:\n${JSON.stringify(step.client_computation.result, null, 2)}`;
            detail.append(summary);
            if (step.client_computation.failure_message) {
                const error = document.createElement('p');
                error.className = 'ai-client-computation-error';
                error.setAttribute('role', 'status');
                error.textContent = step.client_computation.failure_message;
                detail.append(error);
            }
            const description = document.createElement('p');
            description.className = 'ai-client-computation-description';
            description.textContent = `Maksud perhitungan: ${step.client_computation.description ?? ''}`;
            detail.append(description, code);
            copy.append(detail);
        }
        const meta = document.createElement('small');
        const type = step.kind === 'tool_call' ? 'Aktivitas alat' : 'Pemrosesan AI';
        const duration = step.duration_ms === null ? '' : ` · ${Math.max(1, Math.round(step.duration_ms / 1000))} dtk`;
        meta.textContent = `${type}${duration} · ${step.status === 'failed' ? 'Gagal' : 'Selesai'}`;
        copy.append(meta);
        item.append(mark, copy);
        steps.append(item);
    });
    message.querySelector('.ai-message-body').prepend(details);
}

function initMessageInteractions(root, state) {
    const pendingTurns = state.pendingTurns;
    const copyTimers = new WeakMap();
    root.addEventListener('click', async event => {
        const copy = event.target.closest('[data-ai-copy-message]');
        if (copy) {
            const message = copy.closest('.ai-message');
            try {
                await copyText(message.dataset.replySource ?? message.querySelector('[data-message-text]').textContent);
                copy.dataset.result = 'success';
                copy.title = 'Pesan tersalin';
            } catch {
                copy.dataset.result = 'error';
                copy.title = 'Gagal menyalin. Pilih teks dan salin secara manual.';
            }
            const status = copy.querySelector('[role="status"]');
            status.textContent = copy.title;
            clearTimeout(copyTimers.get(copy));
            copyTimers.set(copy, setTimeout(() => {
                delete copy.dataset.result;
                status.textContent = '';
                copy.title = copy.getAttribute('aria-label');
            }, 1800));
            return;
        }

        const message = event.target.closest('.ai-message-user');
        if (!message) return;
        if (event.target.closest('[data-ai-edit-open]')) {
            const form = message.querySelector('[data-ai-edit-form]');
            if (state.isBusy(form) || !message.dataset.messageId) return;
            setEditMode(message, true, Boolean(pendingTurns.get(form)));
            return;
        }
        if (event.target.closest('[data-ai-edit-cancel]')) {
            setEditMode(message, false);
            return;
        }

        const versionButton = event.target.closest('[data-ai-version-branch]');
        if (versionButton && versionButton.dataset.aiVersionBranch && !state.isBusy()) {
            await activateBranch(root, versionButton.dataset.aiVersionBranch, versionButton);
        }
    });

    root.addEventListener('input', event => {
        if (event.target.matches('[data-ai-edit-input]')) resizeEditInput(event.target);
    });
    root.addEventListener('keydown', event => {
        if (event.isComposing) return;
        const form = event.target.closest('[data-ai-edit-form]');
        if (!form) return;
        if (event.key === 'Enter' && !event.shiftKey && event.target.matches('[data-ai-edit-input]')
            && window.matchMedia('(pointer: fine)').matches) {
            event.preventDefault();
            if (!event.repeat && event.target.value.trim()) form.requestSubmit();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            setEditMode(form.closest('.ai-message-user'), false);
        }
    });

    root.addEventListener('submit', async event => {
        const form = event.target.closest('[data-ai-edit-form]');
        if (!form) return;
        event.preventDefault();
        const message = form.closest('.ai-message-user');
        const input = form.querySelector('[data-ai-edit-input]');
        const error = form.querySelector('[data-ai-edit-error]');
        const prompt = input.value.trim();
        if (!prompt || state.isBusy(form) || !message.dataset.messageId) return;
        let turn = pendingTurns.get(form);
        if (turn && turn.prompt !== prompt) {
            error.textContent = 'Edit sebelumnya belum diketahui hasilnya. Periksa edit yang sama atau muat ulang sebelum mengubah draft.';
            error.hidden = false;
            return;
        }
        turn ??= new PendingAiTurn(createRequestId(), prompt, null, null, root.dataset.aiResponseMode, state.thinking?.getValue() ?? null);
        pendingTurns.set(form, turn);

        state.setBusy(true);
        form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('button, textarea').forEach(control => { control.disabled = true; });
        error.hidden = true;
        const edit = state.beginEdit(message, prompt);
        try {
            state.thinking?.markSubmitted();
            const url = root.dataset.editUrlTemplate.replace('__MESSAGE__', message.dataset.messageId);
            const accepted = await turn.reconcile(payload => sendJson(url, 'PATCH', {
                message: payload.message, request_id: payload.request_id,
                stream_reply: true,
                ...(payload.response_mode ? { response_mode: payload.response_mode } : {}),
                ...(payload.thinking_effort ? { thinking_effort: payload.thinking_effort } : {}),
                science_client: typeof Worker === 'function' && Boolean(globalThis.crypto?.randomUUID),
            }));
            state.thinking?.confirmSubmitted(turn.thinkingEffort);
            state.refresh();
            const data = await waitForRun(root, accepted.run_id, state.onRunStatus);
            edit.complete(data);
            pendingTurns.delete(form);
        } catch (exception) {
            edit.restore();
            if (exception?.code === 'thinking_effort_not_allowed') {
                state.thinking?.rejectEntitlement(exception.message);
            } else {
                state.thinking?.restorePending();
            }
            if (isDefinitiveFailure(exception, Boolean(turn.accepted || turn.uncertain))) pendingTurns.delete(form);
            if (exception.name !== 'AbortError') {
                error.textContent = `${exception.message} Draft edit tetap tersedia.`;
                error.hidden = false;
            }
            form.setAttribute('aria-busy', 'false');
            form.querySelectorAll('button, textarea').forEach(control => { control.disabled = false; });
            input.focus();
        } finally {
            state.setBusy(false);
        }
    });
}

function resizeEditInput(input) {
    input.style.height = 'auto';
    input.style.height = input.scrollHeight + 'px';
    input.form.querySelector('[data-ai-edit-save]').disabled = !input.value.trim();
}

function setEditMode(message, editing, preserveDraft = false) {
    const text = message.querySelector('[data-message-text]');
    const form = message.querySelector('[data-ai-edit-form]');
    const actions = message.querySelector('[data-ai-message-actions]');
    const input = form.querySelector('[data-ai-edit-input]');
    if (editing && !preserveDraft) input.value = text.textContent;
    text.hidden = editing;
    form.hidden = !editing;
    actions.hidden = editing;
    if (editing) {
        resizeEditInput(input);
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
    } else {
        message.querySelector('[data-ai-edit-open]')?.focus();
    }
}

async function activateBranch(root, branchId, button) {
    button.disabled = true;
    try {
        const url = root.dataset.activateBranchUrlTemplate.replace('__BRANCH__', branchId);
        const data = await postJson(url, {});
        window.location.assign(data.url);
    } catch (exception) {
        const error = root.querySelector('[data-ai-error]');
        const text = error.querySelector('[data-ai-error-text]') ?? error;
        text.textContent = exception.message;
        error.hidden = false;
        button.disabled = false;
    }
}

function initEarlierMessages(root, list, scroller, onLoaded = () => {}) {
    list.addEventListener('click', async event => {
        const button = event.target.closest('[data-ai-load-earlier]');
        if (!button) return;
        const firstMessage = list.querySelector('.ai-message[data-message-id]');
        if (!firstMessage || !root.dataset.sessionId) return;
        button.disabled = true;
        button.textContent = 'Memuat percakapan sebelumnya…';
        try {
            const url = new URL(root.dataset.messagesUrlTemplate.replace('__SESSION__', root.dataset.sessionId), window.location.origin);
            url.searchParams.set('before', firstMessage.dataset.messageId);
            const data = await fetch(url, { headers: { Accept: 'application/json' } }).then(async response => {
                const payload = await response.json();
                if (!response.ok) throw new Error(payload.message || 'Riwayat sebelumnya gagal dimuat.');
                return payload;
            });
            scroller.preservePosition(() => {
                button.insertAdjacentHTML('afterend', data.html);
                if (data.has_more) {
                    button.disabled = false;
                    button.textContent = 'Muat percakapan sebelumnya';
                } else {
                    button.remove();
                }
            });
            onLoaded();
        } catch (exception) {
            button.disabled = false;
            button.textContent = 'Coba muat lagi';
            const error = root.querySelector('[data-ai-error]');
            const text = error.querySelector('[data-ai-error-text]') ?? error;
            text.textContent = exception.message;
            error.hidden = false;
        }
    });
}

async function waitForRun(root, runId, onStatus = () => {}) {
    const url = root.dataset.runUrlTemplate.replace('__RUN__', runId);
    const science = new ScienceCoordinator({ tier1Enabled: root.dataset.scienceTier1Enabled === 'true',
        autoExecute: root.dataset.scienceClientAutoExecute === 'true',
        requestApproval: (claim, signal) => requestClientApproval(root, claim, signal) });
    const connection = new AbortController();
    const dispose = () => {
        connection.abort();
        science.dispose();
    };
    // Release browser compute on the server acknowledgement, not the next poll.
    const cancelled = event => { if (event.detail?.runId === runId) dispose(); };
    root.addEventListener('ai:run-cancelled', cancelled);
    globalThis.addEventListener('pagehide', dispose, { once: true });
    try {
        return await observeAiRun(url, { signal: connection.signal, onStatus, onProgress: data => {
            science.observe(data.science_execution);
            const activeStep = data.steps?.at(-1);
            const mark = root.querySelector('[data-ai-thinking-indicator] .ai-message-mark');
            const executionMode = activeStep?.execution_mode === 'client_script' ? 'client_script' : 'normal';
            if (mark && mark.dataset.executionMode !== executionMode) {
                const icon = executionMode === 'client_script'
                    ? root.querySelector('[data-ai-terminal-icon-template]')?.content.firstElementChild
                    : root.querySelector('[data-ai-thinking-template]')?.content.querySelector('.ai-icon');
                if (icon) mark.replaceChildren(icon.cloneNode(true));
                mark.dataset.executionMode = executionMode;
            }
            const thinkingCopy = root.querySelector('[data-ai-thinking-indicator] [data-ai-thinking-copy]');
            if (thinkingCopy) {
                thinkingCopy.textContent = data.phase === 'queued'
                    ? 'Menunggu proses AI'
                    : activeStep?.kind === 'tool_call'
                        ? activeStep.label
                        : 'Memproses permintaan';
            }
        } });
    } finally {
        root.removeEventListener('ai:run-cancelled', cancelled);
        globalThis.removeEventListener('pagehide', dispose);
        science.dispose();
    }
}

function initSettingsEffortSlider(root) {
    const control = root.querySelector('[data-ai-settings-effort]');
    if (!control) return;
    const slider = control.querySelector('[data-ai-settings-effort-slider]');
    const label = control.querySelector('[data-ai-settings-effort-label]');
    const options = [...control.querySelectorAll('input[name="thinking_effort"]')];
    let previous = Number(slider.value);
    slider.addEventListener('input', () => {
        const index = Number(slider.value);
        if (!options[index]) return;
        animateEffortSlider(slider, previous, index, options.length);
        previous = index;
        options.forEach((option, position) => { option.checked = position === index; });
        label.textContent = options[index].closest('label').querySelector('strong').textContent;
        slider.setAttribute('aria-valuetext', label.textContent);
    });
}

function triggerComposerIntroGlow(form) {
    if (!form) return;
    let timer = null;
    const clear = () => {
        globalThis.clearTimeout(timer);
        timer = null;
        form.classList.remove('ai-composer-intro');
    };
    const start = () => {
        clear();
        // Wait for the initial paint so the opening glow never drops its first frames.
        form.classList.add('ai-composer-intro');
        timer = globalThis.setTimeout(clear, 1080);
    };
    if (typeof globalThis.requestAnimationFrame === 'function') {
        globalThis.requestAnimationFrame(() => globalThis.requestAnimationFrame(start));
    } else {
        start();
    }
}

function initThinkingControl(root) {
    const noop = {
        getValue: () => root.dataset.aiThinkingEffort || null,
        markSubmitted: () => {},
        confirmSubmitted: () => {},
        restorePending: () => {},
        rejectEntitlement: () => {},
    };
    const control = root.querySelector('[data-ai-thinking]');
    if (!control) return noop;

    const summary = control.querySelector('summary');
    const popover = control.querySelector('.ai-thinking-popover');
    const label = control.querySelector('[data-ai-thinking-label]');
    const status = control.querySelector('[data-ai-thinking-status]');
    const options = [...control.querySelectorAll('[data-ai-thinking-option]')];
    const slider = control.querySelector('[data-ai-effort-slider]');
    const preview = control.querySelector('[data-ai-effort-preview]');
    const scope = root.dataset.modePreferenceScope;
    const allowedValues = options.map(option => option.value);
    let saving = false;
    let dragging = false;
    let paintedIndex = null;

    const optionLabel = value => {
        const match = options.find(item => item.value === value);
        return match?.closest('label')?.querySelector('strong')?.textContent ?? value;
    };
    const applyDisplayLabel = value => {
        const text = optionLabel(value);
        if (label) label.textContent = text;
        summary?.setAttribute('aria-label', `Atur tingkat thinking, saat ini ${text}`);
    };
    const syncActiveGlow = () => {
        popover?.classList.toggle('ai-thinking-active', dragging || saving);
    };
    const endDrag = () => {
        if (!dragging) return;
        dragging = false;
        syncActiveGlow();
    };
    control.addEventListener('toggle', () => {
        if (!control.open) {
            dragging = false;
            syncActiveGlow();
        }
    });

    const paintSlider = index => {
        if (!slider || !options[index]) return;
        animateEffortSlider(slider, paintedIndex, index, options.length);
        paintedIndex = index;
        const text = options[index].closest('label').querySelector('strong').textContent;
        slider.value = String(index);
        slider.style.setProperty('--ai-effort-progress', `${index / (options.length - 1) * 100}%`);
        slider.setAttribute('aria-valuetext', text);
        preview.textContent = text;
    };

    const syncSelection = value => {
        root.dataset.aiThinkingEffort = value;
        root.querySelectorAll('input[name="thinking_effort"]').forEach(input => {
            input.checked = input.value === value;
        });
        paintSlider(options.findIndex(option => option.value === value));
        applyDisplayLabel(value);
    };

    const setStatus = (text, isError = false) => {
        if (!status) return;
        if (isError) status.dataset.error = 'true';
        else status.removeAttribute('data-error');
        status.textContent = text;
    };

    const sync = createThinkingSync({
        storageKey: scope ? `polylife.ai.thinking.${scope}` : null,
        initialValue: control.dataset.currentEffort,
        maxAllowedValues: allowedValues,
        syncUrl: root.dataset.thinkingUrl || '',
        getCsrfToken: () => document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        sendPatch: async (url, value, signal) => {
            saving = true;
            syncActiveGlow();
            control.setAttribute('aria-busy', 'true');
            try {
                return await sendJson(url, 'PATCH', { thinking_effort: value }, { signal });
            } finally {
                saving = false;
                syncActiveGlow();
                control.setAttribute('aria-busy', 'false');
            }
        },
        sendBeacon: (url, value, csrfToken) => {
            if (!globalThis.navigator?.sendBeacon || !csrfToken) return false;
            const payload = new FormData();
            payload.append('_token', csrfToken);
            payload.append('_method', 'PATCH');
            payload.append('thinking_effort', value);
            return globalThis.navigator.sendBeacon(url, payload);
        },
        onStatus: text => setStatus(text, false),
        onSaved: data => {
            if (data?.thinking_effort) control.dataset.currentEffort = data.thinking_effort;
            setStatus('Pilihan tersimpan.', false);
        },
        onRevert: (fallbackValue, message) => {
            control.dataset.currentEffort = fallbackValue;
            syncSelection(fallbackValue);
            setStatus(message || 'Pilihan penalaran tidak tersedia untuk paketmu.', true);
        },
        onError: message => setStatus(message, true),
    });

    syncSelection(sync.getValue());

    slider?.addEventListener('pointerdown', () => {
        dragging = true;
        syncActiveGlow();
    });
    slider?.addEventListener('input', () => {
        const index = Number(slider.value);
        paintSlider(index);
        if (options[index]) {
            const value = options[index].value;
            root.dataset.aiThinkingEffort = value;
            applyDisplayLabel(value);
        }
        syncActiveGlow();
    });
    slider?.addEventListener('blur', endDrag);
    slider?.addEventListener('lostpointercapture', endDrag);
    document.addEventListener('pointerup', endDrag);
    document.addEventListener('pointercancel', endDrag);
    slider?.addEventListener('change', () => {
        const option = options[Number(slider.value)];
        if (!option) {
            endDrag();
            return;
        }
        option.checked = true;
        option.dispatchEvent(new Event('change'));
        endDrag();
    });

    options.forEach(option => option.addEventListener('change', () => {
        if (!option.checked) return;
        syncSelection(option.value);
        sync.select(option.value);
    }));

    const flushOnLeave = () => {
        sync.flushBeacon();
    };
    globalThis.addEventListener('pagehide', flushOnLeave);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') flushOnLeave();
    });
    root.querySelector('[data-ai-settings] form')?.addEventListener('submit', () => {
        sync.clearLocal();
    });

    document.addEventListener('click', event => {
        if (control.open && !control.contains(event.target)) control.removeAttribute('open');
    });
    control.addEventListener('keydown', event => {
        if (event.key === 'Escape' && control.open) {
            event.preventDefault();
            control.removeAttribute('open');
            summary.focus();
        }
    });

    return {
        getValue: () => sync.getValue(),
        markSubmitted: () => sync.markSubmitted(),
        confirmSubmitted: sentValue => {
            sync.confirmSubmitted(sentValue);
            control.dataset.currentEffort = sync.getLastSyncedValue();
        },
        restorePending: () => sync.restorePending(),
        rejectEntitlement: message => sync.rejectEntitlement(message),
    };
}

function initTokenCounter(root, input) {
    const counter = root.querySelector('[data-ai-token-counter]');
    if (!counter) return { update: () => {}, updateDraft: () => {} };
    const cost = counter.dataset.costProfile ? initTokenCost(counter) : null;

    const trigger = counter.querySelector('[data-ai-token-trigger]');
    const popover = counter.querySelector('[data-ai-token-popover]');
    const inEl = counter.querySelector('[data-ai-token-in]');
    const outEl = counter.querySelector('[data-ai-token-out]');
    const detailIn = counter.querySelector('[data-ai-token-detail-in]');
    const detailOut = counter.querySelector('[data-ai-token-detail-out]');
    const detailTotal = counter.querySelector('[data-ai-token-detail-total]');
    const sessionTotalEl = counter.querySelector('[data-ai-token-session-total]');
    const draftRow = counter.querySelector('[data-ai-token-draft-row]');
    const draftEstimate = counter.querySelector('[data-ai-token-draft-estimate]');

    const togglePopover = show => {
        const isOpen = show ?? popover?.hasAttribute('hidden');
        if (isOpen) {
            popover?.removeAttribute('hidden');
            counter.setAttribute('data-open', 'true');
            trigger?.setAttribute('aria-expanded', 'true');
        } else {
            popover?.setAttribute('hidden', '');
            counter.removeAttribute('data-open');
            trigger?.setAttribute('aria-expanded', 'false');
        }
    };

    trigger?.addEventListener('click', event => {
        event.stopPropagation();
        togglePopover();
    });

    document.addEventListener('click', event => {
        if (popover && !popover.hasAttribute('hidden') && !counter.contains(event.target)) {
            togglePopover(false);
        }
    });

    counter.addEventListener('keydown', event => {
        if (event.key === 'Escape' && popover && !popover.hasAttribute('hidden')) {
            event.preventDefault();
            togglePopover(false);
            trigger?.focus();
        }
    });

    const updateDraft = () => {
        if (!draftRow || !draftEstimate) return;
        const value = input?.value.trim() ?? '';
        draftRow.hidden = !value;
        draftEstimate.textContent = value ? `~${Math.max(1, Math.ceil(value.length / 3.5))} tok` : '';
    };
    input?.addEventListener('input', updateDraft);
    updateDraft();

    const update = (tokens, sessionTokens) => {
        if (tokens) {
            counter.dataset.latestPrompt = tokens.prompt ?? 0;
            counter.dataset.latestCompletion = tokens.completion ?? 0;
            counter.dataset.latestTotal = tokens.total ?? 0;
            counter.dataset.latestStatus = tokens.status ?? 'unknown';
            const display = tokenDisplay(tokens);
            if (detailIn) detailIn.textContent = display.prompt;
            if (detailOut) detailOut.textContent = display.completion;
            if (detailTotal) detailTotal.textContent = display.total;
            const label = counter.querySelector('[data-ai-token-measurement]');
            if (label) label.textContent = display.label;
        }
        // Server totals are authoritative; observing the same run twice never adds twice.
        if (sessionTokens) {
            counter.dataset.sessionPrompt = sessionTokens.prompt ?? 0;
            counter.dataset.sessionCompletion = sessionTokens.completion ?? 0;
            counter.dataset.sessionTotal = sessionTokens.total ?? 0;
            counter.dataset.sessionStatus = sessionTokens.status ?? 'unknown';
            const display = tokenDisplay(sessionTokens);
            if (inEl) inEl.textContent = `${display.prompt} in`;
            if (outEl) outEl.textContent = `${display.completion} out`;
            if (sessionTotalEl) sessionTotalEl.textContent = `${display.total} tok`;
        }
        cost?.update(tokens, sessionTokens);
        updateDraft();
    };

    return { update, updateDraft };
}
