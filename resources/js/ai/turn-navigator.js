export const DEFAULT_MIN_TURNS = 3;
export const DEFAULT_INITIAL_VISIBLE_DOTS = 14;
export const DEFAULT_PILL_BATCH = 8;
export const DEFAULT_MAX_PILLS = 3;
export const DEFAULT_SCROLL_DURATION_MS = 280;

/**
 * Partition older hidden turns into vertical pills stacked above visible dots.
 * Newly expanded batches reveal directly at the top of the visible dots section.
 */
export function buildTurnRailModel(total, visibleCount, options = {}) {
    const pillBatch = Math.max(1, options.pillBatch ?? DEFAULT_PILL_BATCH);
    const maxPills = Math.max(1, options.maxPills ?? DEFAULT_MAX_PILLS);
    const safeTotal = Math.max(0, Math.floor(total));
    if (safeTotal === 0) {
        return { pills: [], dots: [], hiddenCount: 0, visibleStart: 0 };
    }

    const clampedVisible = Math.max(0, Math.min(safeTotal, Math.floor(visibleCount)));
    const hiddenCount = safeTotal - clampedVisible;
    const pills = [];

    if (hiddenCount > 0) {
        const pillCount = Math.min(maxPills, Math.ceil(hiddenCount / pillBatch));
        const base = Math.floor(hiddenCount / pillCount);
        const remainder = hiddenCount % pillCount;
        let cursor = 0;

        for (let i = 0; i < pillCount; i++) {
            const count = base + (i < remainder ? 1 : 0);
            pills.push({
                index: i,
                start: cursor,
                end: cursor + count - 1,
                count,
            });
            cursor += count;
        }
    }

    const dots = [];
    for (let index = hiddenCount; index < safeTotal; index++) {
        dots.push(index);
    }

    return {
        pills,
        dots,
        hiddenCount,
        visibleStart: hiddenCount,
    };
}

/** Expand one batch upward; avoid leaving a tiny 1-2 turn remnant pill behind. */
export function nextVisibleCount(total, currentVisible, pillBatch = DEFAULT_PILL_BATCH) {
    const safeTotal = Math.max(0, Math.floor(total));
    const safeCurrent = Math.max(0, Math.floor(currentVisible));
    const next = Math.min(safeTotal, safeCurrent + Math.max(1, pillBatch));
    return safeTotal - next <= 2 ? safeTotal : next;
}

/** Format ISO timestamp into compact local time (or short date + time for older days). */
export function formatTurnTime(isoString, now = new Date()) {
    if (!isoString) return '';
    const date = new Date(isoString);
    if (Number.isNaN(date.getTime())) return '';

    const time = new Intl.DateTimeFormat('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    }).format(date).replace('.', ':');

    const sameDay = date.getFullYear() === now.getFullYear()
        && date.getMonth() === now.getMonth()
        && date.getDate() === now.getDate();

    if (sameDay) return time;

    const day = new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
    }).format(date);

    return `${day} · ${time}`;
}

/** Extract clean plain-text preview while skipping hidden MathML and code toolbars. */
export function extractMessagePreview(element, maxLength = 180) {
    if (!element) return '';

    let text = '';
    if (typeof element.cloneNode === 'function' && typeof element.querySelectorAll === 'function') {
        const clone = element.cloneNode(true);
        clone.querySelectorAll?.('.katex-mathml, .ai-code-toolbar, script, style').forEach(node => node.remove());
        text = clone.textContent ?? '';
    } else {
        text = element.textContent ?? '';
    }

    const collapsed = text.replace(/\s+/g, ' ').trim();
    if (collapsed.length <= maxLength) return collapsed;
    return `${collapsed.slice(0, Math.max(0, maxLength - 1)).trimEnd()}…`;
}

/**
 * Interactive turn navigator docked beside the sidebar on desktop viewports.
 */
export function createTurnNavigator({
    nav,
    viewport,
    list,
    minTurns = DEFAULT_MIN_TURNS,
    initialVisible = DEFAULT_INITIAL_VISIBLE_DOTS,
    pillBatch = DEFAULT_PILL_BATCH,
    maxPills = DEFAULT_MAX_PILLS,
    scrollDurationMs = DEFAULT_SCROLL_DURATION_MS,
} = {}) {
    if (!nav || !viewport || !list) {
        return {
            refresh() {},
            scrollToTurn() {},
            dispose() {},
        };
    }

    const track = nav.querySelector('[data-ai-turn-track]');
    const tooltip = nav.querySelector('[data-ai-turn-tooltip]');
    const tooltipTitle = nav.querySelector('[data-ai-turn-tooltip-title]');
    const tooltipExcerpt = nav.querySelector('[data-ai-turn-tooltip-excerpt]');
    const tooltipIndex = nav.querySelector('[data-ai-turn-tooltip-index]');
    const tooltipTime = nav.querySelector('[data-ai-turn-tooltip-time]');

    if (!track || !tooltip || !tooltipTitle || !tooltipExcerpt || !tooltipIndex || !tooltipTime) {
        return {
            refresh() {},
            scrollToTurn() {},
            dispose() {},
        };
    }

    let turns = [];
    let model = { pills: [], dots: [], hiddenCount: 0, visibleStart: 0 };
    let visibleCount = initialVisible;
    let userExpanded = false;
    let activeTurnIndex = -1;
    let hoveredTarget = null;
    let disposed = false;
    let scrollSpyFrame = null;
    let jumpFrame = null;
    let highlightTimer = null;
    let lastHighlighted = null;
    let revealRange = null;
    let lastTurnCount = 0;
    let firstTurnEl = null;

    const prefersReducedMotion = () =>
        Boolean(globalThis.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);

    const collectTurns = () => {
        const children = [...list.querySelectorAll(':scope > .ai-message')];
        const collected = [];
        for (const el of children) {
            if (el.classList.contains('ai-message-user')) {
                collected.push({
                    userEl: el,
                    assistantEl: null,
                    timeIso: el.dataset?.messageTime ?? '',
                });
            } else if (
                el.classList.contains('ai-message-assistant')
                && !el.classList.contains('ai-thinking-indicator')
                && collected.length > 0
                && !collected[collected.length - 1].assistantEl
            ) {
                collected[collected.length - 1].assistantEl = el;
            }
        }
        return collected;
    };

    const hideTooltip = () => {
        hoveredTarget = null;
        tooltip.hidden = true;
    };

    const positionTooltip = anchorEl => {
        if (!anchorEl || typeof anchorEl.getBoundingClientRect !== 'function') return;
        const navRect = nav.getBoundingClientRect();
        const anchorRect = anchorEl.getBoundingClientRect();
        const tooltipHeight = tooltip.offsetHeight || 96;
        const stageRect = nav.parentElement?.getBoundingClientRect?.() ?? navRect;

        const desiredCenter = anchorRect.top + anchorRect.height / 2 - navRect.top;
        let top = desiredCenter - tooltipHeight / 2;

        // Clamp inside the message stage so the tooltip never overlaps the header or composer.
        const minTop = stageRect.top - navRect.top + 8;
        const maxTop = stageRect.bottom - navRect.top - tooltipHeight - 8;
        if (maxTop >= minTop) {
            top = Math.max(minTop, Math.min(maxTop, top));
        }

        tooltip.style.top = `${Math.round(top)}px`;
    };

    const showDotTooltip = (index, anchorEl) => {
        const turn = turns[index];
        if (!turn) return;
        hoveredTarget = anchorEl;

        const promptText = extractMessagePreview(
            turn.userEl.querySelector('[data-message-text]'),
            120,
        ) || `Pesan #${index + 1}`;
        const replyText = turn.assistantEl
            ? extractMessagePreview(turn.assistantEl.querySelector('[data-message-text]'), 180)
            : '';

        tooltipTitle.textContent = promptText;
        tooltipExcerpt.textContent = replyText;
        tooltipExcerpt.hidden = !replyText;
        tooltipIndex.textContent = `${index + 1} dari ${turns.length}`;
        tooltipTime.textContent = formatTurnTime(turn.timeIso);
        tooltip.hidden = false;
        positionTooltip(anchorEl);
    };

    const showPillTooltip = (pill, anchorEl) => {
        hoveredTarget = anchorEl;
        const firstPrompt = extractMessagePreview(
            turns[pill.start]?.userEl.querySelector('[data-message-text]'),
            90,
        );
        const revealCount = Math.min(model.hiddenCount, pillBatch);

        tooltipTitle.textContent = `Buka ${revealCount} pesan sebelumnya`;
        tooltipExcerpt.textContent = firstPrompt
            ? `Pesan ${pill.start + 1}–${pill.end + 1}: ${firstPrompt}`
            : `Tampilkan pesan ${pill.start + 1}–${pill.end + 1} di bagian atas.`;
        tooltipExcerpt.hidden = false;
        tooltipIndex.textContent = `${model.hiddenCount} tersembunyi`;
        tooltipTime.textContent = `${turns.length} total`;
        tooltip.hidden = false;
        positionTooltip(anchorEl);
    };

    const syncActiveClasses = () => {
        track.querySelectorAll('.ai-turn-dot').forEach(dot => {
            const idx = Number(dot.dataset.turnIndex);
            const active = idx === activeTurnIndex;
            dot.classList.toggle('is-active', active);
            if (active) dot.setAttribute('aria-current', 'true');
            else dot.removeAttribute('aria-current');
        });
        track.querySelectorAll('.ai-turn-pill').forEach(pillEl => {
            const start = Number(pillEl.dataset.pillStart);
            const end = Number(pillEl.dataset.pillEnd);
            const active = activeTurnIndex >= start && activeTurnIndex <= end;
            pillEl.classList.toggle('is-active', active);
            if (active) pillEl.setAttribute('aria-current', 'true');
            else pillEl.removeAttribute('aria-current');
        });
    };

    const updateActiveTurn = () => {
        if (disposed || turns.length === 0) return;

        const maxScroll = Math.max(0, viewport.scrollHeight - viewport.clientHeight);
        if (maxScroll > 0 && maxScroll - viewport.scrollTop <= 64) {
            if (activeTurnIndex !== turns.length - 1) {
                activeTurnIndex = turns.length - 1;
                syncActiveClasses();
            }
            return;
        }

        const vpRect = viewport.getBoundingClientRect();
        const probeY = vpRect.top + Math.min(200, viewport.clientHeight * 0.32);
        let nextActive = 0;

        for (let i = 0; i < turns.length; i++) {
            const rect = turns[i].userEl.getBoundingClientRect();
            if (rect.top <= probeY) {
                nextActive = i;
            } else {
                break;
            }
        }

        if (nextActive !== activeTurnIndex) {
            activeTurnIndex = nextActive;
            syncActiveClasses();
        }
    };

    const scheduleScrollSpy = () => {
        if (disposed || scrollSpyFrame !== null) return;
        if (typeof globalThis.requestAnimationFrame !== 'function') {
            updateActiveTurn();
            return;
        }
        scrollSpyFrame = globalThis.requestAnimationFrame(() => {
            scrollSpyFrame = null;
            updateActiveTurn();
        });
    };

    const cancelJumpAnimation = () => {
        if (jumpFrame !== null) {
            globalThis.cancelAnimationFrame?.(jumpFrame);
            jumpFrame = null;
        }
    };

    const highlightMessage = userEl => {
        if (lastHighlighted) {
            lastHighlighted.classList.remove('ai-message-jump-highlight');
        }
        globalThis.clearTimeout(highlightTimer);
        if (!userEl || prefersReducedMotion()) return;
        // Force reflow so re-clicking the same dot replays the pulse cleanly.
        userEl.classList.remove('ai-message-jump-highlight');
        void userEl.offsetWidth;
        userEl.classList.add('ai-message-jump-highlight');
        lastHighlighted = userEl;
        highlightTimer = globalThis.setTimeout(() => {
            userEl.classList.remove('ai-message-jump-highlight');
            if (lastHighlighted === userEl) lastHighlighted = null;
        }, 950);
    };

    const scrollToTurn = index => {
        const turn = turns[index];
        if (!turn) return;

        cancelJumpAnimation();
        activeTurnIndex = index;
        syncActiveClasses();

        const vpRect = viewport.getBoundingClientRect();
        const elRect = turn.userEl.getBoundingClientRect();
        const maxScroll = Math.max(0, viewport.scrollHeight - viewport.clientHeight);
        const targetTop = Math.max(0, Math.min(maxScroll, viewport.scrollTop + elRect.top - vpRect.top - 16));
        const startTop = viewport.scrollTop;
        const delta = targetTop - startTop;

        highlightMessage(turn.userEl);

        if (
            Math.abs(delta) < 2
            || prefersReducedMotion()
            || typeof globalThis.requestAnimationFrame !== 'function'
            || typeof globalThis.performance?.now !== 'function'
        ) {
            viewport.scrollTop = targetTop;
            return;
        }

        const startTime = globalThis.performance.now();
        const step = now => {
            if (disposed) {
                jumpFrame = null;
                return;
            }
            const progress = Math.min(1, (now - startTime) / scrollDurationMs);
            const eased = 1 - (1 - progress) ** 3;
            viewport.scrollTop = startTop + delta * eased;
            if (progress < 1) {
                jumpFrame = globalThis.requestAnimationFrame(step);
            } else {
                jumpFrame = null;
            }
        };
        jumpFrame = globalThis.requestAnimationFrame(step);
    };

    const renderRail = () => {
        model = buildTurnRailModel(turns.length, visibleCount, { pillBatch, maxPills });
        nav.hidden = turns.length < minTurns;
        if (turns.length < minTurns) {
            track.replaceChildren();
            hideTooltip();
            return;
        }

        const fragment = document.createDocumentFragment();

        for (const pill of model.pills) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ai-turn-pill';
            btn.dataset.pillIndex = String(pill.index);
            btn.dataset.pillStart = String(pill.start);
            btn.dataset.pillEnd = String(pill.end);
            btn.setAttribute(
                'aria-label',
                `Buka ${Math.min(model.hiddenCount, pillBatch)} pesan sebelumnya (pesan ${pill.start + 1} sampai ${pill.end + 1})`,
            );
            fragment.append(btn);
        }

        for (const index of model.dots) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ai-turn-dot';
            btn.dataset.turnIndex = String(index);
            btn.setAttribute('aria-label', `Lompat ke pesan ${index + 1} dari ${turns.length}`);
            if (revealRange && index >= revealRange.start && index < revealRange.end) {
                btn.dataset.turnDotNew = '';
            }
            fragment.append(btn);
        }

        track.replaceChildren(fragment);
        syncActiveClasses();
        revealRange = null;
    };

    const expandFromPill = () => {
        if (model.hiddenCount <= 0) return;
        const previousVisibleStart = model.visibleStart;
        visibleCount = nextVisibleCount(turns.length, visibleCount, pillBatch);
        userExpanded = true;
        const nextHidden = Math.max(0, turns.length - visibleCount);
        revealRange = { start: nextHidden, end: previousVisibleStart };
        renderRail();
        track.scrollTop = 0;
        hideTooltip();

        // Focus the topmost newly opened dot for smooth keyboard navigation.
        const firstNewDot = track.querySelector(`.ai-turn-dot[data-turn-index="${nextHidden}"]`);
        firstNewDot?.focus({ preventScroll: true });
    };

    const refresh = () => {
        if (disposed) return;
        const nextTurns = collectTurns();
        const delta = nextTurns.length - lastTurnCount;
        const prepended = Boolean(firstTurnEl && nextTurns[0]?.userEl && nextTurns[0].userEl !== firstTurnEl);
        if (lastTurnCount === 0) {
            visibleCount = Math.min(initialVisible, nextTurns.length);
        } else if (delta > 0 && userExpanded && !prepended) {
            visibleCount = Math.min(nextTurns.length, visibleCount + delta);
        } else if (!userExpanded) {
            visibleCount = Math.min(initialVisible, nextTurns.length);
        } else {
            visibleCount = Math.min(visibleCount, nextTurns.length);
        }
        turns = nextTurns;
        lastTurnCount = turns.length;
        firstTurnEl = turns[0]?.userEl ?? null;
        renderRail();
        updateActiveTurn();
    };

    const onTrackClick = event => {
        const dot = event.target.closest('.ai-turn-dot');
        if (dot) {
            scrollToTurn(Number(dot.dataset.turnIndex));
            return;
        }
        const pill = event.target.closest('.ai-turn-pill');
        if (pill) {
            expandFromPill();
        }
    };

    const onTrackHover = event => {
        const dot = event.target.closest('.ai-turn-dot');
        if (dot) {
            showDotTooltip(Number(dot.dataset.turnIndex), dot);
            return;
        }
        const pill = event.target.closest('.ai-turn-pill');
        if (pill) {
            const idx = Number(pill.dataset.pillIndex);
            const pillData = model.pills.find(item => item.index === idx);
            if (pillData) showPillTooltip(pillData, pill);
        }
    };

    const onTrackLeave = () => hideTooltip();

    const onTrackFocusOut = event => {
        if (!track.contains(event.relatedTarget)) hideTooltip();
    };

    const onTrackScroll = () => {
        if (hoveredTarget && !tooltip.hidden) {
            positionTooltip(hoveredTarget);
        }
    };

    const onResize = () => {
        if (hoveredTarget && !tooltip.hidden) {
            positionTooltip(hoveredTarget);
        }
        scheduleScrollSpy();
    };

    const onUserInterrupt = () => cancelJumpAnimation();

    track.addEventListener('click', onTrackClick);
    track.addEventListener('pointerover', onTrackHover);
    track.addEventListener('pointerleave', onTrackLeave);
    track.addEventListener('focusin', onTrackHover);
    track.addEventListener('focusout', onTrackFocusOut);
    track.addEventListener('scroll', onTrackScroll, { passive: true });
    viewport.addEventListener('scroll', scheduleScrollSpy, { passive: true });
    viewport.addEventListener('wheel', onUserInterrupt, { passive: true });
    viewport.addEventListener('touchstart', onUserInterrupt, { passive: true });
    globalThis.addEventListener?.('resize', onResize, { passive: true });

    const dispose = () => {
        if (disposed) return;
        disposed = true;
        cancelJumpAnimation();
        if (scrollSpyFrame !== null) {
            globalThis.cancelAnimationFrame?.(scrollSpyFrame);
            scrollSpyFrame = null;
        }
        globalThis.clearTimeout(highlightTimer);
        track.removeEventListener('click', onTrackClick);
        track.removeEventListener('pointerover', onTrackHover);
        track.removeEventListener('pointerleave', onTrackLeave);
        track.removeEventListener('focusin', onTrackHover);
        track.removeEventListener('focusout', onTrackFocusOut);
        track.removeEventListener('scroll', onTrackScroll);
        viewport.removeEventListener('scroll', scheduleScrollSpy);
        viewport.removeEventListener('wheel', onUserInterrupt);
        viewport.removeEventListener('touchstart', onUserInterrupt);
        globalThis.removeEventListener?.('resize', onResize);
        globalThis.removeEventListener?.('pagehide', onPageHide);
    };

    const onPageHide = event => {
        if (!event.persisted) dispose();
    };
    globalThis.addEventListener?.('pagehide', onPageHide);

    refresh();

    return {
        refresh,
        scrollToTurn,
        dispose,
    };
}
