import {afterEach, describe, expect, it, vi} from 'vitest';
import {createSSRApp} from 'vue';
import {renderToString} from '@vue/server-renderer';

const permission = vi.hoisted(() => ({allowed: true}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text, translateNumber: value => value}));
vi.mock('@/Bits/productService', () => ({formatNumber: value => value}));
vi.mock('@/Bits/Components/Card/Card.js', () => ({
    __v_isRef: false,
    Container: {render() { return this.$slots.default?.(); }},
    Header: {render: () => null},
    Body: {render() { return this.$slots.default?.(); }},
}));
vi.mock('@/Bits/Components/UserAvatar.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/CopyToClipboard.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/parts/CustomerPurchaseValue.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Orders/Modals/NewCustomerModal.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/Modals/ManageCustomerAddressModal.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/Modals/AddOrEditAddressModal.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Customers/parts/UserAttchModal.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Permission/UserCan.vue', () => ({default: {
    props: ['permission'],
    render() { return permission.allowed && this.permission === 'customers/manage' ? this.$slots.default?.() : null; },
}}));

import CustomerInformation from '@/Modules/Customers/parts/CustomerInformation.vue';

async function render(merge) {
    vi.stubGlobal('window', {fluentCartAdminApp: {is_full_name_required: true}});
    const app = createSSRApp(CustomerInformation, {
        customer_id: 203,
        customer: {id: 203, user_id: 54, full_name: 'Test Customer', email: 'current@example.test', unverified_email: '', merge},
    });
    app.config.globalProperties.$t = text => text;
    app.config.globalProperties.$n = (singular, plural, count, empty) => count ? plural : empty;
    app.component('FctPopover', {render() { return this.$slots.reference?.(); }});
    app.component('FctButton', {render() { return this.$slots.default?.(); }});
    app.component('FctDialog', {render: () => null});
    app.component('ElTag', {render() { return this.$slots.default?.(); }});
    app.component('FctDropdown', {render: () => null});
    app.component('ElIcon', {render: () => null});
    app.directive('loading', {});
    return renderToString(app);
}

afterEach(() => {
    permission.allowed = true;
    vi.unstubAllGlobals();
});

describe('staff customer history recovery', () => {
    it('offers recovery for a verified retained customer with late history', async () => {
        const html = await render({has_linked_duplicates: false, has_recoverable_history: true, status: 'completed'});
        expect(html).toContain('Recover history');
        expect(html).not.toContain('Multiple customer profiles');
    });

    it.each([
        {has_recoverable_history: false, status: 'completed'},
        {has_recoverable_history: true, status: 'pending'},
    ])('hides recovery when no work is available or a job is running: %o', async (merge) => {
        expect(await render(merge)).not.toContain('Recover history');
    });

    it('requires customer management permission', async () => {
        permission.allowed = false;
        expect(await render({has_recoverable_history: true, status: 'completed'})).not.toContain('Recover history');
    });
});
