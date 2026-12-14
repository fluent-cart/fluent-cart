import CheckoutHelper from "./CheckoutHelper";
import Url from "@/utils/support/Url";
import CartCheckoutHelper from "./CheckoutHelper";
import {
    checkoutSaveQueue,
    destinationSignature,
    destinationTracker,
    needsCheckoutHold,
    saveResponseSequence,
    startCheckoutSave,
} from "./shippingDestination";
import {savedByPick} from "./selectPickSave";

const isCustom = ([key]) => key.startsWith('custom_fields[');
const customEntries = (formData) => [...formData.entries()].filter(isCustom);

// The form with its custom field answers swapped for the given ones.
function withAnswers(formData, entries) {
    const merged = new FormData();
    [...formData.entries()].filter((entry) => !isCustom(entry)).concat(entries).forEach(([key, value]) => merged.append(key, value));
    return merged;
}

export default class DataWatcher {

    static instance = null;
    checkoutHandler = null;
    form = null;
    #nonce = ''
    // Field name => the control and the custom field answers as they were when the shopper finished it.
    #answers = new Map();

    static init(checkoutHandler) {
        if (DataWatcher.instance === null) {
            DataWatcher.instance = new DataWatcher(checkoutHandler);
        }
        window.fluent_cart_checkout_data_watcher = DataWatcher.instance;
        return DataWatcher.instance;
    }

    constructor(checkoutHandler) {
        this.checkoutHandler = checkoutHandler;
        this.form = checkoutHandler.form;
        this.#nonce = window.fluentcart_checkout_info.checkout_nonce;
        // The page renders the stored destination, so start from what the form shows.
        destinationTracker.reset(destinationSignature(this.checkoutHandler.prepareFormData(), '', '', this.isShippingToDifferent()));
        this.bindEvents();
    }

    isShippingToDifferent() {
        return !!this.form.querySelector('input[name="ship_to_different"]')?.checked;
    }

    bindEvents() {
        const countrySelects = [
            'billing_country',
            'shipping_country',
        ];
        for (const select of countrySelects) {
            const element = document.getElementById(select);
            if (element) {
                element.addEventListener('change', this.debounce((event) => {
                    if (savedByPick(event.target, event.target.value)) {
                        return;
                    }
                    this.saveCustomerData(select, event.target.value);
                }, 400));
            }
        }

        const stateSelects = [
            'billing_state',
            'shipping_state',
        ];
        for (const select of stateSelects) {
            const element = document.getElementById(select);
            if (element) {
                element.addEventListener('change', this.debounce((event) => {
                    if (event.target.value === 'Select State' || event.target.value === '') {
                        return;
                    }
                    if (savedByPick(event.target, event.target.value)) {
                        return;
                    }
                    this.saveCustomerData(select, event.target.value);
                }, 400));
            }
        }


        const inputs = [
            'billing_address',
            'billing_full_name',
            'billing_first_name',
            'billing_last_name',
            'billing_email',
            'billing_address_1',
            'billing_address_2',
            'billing_city',
            'billing_postcode',
            'billing_company_name',
            'billing_legal_registration_id',
            'billing_phone',

            'shipping_address',
            'shipping_full_name',
            'shipping_address_1',
            'shipping_address_2',
            'shipping_city',
            'shipping_postcode',
            'shipping_company_name',
            'shipping_phone',

            'order_notes',
        ];

        for (let input of inputs) {
            const element = document.getElementById(input);
            if (element) {
                element.addEventListener('change', this.debounce((event) => {
                    if (input === 'shipping_address') {
                        input = 'shipping_address_id';
                    }
                    if (input === 'billing_address') {
                        input = 'billing_address_id';
                    }
                    this.saveCustomerData(input, event.target.value);
                }, 400));
            }
        }


        // Payment method radios — use event delegation so it survives DOM replacement
        // (when address/state changes trigger fragment re-render of payment methods)
        window.addEventListener('change', (event) => {
            const target = event.target;
            if (target && target.name === '_fct_pay_method' && target.checked) {
                this.saveCustomerData('_fct_pay_method', target.value);
            }
        });

        // const shippingMethods = document.querySelectorAll('input[name="fc_shipping_method"]');
        // shippingMethods.forEach((radio) => {
        //     radio.addEventListener('change', (event) => {
        //         if (event.target.checked) {
        //             this.saveCustomerData('shipping_method_id', event.target.value);
        //         }
        //     });
        // });

        window.addEventListener('change', (event) => {
            const target = event.target;
            if (target && target.name === 'fc_shipping_method' && target.checked) {
                this.saveCustomerData('shipping_method_id', target.value);
            }
        });

        // Save VAT/tax ID on change — only for non-EU (no Apply button); EU saves via Apply click
        this.form.addEventListener('change', (event) => {
            const target = event.target;
            if (!target || !target.matches('[data-fluent-cart-checkout-page-tax-id]')) {
                return;
            }
            const wrapper = target.closest('[data-fluent-cart-checkout-page-tax-wrapper]');
            const hasApplyBtn = wrapper && wrapper.querySelector('[data-fluent-cart-checkout-page-tax-apply-btn]');
            if (!hasApplyBtn) {
                this.saveCustomerData('fct_billing_tax_id', target.value.trim());
            }
        });


        // Custom field answers ride along in the posted form; the server keeps only enabled fields.
        const saveCustomFields = this.debounce((name) => this.saveCustomerData(name, ''), 400);
        // Saved once typing is done (change fires when a typed field loses focus), like the core fields.
        this.form.addEventListener('change', (event) => {
            const name = event.target?.name || '';
            if (name.startsWith('custom_fields[')) {
                const key = name.replace(/\[\]$/, '');
                this.#answers.delete(key);
                this.#answers.set(key, {control: event.target, entries: customEntries(this.checkoutHandler.prepareFormData())});
                saveCustomFields(key);
            }
        });

        document.addEventListener('change', (event) => {
            if (!event.target.matches('input[name="ship_to_different"]')) return;
            this.saveCustomerData('ship_to_different', event.target.checked ? 'yes' : 'no');
        });

        document.addEventListener('change', (event) => {
            if (!event.target.matches('[data-fluent-cart-b2b-toggle]')) return;
            const isB2B = event.target.checked;
            this.handleB2BToggle(isB2B, event.target);
            this.saveCustomerData('is_business', isB2B ? 'yes' : 'no');
        });
    }

    handleB2BToggle(isB2B, toggleEl = null) {
        const businessSection = document.querySelector('[data-fluent-cart-b2b-section]');
        const toggle = toggleEl || document.querySelector('[data-fluent-cart-b2b-toggle]');

        if (businessSection) {
            businessSection.style.display = isB2B ? '' : 'none';

            businessSection.querySelectorAll('[data-b2b-required="yes"]').forEach((input) => {
                // A live required rule sets it (applyFieldConditions), the business state included.
                if (input.closest?.('[data-fct-required-when]')) return;
                input.required = isB2B;
                // A radio's aria-required sits on its group.
                if (isB2B && input.type !== 'radio') {
                    input.setAttribute('aria-required', 'true');
                } else {
                    input.removeAttribute('aria-required');
                }
            });
        }

        if (toggle) {
            toggle.setAttribute('aria-expanded', isB2B ? 'true' : 'false');
        }
    }

    debounce(func, delay) {
        let timeout;
        return (...args) => {
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(this, args), delay);
        };
    }

    saveCustomerData(column, value) {
        // Custom fields carry no data_key meaning: one waiting save posts them all.
        const key = column.startsWith('custom_fields[') ? 'custom_fields' : column;
        checkoutSaveQueue().run(key, (heldOwner, signal) => this.#send(column, value, heldOwner, signal),
            () => needsCheckoutHold(this.checkoutHandler.prepareFormData(), column, value, this.isShippingToDifferent()),
            window.fluent_cart_checkout_ui_service);
    }

    #send(column, value, heldOwner, signal) {
        const formData = this.checkoutHandler.prepareFormData();
        if (!column.startsWith('custom_fields[')) {
            return this.#post(formData, column, value, heldOwner, signal);
        }

        // An answer whose field got hidden before this save would post nothing, and the server keeps a hidden
        // field's old answer: post the answers as they were first, so the server sees the field shown.
        const earlier = [...this.#answers.values()].filter(({control}) => control.disabled || !control.isConnected);
        this.#answers.clear();
        // Started at once, as a save always is; each waits for the one before it.
        const posts = earlier.map(({entries}) => () => this.#post(withAnswers(formData, entries), column, value, null, signal).catch(() => {}));
        posts.push(() => this.#post(formData, column, value, heldOwner, signal));
        return posts.slice(1).reduce((chain, post) => chain.then(post), posts[0]());
    }

    #post(formData, column, value, heldOwner, signal) {

        const utmData = window.fluentCartUtmManager?.get() || {};

        Object.keys(utmData).forEach((key) => {
            if (value) {
                formData.append(`utm_data[${key}]`, utmData[key]);
            }
        })

        const params = new URLSearchParams();
        for (const [key, form_value] of formData.entries()) {
            params.append(key, form_value);
        }

        const saveUrl = CheckoutHelper.buildUrl(`${window.fluentcart_checkout_vars.ajaxurl}?action=fluent_cart_checkout_routes`)
        const url = Url.appendQueryParams(
            saveUrl.toString(), {
                fc_checkout_action: 'save_checkout_data',
                data_key: column,
                data_value: value
            });

        const save = startCheckoutSave(params, column, value, this.isShippingToDifferent(), window.fluent_cart_checkout_ui_service, heldOwner);
        let stored = false;

        return fetch(url, {
            method: "POST",
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                "X-WP-Nonce": this.#nonce,
            },
            credentials: 'include',
            body: params,
            signal
        }).then((response) => {
            stored = response.ok;
            return response.json();
        }).then(data => {
            save.settled(stored);
            if (!saveResponseSequence.shouldApply(save.sequence, data)) {
                return;
            }
            if (data?.fragments) {
                CheckoutHelper.handleFragments(saveResponseSequence.freshFragments(save.sequence, data.fragments));
            }
            if (data?.shipping_charge_changes || data?.tax_total_Changes) {
                this.checkoutHandler.handleCheckoutAmountChanges();
            }
        }).catch((error) => {
            save.settled(false);
            throw error;
        }).finally(() => {
            save.release();
        });

    }

}
