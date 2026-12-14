import {describe, expect, it, vi} from 'vitest';
import {defineComponent, h, nextTick} from 'vue';

/**
 * The renewal line in the portal's subscription list matches how the
 * subscription renews: a manual one renews only when the customer pays.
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
    next_billing_date: '2028-10-14 07:08:00', collection_method: 'automatic',
};

describe('customer portal subscription renewal line', () => {
    it('says an automatic subscription auto renews', async () => {
        const text = await mount(subscription);

        expect(text).toContain('Auto renews on');
    });

    it('says when the next payment of a manual subscription is due', async () => {
        const text = await mount({...subscription, collection_method: 'manual'});

        expect(text).toContain('Next payment due on');
        expect(text).not.toContain('Auto renews on');
    });
});
