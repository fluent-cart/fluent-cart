const HOLD_OWNER = 'shipping-method';
const SECTION = '[data-fluent-cart-checkout-page-shipping-methods-wrapper]';
const ERROR = '[data-fluent-cart-checkout-page-form-error]';

// No section means nothing to ship. A checked rate or a kept method means a choice exists.
export function shippingMethodMissing(form) {
    if (!form.querySelector(SECTION)) {
        return false;
    }

    return !form.querySelector('input[name="fc_shipping_method"]:checked')
        && !form.querySelector('input[name="fc_selected_shipping_method"]')?.value;
}

// Text, never markup: the message comes from the server or a translation.
export function showShippingMethodError(form, message) {
    const wrapper = form.querySelector(SECTION);
    const error = wrapper?.querySelector(ERROR);
    if (!error) {
        return;
    }

    wrapper.classList.add('has-error');
    error.textContent = message;
    error.classList.add('show_error');
}

export function clearShippingMethodError(form) {
    const wrapper = form.querySelector(SECTION);
    const error = wrapper?.querySelector(ERROR);
    if (!error) {
        return;
    }

    wrapper.classList.remove('has-error');
    error.textContent = '';
    error.classList.remove('show_error');
}

// An order that needs shipping cannot be placed without a method.
// A hold, not a plain disable: payment methods re-enable the button when they reload.
export default class ShippingMethodHold {
    static init(form, checkoutUiService) {
        const sync = () => {
            if (shippingMethodMissing(form)) {
                checkoutUiService.holdCheckoutButton(HOLD_OWNER);
            } else {
                checkoutUiService.releaseCheckoutButton(HOLD_OWNER);
            }
        };

        sync();

        window.addEventListener('fluentCartFragmentsReplaced', sync);
        form.addEventListener('change', (event) => {
            if (event.target?.name === 'fc_shipping_method') {
                clearShippingMethodError(form);
                sync();
            }
        });
    }
}
