import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import fs from 'node:fs';
import vm from 'node:vm';

import CheckoutUIService from '../../resources/public/checkout/CheckoutUIService.js';
import ShippingMethodHold, {
    clearShippingMethodError,
    shippingMethodMissing,
    showShippingMethodError
} from '../../resources/public/checkout/ShippingMethodHold.js';

/**
 * A missing shipping method is shown under Shipping Options, inline. It can come
 * from the customer's own Place Order attempt, or from the server refusing the
 * order. A gateway button that hands its click to the same handler gets the same
 * message, so its customer is not left with no reason.
 */

const HANDLER = new URL('../../resources/public/checkout/FluentCartCheckoutHandler.js', import.meta.url);

const source = fs.readFileSync(HANDLER, 'utf8')
    .replace(/^import .*$/gm, '')
    .replace(/^export default .*$/gm, '');

const SECTION = '[data-fluent-cart-checkout-page-shipping-methods-wrapper]';
const ERROR = '[data-fluent-cart-checkout-page-form-error]';
const MISSING = 'You must select a shipping method.';

function classSet() {
    const names = new Set();
    return {
        add: name => names.add(name),
        remove: name => names.delete(name),
        has: name => names.has(name)
    };
}

function shippingForm(state) {
    const error = {textContent: '', classList: classSet()};
    const wrapper = {classList: classSet(), querySelector: sel => (sel === ERROR ? error : null)};
    const listeners = {};
    const button = {
        dataset: {},
        attrs: {},
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
        get disabled() { return 'disabled' in this.attrs; }
    };

    return {
        state,
        error,
        wrapper,
        button,
        querySelector(sel) {
            if (sel === '#fluent_cart_order_btn') return button;
            if (sel === SECTION) return state.section ? wrapper : null;
            if (sel === 'input[name="fc_shipping_method"]') return state.options ? {} : null;
            if (sel === 'input[name="fc_shipping_method"]:checked') return state.checked ? {} : null;
            if (sel === 'input[name="fc_selected_shipping_method"]') {
                return state.selected === null ? null : {value: state.selected};
            }
            if (sel === '[data-fct-pending-rate-sources]') return state.pending ? {} : null;
            return null;
        },
        querySelectorAll: () => [],
        addEventListener(type, handler) { (listeners[type] = listeners[type] || []).push(handler); },
        fire(type, event) { (listeners[type] || []).forEach(handler => handler(event)); }
    };
}

function setup(shipping = {}) {
    const state = {section: true, options: true, checked: false, selected: null, pending: false, ...shipping};
    const form = shippingForm(state);
    const ui = new CheckoutUIService({form});
    const toasts = [];
    const requests = [];

    const paymentLoader = {
        payMethod: 'offline_payment',
        load: vi.fn(),
        disableCheckoutButton: vi.fn(),
        enableCheckoutButton: vi.fn(),
        changeLoaderStatus: vi.fn(),
        hideLoader: vi.fn(),
        isSubmitting: () => false
    };

    const context = vm.createContext({
        console,
        Promise,
        setTimeout: vi.fn(),
        FormData: function () {
            this.append = vi.fn();
            this.entries = () => [];
        },
        URLSearchParams,
        CustomEvent: function (type, init) {
            this.type = type;
            this.detail = init && init.detail;
        },
        Toastify: function (config) { this.showToast = () => toasts.push(config); },
        fetch: vi.fn(() => {
            const request = {};
            request.promise = new Promise(resolve => { request.resolve = resolve; });
            requests.push(request);
            return request.promise;
        }),
        dayjs: Object.assign(() => ({}), {extend: vi.fn(), tz: {guess: () => 'UTC'}}),
        utc: {}, timezone: {},
        AddressField: function () { return {init: vi.fn()}; },
        CouponService: function () { return {init: vi.fn()}; },
        CheckoutHelper: {buildUrl: url => url, getParams: () => ({}), watchComposition: () => {}},
        Url: function () {},
        ShippingService: {init: vi.fn()},
        AddressService: {init: vi.fn()},
        DataWatcher: {init: vi.fn()},
        TaxService: {init: vi.fn()},
        ProgressiveShippingRates: {init: vi.fn()},
        TurnstileHandler: function () {
            this.handleCheckoutSecurityVerification = async () => true;
            this.reset = vi.fn();
        },
        CheckoutUIService: {init: () => ui},
        applyFieldConditions: () => {},
        clearCustomFieldError: () => {},
        initFileFields: () => {},
        ShippingMethodHold,
        shippingMethodMissing,
        showShippingMethodError,
        clearShippingMethodError,
        PaymentLoader: function () { return paymentLoader; },
        document: {
            addEventListener: vi.fn(),
            querySelector: () => null,
            querySelectorAll: () => [],
            createElement: () => ({}),
            body: {appendChild: vi.fn()}
        },
        window: {
            addEventListener: vi.fn(),
            dispatchEvent: vi.fn(),
            fluentcart: {$t: text => text},
            fluentCartRestVars: {rest: {url: 'https://shop.test/wp-json/', nonce: 'n'}},
            fluentCartCheckout: {nonce: 'n'},
            fluentcart_checkout_info: {rest: {nonce: 'n'}, order_confirmation_url: 'https://shop.test/confirm'},
            fluentcart_checkout_vars: {
                submit_button: {text: 'Place Order'},
                is_all_digital: '',
                is_cart_locked: 'no',
                payment_methods_with_custom_checkout_buttons: []
            }
        }
    });
    context.window.window = context.window;
    context.globalThis = context;

    vm.runInContext(source, context);
    const handler = vm.runInContext('new FluentCartCheckoutHandler(null, form, {})', Object.assign(context, {form}));

    const settle = () => new Promise(resolve => setImmediate(resolve));
    const respond = async body => {
        requests[requests.length - 1].resolve({json: async () => body});
        await settle();
    };

    return {handler, form, ui, requests, toasts, settle, respond};
}

beforeEach(() => {
    vi.stubGlobal('window', {addEventListener: vi.fn(), dispatchEvent: vi.fn()});
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('Place Order with no shipping method chosen', () => {
    it('stops before any order request and says why under Shipping Options', async () => {
        const {handler, form, requests} = setup({options: true, checked: false});

        const result = await handler.handleOrder();

        expect(result).toBe(false);
        expect(requests).toHaveLength(0);
        expect(form.button.disabled).toBe(true);
        expect(form.error.textContent).toBe(MISSING);
        expect(form.error.classList.has('show_error')).toBe(true);
        expect(form.wrapper.classList.has('has-error')).toBe(true);
    });

    it('shows no message when the section has no options (the empty state already says so)', async () => {
        const {handler, form, requests} = setup({options: false, checked: false});

        await handler.handleOrder();

        expect(requests).toHaveLength(0);
        expect(form.error.textContent).toBe('');
        expect(form.error.classList.has('show_error')).toBe(false);
    });

    it('shows no message while late shipping rates are still loading', async () => {
        const {handler, form, requests} = setup({options: true, checked: false, pending: true});

        await handler.handleOrder();

        expect(requests).toHaveLength(0);
        expect(form.error.textContent).toBe('');
    });

    it('clears the message when the customer picks a rate', async () => {
        const {handler, form} = setup({options: true, checked: false});

        await handler.handleOrder();
        form.state.checked = true;
        form.fire('change', {target: {name: 'fc_shipping_method'}});

        expect(form.error.textContent).toBe('');
        expect(form.error.classList.has('show_error')).toBe(false);
        expect(form.wrapper.classList.has('has-error')).toBe(false);
        expect(form.button.disabled).toBe(false);
    });

    it('lets a chosen method through to the order request', async () => {
        const {handler, form, requests, settle} = setup({options: true, checked: true});

        handler.handleOrder();
        await settle();

        expect(requests).toHaveLength(1);
        expect(form.error.textContent).toBe('');
    });
});

describe('Server refusal of the shipping method', () => {
    it('shows the message under Shipping Options as well as in the toast', async () => {
        const {handler, form, toasts, settle, respond} = setup({options: true, checked: true});

        handler.handleOrder();
        await settle();
        await respond({status: 'failed', errors: {shipping_method: {required: MISSING}}});

        expect(form.error.textContent).toBe(MISSING);
        expect(form.error.classList.has('show_error')).toBe(true);
        expect(toasts.some(toast => toast.text.includes(MISSING))).toBe(true);
    });

});
