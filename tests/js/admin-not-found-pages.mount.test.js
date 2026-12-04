import {beforeEach, describe, expect, it, vi} from 'vitest';
import {h, nextTick} from 'vue';

/** Detail pages for a missing record show the not-found screen, not "Something went wrong!". */

vi.hoisted(() => {
    globalThis.window = globalThis.window || {};
    globalThis.window.addEventListener = globalThis.window.addEventListener || (() => {});
    globalThis.window.removeEventListener = globalThis.window.removeEventListener || (() => {});
    const query = () => ({length: 0, remove: () => {}, append: () => {}, find: query});
    globalThis.jQuery = query;
    globalThis.document = globalThis.document || {createElement: () => ({innerHTML: '', value: ''}), addEventListener: () => {}, removeEventListener: () => {}};
    globalThis.BroadcastChannel = undefined;
    globalThis.navigator = globalThis.navigator || {language: 'en-US', userAgent: ''};
    globalThis.window.navigator = globalThis.navigator;
    globalThis.window.fluentCartAdminApp = {shop: {currency_sign: '$'}};
});

const rest = vi.hoisted(() => ({get: vi.fn()}));
const notify = vi.hoisted(() => ({success: vi.fn(), error: vi.fn(), validationErrors: vi.fn()}));

vi.mock('@/utils/http/Rest', () => ({default: rest}));
vi.mock('@/utils/Notify', () => ({default: notify}));
vi.mock('vue-router', () => ({useRoute: () => ({name: 'product_edit'}), useRouter: () => ({})}));
vi.mock('@/Pages/NotFound.vue', () => ({
    default: {props: ['message', 'buttonText', 'route'], setup: (props) => () => h('section', `${props.message}|${props.buttonText}|${props.route}`)},
}));
vi.mock('@/Modules/Products/parts/SingleProductLoader.vue', () => ({default: {render: () => null}}));
vi.mock('@/utils/Theme', () => ({default: {}}));
vi.mock('echarts', () => ({}));
vi.mock('vue-easy-lightbox', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));

import ProductRoute from '@/Modules/Products/ProductRoute.vue';
import SingleOrder from '@/Modules/Orders/SingleOrder.vue';
import SingleSubscription from '@/Modules/Subscriptions/SingleSubscription.vue';
import SingleCustomer from '@/Modules/Customers/SingleCustomer.vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

const notFoundError = (message, buttonText, route) => ({
    data: {code: 'fluent_cart_entity_not_found', message, data: {message, buttonText, route}},
    status_code: 404,
});

const flush = async () => {
    for (let tick = 0; tick < 6; tick++) {
        await Promise.resolve();
        await nextTick();
    }
};

// Runs an Options API page's fetch method on a bare context: these pages are too large to mount.
const runFetch = async (component, method, error) => {
    const ctx = {
        notFound: {show: false, message: '', buttonText: '', route: ''},
        order: {}, subscription: {}, customer: {},
        $get: () => Promise.reject(error),
        $router: {replace: vi.fn()},
    };
    rest.get.mockRejectedValue(error);
    component.methods[method].call(ctx);
    await flush();
    return ctx;
};

describe('admin detail pages for a missing record', () => {
    beforeEach(() => {
        rest.get.mockReset();
        notify.error.mockReset();
        notify.validationErrors.mockReset();
    });

    it.each([
        [SingleOrder, 'fetch', 'Order not found', 'Back to orders', '/orders'],
        [SingleSubscription, 'fetchSubscription', 'Subscription not found', 'Back to subscriptions', '/subscriptions'],
        [SingleCustomer, 'fetch', 'Customer not found', 'Back to customers', '/customers'],
    ])('%#: shows the not-found screen', async (component, method, message, buttonText, route) => {
        const ctx = await runFetch(component, method, notFoundError(message, buttonText, route));

        expect(ctx.notFound).toEqual({show: true, message, buttonText, route});
        expect(notify.error).not.toHaveBeenCalled();
        expect(ctx.$router.replace).not.toHaveBeenCalled();
    });

    it('keeps the toast for other errors', async () => {
        const ctx = await runFetch(SingleOrder, 'fetch', {data: {message: 'Boom'}, status_code: 500});

        expect(ctx.notFound.show).toBe(false);
        expect(notify.error).toHaveBeenCalledWith('Boom');
    });

    it('product page renders the not-found screen', async () => {
        rest.get.mockRejectedValue(notFoundError('Product not found', 'Back to products', '/products'));
        const root = new FakeNode('div');
        const app = renderer.createApp(ProductRoute, {product_id: 99});
        app.component('router-view', {render: () => null});
        app.mount(root);
        await flush();

        expect(root.findAll(node => node.tagName === 'section')[0].textContent).toBe('Product not found|Back to products|/products');
        expect(notify.error).not.toHaveBeenCalled();
    });
});
