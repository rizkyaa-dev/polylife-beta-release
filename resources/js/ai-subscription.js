import { initHistory } from './ai/history.js';
import { postJson } from './ai/transport.js';

const root = document.querySelector('[data-ai-subscription-page]');
if (root) {
    initHistory(root.dataset.workspaceUrl || '/workspace/ai');

    const tabButtons = Array.from(root.querySelectorAll('[data-ai-subscription-tab]'));
    const tabPanels = Array.from(root.querySelectorAll('[data-ai-subscription-panel]'));
    const validTabs = new Set(tabButtons.map((btn) => btn.dataset.aiSubscriptionTab).filter(Boolean));

    const setActiveTab = (nextTab, updateUrl = true) => {
        if (!validTabs.has(nextTab)) return;

        tabButtons.forEach((btn) => {
            const isActive = btn.dataset.aiSubscriptionTab === nextTab;
            btn.classList.toggle('is-active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        tabPanels.forEach((panel) => {
            panel.hidden = panel.dataset.aiSubscriptionPanel !== nextTab;
        });

        if (updateUrl) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', nextTab);
            window.history.replaceState(null, '', url);
        }
    };

    const params = new URLSearchParams(window.location.search);
    const requestedTab = params.get('tab');
    const initialTab = validTabs.has(requestedTab)
        ? requestedTab
        : (params.get('order_id') && validTabs.has('riwayat') ? 'riwayat' : 'paket');
    setActiveTab(initialTab, false);

    tabButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            setActiveTab(btn.dataset.aiSubscriptionTab, true);
        });
    });

    root.querySelectorAll('[data-ai-subscription-jump]').forEach((btn) => {
        btn.addEventListener('click', () => {
            setActiveTab(btn.dataset.aiSubscriptionJump, true);
        });
    });

    const resetTabs = Array.from(root.querySelectorAll('[data-reset-view-tab]'));
    const resetPanels = Array.from(root.querySelectorAll('[data-reset-view-panel]'));
    resetTabs.forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.resetViewTab;
            resetTabs.forEach((tabBtn) => {
                const active = tabBtn.dataset.resetViewTab === target;
                tabBtn.classList.toggle('is-active', active);
                tabBtn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            resetPanels.forEach((panel) => {
                panel.hidden = panel.dataset.resetViewPanel !== target;
            });
        });
    });

    const bankClaimInput = root.querySelector('[data-bank-claim-input]');
    const bankClaimBtn = root.querySelector('[data-bank-claim-btn]');
    const bankStatusLabel = root.querySelector('[data-bank-status-label]');
    const checkpointButtons = Array.from(root.querySelectorAll('[data-bank-checkpoint-select]'));
    checkpointButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const type = btn.dataset.bankCheckpointSelect;
            const title = btn.dataset.bankCheckpointTitle;
            if (!type || !bankClaimInput || !bankClaimBtn) return;

            bankClaimInput.value = type;
            if (bankStatusLabel) {
                bankStatusLabel.textContent = title;
            }
            checkpointButtons.forEach((item) => {
                item.classList.toggle('is-selected', item === btn);
            });
        });
    });

    const termsModal = root.querySelector('[data-bank-terms-modal]');
    const termsOpenBtn = root.querySelector('[data-bank-terms-open]');
    const termsCloseButtons = Array.from(root.querySelectorAll('[data-bank-terms-close]'));
    if (termsModal && termsOpenBtn) {
        const closeTerms = () => {
            termsModal.hidden = true;
            termsOpenBtn.focus();
        };
        termsOpenBtn.addEventListener('click', () => {
            termsModal.hidden = false;
        });
        termsCloseButtons.forEach((btn) => btn.addEventListener('click', closeTerms));
        termsModal.addEventListener('click', (event) => {
            if (event.target === termsModal) {
                closeTerms();
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !termsModal.hidden) {
                closeTerms();
            }
        });
    }

    const alertBox = root.querySelector('[data-subscription-alert]');
    const showAlert = (message, isError = false) => {
        if (!alertBox) return;
        alertBox.textContent = message;
        alertBox.hidden = false;
        alertBox.className = isError
            ? 'ai-sub-alert ai-sub-alert-error'
            : 'ai-sub-alert ai-sub-alert-success';
    };

    // History and entitlements are rendered together by Laravel. A new Snap
    // order is absent from this document even if it is still pending.
    const refreshHistory = (orderId) => {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'riwayat');
        url.searchParams.set('order_id', orderId);
        window.location.replace(url.href);
    };

    const syncOrder = async (syncUrl, orderId, isNew = false) => {
        try {
            const res = await postJson(syncUrl, {});
            if (!res.transaction_status) throw new Error('Status transaksi tidak tersedia.');
            if (res.transaction_status === 'paid') {
                showAlert('Pembayaran berhasil dikonfirmasi. Paket AI Anda telah aktif.');
            } else {
                showAlert(`Status transaksi saat ini: ${res.transaction_status.toUpperCase()}.`);
            }
            if (!isNew && res.transaction_status === 'pending') return false;
        } catch (err) {
            showAlert(err.message || 'Gagal memeriksa status pembayaran.', true);
            if (!isNew) return false;
        }
        window.setTimeout(() => refreshHistory(orderId), 700);
        return true;
    };

    root.querySelectorAll('[data-checkout-plan]').forEach((button) => {
        button.addEventListener('click', async () => {
            const planCode = button.dataset.checkoutPlan;
            const url = button.dataset.checkoutUrl;
            if (!planCode || !url) return;

            button.disabled = true;
            const originalLabel = button.textContent;
            button.textContent = 'Memproses…';

            try {
                const data = await postJson(url, { plan_code: planCode });
                if (typeof window.snap?.pay === 'function' && data.snap_token) {
                    window.snap.pay(data.snap_token, {
                        onSuccess: () => syncOrder(data.sync_url, data.order_id, true),
                        onPending: () => syncOrder(data.sync_url, data.order_id, true),
                        onError: () => {
                            showAlert('Pembayaran tidak berhasil diselesaikan.', true);
                            window.setTimeout(() => refreshHistory(data.order_id), 700);
                        },
                        onClose: () => {
                            showAlert('Jendela pembayaran ditutup. Anda dapat melanjutkan dari Riwayat Transaksi.');
                            refreshHistory(data.order_id);
                        },
                    });
                } else if (data.redirect_url) {
                    window.location.href = data.redirect_url;
                } else {
                    showAlert('Token pembayaran tidak tersedia.', true);
                }
            } catch (err) {
                showAlert(err.message || 'Transaksi belum dapat dibuat.', true);
            } finally {
                button.disabled = false;
                button.textContent = originalLabel;
            }
        });
    });

    root.querySelectorAll('[data-sync-order]').forEach((button) => {
        button.addEventListener('click', async () => {
            const syncUrl = button.dataset.syncUrl;
            if (!syncUrl) return;
            button.disabled = true;
            const refreshing = await syncOrder(syncUrl, button.dataset.syncOrder);
            if (!refreshing) button.disabled = false;
            else button.closest?.('td')?.querySelector('a')?.removeAttribute('href');
        });
    });
}
