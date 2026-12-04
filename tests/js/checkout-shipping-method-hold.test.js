import {beforeEach, describe, expect, it, vi} from 'vitest';

import CheckoutUIService from '../../resources/public/checkout/CheckoutUIService.js';
import ShippingMethodHold, {shippingMethodMissing} from '../../resources/public/checkout/ShippingMethodHold.js';

/**
 * A physical order needs a shipping method. While the checkout shows a shipping
 * section and no method is chosen, Place Order stays disabled, whatever else
 * (a gateway, a payment method change) asks to enable it.
 */

const SECTION = '[data-fluent-cart-checkout-page-shipping-methods-wrapper]';
const CHECKED_RADIO = 'input[name="fc_shipping_method"]:checked';
const SELECTED_FIELD = 'input[name="fc_selected_shipping_method"]';

function checkoutForm({section = true, checkedRadio = false, selectedValue = null} = {}) {
    const state = {section, checkedRadio, selectedValue};
    const listeners = {};
    const button = {
        dataset: {},
        attrs: {},
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
        get disabled() { return 'disabled' in this.attrs; }
    };

    const form = {
        state,
        button,
        querySelector(selector) {
            if (selector === '#fluent_cart_order_btn') return button;
            if (selector === SECTION) return state.section ? {classList: {add() {}, remove() {}}, querySelector: () => null} : null;
            if (selector === CHECKED_RADIO) return state.checkedRadio ? {} : null;
            if (selector === SELECTED_FIELD) {
                return state.selectedValue === null ? null : {value: state.selectedValue};
            }
            return null;
        },
        addEventListener(type, handler) { listeners[type] = handler; },
        change(name) { listeners.change?.({target: {name}}); }
    };

    return form;
}

let fragmentsReplaced;

beforeEach(() => {
    fragmentsReplaced = null;
    vi.stubGlobal('window', {
        dispatchEvent: vi.fn(),
        addEventListener: (type, handler) => {
            if (type === 'fluentCartFragmentsReplaced') fragmentsReplaced = handler;
        }
    });
});

function start(options) {
    const form = checkoutForm(options);
    const ui = new CheckoutUIService({form});
    ui.enableCheckoutButton();
    ShippingMethodHold.init(form, ui);
    return {form, ui};
}

describe('shippingMethodMissing', () => {
    it('is false when the checkout has no shipping section', () => {
        expect(shippingMethodMissing(checkoutForm({section: false}))).toBe(false);
    });

    it('is true when the section has no options at all', () => {
        expect(shippingMethodMissing(checkoutForm())).toBe(true);
    });

    it('is true when options exist but none is chosen', () => {
        expect(shippingMethodMissing(checkoutForm({selectedValue: ''}))).toBe(true);
    });

    it('is false when a rate is checked', () => {
        expect(shippingMethodMissing(checkoutForm({selectedValue: '', checkedRadio: true}))).toBe(false);
    });

    it('is false when the cart already holds a selected method', () => {
        expect(shippingMethodMissing(checkoutForm({selectedValue: '9'}))).toBe(false);
    });
});

describe('Place Order and the shipping method', () => {
    it('leaves the button enabled for a cart with no shipping section', () => {
        const {form} = start({section: false});

        expect(form.button.disabled).toBe(false);
    });

    it('disables the button when no shipping option is available', () => {
        const {form} = start();

        expect(form.button.disabled).toBe(true);
    });

    it('keeps the button disabled when a payment method asks to enable it', () => {
        const {form, ui} = start();

        ui.enableCheckoutButton(); // e.g. the payment method changed

        expect(form.button.disabled).toBe(true);
    });

    it('enables the button once the customer picks a rate', () => {
        const {form} = start({selectedValue: ''});

        form.state.checkedRadio = true;
        form.change('fc_shipping_method');

        expect(form.button.disabled).toBe(false);
    });

    it('ignores changes to other fields', () => {
        const {form} = start({selectedValue: ''});

        form.state.checkedRadio = true;
        form.change('billing_city');

        expect(form.button.disabled).toBe(true);
    });

    it('re-checks after the shipping area is refreshed', () => {
        const {form} = start();

        form.state.selectedValue = '9'; // the refreshed area carries a selected method
        fragmentsReplaced();
        expect(form.button.disabled).toBe(false);

        form.state.selectedValue = null; // a new address has no options
        form.state.section = true;
        fragmentsReplaced();
        expect(form.button.disabled).toBe(true);
    });

    it('releases the button when the shipping section goes away', () => {
        const {form} = start();

        form.state.section = false;
        fragmentsReplaced();

        expect(form.button.disabled).toBe(false);
    });
});
