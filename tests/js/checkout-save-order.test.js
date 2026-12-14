import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('../../resources/public/checkout/CheckoutHelper', () => ({
    default: {
        buildUrl: () => 'https://shop.test/wp-admin/admin-ajax.php',
        handleFragments: vi.fn(),
    },
}));

vi.mock('@/utils/support/Url', () => ({
    default: {appendQueryParams: (url) => url},
}));

vi.mock('../../resources/public/components/select/SearchableSelect', () => ({default: class {}}));
vi.mock('../../resources/public/components/select/NiceSelect', () => ({default: class {}}));

import DataWatcher from '../../resources/public/checkout/DataWatcher.js';
import {CheckoutSaveQueue, checkoutSaveQueue} from '../../resources/public/checkout/shippingDestination.js';

/**
 * Checkout saves run one at a time, and the server skips one older than a save it already applied from the same page,
 * so a save the browser gave up on cannot land last. An answer finished while its field was shown is saved even when
 * another answer hides the field before the save starts.
 */

const ui = () => ({holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn(), setLoading: vi.fn(), finishLoading: vi.fn()});

function stubPage(uiService) {
    vi.stubGlobal('document', {getElementById: () => null, addEventListener: () => {}});
    vi.stubGlobal('window', {
        fluentcart: {$t: (text) => text},
        fluentCartRestVars: {rest: {url: 'https://shop.test/wp-json/fluent-cart/v2', nonce: 'nonce'}},
        fluentcart_checkout_info: {checkout_nonce: 'nonce'},
        fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/wp-admin/admin-ajax.php', is_all_digital: 0},
        fluent_cart_checkout_ui_service: uiService,
        addEventListener: () => {},
    });
}

function answeringFetch() {
    const bodies = [];
    const pending = [];
    vi.stubGlobal('fetch', vi.fn((url, options) => new Promise((resolve) => {
        bodies.push(new URLSearchParams(options.body));
        pending.push(() => resolve({ok: true, json: () => Promise.resolve({message: 'ok'})}));
    })));
    return {bodies, pending};
}

const formDataOf = (fields) => {
    const formData = new FormData();
    Object.entries(fields).forEach(([key, value]) => formData.append(key, value));
    return formData;
};

describe('save stamp', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('numbers saves in the order they start, under one page id per queue', async () => {
        const queue = new CheckoutSaveQueue();
        const first = new URLSearchParams();
        const second = new URLSearchParams();
        let finish;
        queue.run('a', () => { queue.stamp(first); return new Promise((resolve) => { finish = resolve; }); }, () => false, null);
        queue.run('b', () => { queue.stamp(second); return Promise.resolve(); }, () => false, null);

        finish();
        await vi.waitFor(() => expect(second.get('fct_save_seq')).toBe('2'));
        expect(first.get('fct_save_seq')).toBe('1');
        expect(first.get('fct_save_page')).toMatch(/^[a-z0-9]{8,}$/);
        expect(second.get('fct_save_page')).toBe(first.get('fct_save_page'));
        expect(new CheckoutSaveQueue().stamp(new URLSearchParams()).get('fct_save_page')).not.toBe(first.get('fct_save_page'));
    });

    it('is posted by every checkout save sender', async () => {
        const uiService = ui();
        stubPage(uiService);
        const {bodies, pending} = answeringFetch();
        const form = {querySelector: () => null, addEventListener: () => {}};
        const handler = {form, prepareFormData: () => new FormData(), handleCheckoutAmountChanges: vi.fn()};

        const {default: AddressField} = await import('../../resources/public/checkout/AddressField.js');
        const {default: AddressService} = await import('../../resources/public/checkout/AddressService.js');
        new DataWatcher(handler).saveCustomerData('billing_city', 'Berlin');
        new AddressField(handler).saveCustomerData('billing_address_id', '42');
        const service = new AddressService(handler, () => {});
        service.saveCustomerData('billing_country', 'DE');

        for (let index = 0; index < 3; index++) {
            await vi.waitFor(() => expect(bodies).toHaveLength(index + 1));
            pending[index]();
        }

        const numbers = bodies.map((body) => Number(body.get('fct_save_seq')));
        expect(numbers[0]).toBeGreaterThan(0);
        expect(numbers).toEqual([...numbers].sort((left, right) => left - right));
        expect(new Set(numbers).size).toBe(3);
        expect(new Set(bodies.map((body) => body.get('fct_save_page'))).size).toBe(1);
    });
});

describe('DataWatcher saves an answer its field hid before the save started', () => {
    let listeners;
    let fields;
    let fetched;

    const control = (name) => ({name, disabled: false, isConnected: true, matches: () => false});
    const change = (target) => listeners.forEach((listener) => listener({target}));

    beforeEach(() => {
        vi.useFakeTimers();
        stubPage(ui());
        fetched = answeringFetch();
        listeners = [];
        fields = {'custom_fields[a]': 'no', 'custom_fields[b]': ''};
        const form = {
            querySelector: () => null,
            addEventListener: (type, listener) => type === 'change' && listeners.push(listener),
        };
        new DataWatcher({form, prepareFormData: () => formDataOf(fields), handleCheckoutAmountChanges: vi.fn()});
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('posts the answer as it was shown, then the form as it is now', async () => {
        const b = control('custom_fields[b]');
        const a = control('custom_fields[a]');
        fields['custom_fields[b]'] = 'Hello';
        change(b);
        // A's answer hides B: its input is disabled and posts nothing.
        fields['custom_fields[a]'] = 'yes';
        delete fields['custom_fields[b]'];
        b.disabled = true;
        change(a);

        await vi.advanceTimersByTimeAsync(400);
        expect(fetched.bodies).toHaveLength(1);
        expect(fetched.bodies[0].get('custom_fields[b]')).toBe('Hello');
        expect(fetched.bodies[0].get('custom_fields[a]')).toBe('no');

        fetched.pending[0]();
        await vi.advanceTimersByTimeAsync(0);
        expect(fetched.bodies).toHaveLength(2);
        expect(fetched.bodies[1].get('custom_fields[a]')).toBe('yes');
        expect(fetched.bodies[1].has('custom_fields[b]')).toBe(false);
    });

    it('keeps the answer when the save waits behind another one', async () => {
        const b = control('custom_fields[b]');
        checkoutSaveQueue().run('billing_city', () => new Promise(() => {}), () => false, null);

        fields['custom_fields[b]'] = 'Hello';
        change(b);
        await vi.advanceTimersByTimeAsync(400);
        fields['custom_fields[a]'] = 'yes';
        delete fields['custom_fields[b]'];
        b.disabled = true;

        await vi.advanceTimersByTimeAsync(CheckoutSaveQueue.TIMEOUT_MS);
        expect(fetched.bodies[0].get('custom_fields[b]')).toBe('Hello');
    });

    it('sends one save when the field is still shown', async () => {
        fields['custom_fields[b]'] = 'Hello';
        change(control('custom_fields[b]'));

        await vi.advanceTimersByTimeAsync(400);
        fetched.pending[0]();
        await vi.advanceTimersByTimeAsync(0);
        expect(fetched.bodies).toHaveLength(1);
        expect(fetched.bodies[0].get('custom_fields[b]')).toBe('Hello');
    });
});
