import {describe, expect, it, vi} from 'vitest';
import {defineComponent, h, nextTick} from 'vue';

/**
 * The portal's subscription list shows a renewal date only for a subscription
 * that renews, and the access end for one that stopped with paid time left.
 */

vi.hoisted(() => {
    globalThis.window = globalThis.window || {};
    globalThis.window.fluentcart_customer_profile_vars = {datei18: {}};
});

vi.mock('../../resources/public/customer-profile/Vue/parts/CardInfo.vue', () => ({default: {name: 'CardInfo', render: () => null}}));
vi.mock('../../resources/public/customer-profile/Vue/parts/PaymentInfo.vue', () => ({default: {name: 'PaymentInfo', render: () => null}}));
vi.mock('../../resources/public/customer-profile/Vue/parts/Badge.vue', () => ({default: {name: 'Badge', render: () => null}}));

import translate from '../../resources/public/customer-profile/translator/Translator';
import SubscriptionTable from '../../resources/public/customer-profile/Vue/parts/SubscriptionTable.vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

const mount = async (subscription) => {
    const root = new FakeNode('div');
    const app = renderer.createApp(defineComponent({setup: () => () => h(SubscriptionTable, {subscriptions: [subscription]})}));
    app.config.globalProperties.$t = translate;
    // Only the mobile list is under test; the desktop table is a global component.
    app.component('fct-table', {render: () => null});
    app.component('fct-table-column', {render: () => null});
    app.mount(root);
    await nextTick();
    return root.textContent;
};

const subscription = {
    id: 1, uuid: 'abc', item_name: 'Pro Plan', status: 'active',
    next_billing_date: '2028-10-14 07:08:00', collection_method: 'automatic', access_valid_until: null,
};

describe('customer portal subscription access line', () => {
    it('shows the renewal date of a renewing subscription', async () => {
        const text = await mount(subscription);

        expect(text).toContain('Auto renews on');
        expect(text).not.toContain('Access valid until');
    });

    it('shows when access ends for a canceled subscription with paid time left', async () => {
        const text = await mount({...subscription, status: 'canceled', access_valid_until: '2028-10-14 07:08:00'});

        expect(text).toContain('Access valid until');
        expect(text).not.toContain('Auto renews on');
    });

    it('shows when access ends for an active subscription with a scheduled cancel', async () => {
        const text = await mount({...subscription, canceled_at: '2029-03-20 07:08:00', cancel_scheduled: true, access_valid_until: '2029-03-20 07:08:00'});

        expect(text).toContain('Access valid until');
        expect(text).not.toContain('Auto renews on');
    });

    it('shows no date for a canceled subscription without paid time left', async () => {
        const text = await mount({...subscription, status: 'canceled', next_billing_date: '2020-01-01 00:00:00'});

        expect(text).not.toContain('Access valid until');
        expect(text).not.toContain('Auto renews on');
    });
});
