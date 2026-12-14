import AddressField from "./AddressField";
import PaymentLoader from "../payments/payment-loader";
import CouponService from "./CouponService";
import dayjs from "dayjs";
import utc from "dayjs/plugin/utc";
import timezone from "dayjs/plugin/timezone";
import CheckoutHelper from "./CheckoutHelper";
import Url from "../../admin/utils/support/Url";
import ShippingService from "./ShippingService";
import ProgressiveShippingRates from "./ProgressiveShippingRates";
import ShippingMethodHold, {clearShippingMethodError, shippingMethodMissing, showShippingMethodError} from "./ShippingMethodHold";
import AddressService from "./AddressService";
import DataWatcher from "./DataWatcher";
import CheckoutUIService from "./CheckoutUIService";
import TaxService from "./TaxService";
import NiceSelect from "../components/select/NiceSelect";
import {applyFieldConditions, clearCustomFieldError} from "./customFieldConditions";
import {initFileFields} from "./customFieldFiles";

import TurnstileHandler from './TurnstileHandler';

class FluentCartCheckoutHandler {
    static #instance = null;
    #paymentLoader = null;
    #cartData;
    #appliedCoupons = [];
    #turnstileHandler = null;

    #timezone = null;
    #baseUrl;
    #submitButton;
    #shipToDifferentCheckbox = null;
    #shippingToDifferent = false;
    #orderNotesToggle;
    #orderNotesWrapper;
    #isZeroPayment = false;
    #hasSubscriptions = false;
    #isSubmitting = false;
    checkoutUiService;
    translate = window.fluentcart.$t;
    #errorConfig = {
        '.fct_error_billing_personal_information_section': [
            'billing_full_name',
            'billing_first_name',
            'billing_last_name',
            'billing_email',
            'billing_company_name',
            'fct_billing_tax_id'
        ],
        '.fct_error_billing_address_section_section': [
            'billing_address_1',
            'billing_address_2',
            'billing_city',
            'billing_postcode',
            'billing_country',
            'billing_state',
            'billing_phone'
        ],
        '.fct_error_shipping_address_section_section': [
            'shipping_full_name',
            'shipping_address_1',
            'shipping_address_2',
            'shipping_city',
            'shipping_postcode',
            'shipping_country',
            'shipping_state',
            'shipping_phone'
        ],
        '.fct_error_agree_terms_section': [
            'agree_terms'
        ]
    };

    get #fluentCartCart() {
        return window.fluentCartCart;
    }




    constructor(checkoutFormContainer, form, settings) {
        // Check if window.fluentCartCart is defined
        dayjs.extend(utc);
        dayjs.extend(timezone);
        this.#timezone = dayjs.tz.guess();

        if (FluentCartCheckoutHandler.#instance !== null) {
            return FluentCartCheckoutHandler.#instance;
        }
        this.form = form;
        this.settings = settings;
        this.#baseUrl = window.fluentCartRestVars.rest.url;
        this.checkoutInfo = window.fluentcart_checkout_info;
        this.#isZeroPayment = window.fluentcart_checkout_info?.is_zero_payment === 'yes';
        this.#hasSubscriptions = window.fluentcart_checkout_info?.has_subscription == 'yes';
        this.nonce = this.checkoutInfo?.rest.nonce;
        this.checkoutUrl = this.checkoutInfo?.order_confirmation_url;
        this.checkoutUrl = CheckoutHelper.buildUrl(this.checkoutUrl);
        this.#submitButton = window.fluentcart_checkout_vars?.submit_button;
        this.#shipToDifferentCheckbox = this.form.querySelector("[data-fluent-cart-ship-to-different-address]");
        this.#orderNotesToggle = this.form.querySelector("[data-fluent-cart-checkout-order-notes-toggle]");
        this.#orderNotesWrapper = this.form.querySelector("[data-fluent-cart-checkout-order-notes-wrapper]");
        this.isAllDigital = window.fluentcart_checkout_vars?.is_all_digital.toString() === '1';

        this.buttons = this.form.querySelector("[data-fluent-cart-checkout-page-checkout-button]");

        this.checkoutUiService = CheckoutUIService.init(this);

        this.#paymentLoader = new PaymentLoader({
            form: this.form,
            orderHandler: this.handleOrder.bind(this),
            checkoutHandler: this
        });

        // Initialize Turnstile Handler
        this.#turnstileHandler = new TurnstileHandler(this);

        new AddressField(this).init();
        this.initSearchableSelects();
        // A re-rendered custom card brings new selects; ones already set up are skipped.
        window.addEventListener('fluentCartFragmentsReplaced', () => this.initSearchableSelects());
        CheckoutHelper.watchComposition();
        // Conditions on another field's answer follow the typing, with no server round trip.
        applyFieldConditions(this.form);
        ['input', 'change'].forEach((name) => this.form.addEventListener(name, () => applyFieldConditions(this.form)));
        initFileFields(this.form);
        new CouponService(this.form).init();

        if (!this.isAllDigital) {
            ProgressiveShippingRates.init(this.form);
            ShippingMethodHold.init(this.form, this.checkoutUiService);
        }

        AddressService.init(this, () => {

            setTimeout(() => {
                DataWatcher.init(this);
                if (!this.isAllDigital) {
                    //if everything is digital, no need to init shipping service
                    ShippingService.init(this.form, this);
                }
            }, 1000);

        });

        // Initialize VAT/tax ID UI whenever the checkout renders that field.
        if (this.form.querySelector('[data-fluent-cart-checkout-page-tax-wrapper]')) {
            TaxService.init(this);
        }


        this.init();
        this.handleShippingForm(form);
        this.loadPaymentEmbedModules();
        this.formatErrorFields();
        this.handleCartItemsCollapse();
        this.handleCouponItemsCollapse();
        this.isCartLocked = window.fluentcart_checkout_vars?.is_cart_locked.toString() === 'yes';
        // this.initCustomSelect();
        this.setDefaultCountry();
        //this.load();
        this.setupDeleteCartItemHandler();
        this.handleCountryChange();
        this.handlePhoneInput();
        this.handleOrderNotesToggle();
    }

    handleCountryChange() {

        this.#shipToDifferentCheckbox?.addEventListener('change', (event) => {
            this.#shippingToDifferent = event.target.checked;
        });

    }

    async setDefaultCountry() {

    }

    handleCheckoutAmountChanges() {
        return;
        const params = CheckoutHelper.getParams();
        const url = CheckoutHelper.buildUrl(`${window.fluentcart_checkout_vars.ajaxurl}?action=fluent_cart_checkout_routes&fc_checkout_action=get_checkout_summary_view`, params).toString();
        this.buttonState(
            "order_processing",
            this.translate("Please wait..."),
            "Processing"
        );

        fetch(url, {
            headers: {
                'X-WP-Nonce': window.fluentCartRestVars.rest.nonce
            },
            credentials: 'include',
        }).then((response) => {
            return response.json();
        }).then(data => {

            if (data?.fragments) {
                CheckoutHelper.handleFragments(data.fragments);
            }

            window.dispatchEvent(new CustomEvent('fluentCartCheckoutDataChanged', {
                detail: {
                    response: data
                }
            }));
        })
    }


    async load() {
        try {
            const data = await this.loadCartItems();
            if (data) {
                this.#cartData = data;
            }
            return this.#cartData;
        } catch (error) {
        }
    }

    async loadCartItems() {
        try {
            return await this.#fluentCartCart.getCart();
        } catch (error) {
            throw error;
        }
    }

    setupDeleteCartItemHandler() {
        const ref = this;
        document.addEventListener('click', async (e) => {
            if (e.target.matches('[data-fluent-cart-checkout-item-remove-button]')) {
                const button = e.target;
                const itemId = button.dataset.fluentCartCheckoutItemId;

                try {
                    await ref.#fluentCartCart.removeProduct(itemId);
                    const newCartData = await ref.load();

                    if (!newCartData || Object.keys(newCartData).length === 0) {
                        location.reload();
                    }
                } catch (error) {
                }
            }
        });
    }

    formatErrorFields() {
        const containers = document.querySelectorAll("[data-fluent-cart-checkout-page-form-section]");
        containers.forEach(container => {
            const errors = container.querySelectorAll("[data-fluent-cart-checkout-page-form-error]");
            errors.forEach(error => {
                const cloned = error.cloneNode(true);
                error.remove();
                container.appendChild(cloned);
            });
        });
    }

    // Custom-field dropdowns marked searchable; the native select stays the form value.
    initSearchableSelects() {
        this.form.querySelectorAll('select[data-fct-searchable="yes"]').forEach((select) => {
            if (select._niceSelect) {
                return;
            }
            select.nextElementSibling?.classList?.contains('fct-nice-select') && select.nextElementSibling.remove();

            const emptyOption = select.querySelector('option[value=""]');
            // NiceSelect would list the empty option as a choice, so hand it the real options.
            const data = Array.from(select.options)
                .filter((option) => option.value !== '')
                .map((option) => ({value: option.value, text: option.textContent.trim(), selected: option.defaultSelected}));
            new NiceSelect(select, {
                placeholder: emptyOption?.textContent.trim() || (select.getAttribute('aria-label') || '') + (select.required ? ' *' : ''),
                // the chip list NiceSelect draws above a multi-select is unstyled here; the header shows the picks
                showSelectedItems: false,
                // an optional single select can go back to no answer
                clearable: !select.required && !select.multiple,
                data
            });

            // CSS can't see an empty multi-select, so the wrapper carries the state.
            const wrapper = select.closest('[data-fct-field="select"]');
            const syncEmpty = () => wrapper?.classList.toggle('fct-select-empty', Array.from(select.selectedOptions).every((option) => option.value === ''));
            select.addEventListener('change', syncEmpty);
            syncEmpty();
        });
    }

    init() {

        this.bindErrorCleanupListeners();

        this.form.addEventListener("submit", (e) => {
            e.preventDefault();
            if (e.detail !== undefined) {
                return;
            }
            this.handleOrder(e);
        });

        if (this.buttons) {
            this.buttons.addEventListener("click", (event) => {
                event.preventDefault();
                this.form.dispatchEvent(new Event("submit", {bubbles: true, cancelable: true}));
            });
        }
    }

    loadPaymentEmbedModules() {
        this.#paymentLoader.load();
    }

    handleShippingForm(form) {
        this.disableRequiredShipping();
        const checkoutHandler = this;

        const shipToDifferent = form.querySelector("[data-fluent-cart-ship-to-different-address]");
        const shippingFields = form.querySelector("[data-fluent-cart-checkout-page-shipping-fields]");
        if (shipToDifferent?.checked) {
            this.#shippingToDifferent = true;
            shippingFields.style.display = 'block';
            const shippingInputs = shippingFields.querySelectorAll('input[data-required="disabled"]');
            shippingInputs.forEach(input => {
                input.dataset.required = "yes";
                input.required = true;
            });
        }
        if (shipToDifferent) {
            shipToDifferent.addEventListener("change", function (e) {
                const shippingFields = form.querySelector("[data-fluent-cart-checkout-page-shipping-fields]");
                if (this.checked) {
                    shippingFields.style.display = 'block';
                    const shippingInputs = shippingFields.querySelectorAll('input[data-required="disabled"]');
                    shippingInputs.forEach(input => {
                        input.dataset.required = "yes";
                        input.required = true;
                    });
                } else {
                    checkoutHandler.disableRequiredShipping();
                }
            });
        }
    }

    disableRequiredShipping() {
        const shippingFieldsWrapper = this.form.querySelector("[data-fluent-cart-checkout-page-shipping-fields]");
        if (shippingFieldsWrapper) {
            shippingFieldsWrapper.style.display = 'none';
            const shippingInputs = shippingFieldsWrapper.querySelectorAll('input[data-required="yes"]');
            shippingInputs.forEach(input => {
                input.dataset.required = "disabled";
                input.required = false;
            });
        }
    }

    buttonState(state, message, buttonState = "disabled") {
        if (buttonState === "disabled") {
            this.#paymentLoader.disableCheckoutButton(message);
        } else if (buttonState === "hide") {
            this.#paymentLoader.hideCheckoutButton();
        } else {
            this.#paymentLoader.enableCheckoutButton(message);
        }
        this.form.classList.add("fluent_cart_" + state);
    }

    isSubmitting() {
        return this.#isSubmitting;
    }

    endSubmission() {
        this.#isSubmitting = false;
    }

    async handleOrder(e) {
        if (this.isSubmitting()) {
            return;
        }
        // Rates still loading, or no options: the section already says so.
        if (shippingMethodMissing(this.form)) {
            if (this.form.querySelector('input[name="fc_shipping_method"]') && !this.form.querySelector('[data-fct-pending-rate-sources]')) {
                showShippingMethodError(this.form, this.translate('You must select a shipping method.'));
            }
            return false;
        }
        if (this.checkoutUiService.isCheckoutButtonDisabled()) {
            return;
        }
        const errorMessages = document.querySelectorAll('.fct-error-message');
        errorMessages.forEach(msg => msg.remove());

        this.payMethod = this.#paymentLoader.payMethod;
        const paymentElementState = window["is_" + this.payMethod + "_ready"];

        if (this.payMethod !== "offline_payment" && !paymentElementState) {
            window.dispatchEvent(
                new CustomEvent("fluent_cart_validate_checkout_" + this.payMethod)
            );
            return false;
        }

        this.#isSubmitting = true;
        this.#paymentLoader.disableCheckoutButton(this.translate("Processing Order..."));

        // Safari drops the user gesture across any await, so a wallet sheet has to
        // start opening here — still inside the click — not after the order request.
        const preparations = [];
        window.dispatchEvent(new CustomEvent("fluent_cart_before_checkout_" + this.payMethod, {
            detail: {
                // A rejection vetoes too — collection state is unknown.
                waitFor: (promise) => preparations.push(
                    Promise.resolve(promise).catch(() => false)
                )
            }
        }));

        if (preparations.length && (await Promise.all(preparations)).includes(false)) {
            this.cleanupAfterProcessing();
            return false;
        }

        const loaderElement = '<div class="fct-loader-spinner"></div>';
        let processingDiv = document.querySelector('.fct-order-processing');
        if (!processingDiv) {
            processingDiv = this.createProcessingDiv(loaderElement);
            document.body.appendChild(processingDiv);
        } else {
            processingDiv.classList.remove('fct-loader-hidden');
        }

        this.removeValidationErrors();
        clearShippingMethodError(this.form);

        const callbacks = window.fluentCartCheckout?.beforeCheckoutCallbacks;

        let proceed = true;
        if (Array.isArray(callbacks)) {
            try {
                for (let callback of callbacks) {
                    if (typeof callback === "function") {
                        let result = await callback({
                            paymentLoader: this.#paymentLoader
                        });
                        proceed = proceed && result;
                    }
                }
            } catch (error) {
                this.cleanupAfterProcessing();
                return false;
            }
        }

        if (proceed === false) {
            // A vetoing callback shows its own message — re-enable the button
            // and hide the spinner so checkout isn't left permanently stuck.
            this.cleanupAfterProcessing();
            return;
        }

        try {
            let data = await this.#submitWithSecurityToken();

            // An expired or reused token is refused before any order exists, so one retry is safe.
            if (data?.code === 'turnstile_invalid') {
                data = await this.#submitWithSecurityToken();
            }

            if (data === false) {
                return false;
            }

            if (data.status === 'success') {
                window.fluentCartUtmManager?.clear();
                this.handleSuccessfulResponse(data);
                return data;
            } else {
                // Re-priced (new rate or currency): reload so the total and the
                // payment form match what will be charged; the notice shows after
                if (data?.reload) {
                    // Without ?currency=, which would switch back to the old one
                    const url = new URL(window.location.href);
                    url.searchParams.delete('currency');
                    window.location.replace(url.toString());
                    return false;
                }
                if (data?.errors && typeof data?.errors === 'object') {
                    let message = '';
                    for (const fieldKey in data.errors) {
                        this.handleErrorMessage(data.errors, fieldKey);
                        const errorData = data.errors[fieldKey];
                        const firstError = Object.values(errorData)[0];
                        message += firstError + ' \n';
                    }
                    const shippingErrors = data.errors.shipping_method;
                    if (shippingErrors && typeof shippingErrors === 'object') {
                        showShippingMethodError(this.form, Object.values(shippingErrors)[0]);
                    }
                    this.showCustomFieldErrors(data.errors);
                    new Toastify({
                        text: message,
                        className: "warning",
                        duration: 1500
                    }).showToast();
                    this.cleanupAfterProcessing();
                    return false;
                }
                this.showValidationErrors(data?.errors);
                let message = data?.message || data?.message;
                if (message) {
                    this.showProductValidationError(message);
                }
                this.cleanupAfterProcessing();
                return false;
            }
        } catch (data) {
            this.cleanupAfterProcessing();
            return false;
        }
    }

    // Resolves to the response data, or false when no security token could be obtained.
    async #submitWithSecurityToken() {
        const formData = this.prepareFormData();

        if (!await this.#turnstileHandler.handleCheckoutSecurityVerification(formData)) {
            return false;
        }

        this.removeValidationErrors();
        const response = await this.submitCheckoutForm(formData);
        const data = await response.json();

        // Reset Turnstile widget for next verification
        if (this.#turnstileHandler) {
            this.#turnstileHandler.reset();
        }

        return data;
    }

    handleErrorMessage(errors, fieldKey) {

        const formSections = document.querySelectorAll('[data-fct-checkout-form-section]');

        formSections.forEach(formSection => {
            // Loop through each error configuration
            Object.entries(this.#errorConfig).forEach(([errorSelector, fieldKeys]) => {
                const errorContainer = formSection.querySelector(errorSelector);

                if (!errorContainer) return;

                const messages = this.getFieldsPriorityBaseErrors(errors, fieldKeys);


                if (Array.isArray(messages) && messages.length) {
                    errorContainer.classList.add('show_error');
                    errorContainer.innerHTML = messages
                        .map(err =>
                            `<span data-fct-error-field="${err.field}">${err.message}</span>`
                        )
                        .join('');
                } else {
                    errorContainer.classList.remove('show_error');
                    errorContainer.innerHTML = '';
                }
            });
        });

    }

    getFieldsPriorityBaseErrors(errors, fieldKeys) {
        const messages = [];

        fieldKeys.forEach(key => {
            const fieldErrors = errors[key];
            if (!fieldErrors) return;

            // Take Required error as per key
            if (fieldErrors.required) {
                messages.push({
                    field: key,
                    message: fieldErrors.required
                });
                return;
            }

            // Otherwise take invalid and other errors as per key
            Object.entries(fieldErrors).forEach(([type, message]) => {
                if (type !== 'required') {
                    messages.push({
                        field: key,
                        message
                    });
                }
            });
        });

        return messages;
    }

    // Custom fields sit outside #errorConfig, so each error goes right under its field.
    showCustomFieldErrors(errors) {
        Object.entries(errors).forEach(([name, fieldErrors]) => {
            // The error key is the input name; multi-value inputs add `[]`.
            // A file field may have no stored file yet, so its picker stands in.
            const input = name.startsWith('custom_fields[') && this.form.querySelector(`[name="${CSS.escape(name)}"], [name="${CSS.escape(name + '[]')}"], [data-fct-file-input="${CSS.escape(name)}"]`);
            const wrapper = input && input.closest('.fct_custom_field');
            if (!wrapper || !fieldErrors || typeof fieldErrors !== 'object') return;

            const errorEl = document.createElement('div');
            errorEl.id = `${wrapper.id}_error`;
            errorEl.className = 'fct_form_error show_error fct_custom_field_error';
            errorEl.setAttribute('role', 'alert');
            errorEl.dataset.fctCustomFieldError = name;
            if (fieldErrors.required) {
                // The page drops it when a live rule makes the field optional.
                errorEl.dataset.fctRequiredError = '';
            }
            const message = document.createElement('span');
            message.textContent = fieldErrors.required || Object.values(fieldErrors)[0];
            errorEl.appendChild(message);

            // Below the joined input group, so the error does not split its borders.
            let anchor = wrapper.closest('.fct_checkout_input_group') || wrapper;
            while (anchor.nextElementSibling?.matches('.fct_custom_field_error')) {
                anchor = anchor.nextElementSibling;
            }
            anchor.after(errorEl);

            wrapper.querySelectorAll('input, select, textarea').forEach(input => {
                input.setAttribute('aria-invalid', 'true');
                const describedBy = (input.getAttribute('aria-describedby') || '').split(' ').filter(Boolean);
                input.setAttribute('aria-describedby', [...describedBy, errorEl.id].join(' '));
            });
        });
    }

    clearCustomFieldError(name) {
        clearCustomFieldError(this.form, name);
    }

    clearFieldError(fieldName) {
        if (fieldName.startsWith('custom_fields[')) {
            this.clearCustomFieldError(fieldName.replace(/\[\]$/, ''));
            return;
        }

        Object.entries(this.#errorConfig).forEach(([selector, fields]) => {
            if (!fields.includes(fieldName)) return;

            const errorEl = document.querySelector(selector);
            if (!errorEl) return;

            const fieldError = errorEl.querySelector(
                `[data-fct-error-field="${fieldName}"]`
            );

            if (!fieldError) return;

            fieldError.classList.add('fct-error-leave');

            fieldError.addEventListener(
                'transitionend',
                () => {
                    fieldError.remove();

                    // hide container if empty
                    if (!errorEl.querySelector('span')) {
                        errorEl.classList.remove('show_error');
                    }
                },
                { once: true }
            );
        });
    }

    bindErrorCleanupListeners() {
        const handler = (e) => {
            const field = e.target;
            if (!field.name) return;
            // A cleared custom answer drops its error too; core fields keep theirs until refilled.
            if (!field.value?.trim() && !field.name.startsWith('custom_fields[')) return;

            this.clearFieldError(field.name);
        };

        document.addEventListener('input', handler);

        document.addEventListener('change', handler);
    }

    createProcessingDiv(loaderElement) {
        const processingDiv = document.createElement('div');
        processingDiv.className = 'fct-order-processing';
        processingDiv.innerHTML = loaderElement + "<br/><div class='loading-status'>" + this.translate("Order Processing...") + "</div><div class='fct-browser-notify'>" + this.translate("Please Don't close the browser") + "</div>";
        return processingDiv;
    }

    prepareFormData() {
        const formData = new FormData(this.form);
        formData.append("_wpnonce", this.nonce);

        const shownCurrency = window.fluentcart_checkout_vars?.currency;
        if (shownCurrency) {
            formData.append("fct_shown_currency", shownCurrency);
        }

        // The quote this page was priced at; a rate refreshed in another tab is refused
        const shownQuote = window.fluentcart_checkout_vars?.quote_revision;
        if (shownQuote) {
            formData.append("fct_shown_quote", shownQuote);
        }

        const utmData = window.fluentCartUtmManager?.get() || {};

        Object.keys(utmData).forEach((key) => {
            const value = utmData[key];
            if (value) {
                formData.append(`utm_data[${key}]`, value);
            }
        });

        return formData;
    }

    async submitCheckoutForm(formData) {
        formData.append("user_tz", this.#timezone);

        // Convert object to URLSearchParams
        const params = new URLSearchParams();

        const addedKeys = new Set();

        for (const [key, value] of formData.entries()) {
            if (key.endsWith('[]') || !addedKeys.has(key)) {
                params.append(key, value);
                addedKeys.add(key);
            }
        }

        let url = this.checkoutUrl.toString();

        return await fetch(url, {
            method: 'POST',
            headers: {
                'X-WP-Nonce': window.fluentCartCheckout.nonce,
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params
        });
    }

    async handleSuccessfulResponse(data) {

        const callbacks = window.fluentCartCheckout?.afterCheckoutCallbacks;
        let completedCallbacks = 0;

        if (Array.isArray(callbacks)) {
            for (let callback of callbacks) {
                if (typeof callback === "function") {
                    try {
                        await callback(data);
                        completedCallbacks++;
                    } catch (error) {
                        // The order is placed; a failing extension must not block the receipt redirect.
                    }
                }
            }
        }

        const searchParams = new URLSearchParams(window.location.search);
        if (!searchParams.has('fct_cart_hash') && window.fluentCartCart) {
            window.fluentCartCart.broadcastCartCleared();
        }

        if (data?.redirect_to) {
            this.buttonState(
                "order_processing",
                this.translate("Please wait..."),
                data?.buttonState
            );
            // Check if we're in an iframe (modal checkout)
            if (window.self !== window.top) {
                // We're in an iframe, redirect the parent window
                window.top.location.href = data.redirect_to;
            } else {
                // Normal redirect
                window.location.href = data.redirect_to;
            }
        }

        if (data?.actionName === "custom") {
            window.dispatchEvent(
                new CustomEvent(
                    "fluent_cart_payment_next_action_" + data?.nextAction,
                    {
                        detail: {
                            response: data,
                        }
                    }
                )
            );
        } else if (data?.actionName === "redirect") {
            // Check if we're in an iframe (modal checkout)
            if (window.self !== window.top) {
                // We're in an iframe, redirect the parent window
                window.top.location.href = data?.payment_args?.checkout_url;
            } else {
                // Normal redirect
                window.location.href = data?.payment_args?.checkout_url;
            }
        } else if (!data?.redirect_to && !completedCallbacks) {
            // Nothing will navigate away, so the overlay would spin forever.
            // A completed after-checkout callback may own navigation; leave it be.
            this.cleanupAfterProcessing();
            this.showProductValidationError(this.translate("Something went wrong"));
        }
    }

    cleanupAfterProcessing() {
        this.#isSubmitting = false;
        const processingDiv = document.querySelector('.fct-order-processing');
        if (processingDiv) {
            processingDiv.classList.add('fct-loader-hidden');
        }
        this.#paymentLoader.enableCheckoutButton(this.translate("Place Order"));
    }

    removeValidationErrors() {
        this.form.querySelectorAll('[data-fct-custom-field-error]').forEach(el => {
            this.clearCustomFieldError(el.dataset.fctCustomFieldError);
        });
        document.querySelectorAll("[data-fluent-cart-checkout-page-form-input-wrapper]").forEach(el => {
            el.classList.remove("has-error");
        });
        document.querySelectorAll("[data-fluent-cart-checkout-page-form-error]").forEach(el => {
            el.innerHTML = "";
        });
        document.querySelectorAll("[data-fluent-cart-checkout-page-form-section]").forEach(el => {
            el.classList.remove("has-error");
        });
    }

    showProductValidationError(error = this.translate("Error! Please update cart items!")) {
        new Toastify({
            text: '<span class="warn warning"></span>' + error,
            className: "warning",
            escapeMarkup: false,
            duration: 3000,
            close: true,
            style: {
                color: "#000",
                background: "#ffffff",
            },
        }).showToast();
    }

    showValidationErrors(errors) {
        if (!errors || Object.keys(errors).length < 1) return;

        for (const fieldId in errors) {
            const containers = document.querySelectorAll("[data-fluent-cart-checkout-page-form-section]");
            const input = this.form.querySelector('#' + fieldId);
            //const input = document.getElementById(fieldId);
            if (input) {
                if (input.closest("[data-fluent-cart-checkout-page-form-input-wrapper]")) {
                    input.closest("[data-fluent-cart-checkout-page-form-input-wrapper]").classList.add("has-error");
                }
                containers.forEach(container => container.classList.add("has-error"));

                const errorMessages = errors[fieldId];
                if (typeof errorMessages === "object") {
                    let errorMessage = "";
                    let index = 0;
                    const errorCount = Object.entries(errorMessages).length;

                    for (const messageId in errorMessages) {
                        errorMessage += errorMessages[messageId];
                        if (index !== errorCount) {
                            errorMessage += "<br>";
                        }
                        index++;
                        break;
                    }

                    new Toastify({
                        text: errorMessage,
                        className: "warning",
                        escapeMarkup: false,
                        duration: 1500,
                        style: {
                            color: "#000",
                            background: "#ffffff",
                        },
                    }).showToast();

                    if (fieldId === 'order_notes') {
                        new Toastify({
                            text: '<span class="warn error"></span>' + errorMessage,
                            className: "error",
                            escapeMarkup: false,
                            duration: 1500,
                            style: {
                                color: "#000",
                                background: "#ffffff",
                            },
                        }).showToast();
                    }
                    const selector = `[data-fluent-cart-checkout-page-form-error][for="${input.name}"]`;
                    document.querySelector(selector).innerHTML = errorMessage;
                    document.querySelector(selector).classList.add("show_error");

                }
            } else if (fieldId === 'shipping_method') { // shipping method element structure is different from other input fields
                const shippingMethodsWrapper = document.querySelector("[data-fluent-cart-checkout-page-shipping-methods-wrapper]");
                if (shippingMethodsWrapper) {
                    shippingMethodsWrapper.classList.add("has-error");
                    shippingMethodsWrapper.querySelector("[data-fluent-cart-checkout-page-form-error]").innerHTML = errors[fieldId];
                }
            } else {
                new Toastify({
                    text: '<span class="warn warning"></span>' + this.translate("Validation Error! Please fill required fields!"),
                    className: "warning",
                    escapeMarkup: false,
                    duration: 1300,
                    style: {
                        color: "#000",
                        background: "#ffffff",
                    },
                }).showToast();
            }
        }

    }

    handleCartItemsCollapse() {
        const toggleItems = () => {
            const wrapper = this.form.querySelector("[data-fluent-cart-checkout-page-cart-items-wrapper]");
            wrapper.classList.toggle('box_closed');
            CheckoutHelper.syncCartItemsState(wrapper);
        };

        this.form.addEventListener('click', (e) => {
            const toggle = e.target.closest('[data-fluent-cart-checkout-cart-items-toggle]');
            if (toggle) {
                toggleItems();
            }
        });

        // The toggle is a div with role="button", so the keys a <button> gets are added here
        this.form.addEventListener('keydown', (e) => {
            const toggle = e.target.closest('[data-fluent-cart-checkout-cart-items-toggle]');
            if (toggle && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault();
                toggleItems();
            }
        });
    }

    handleCouponItemsCollapse() {
        const toggleElement = document.querySelector("[data-fluent-cart-checkout-coupon-items-toggle]");
        const targetElement = document.querySelector("[data-fluent-cart-checkout-coupon-items-wrapper]");

        if (toggleElement && targetElement) {
            toggleElement.addEventListener("click", () => {
                toggleElement.classList.toggle("active");
                targetElement.style.display = targetElement.style.display === 'none' ? 'block' : 'none';
            });
        }
    }

    handlePhoneInput() {
        const billingPhoneInput = document.querySelector("[data-fluent-cart-checkout-page-form-input-wrapper][id='billing_phone_wrapper'] input");
        const shippingPhoneInput = document.querySelector("[data-fluent-cart-checkout-page-form-input-wrapper][id='shipping_phone_wrapper'] input");

        const validatePhone = (input) => {
            if (!input) return;

            // Limit to 15 characters
            if (input.value.length > 15) {
                input.value = input.value.substring(0, 15);
            }
        };

        if (billingPhoneInput) {
            billingPhoneInput.addEventListener('input', () => validatePhone(billingPhoneInput));
            billingPhoneInput.addEventListener('paste', () => {
                setTimeout(() => validatePhone(billingPhoneInput), 0);
            });
        }

        if (shippingPhoneInput) {
            shippingPhoneInput.addEventListener('input', () => validatePhone(shippingPhoneInput));
            shippingPhoneInput.addEventListener('paste', () => {
                setTimeout(() => validatePhone(shippingPhoneInput), 0);
            });
        }
    }

    handleOrderNotesToggle() {

        let toggleItems = this.form.querySelectorAll("[data-fct-item-toggle-control]");
        toggleItems.forEach(item => {
            item.addEventListener('click', () => {
                // get the parent element with the attribute data-fct-item
                const parent = item.closest("[data-fct-item-toggle]");
                if (parent) {
                    parent.classList.toggle('active');
                }
            });
        });

        if (!this.#orderNotesToggle) return;
        this.#orderNotesToggle.addEventListener('click', () => {
            this.#orderNotesToggle.classList.toggle('active');
            this.#orderNotesWrapper.classList.toggle('active');
        });
    }
}

export default FluentCartCheckoutHandler;
