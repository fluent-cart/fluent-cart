import {beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('../../resources/public/checkout/CheckoutHelper', () => ({
    default: {
        buildUrl: () => 'https://shop.test/wp-admin/admin-ajax.php',
        handleFragments: vi.fn(),
    },
}));

vi.mock('@/utils/support/Url', () => ({
    default: {appendQueryParams: (url) => url},
}));

import CheckoutHelper from '../../resources/public/checkout/CheckoutHelper';
import CouponService from '../../resources/public/checkout/CouponService.js';
import DataWatcher from '../../resources/public/checkout/DataWatcher.js';
import {
    CheckoutSaveQueue,
    isShippingDestinationKey,
    SaveResponseSequence,
    saveResponseSequence,
} from '../../resources/public/checkout/shippingDestination.js';

/**
 * Live carriers price by postcode and city. Saving a field of the shipping
 * destination re-quotes the rates, holds the place-order button until they
 * arrive, and a late response for an older address never overwrites newer rates.
 */

describe('isShippingDestinationKey', () => {
    it('treats billing address fields as the destination when shipping to the same address', () => {
        for (const key of ['billing_country', 'billing_state', 'billing_postcode', 'billing_city', 'billing_address_id']) {
            expect(isShippingDestinationKey(key, false)).toBe(true);
        }
        expect(isShippingDestinationKey('shipping_postcode', false)).toBe(false);
    });

    it('treats shipping address fields as the destination when shipping elsewhere', () => {
        for (const key of ['shipping_country', 'shipping_state', 'shipping_postcode', 'shipping_city', 'shipping_address_id']) {
            expect(isShippingDestinationKey(key, true)).toBe(true);
        }
        expect(isShippingDestinationKey('billing_postcode', true)).toBe(false);
    });

    it('counts the ship-to-different toggle and ignores fields that do not move the parcel', () => {
        expect(isShippingDestinationKey('ship_to_different', false)).toBe(true);
        expect(isShippingDestinationKey('ship_to_different', true)).toBe(true);
        for (const key of ['billing_phone', 'billing_full_name', 'billing_email', 'billing_address_1', 'shipping_method_id', '', undefined]) {
            expect(isShippingDestinationKey(key, false)).toBe(false);
        }
    });
});

describe('SaveResponseSequence', () => {
    it('drops fragments older than ones already applied', () => {
        const seq = new SaveResponseSequence();
        const first = seq.next();
        const second = seq.next();

        expect(seq.shouldApply(second, {fragments: []})).toBe(true);
        expect(seq.shouldApply(first, {fragments: []})).toBe(false);
    });

    it('lets an older response through when the newer one carried no fragments', () => {
        const seq = new SaveResponseSequence();
        const first = seq.next();
        const second = seq.next();

        expect(seq.shouldApply(second, {message: 'No changes detected'})).toBe(true);
        expect(seq.shouldApply(first, {fragments: []})).toBe(true);
    });
});

describe('custom card freshness', () => {
    const card = {selector: '[data-fct-custom-card="gift"]', content: 'card'};
    const rates = {selector: '[data-fluent-cart-checkout-page-shipping-methods-wrapper]', content: 'rates'};

    it('lets a save land after a later coupon answer, dropping only the cards the coupon already replaced', () => {
        const seq = new SaveResponseSequence();
        const save = seq.next();
        const coupon = seq.next();

        expect(seq.freshFragments(coupon, [card])).toEqual([card]);
        expect(seq.shouldApply(save, {fragments: [rates, card]})).toBe(true);
        expect(seq.freshFragments(save, [rates, card])).toEqual([rates]);
    });

    it('treats a field slot like a card', () => {
        const seq = new SaveResponseSequence();
        const coupon = seq.next();
        const save = seq.next();
        const slot = {selector: '[data-fct-cf-slot="po"]', content: 'slot', type: 'outer', visible: ''};

        expect(seq.freshFragments(save, [slot])).toEqual([slot]);
        expect(seq.freshFragments(coupon, [rates, slot])).toEqual([rates]);
    });

    it('drops an older coupon answer\'s cards once a save put newer ones on the page', () => {
        const seq = new SaveResponseSequence();
        const coupon = seq.next();
        const save = seq.next();

        expect(seq.shouldApply(save, {fragments: [card]})).toBe(true);
        expect(seq.freshFragments(save, [card])).toEqual([card]);
        expect(seq.freshFragments(coupon, [rates, card])).toEqual([rates]);
        expect(seq.isStale(coupon)).toBe(true);
        expect(seq.isStale(save)).toBe(false);
    });

    it('keeps the rates of a destination save that answers after a coupon request issued later', async () => {
        const ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        const fetchCtl = deferredFetch();
        vi.stubGlobal('fetch', fetchCtl.fetchMock);
        vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
        vi.stubGlobal('window', {
            fluentcart_checkout_info: {checkout_nonce: 'nonce'},
            fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php'},
            fluent_cart_checkout_ui_service: ui,
            addEventListener: () => {},
        });
        CheckoutHelper.handleFragments.mockClear();

        watcher().saveCustomerData('billing_postcode', '90210');
        const coupon = saveResponseSequence.next();
        expect(CouponService.freshFragments(coupon, {fragments: [card]})).toEqual([card]);

        fetchCtl.pending[0]({fragments: [rates, card]});
        await flush();
        expect(CheckoutHelper.handleFragments).toHaveBeenCalledWith([rates]);
        expect(ui.releaseCheckoutButton).toHaveBeenCalledTimes(1);
    });
});

describe('CheckoutSaveQueue', () => {
    it('releases the hold of a waiting save that throws before it starts, and goes on with the next', async () => {
        const queue = new CheckoutSaveQueue();
        const ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        let finishFirst;
        const started = [];
        queue.run('a', () => new Promise((resolve) => { finishFirst = resolve; }), () => false, ui);
        queue.run('b', () => { throw new Error('form gone'); }, () => true, ui);
        queue.run('c', () => { throw new Error('no hold either'); }, () => false, ui);
        queue.run('d', () => { started.push('d'); return Promise.resolve(); }, () => false, ui);

        finishFirst();
        await vi.waitFor(() => expect(started).toEqual(['d']));
        expect(ui.releaseCheckoutButton).toHaveBeenCalledWith(ui.holdCheckoutButton.mock.calls[0][0]);
    });

    it('aborts a save that never answers, so its own chain releases the button', async () => {
        vi.useFakeTimers();
        try {
            const queue = new CheckoutSaveQueue();
            let signal;
            queue.run('a', (heldOwner, abortSignal) => { signal = abortSignal; return new Promise(() => {}); }, () => false, null);
            expect(signal.aborted).toBe(false);

            await vi.advanceTimersByTimeAsync(CheckoutSaveQueue.TIMEOUT_MS);
            expect(signal.aborted).toBe(true);
        } finally {
            vi.useRealTimers();
        }
    });

    it('releases the hold of a destination save that timed out, and ignores its late answer', async () => {
        vi.useFakeTimers();
        try {
            const ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
            const late = [];
            // Behaves like fetch: an abort rejects, a late answer still arrives if not aborted.
            vi.stubGlobal('fetch', vi.fn((url, options) => new Promise((resolve, reject) => {
                late.push(() => resolve({ok: true, json: () => Promise.resolve({fragments: [{selector: 'methods', content: 'old'}]})}));
                options?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
            })));
            vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
            vi.stubGlobal('window', {
                fluentcart_checkout_info: {checkout_nonce: 'nonce'},
                fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php'},
                fluent_cart_checkout_ui_service: ui,
                addEventListener: () => {},
            });
            CheckoutHelper.handleFragments.mockClear();

            watcher().saveCustomerData('billing_postcode', '90210');
            const owner = ui.holdCheckoutButton.mock.calls[0][0];

            await vi.advanceTimersByTimeAsync(CheckoutSaveQueue.TIMEOUT_MS);
            expect(ui.releaseCheckoutButton).toHaveBeenCalledWith(owner);

            late[0]();
            await vi.advanceTimersByTimeAsync(0);
            expect(CheckoutHelper.handleFragments).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });


    it('moves on when a save never answers, so later saves are not stuck behind it', async () => {
        vi.useFakeTimers();
        try {
            const queue = new CheckoutSaveQueue();
            const started = [];
            queue.run('a', () => new Promise(() => started.push('hung')), () => false, null);
            queue.run('b', () => new Promise((resolve) => { started.push('b'); resolve(); }), () => false, null);
            expect(started).toEqual(['hung']);

            await vi.advanceTimersByTimeAsync(CheckoutSaveQueue.TIMEOUT_MS);
            expect(started).toEqual(['hung', 'b']);
        } finally {
            vi.useRealTimers();
        }
    });

    it('runs one save at a time, the latest per key, and goes on after a failed one', async () => {
        const queue = new CheckoutSaveQueue();
        const ui = {holdCheckoutButton: vi.fn()};
        const started = [];
        const send = (name) => (heldOwner) => new Promise((resolve, reject) => started.push({name, heldOwner, resolve, reject}));

        queue.run('a', send('a1'), () => true, ui);
        queue.run('b', send('b1'), () => true, ui);
        queue.run('b', send('b2'), () => false, ui);
        queue.run('c', send('c1'), () => false, ui);
        expect(started.map((item) => item.name)).toEqual(['a1']);
        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);

        started[0].reject(new Error('offline'));
        await vi.waitFor(() => expect(started).toHaveLength(2));
        // b2 replaced b1 and keeps the hold b1 took while waiting.
        expect(started[1]).toMatchObject({name: 'b2', heldOwner: ui.holdCheckoutButton.mock.calls[0][0]});

        started[1].resolve();
        await vi.waitFor(() => expect(started).toHaveLength(3));
        expect(started[2]).toMatchObject({name: 'c1', heldOwner: null});
    });
});

function deferredFetch() {
    const pending = [];
    const fetchMock = vi.fn(() => new Promise((resolve) => {
        pending.push((data, ok = true) => resolve({ok, json: () => Promise.resolve(data)}));
    }));
    return {fetchMock, pending};
}

function formDataOf(fields) {
    const formData = new FormData();
    for (const [key, value] of Object.entries(fields)) {
        formData.append(key, value);
    }
    return formData;
}

// `fields` is the live form: mutate it to simulate typing or autofill.
function watcher(shipToDifferent = false, fields = {}) {
    const checkbox = {checked: shipToDifferent};
    const form = {
        querySelector: (selector) => (selector === 'input[name="ship_to_different"]' ? checkbox : null),
        addEventListener: () => {},
    };
    const handler = {
        form,
        prepareFormData: () => formDataOf(fields),
        handleCheckoutAmountChanges: vi.fn(),
    };
    return new DataWatcher(handler);
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('DataWatcher shipping destination saves', () => {
    let ui;
    let fetchCtl;

    beforeEach(() => {
        ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        fetchCtl = deferredFetch();
        vi.stubGlobal('fetch', fetchCtl.fetchMock);
        vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
        vi.stubGlobal('window', {
            fluentcart_checkout_info: {checkout_nonce: 'nonce'},
            fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php'},
            fluent_cart_checkout_ui_service: ui,
            addEventListener: () => {},
        });
        CheckoutHelper.handleFragments.mockClear();
    });

    it('sends the new postcode after the old one settles, so the new rates land last', async () => {
        const dw = watcher();
        dw.saveCustomerData('billing_postcode', '10001');
        dw.saveCustomerData('billing_postcode', '90210');
        expect(fetchCtl.pending).toHaveLength(1);

        fetchCtl.pending[0]({fragments: [{selector: 'methods', content: 'rates for 10001'}]});
        await flush();
        expect(fetchCtl.pending).toHaveLength(2);
        fetchCtl.pending[1]({fragments: [{selector: 'methods', content: 'rates for 90210'}]});
        await flush();

        expect(CheckoutHelper.handleFragments).toHaveBeenCalledTimes(2);
        expect(CheckoutHelper.handleFragments.mock.calls[1][0][0].content).toBe('rates for 90210');
    });

    it('holds the place-order button until each destination save settles', async () => {
        const dw = watcher();
        dw.saveCustomerData('billing_postcode', '10001');
        dw.saveCustomerData('billing_city', 'Beverly Hills');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(2);
        const owners = ui.holdCheckoutButton.mock.calls.map((call) => call[0]);
        expect(new Set(owners).size).toBe(2);

        fetchCtl.pending[0]({message: 'ok'});
        await flush();
        expect(ui.releaseCheckoutButton).toHaveBeenCalledWith(owners[0]);
        expect(ui.releaseCheckoutButton).not.toHaveBeenCalledWith(owners[1]);

        fetchCtl.pending[1]({message: 'ok'});
        await flush();
        expect(ui.releaseCheckoutButton).toHaveBeenCalledWith(owners[1]);
    });

    it('does not hold the button for fields that cannot change the rates', () => {
        watcher().saveCustomerData('billing_phone', '555');
        watcher(true).saveCustomerData('billing_postcode', '10001');

        expect(ui.holdCheckoutButton).not.toHaveBeenCalled();
    });

    it('holds for the shipping postcode when shipping to a different address', () => {
        watcher(true).saveCustomerData('shipping_postcode', '02139');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
    });

    it('holds for a field a request-building carrier quotes from', () => {
        window.fluentcart_checkout_vars.shipping_quote_form_fields = ['billing_email', 'fct_billing_tax_id'];

        watcher().saveCustomerData('billing_email', 'b@example.com');
        watcher().saveCustomerData('fct_billing_tax_id', 'DE2');
        watcher().saveCustomerData('_fct_pay_method', 'stripe');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(2);
    });
});

describe('DataWatcher holds the button for the destination the form posts', () => {
    let ui;
    let fetchCtl;

    beforeEach(() => {
        ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        fetchCtl = deferredFetch();
        vi.stubGlobal('fetch', fetchCtl.fetchMock);
        vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
        vi.stubGlobal('window', {
            fluentcart_checkout_info: {checkout_nonce: 'nonce'},
            fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php'},
            fluent_cart_checkout_ui_service: ui,
            addEventListener: () => {},
        });
    });

    const address = () => ({
        billing_full_name: '',
        billing_country: 'US',
        billing_state: 'NY',
        billing_postcode: '10001',
        billing_city: 'New York',
    });

    it('holds a name save when autofill changed the postcode in the same form', () => {
        const fields = address();
        const dw = watcher(false, fields);

        // Autofill fills name and address at once; the name change event saves first.
        Object.assign(fields, {billing_full_name: 'Jane Roe', billing_postcode: '90210', billing_city: 'Beverly Hills'});
        dw.saveCustomerData('billing_full_name', 'Jane Roe');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
    });

    it('holds the shipping-address destination posted with a non-destination key', () => {
        const fields = {...address(), ship_to_different: 'yes', shipping_postcode: '02139'};
        const dw = watcher(true, fields);

        fields.shipping_postcode = '94103';
        dw.saveCustomerData('shipping_full_name', 'Jane Roe');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
    });

    it('stops holding once the server confirmed the new destination', async () => {
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_postcode = '90210';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');
        fetchCtl.pending[0]({message: 'Data saved successfully'});
        await flush();

        dw.saveCustomerData('billing_phone', '555');
        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
    });

    it('keeps holding while the first save of a new destination is still in flight', () => {
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_postcode = '90210';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');
        dw.saveCustomerData('billing_phone', '555');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(2);
    });

    it('holds the next save after a failed one, since the server may not have stored it', async () => {
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_postcode = '90210';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');
        fetchCtl.pending[0]({message: 'error'}, false);
        await flush();

        dw.saveCustomerData('billing_phone', '555');
        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(2);
    });

    it('ignores billing changes when shipping to a different address', () => {
        const fields = {...address(), ship_to_different: 'yes', shipping_postcode: '02139'};
        const dw = watcher(true, fields);

        fields.billing_postcode = '90210';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');

        expect(ui.holdCheckoutButton).not.toHaveBeenCalled();
    });
});


describe('DataWatcher re-quotes with the contact once it is complete', () => {
    let ui;
    let fetchCtl;

    const stubWindow = (quoteFields) => {
        vi.stubGlobal('window', {
            fluentcart_checkout_info: {checkout_nonce: 'nonce'},
            fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php', shipping_quote_fields: quoteFields},
            fluent_cart_checkout_ui_service: ui,
            addEventListener: () => {},
        });
    };

    beforeEach(() => {
        ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        fetchCtl = deferredFetch();
        vi.stubGlobal('fetch', fetchCtl.fetchMock);
        vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
    });

    const address = () => ({billing_country: 'US', billing_state: 'NY', billing_postcode: '10001', billing_city: 'New York'});

    it('re-quotes once a lone name field is typed', () => {
        stubWindow({billing: ['billing_full_name'], shipping: ['shipping_full_name']});
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_full_name = 'Jane Roe';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
    });

    it('waits for every shown contact field, then re-quotes on later changes', async () => {
        stubWindow({billing: ['billing_full_name', 'billing_phone'], shipping: []});
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_full_name = 'Jane Roe';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');
        fetchCtl.pending[0]({message: 'ok'});
        await flush();
        fields.billing_company_name = 'Acme';
        dw.saveCustomerData('billing_company_name', 'Acme');
        fetchCtl.pending[1]({message: 'ok'});
        await flush();
        expect(ui.holdCheckoutButton).not.toHaveBeenCalled();

        fields.billing_phone = '555 0100';
        dw.saveCustomerData('billing_phone', '555 0100');
        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
        fetchCtl.pending[2]({message: 'ok'});
        await flush();

        fields.billing_full_name = 'Jane Q Roe';
        dw.saveCustomerData('billing_full_name', 'Jane Q Roe');
        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(2);
    });

    it('never holds for contact fields when no live carrier quotes', () => {
        stubWindow({billing: [], shipping: []});
        const fields = address();
        const dw = watcher(false, fields);

        fields.billing_full_name = 'Jane Roe';
        dw.saveCustomerData('billing_full_name', 'Jane Roe');

        expect(ui.holdCheckoutButton).not.toHaveBeenCalled();
    });
});
