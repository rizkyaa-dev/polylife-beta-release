import test from 'node:test';
import assert from 'node:assert/strict';

async function loadSubscription(t, status) {
    const makeButton = (dataset) => ({
        dataset, addEventListener(name, handler) { this[name] = handler; },
    });
    const check = makeButton({syncOrder: 'old', syncUrl: '/sync'});
    const checkout = makeButton({checkoutPlan: 'pro', checkoutUrl: '/checkout'});
    const alert = {};
    const root = {
        dataset: {},
        querySelector: selector => selector === '[data-subscription-alert]' ? alert : null,
        querySelectorAll: selector => ({
            '[data-sync-order]': [check],
            '[data-checkout-plan]': [checkout],
        })[selector] ?? [],
    };
    const navigations = [];
    let snap;
    const previous = {window: globalThis.window, document: globalThis.document, fetch: globalThis.fetch};
    t.after(() => {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    });
    globalThis.document = {querySelector: selector => selector === '[data-ai-subscription-page]' ? root : null};
    globalThis.window = {
        location: {
            href: 'https://example.test/subscriptions?tab=paket',
            search: '?tab=paket',
            reload: () => navigations.push('reload'),
            replace: url => navigations.push(String(url)),
        },
        setTimeout: callback => callback(),
        snap: {pay: (_, callbacks) => { snap = callbacks; }},
    };
    globalThis.fetch = async url => {
        if (status === 'offline') throw new Error('offline');
        return {ok: true, json: async () => url === '/checkout'
            ? {order_id: 'new', snap_token: 'fixture', sync_url: '/sync'}
            : {transaction_status: status}};
    };
    await import('../../resources/js/ai-subscription.js?case=' + encodeURIComponent(t.name));
    return {alert, check, checkout, navigations, callbacks: () => snap};
}

for (const status of ['expired', 'cancelled', 'failed', 'refunded', 'paid', 'pending', 'offline']) {
    test('existing payment history reflects ' + status, async t => {
        const {check, navigations, alert} = await loadSubscription(t, status);
        await check.click();
        if (status === 'pending' || status === 'offline') {
            assert.equal(check.disabled, false);
            assert.equal(navigations.length, 0);
            assert.equal(alert.hidden, false);
        } else {
            assert.equal(navigations.length, 1);
            assert.equal(check.disabled, true);
        }
    });
}

for (const callback of ['onClose', 'onPending', 'onSuccess']) {
    test('new checkout refreshes the server-rendered order history on ' + callback, async t => {
        const {checkout, callbacks, navigations} = await loadSubscription(t, callback === 'onSuccess' ? 'paid' : 'pending');
        await checkout.click();
        await callbacks()[callback]();
        assert.equal(navigations.length, 1);
        const url = new URL(navigations[0]);
        assert.equal(url.searchParams.get('order_id'), 'new');
        assert.equal(url.searchParams.get('tab'), 'riwayat');
    });
}
