import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('@/utils/support/Url', () => ({
    default: {appendQueryParams: (url, query) => url + '?' + new URLSearchParams(query)},
}));

import CheckoutHelper from '../../resources/public/checkout/CheckoutHelper.js';
import CouponService from '../../resources/public/checkout/CouponService.js';
import DataWatcher from '../../resources/public/checkout/DataWatcher.js';
import {saveResponseSequence} from '../../resources/public/checkout/shippingDestination.js';

// Fetches answered by hand, in any order.
function deferredFetch() {
    const calls = [];
    const fetchMock = vi.fn((url, init) => new Promise((resolve, reject) => {
        calls.push({url, init, reply: (data, ok = true) => resolve({ok, json: async () => data}), reject});
    }));
    return {fetchMock, calls};
}

// A newer save whose fragments are already on the page.
const newerSaveApplied = () => saveResponseSequence.shouldApply(saveResponseSequence.next(), {fragments: []});

describe('checkout fragments keep their request order', () => {
    let calls;
    let handleFragments;

    beforeEach(() => {
        const deferred = deferredFetch();
        calls = deferred.calls;
        vi.stubGlobal('fetch', deferred.fetchMock);
        vi.stubGlobal('document', {getElementById: () => null, querySelector: () => null, addEventListener: () => {}});
        vi.stubGlobal('window', {
            fluentcart: {$t: (text) => text},
            fluentcart_checkout_info: {checkout_nonce: 'nonce'},
            fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php', rest: {url: 'https://shop.test/wp-json/'}, disable_coupons: 'no'},
            fluentCartRestVars: {rest: {nonce: 'nonce'}},
            location: {search: '', href: 'https://shop.test/checkout/'},
            addEventListener: () => {},
            dispatchEvent: () => {},
        });
        vi.stubGlobal('Toastify', class { showToast() {} });
        handleFragments = vi.spyOn(CheckoutHelper, 'handleFragments').mockImplementation(() => {});
    });

    afterEach(() => vi.unstubAllGlobals());

    it('lets an older custom-field save finish, so the fragments only it carried still land', async () => {
        const form = {querySelector: () => null, addEventListener: () => {}};
        const watcher = new DataWatcher({form, prepareFormData: () => new FormData(), handleCheckoutAmountChanges: vi.fn()});

        watcher.saveCustomerData('custom_fields[a]', 'x');
        watcher.saveCustomerData('custom_fields[b]', 'y');
        expect(calls.map((call) => call.init.signal?.aborted ?? false)).toEqual([false]);

        calls[0].reply({fragments: ['card from a']});
        await vi.waitFor(() => expect(handleFragments).toHaveBeenCalledWith(['card from a']));
        await vi.waitFor(() => expect(calls).toHaveLength(2));
        calls[1].reply({fragments: ['card from b']});
        await vi.waitFor(() => expect(handleFragments).toHaveBeenCalledWith(['card from b']));
    });

    // Each save posts the whole form and the server replaces custom_fields with it: an older one landing last undoes a newer one.
    it('sends one save at a time, then the latest form once per waiting key', async () => {
        const fields = {'custom_fields[a]': 'x'};
        const prepareFormData = () => {
            const formData = new FormData();
            Object.entries(fields).forEach(([key, value]) => formData.append(key, value));
            return formData;
        };
        const form = {querySelector: () => null, addEventListener: () => {}};
        const watcher = new DataWatcher({form, prepareFormData, handleCheckoutAmountChanges: vi.fn()});
        const dataKey = (call) => new URL(call.url).searchParams.get('data_key');

        watcher.saveCustomerData('custom_fields[a]', '');
        fields['custom_fields[a]'] = 'xy';
        watcher.saveCustomerData('custom_fields[a]', '');
        fields['custom_fields[b]'] = 'z';
        watcher.saveCustomerData('custom_fields[b]', '');
        watcher.saveCustomerData('_fct_pay_method', 'stripe');
        expect(calls).toHaveLength(1);
        expect(calls[0].init.body.get('custom_fields[a]')).toBe('x');

        calls[0].reply({message: 'ok'});
        await vi.waitFor(() => expect(calls).toHaveLength(2));
        // The custom-field saves waiting meanwhile go as one, with every answer typed since.
        expect(calls[1].init.body.get('custom_fields[a]')).toBe('xy');
        expect(calls[1].init.body.get('custom_fields[b]')).toBe('z');

        fields['custom_fields[a]'] = 'xyz';
        calls[1].reply({message: 'error'}, false);
        await vi.waitFor(() => expect(calls).toHaveLength(3));
        expect(dataKey(calls[2])).toBe('_fct_pay_method');
        expect(calls[2].init.body.get('custom_fields[a]')).toBe('xyz');

        calls[2].reply({message: 'ok'});
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(calls).toHaveLength(3);

        // Idle again: the next save goes at once.
        watcher.saveCustomerData('custom_fields[a]', '');
        expect(calls).toHaveLength(4);
    });

    it('drops a summary refresh answered after a newer save', async () => {
        CheckoutHelper.handleSummaryViewUpdated();
        newerSaveApplied();
        calls[0].reply({fragments: ['stale summary']});
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(handleFragments).not.toHaveBeenCalled();
    });

    it('keeps a late coupon answer\'s totals but drops its custom cards, and still records the coupons', async () => {
        vi.useFakeTimers();
        const form = new EventTarget();
        const coupon = new CouponService(form);
        coupon.init();
        vi.advanceTimersByTime(300);
        vi.useRealTimers();
        const fields = {coupon: {value: 'SAVE10'}, billing_email: {value: 'a@b.test'}};
        document.getElementById = (id) => fields[id] || null;

        const pointerdown = new Event('pointerdown');
        Object.defineProperty(pointerdown, 'target', {value: {closest: (selector) => selector.includes('validate') ? {} : null}});
        form.dispatchEvent(pointerdown);
        newerSaveApplied();
        const totals = {selector: '[data-fluent-cart-checkout-subtotal]', content: '$9'};
        const card = {selector: '[data-fct-custom-card="gift"]', content: 'old card'};
        calls[0].reply({fragments: [totals, card], applied_coupons: ['SAVE10']});
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(handleFragments).toHaveBeenCalledWith([totals]);
        expect(coupon.getCoupons()).toEqual(['SAVE10']);
    });
});

describe('custom field answers are saved once typing is done', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('does not save while typing, only on change (when the field loses focus)', () => {
        vi.useFakeTimers();
        vi.stubGlobal('document', {getElementById: () => null, querySelector: () => null, addEventListener: () => {}});
        vi.stubGlobal('window', {fluentcart_checkout_info: {checkout_nonce: 'nonce'}, addEventListener: () => {}});
        const listeners = {};
        const form = {querySelector: () => null, addEventListener: (name, handler) => (listeners[name] = listeners[name] || []).push(handler)};
        const watcher = new DataWatcher({form, prepareFormData: () => new FormData()});
        const save = vi.spyOn(watcher, 'saveCustomerData').mockImplementation(() => {});
        const typed = {name: 'custom_fields[note]', matches: (selector) => selector.startsWith('textarea')}; // a text input
        const fire = (name) => (listeners[name] || []).forEach((handler) => handler({target: typed}));

        fire('input');
        fire('input');
        vi.advanceTimersByTime(2000);
        expect(save).not.toHaveBeenCalled();

        fire('change');
        vi.advanceTimersByTime(500);
        expect(save).toHaveBeenCalledTimes(1);
        expect(save).toHaveBeenCalledWith('custom_fields[note]', '');
    });
});
