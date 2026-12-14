import {describe, expect, it, vi} from 'vitest';
import {h, nextTick, ref} from 'vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

const rest = vi.hoisted(() => ({get: vi.fn()}));
vi.mock('@/utils/http/Rest', () => ({default: rest}));
vi.mock('@/utils/Notify', () => ({default: {error: vi.fn(), validationErrors: vi.fn()}}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text, translateNumber: String}));
vi.mock('@/utils/permission/Permission', () => ({default: {has: () => false}}));
vi.mock('@/utils/extensionComponents', () => ({hasExtensionComponent: () => false}));
vi.mock('@/Bits/Components/Card/Card.js', () => ({Container: {}, Header: {}, Body: {}}));
vi.mock('@/Pages/NotFound.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Pagination.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/CustomerOrdersLoader.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/parts/CustomerMergeNotice.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Orders/Components/OrdersTable.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Orders/Components/OrdersTableMobile.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Extension/ExtensionComponent.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Licensing/LicensingUnavailable.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Table/Empty.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Badge.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/SaveBar.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/parts/CustomerInformation.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Parts/Labels/Label.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/DynamicTemplates/DynamicTemplates.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Buttons/IconButton.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Subscriptions/Components/SubscriptionsTable.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Subscriptions/Components/SubscriptionsTableMobile.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/parts/SingleCustomerLoader.vue', () => ({default: {render: () => null}}));

import SingleCustomer from '@/Modules/Customers/SingleCustomer.vue';

const flush = async () => {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
        await nextTick();
    }
};

function mountCustomer(id) {
    const customerId = ref(id);
    const root = new FakeNode('div');
    // Render only the returned orders; the real component owns fetching and route watches.
    const Subject = {...SingleCustomer, render(context) {
        return h('div', (context.$data.customerOrders.data || []).map(order => h('span', order.title)));
    }};
    let vm;
    const app = renderer.createApp({render: () => h(Subject, {customer_id: customerId.value, ref: value => {vm = value;}})});
    Object.assign(app.config.globalProperties, {appVars: {editable_order_statues: []}, changeTitle: () => {}});
    app.mount(root);
    return {app, root, customerId, get vm() {return vm;}};
}

const orders = title => ({orders: {data: [{id: 1, title}], total: 1, per_page: 10, current_page: 1, last_page: 1}});

function respondToCustomer(url) {
    return Promise.resolve({customer: {id: Number(url.split('/')[1]), full_name: 'Demo', selected_labels: [], subscriptions: []}});
}

describe('customer profile order navigation', () => {
    it('loads the retained customer orders and clears the previous search and page', async () => {
        rest.get.mockImplementation((url) => url.endsWith('/orders')
            ? Promise.resolve(orders(url === 'customers/2/orders' ? 'Source order' : 'Retained order'))
            : respondToCustomer(url));
        const mounted = mountCustomer(2);
        try {
            await flush();
            expect(mounted.root.textContent).toBe('Source order');
            mounted.vm.$data.search = 'old search';
            mounted.vm.$data.paginate.current_page = 4;
            mounted.customerId.value = 1;
            await flush();
            expect(mounted.root.textContent).toBe('Retained order');
            expect(rest.get).toHaveBeenCalledWith('customers/1/orders', expect.objectContaining({page: 1, search: ''}));
        } finally {
            mounted.app.unmount();
        }
    });

    it('ignores an old profile response that arrives after the retained profile response', async () => {
        let resolveSource;
        rest.get.mockImplementation(url => {
            if (url === 'customers/2/orders') {
                return new Promise(resolve => {resolveSource = resolve;});
            }
            return url.endsWith('/orders') ? Promise.resolve(orders('Retained order')) : respondToCustomer(url);
        });
        const mounted = mountCustomer(2);
        try {
            await flush();
            mounted.customerId.value = 1;
            await flush();
            resolveSource(orders('Stale source order'));
            await flush();
            expect(mounted.root.textContent).toBe('Retained order');
            expect(mounted.vm.$data.fetchingOrders).toBe(false);
        } finally {
            mounted.app.unmount();
        }
    });
});
