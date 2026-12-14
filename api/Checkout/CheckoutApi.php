<?php

namespace FluentCart\Api\Checkout;

use FluentCart\Api\Resource\FrontendResource\CustomerAddressResource;
use FluentCart\Api\Resource\FrontendResource\CustomerResource;
use FluentCart\Api\PaymentMethods;
use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Events\StockChanged;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\ShippingMethod;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\CheckoutService;
use FluentCart\App\Services\Checkout\CheckoutException;
use FluentCart\App\Services\Checkout\CheckoutService as PlaceOrderService;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\OrderService;
use FluentCart\App\Services\RateLimiter;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\Framework\Http\Response;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Support\Str;
use FluentCart\Framework\Validator\Validator;

class CheckoutApi
{
    /**
     * @throws \Exception
     */

    /**
     * The theme checkout's place-order answer. The work is done by
     * CheckoutService; this sends its result or refusal as JSON.
     */
    public static function placeOrder(array $data, $fromCheckout = false)
    {
        // The theme's per-IP limit; other callers of the service bring their own.
        RateLimiter::isSpamming('place_order_attempt', 5, 60, true);

        try {
            $result = PlaceOrderService::placeOrder($data, $fromCheckout, static::class);
        } catch (CheckoutException $e) {
            wp_send_json($e->toPayload(), $e->getStatus());
        }

        wp_send_json($result, 200);
    }

    /**
     * Lets CheckoutService run the protected shipping steps through the class
     * placeOrder() was called on, so a subclass's overrides apply.
     *
     * @internal
     */
    public static function runShippingStep(string $step, array $args)
    {
        if (!in_array($step, ['resolveShippingRate', 'normalizeShippingMethodId', 'shippingQuoteSnapshot'], true)) {
            throw new \InvalidArgumentException('Unknown checkout shipping step: ' . $step);
        }

        return static::$step(...$args);
    }

    public static function updateStock($order)
    {
        // pluck product ids to update product default variation as stock has changed
        $productIds = OrderService::pluckProductIds($order);
        if (!empty($productIds)) {
            (new StockChanged($productIds))->dispatch();
        }
    }

    public static function createCustomerWithAddress($customer, $orderData, $billingAddress, $shippingAddress)
    {
        if (empty($customer)) {
            $customer = static::createNewCustomer($orderData, $billingAddress, $shippingAddress);
        } else if ($customer instanceof Customer) {
            static::updateExistingCustomer($customer, $orderData, $billingAddress, $shippingAddress);
        }

        return $customer;
    }

    private static function createNewCustomer($orderData, &$billingAddress, $shippingAddress)
    {
        global $current_user;
        if ($current_user->ID) {
            $billingAddress['email'] = $current_user->user_email;
            $billingAddress['user_id'] = $current_user->ID;
        } else {
            unset($billingAddress['user_id']);
        }

        $customer = CustomerResource::create($billingAddress);
        $customer = Arr::get($customer, 'data', null);
        $customerId = Arr::get($customer, 'id', null);
        if ($customer && $customer->wasRecentlyCreated) {
            static::createCustomerAddress($billingAddress, $customerId);
            static::createCustomerAddress($shippingAddress, $customerId);
        }

        return $customer;
    }

    private static function updateExistingCustomer($customer, $orderData, $billingAddress, $shippingAddress)
    {
        // Order addresses come from this checkout; saved profile data needs proof.
        if (!is_user_logged_in() || (int) $customer->user_id !== get_current_user_id()
            || EmailVerificationService::isRequired(get_current_user_id())) {
            return;
        }
        $customer->load(['billing_address', 'shipping_address']);

        if ($customer->billing_address->count() < 1) {
            static::createCustomerAddress($billingAddress, $customer->id);
        }
        if ($customer->shipping_address->count() < 1) {
            static::createCustomerAddress($shippingAddress, $customer->id);
        }
    }

    public static function shouldCreateUser($data, $billingAddress): bool
    {
        $accountCreationMod = (new StoreSettings())->get('user_account_creation_mode');
        $hasSubscription = (CartCheckoutHelper::make())->hasSubscription() === 'yes';
        if ($accountCreationMod === 'all' || $hasSubscription) {
            return true;
        }

        if (is_user_logged_in()) {
            return false;
        }

        $allow_create_account = Arr::get($data, 'others.allow_create_account') === 'yes';

        $userEmail = Arr::get($billingAddress, 'email');
        $user = get_user_by('email', $userEmail);

        return ($allow_create_account && $accountCreationMod === 'user_choice') || !empty($user);
    }

    private static function createCustomerAddress(array $address, $customerId)
    {
        CustomerAddressResource::create($address, ['id' => $customerId]);
    }

    /**
     * Check if a customer is logged in and has the given address type.
     *
     * @param string $type Address type to check ('billing' or 'shipping').
     * @return bool True if the customer is logged in and the address is available.
     */
    private static function hasCustomerWithAddress(string $type): bool
    {
        $addressType = $type . '_address';
        $currentCustomer = \FluentCart\Api\Resource\CustomerResource::getCurrentCustomer();

        return !empty($currentCustomer) && $currentCustomer->$addressType->count() === 1;
    }


    /**
     * Validate the data against the provided rules.
     * @return array
     */

    public static function billingRules($data = []): array
    {
        $baseRules = [
            'billing_full_name' => 'required|sanitizeText|maxLength:255',
            'billing_email'     => 'required|sanitizeText|email|maxLength:255',
            'order_notes'       => 'nullable|sanitizeTextArea|maxLength:200',
        ];

        return static::generateAddressRules('billing', $data, $baseRules, 'getBillingAddressFields');
    }

    public static function shippingIdRules(): array
    {
        return [
            'shipping_address' => 'exists:fct_customer_addresses,id',
        ];
    }

    public static function shippingRules($data = []): array
    {
        $baseRules = [
            'shipping_full_name' => 'required|sanitizeText|maxLength:255'
        ];

        return static::generateAddressRules('shipping', $data, $baseRules, 'getShippingAddressFields');

    }

    /**
     * Validate the data against the provided rules.
     *
     * @return false|\WP_Error|string
     */

    public static function validateData($data, Cart $cart, CheckoutService $cartCheckoutService, $prevOrder)
    {
        $data = static::stripSmartCodes($data);

        $shippingRequired = $cart->requireShipping();
        $isDifferentShipping = $shippingRequired && Arr::get($data, 'ship_to_different', 'no') === 'yes';
        $fulfillmentType = $shippingRequired ? 'physical' : 'digital';

        $billingValidations = array_filter(CheckoutFieldsSchema::getCheckoutFieldsRequirements('billing', $fulfillmentType, !$isDifferentShipping));

        // Name fields are validated separately below (full_name/first_name/last_name)
        // vat_number uses field name fct_billing_tax_id and is validated separately in the B2B block below
        unset($billingValidations['full_name'], $billingValidations['first_name'], $billingValidations['last_name'], $billingValidations['vat_number']);

        if (!isset($billingValidations['country']) && empty($data['billing_country'])) {
            $data['billing_country'] = (new StoreSettings())->get('store_country');
        }

        $billingAddress = [];
        foreach ($billingValidations as $key => $billingValidation) {
            $billingAddress[$key] = Arr::get($data, 'billing_' . $key, '');
        }
        if (!isset($billingAddress['country'])) {
            $billingAddress['country'] = !empty($data['billing_country'])
                ? $data['billing_country']
                : (new StoreSettings())->get('store_country');
        }

        $shippingAddress = [];
        $shippingValidations = [];
        if ($isDifferentShipping) {
            $shippingValidations = array_filter(CheckoutFieldsSchema::getCheckoutFieldsRequirements('shipping', 'physical'));
            // Name fields are validated via billing basic_info, not shipping address
            unset($shippingValidations['full_name'], $shippingValidations['first_name'], $shippingValidations['last_name'], $shippingValidations['company_name']);
            foreach ($shippingValidations as $key => $shippingValidation) {
                $shippingAddress[$key] = Arr::get($data, 'shipping_' . $key, '');
            }
        }

        if (Arr::get($data, 'ship_to_different', 'no') === 'yes') {
            if (!isset($data['shipping_country'])) {
                // get store country
                $data['shipping_country'] = (new StoreSettings())->get('store_country');
            }
            if (!isset($shippingAddress['country'])) {
                // get store country
                $shippingAddress['country'] = (new StoreSettings())->get('store_country');
            }

        }

        $errors = [];

        $agreeTermsRequired = CheckoutFieldsSchema::isTermsRequired();

        $customTitles = [
            'address_1' => __('Street Address', 'fluent-cart'),
            'address_2' => __('Apt, Suite, Unit', 'fluent-cart'),
            'country'   => __('Country', 'fluent-cart'),
            'state'     => __('State', 'fluent-cart'),
            'city'      => __('City', 'fluent-cart'),
            'postcode'  => __('Postcode', 'fluent-cart'),
            'phone'     => __('Phone', 'fluent-cart'),
        ];

        foreach ($billingValidations as $key => $rule) {
            $value = Arr::get($billingAddress, $key, '');
            $prefixedKey = 'billing_' . $key;
            $titledKey = $customTitles[$key] ?? Str::headline($key);

            if ($key === 'country') {
                $countries = LocalizationManager::getInstance()->countries();

                if ($rule === 'required' && empty($value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['required'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is required.', 'fluent-cart'),
                        $titledKey
                    );
                    continue;
                }

                if (!empty($value) && !Arr::has($countries, $value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['invalid'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is invalid.', 'fluent-cart'),
                        $titledKey
                    );
                    continue;
                }

                continue;
            }

            if ($key === 'state') {
                $country = Arr::get($billingAddress, 'country', '');

                $states = LocalizationManager::getInstance()->statesOptions($country);

                if (empty($states)) {
                    continue;
                }

                if ($rule === 'required' && empty($value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['required'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is required.', 'fluent-cart'),
                        $titledKey
                    );
                    continue;
                }

                if (!empty($value) && !in_array($value, array_column($states, 'value'))) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['invalid'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is invalid.', 'fluent-cart'),
                        $titledKey
                    );
                }

                continue;
            }

            if ($rule === 'required' && empty($value)) {
                if (!isset($errors[$key])) {
                    $errors[$prefixedKey] = [];
                }
                $errors[$prefixedKey]['required'] = sprintf(
                /* translators: %s attribute name */
                    __('%s is required.', 'fluent-cart'),
                    $titledKey
                );
            }
        }

        foreach ($shippingValidations as $key => $rule) {
            $value = Arr::get($shippingAddress, $key, '');
            $prefixedKey = 'shipping_' . $key;
            $titledKey = $customTitles[$key] ?? Str::headline($key);

            if ($key === 'country') {
                $countries = LocalizationManager::getInstance()->countries();

                if ($rule === 'required' && empty($value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['required'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is required.', 'fluent-cart'),
                        $titledKey
                    );

                    continue;
                }

                if (!empty($value) && !Arr::has($countries, $value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['invalid'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is invalid.', 'fluent-cart'),
                        $titledKey
                    );
                    continue;
                }

                continue;
            }

            if ($key === 'state') {
                $country = Arr::get($shippingAddress, 'country', '');

                $states = LocalizationManager::getInstance()->statesOptions($country);

                if (empty($states)) {
                    continue;
                }

                if ($rule === 'required' && empty($value)) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['required'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is required.', 'fluent-cart'),
                        $titledKey
                    );

                    continue;
                }

                if (!empty($value) && !in_array($value, array_column($states, 'value'))) {
                    if (!isset($errors[$key])) {
                        $errors[$prefixedKey] = [];
                    }
                    $errors[$prefixedKey]['invalid'] = sprintf(
                    /* translators: %s attribute name */
                        __('%s is invalid.', 'fluent-cart'),
                        $titledKey
                    );
                }

                continue;
            }

            if ($rule === 'required' && empty($value)) {
                if (!isset($errors[$key])) {
                    $errors[$prefixedKey] = [];
                }
                $errors[$prefixedKey]['required'] = sprintf(
                /* translators: %s attribute name */
                    __('%s is required.', 'fluent-cart'),
                    $titledKey
                );
            }
        }

        $basicInfoFields = (CheckoutFieldsSchema::getNameEmailFieldsSchema())['fields'];

        foreach ($basicInfoFields as $field) {
            $fieldName = (string)Arr::get($field, 'name', '');
            $isRequired = Arr::get($field, 'required', 'no') === 'yes';
            if ($fieldName && $isRequired) {
                $value = Arr::get($data, $fieldName, '');
                if (empty($value)) {
                    Arr::set($errors, $fieldName . '.required', sprintf(
                    /* translators: %s attribute name */
                        __('%s is required.', 'fluent-cart'),
                        Arr::get($field, 'aria-label')
                    ));
                }
            }
        }

        $isB2B = Arr::get($data, 'is_business', 'no') === 'yes' || CheckoutFieldsSchema::isB2BOnlyMode();

        // Required only when the page shows the field; it is hidden while the gateway collects the tax.
        $postedMethod = (string) Arr::get($data, '_fct_pay_method', '');
        $vatFieldHidden = $postedMethod
            ? PaymentMethods::routeCollectsTax($postedMethod, $cart)
            : !empty(Arr::get($cart->checkout_data, 'gateway_collects_tax')) && TaxModule::isTaxEnabled();
        if ($isB2B && CheckoutFieldsSchema::isVatNumberRequired() && !$vatFieldHidden) {
            $vatNumber = Arr::get($data, 'fct_billing_tax_id', '');
            if (empty($vatNumber)) {
                $errors['fct_billing_tax_id']['required'] = __('VAT / Tax ID is required.', 'fluent-cart');
            }
        }

        if ($isB2B && CheckoutFieldsSchema::isCompanyNameRequired()) {
            $companyName = Arr::get($data, 'billing_company_name', '');
            if (empty($companyName)) {
                $errors['billing_company_name']['required'] = __('Company Name is required.', 'fluent-cart');
            }
        }

        if ($isB2B && CheckoutFieldsSchema::isLegalRegistrationIdRequired()) {
            $legalRegId = Arr::get($data, 'billing_legal_registration_id', '');
            if (empty($legalRegId)) {
                $errors['billing_legal_registration_id']['required'] = __('Legal Registration ID is required.', 'fluent-cart');
            }
        }

        if (empty($data['agree_terms']) && $agreeTermsRequired) {
            $errors['agree_terms']['required'] = __('You must agree to the terms and conditions.', 'fluent-cart');
        }

        if (empty($data['billing_email']) || !is_email($data['billing_email'])) {
            $errors['billing_email']['invalid'] = __('Email must be a valid email address.', 'fluent-cart');
        }

        if (CheckoutFieldsSchema::isFullNameRequired()) {
            if (empty($data['billing_full_name'])) {
                $errors['billing_full_name']['required'] = __('Full name is required.', 'fluent-cart');
            }
        } else {
            if (empty($data['billing_first_name'])) {
                $errors['billing_first_name']['required'] = __('First name is required.', 'fluent-cart');
            }

            if(CheckoutFieldsSchema::isLastNameRequired()) {
                if (empty($data['billing_last_name'])) {
                    $errors['billing_last_name']['required'] = __('Last name is required.', 'fluent-cart');
                }
            }
        }

        // Password managers that cannot reach the card iframe sometimes type the
        // card number into the focused name field. Stripe rejects that name, and
        // we must not store the number.
        foreach (['billing_full_name', 'billing_first_name', 'billing_last_name'] as $nameKey) {
            if (empty($errors[$nameKey]) && static::containsCardNumber(Arr::get($data, $nameKey, ''))) {
                $errors[$nameKey]['card_number'] = __('Please remove the card number from the name field. Enter your card details in the payment section.', 'fluent-cart');
            }
        }


        if ($cart->requireShipping()) {
            if (!empty($data['fc_selected_shipping_method'])) {
                // One id, decided here, is both what is checked and what placeOrder() prices.
                // A loose compare let PHP 7.4 match "1<b>2" to method 1, and sanitize_text_field()
                // then turned the same string into "12", so the order was priced by method 12.
                // A zone method id must be a plain integer; a carrier token must equal a listed
                // rate id exactly.
                $rawMethod = $data['fc_selected_shipping_method'];
                $isPlainId = (is_string($rawMethod) || is_int($rawMethod)) && (string) absint($rawMethod) === (string) $rawMethod;
                $selectedMethod = $isPlainId ? absint($rawMethod) : (is_string($rawMethod) ? $rawMethod : 0);
                $data['fc_selected_shipping_method'] = $isPlainId ? $selectedMethod : 0;

                [$shippingCountry, $shippingState, $destination] = static::shippingDestination($data);

                $availableShippingMethods = AddressHelper::getShippingMethods($shippingCountry, $shippingState, null, (array) $cart->cart_data, $destination);


                if (empty($availableShippingMethods) || is_wp_error($availableShippingMethods)) {
                    $errors['shipping_method']['unavailable'] = __('We don\'t ship to this address. Please select a different address.', 'fluent-cart');
                } else {
                    $resolved = AddressHelper::findRate($availableShippingMethods, $selectedMethod);

                    if (!$resolved) {
                        $errors['shipping_method']['invalid'] = __('The selected shipping method is not available.', 'fluent-cart');
                    } else if (!$isPlainId) {
                        $data['fc_selected_shipping_method'] = (string) Arr::get($resolved, 'id');
                    }
                }


            } else {
                $errors['shipping_method']['required'] = __('You must select a shipping method.', 'fluent-cart');
            }
        }

        $customAnswers = CheckoutCustomFieldService::validateAnswers($data, $cart);
        $errors = array_merge($errors, $customAnswers['errors']);

        $errors = apply_filters('fluent_cart/checkout/validate_data', $errors, [
            'data' => $data,
            'cart' => $cart
        ]);

        if (count($errors) > 0) {
            return new \Wp_Error('validation_error', __('Validation error', 'fluent-cart'), $errors);
        }

        // Always overwritten, so a posted key never stands in for the judged answers.
        $data['custom_field_values'] = $customAnswers['values'];

        return $data;
    }

    /**
     * The address the order ships to: billing, or the shipping fields when the
     * shopper ships elsewhere.
     *
     * @return array [country, state, ['postcode' => , 'city' => ]]
     */
    protected static function shippingDestination(array $data): array
    {
        $prefix = Arr::get($data, 'ship_to_different', 'no') === 'yes' ? 'shipping_' : 'billing_';

        return [
            Arr::get($data, $prefix . 'country', ''),
            Arr::get($data, $prefix . 'state', ''),
            [
                'postcode'  => (string) Arr::get($data, $prefix . 'postcode', ''),
                'city'      => (string) Arr::get($data, $prefix . 'city', ''),
                'form_data' => $data,
            ] + AddressHelper::quoteContact($data),
        ];
    }

    /**
     * The selected rate from the address's rate list, priced against the real cart.
     * Validation and the charge both resolve here, so they cannot disagree.
     *
     * @param array      $data       Checkout data.
     * @param array      $cartItems  Cart line items.
     * @param int|string $selectedId Validated zone method id or carrier token.
     * @return array|null Rate array (see CarrierContract::getRates).
     */
    protected static function resolveShippingRate(array $data, array $cartItems, $selectedId): ?array
    {
        if (!$selectedId) {
            return null;
        }

        [$country, $state, $destination] = static::shippingDestination($data);

        return AddressHelper::resolveSelectedRate($country, $state, $cartItems, $selectedId, $destination);
    }

    /**
     * Zone method ids stay integers (stored config expects that); carrier tokens stay strings.
     *
     * @param mixed $id
     * @return int|string
     */
    protected static function normalizeShippingMethodId($id)
    {
        return is_numeric($id) ? (int) $id : (string) $id;
    }

    /**
     * What a live carrier quoted, kept on the order beside the converted charge.
     */
    protected static function shippingQuoteSnapshot(?array $rate): array
    {
        if (!$rate || Arr::get($rate, 'carrier', 'manual') === 'manual') {
            return [];
        }

        return [
            'carrier'         => (string) Arr::get($rate, 'carrier', ''),
            'rate_id'         => (string) (Arr::get($rate, 'provider_rate_id') ?: Arr::get($rate, 'id', '')),
            'source_cost'     => Helper::roundCent(Arr::get($rate, 'source_cost', 0)),
            'source_currency' => (string) Arr::get($rate, 'source_currency', ''),
        ];
    }

    /**
     * Checkout inputs are customer-typed: a {{...}} smartcode pasted into one is
     * removed before validation, so it never reaches stored order data. Only the
     * brace form is stripped — # and ## appear legitimately in street addresses.
     */
    private static function stripSmartCodes(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value) && strpos($value, '{{') !== false) {
                $data[$key] = trim((string) preg_replace('/\{\{.*?\}\}/s', '', $value));
            }
        }

        return $data;
    }

    /**
     * True when the text holds a 13–19 digit run that passes the Luhn check.
     * Spaces and dashes inside the run are allowed ("4242 4242 4242 4242").
     * The Luhn check keeps most tax IDs that buyers type into name fields.
     */
    public static function containsCardNumber($text): bool
    {
        if (!is_string($text) || !preg_match_all('/\d(?:[ -]?\d){12,}/', $text, $matches)) {
            return false;
        }

        foreach ($matches[0] as $run) {
            $digits = preg_replace('/\D/', '', $run);
            $length = strlen($digits);
            if ($length < 13 || $length > 19) {
                continue;
            }

            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $digit = (int) $digits[$length - 1 - $i];
                if ($i % 2 === 1) {
                    $digit *= 2;
                    if ($digit > 9) {
                        $digit -= 9;
                    }
                }
                $sum += $digit;
            }

            if ($sum % 10 === 0) {
                return true;
            }
        }

        return false;
    }

    public static function validateShippingMethod(array $data, CheckoutService $cartCheckoutService): bool
    {

        if ($cartCheckoutService->isAllDigital()) {
            return true;
        }

        $shipping_country = Arr::get($data, 'shipping_country');
        $shipping_state = Arr::get($data, 'shipping_state');


        $methods = ShippingMethod::getApplicableForCountry($shipping_country, $shipping_state)->keyBy('id');
        if ($methods->count() === 0 || \FluentCart\App\App::isDevMode()) {
            return true;
        }

        $shipping_method = Arr::get($data, 'fc_selected_shipping_method');

        if (empty($shipping_method)) {
            return false;
        }


        $exist = $methods->has($shipping_method);
        if (!$exist) {
            return false;
        }

        return true;
    }


    public static function messages(): array
    {
        return [
            'billing_full_name.required'  => esc_html__('Full name field is required.', 'fluent-cart'),
            'billing_email.required'      => esc_html__('Email field is required.', 'fluent-cart'),
            'billing_email.email'         => esc_html__('Email must be a valid email address.', 'fluent-cart'),
            'billing_address.required'    => esc_html__('Address field is required.', 'fluent-cart'),
            'billing_country.required'    => esc_html__('Country field is required.', 'fluent-cart'),
            'billing_address_1.required'  => esc_html__('Street Address field is required.', 'fluent-cart'),
            'billing_city.required'       => esc_html__('City field is required.', 'fluent-cart'),
            'billing_postcode.required'   => esc_html__('Postcode field is required.', 'fluent-cart'),
            'shipping_full_name.required' => esc_html__('Full name field is required.', 'fluent-cart'),
            // 'shipping_email.required' => esc_html__('Email field is required.', 'fluent-cart'),
            // 'shipping_email.email' => esc_html__('Email must be a valid email address.', 'fluent-cart'),
            'shipping_address.required'   => esc_html__('Address field is required.', 'fluent-cart'),
            'shipping_city.required'      => esc_html__('City field is required.', 'fluent-cart'),
            'shipping_postcode.required'  => esc_html__('Postcode field is required.', 'fluent-cart'),
        ];
    }

    private static function generateAddressRules($type, $data, $baseRules, $fieldGetter): array
    {
        $hasAddress = static::hasCustomerWithAddress($type);
        $rules = App::localization()->getValidationRule($data, $type);

        if ($hasAddress) {
            $baseRules["{$type}_address"] = 'required|numeric';
            return $baseRules;
        }

        $cartCheckoutHelper = CartCheckoutHelper::make();
        $fields = $cartCheckoutHelper->{$fieldGetter}();
        $addressFields = Arr::get($fields, 'address_section.schema', []);
        $addressFields = Arr::wrap($addressFields);

        $validFields = array_keys($addressFields);

        // Add prefix to each field (billing_ or shipping_)
        $validFields = array_map(function ($field) use ($type) {
            return $type . '_' . $field;
        }, $validFields);

        // Filter only relevant rules
        $filteredRules = array_filter($rules, function ($key) use ($validFields) {
            return in_array($key, $validFields);
        }, ARRAY_FILTER_USE_KEY);

        return $baseRules + $filteredRules;
    }
}
