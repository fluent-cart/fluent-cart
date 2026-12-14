<?php

namespace FluentCart\App\Services\Renderer;

use FluentCart\Api\PaymentMethods;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\Resource\FrontendResource\CustomerAddressResource;
use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Hooks\Handlers\BlockEditors\Checkout\CheckoutBlockEditor;
use FluentCart\App\Hooks\Handlers\ShortCodes\Checkout\CheckoutPageHandler;
use FluentCart\App\Models\Cart;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\URL;
use FluentCart\Framework\Support\Arr;

class CheckoutRenderer
{

    private $cart;

    private $requireShipping;

    private $hasSubscription = false;

    private $config = [];

    private $billingAddress = [];

    private $shippingAddress = [];

    private $storeSettings;

    public function __construct(Cart $cart, $config = [])
    {
        $this->cart = $cart;
        $this->requireShipping = $cart->requireShipping();
        $this->hasSubscription = $cart->hasSubscription();

        $formData = Arr::get($cart->checkout_data, 'form_data', []);
        $this->storeSettings = new StoreSettings();

        $fallbackCountry = '';
        $HTTP_CF_IP_COUNTRY = Arr::get(App::request()->server(), 'HTTP_CF_IPCOUNTRY');

        if ($HTTP_CF_IP_COUNTRY) {
            $fallbackCountry = $HTTP_CF_IP_COUNTRY;
        }

        $this->billingAddress = [
            'full_name' => trim($this->cart->first_name . ' ' . $this->cart->last_name),
            'country' => Arr::get($formData, 'billing_country', $fallbackCountry),
            'address_1' => Arr::get($formData, 'billing_address_1', ''),
            'address_2' => Arr::get($formData, 'billing_address_2', ''),
            'city' => Arr::get($formData, 'billing_city', ''),
            'state' => Arr::get($formData, 'billing_state', ''),
            'postcode' => Arr::get($formData, 'billing_postcode', ''),
            'company_name' => Arr::get($formData, 'billing_company_name', ''),
            'phone' => Arr::get($formData, 'billing_phone', ''),
        ];

        if ($this->requireShipping) {
            if (Arr::get($formData, 'ship_to_different', '') === 'yes') {
                $shippingCountry = Arr::get($formData, 'shipping_country', $fallbackCountry);
                $shippingValidations = array_filter(CheckoutFieldsSchema::getCheckoutFieldsRequirements('shipping', 'physical'));
                if (!Arr::has($shippingValidations, 'country')) {
                    $shippingCountry = Arr::get($formData, 'billing_country');
                }

                $this->shippingAddress = [
                    'full_name' => Arr::get($formData, 'shipping_full_name', ''),
                    'country' => $shippingCountry,
                    'address_1' => Arr::get($formData, 'shipping_address_1', ''),
                    'address_2' => Arr::get($formData, 'shipping_address_2', ''),
                    'city' => Arr::get($formData, 'shipping_city', ''),
                    'state' => Arr::get($formData, 'shipping_state', ''),
                    'postcode' => Arr::get($formData, 'shipping_postcode', ''),
                    'company_name' => Arr::get($formData, 'shipping_company_name', ''),
                    'phone' => Arr::get($formData, 'shipping_phone', ''),
                ];
            } else {
                $this->shippingAddress = $this->billingAddress;
            }
        }

        $this->config = $config;
    }

    public function render($config = [])
    {
        if ($config) {
            $this->config = wp_parse_args($config, $this->config);
        }

        $this->wrapperStart();
        $this->renderNotices();

        $this->renderCheckoutForm();

        $this->wrapperEnd();
    }

    /**
     * Whether a checkout block/shortcode is configured with its own products.
     * Mirrors Pro's mode inference: products set and `checkout_mode` not `cart`.
     */
    public static function isCustomProductCheckout(array $attributes): bool
    {
        if (Arr::get($attributes, 'checkout_mode') === 'cart') {
            return false;
        }

        foreach (['variant_ids', 'variation_ids', 'variation_id'] as $key) {
            $value = Arr::get($attributes, $key);

            if (is_string($value)) {
                $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
            }

            foreach ((array)$value as $item) {
                if (is_object($item)) {
                    $item = (array)$item;
                }

                if (is_array($item)) {
                    $item = Arr::get($item, 'id', Arr::get($item, 'variation_id', 0));
                }

                if (absint($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A custom-product checkout is rendered by the add-on that supplies its
     * products. Without one it renders nothing, never the shopper's own cart.
     *
     * @param array $context ['surface' => string, 'attributes' => array, 'block' => \WP_Block|null]
     * @return string
     */
    public static function renderCustomProductCheckout(array $context): string
    {
        ob_start();
        do_action('fluent_cart/checkout/render_custom_product_checkout', $context);

        return (string)ob_get_clean();
    }

    /**
     * Render a custom-product checkout from the cart its add-on supplied, on
     * the surface it was placed on. Echoes the markup.
     *
     * @param \FluentCart\App\Models\Cart $cart
     * @param array $context The context passed to render_custom_product_checkout.
     * @return void
     */
    public static function renderCustomProductCart($cart, array $context)
    {
        $attributes = (array)Arr::get($context, 'attributes', []);

        if (Arr::get($context, 'surface') === 'checkout-shortcode') {
            (new CheckoutPageHandler())->renderCart($cart, $attributes);
            return;
        }

        AssetLoader::loadCheckoutAssets($cart);

        echo CheckoutBlockEditor::renderCart($cart, $attributes, Arr::get($context, 'block')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered markup
    }

    public function getFragment($fragmentName)
    {
        $maps = [
            'shipping_methods' => 'renderShippingOptions',
            'payment_methods' => 'renderPaymentMethods',
            'cart_summary_fragment' => 'renderSummaryFragment'
        ];

        if (isset($maps[$fragmentName])) {
            ob_start();
            $this->{$maps[$fragmentName]}();
            return ob_get_clean();
        }
        return '';

    }

    public function wrapperStart()
    {
        $classNames = [
            'fluent-cart-checkout-page',
            'fct-checkout',
            'fct-checkout-type-' . $this->cart->cart_group
        ];
        $configClass = Arr::get($this->config, 'wrapper_class', '');

        if ($configClass) {
            $classNames[] = $configClass;
        }

        $classNames[] = 'fct-field-labels-' . static::resolveFieldLabelStyle(Arr::get($this->config, 'field_label_style', ''));

        $classNames = apply_filters('fluent_cart/checkout_page_css_classes', $classNames, [
            'cart' => $this->cart
        ]);

        $classNames = array_filter(array_unique($classNames));

        $atts = [
            'class' => implode(' ', $classNames),
            'data-fluent-cart-checkout-page' => '',
        ];

        do_action('fluent_cart/before_checkout_page_start', [
            'cart' => $this->cart
        ]);
        ?>
        <?php // The theme's own <main> holds this; a second main confuses screen readers ?>
        <div <?php RenderHelper::renderAtts($atts); ?> role="region"
            aria-label="<?php esc_attr_e('Checkout Page', 'fluent-cart'); ?>">
            <?php
            $hookData = [
                'cart' => $this->cart
            ];
            do_action('fluent_cart/after_checkout_page_start', $hookData);
    }

    /**
     * How grouped checkout fields show their name: 'docked' (default),
     * 'floating' or 'placeholder'. Unknown values fall back to the default.
     */
    public static function resolveFieldLabelStyle($style)
    {
        $allowed = ['docked', 'floating', 'placeholder'];

        return in_array($style, $allowed, true) ? $style : 'docked';
    }

    public function renderNotices()
    {
        $notices = Arr::get($this->cart->checkout_data, '__cart_notices', []);
        $hookedNotices = apply_filters('fluent_cart/checkout_page_notices', [], [
            'cart' => $this->cart
        ]);
        if (!$notices && !$hookedNotices) {
            return;
        }
        ?>
            <div class="fct-cart-notices" role="status" aria-live="polite">
                <?php foreach ($notices as $notice):
                    if (empty($notice['content'])) {
                        continue;
                    } ?>
                    <div class="fct-alert">
                        <?php echo wp_kses_post($notice['content']); ?>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($hookedNotices as $notice):
                    if (empty($notice['content'])) {
                        continue;
                    } ?>
                    <div class="fct-alert">
                        <?php echo wp_kses_post($notice['content']); ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php
    }

    public function renderCheckoutForm()
    {
        global $wp;
        $current_url = home_url(add_query_arg([], $wp->request));
        $current_url = add_query_arg(App::request()->all(), $current_url);

        $formAttributes = [
            'method' => 'POST',
            'data-fluent-cart-checkout-page-checkout-form' => '',
            'class' => 'fct_checkout fluent-cart-checkout-page-checkout-form',
            'action' => $current_url,
            'enctype' => 'multipart/form-data',
        ];
        do_action('fluent_cart/before_checkout_form', ['cart' => $this->cart]);
        ?>
            <form <?php RenderHelper::renderAtts($formAttributes); ?>
                aria-label="<?php esc_attr_e('Checkout Form', 'fluent-cart'); ?>">
                <?php do_action('fluent_cart/checkout_form_opening', ['cart' => $this->cart]); ?>
                <div class="fct_checkout_inner">
                    <div class="fct_checkout_form">
                        <div class="fct_checkout_form_items">
                            <?php $this->renderFormSections(); ?>

                            <?php do_action('fluent_cart/before_payment_methods', ['cart' => $this->cart]); ?>

                            <div class="fct_checkout_payment_methods " data-fluent-cart-checkout-payment-methods>
                                <?php $this->renderPaymentMethods(); ?>
                            </div>

                            <?php do_action('fluent_cart/after_payment_methods', ['cart' => $this->cart]); ?>

                            <?php $this->renderCheckoutButton(); ?>

                            <?php do_action('fluent_cart/after_checkout_button', ['cart' => $this->cart]); ?>

                        </div>
                    </div>
                    <div class="fct_checkout_summary">
                        <div class="fct_summary active" data-fluent-cart-checkout-page-checkout-form-order-summary
                            aria-labelledby="order-summary-heading">
                            <span id="order-summary-heading" class="sr-only">
                                <?php esc_html_e('Order Summary', 'fluent-cart'); ?>
                            </span>

                            <?php do_action('fluent_cart/before_order_summary', ['cart' => $this->cart]); ?>
                            <?php (new CartSummaryRender($this->cart))->render(); ?>
                            <?php do_action('fluent_cart/after_order_summary', ['cart' => $this->cart]); ?>
                            <?php $this->renderOrderNoteField(); ?>
                            <?php do_action('fluent_cart/after_order_notes', ['cart' => $this->cart]); ?>
                        </div>
                    </div>
                </div>
            </form>
            <?php
            do_action('fluent_cart/after_checkout_form', ['cart' => $this->cart]);
    }

    /**
     * Every card in the saved order, then the no-card custom fields. The block checkout turns off
     * a part another block already rendered.
     */
    public function renderFormSections($withCustomFields = true, $withShippingOptions = true)
    {
        foreach (CheckoutFieldsSchema::getSectionOrder() as $section) {
            if ($withCustomFields || in_array($section, CheckoutFieldsSchema::defaultSectionOrder(), true)) {
                $this->renderSection($section, $withShippingOptions);
            }
        }

        if ($withCustomFields) {
            $this->renderCustomFields('');
        }
    }

    protected function renderSection($section, $withShippingOptions = true)
    {
        switch ($section) {
            case 'basic_info':
                do_action('fluent_cart/before_customer_details', ['cart' => $this->cart]);
                $this->renderNameFields(true);
                $this->renderCreateAccountField();
                do_action('fluent_cart/after_customer_details', ['cart' => $this->cart]);
                break;
            case 'business_details':
                // Business details is its own movable card, so it has its own pair outside customer details.
                do_action('fluent_cart/before_business_details', ['cart' => $this->cart]);
                $this->renderB2BToggle();
                do_action('fluent_cart/after_business_details', ['cart' => $this->cart]);
                break;
            case 'address':
                do_action('fluent_cart/before_billing_fields', ['cart' => $this->cart]);
                $this->renderAddressFields();
                if (!$withShippingOptions) {
                    break;
                }
                ?>
                <div class="fct_checkout_shipping_methods <?php echo $this->requireShipping ? '' : 'is-hidden' ?>">
                    <?php $this->renderShippingOptions(); ?>
                </div>
                <?php
                break;
            case 'agree_terms':
                $this->agreeTerms(['title' => $this->configTitle('terms')]);
                break;
            default:
                $this->renderCustomFields($section);
        }
    }

    // Titles the block checkout carried over from the deprecated field blocks.
    private function configTitle($key)
    {
        return (string) Arr::get($this->config, 'titles.' . $key, '');
    }

    public function wrapperEnd()
    {
        do_action('fluent_cart/before_checkout_page_close', [
            'cart' => $this->cart
        ]);
        ?>
        </div>
        <?php
        do_action('fluent_cart/after_checkout_page', [
            'cart' => $this->cart
        ]);
    }

    public function renderCreateAccountField($atts = [])
    {
        //check store settings also
        $attr_title = Arr::get($atts, 'title');
        $extraClass = Arr::get($atts, 'wrapper_atts') ? '' : 'fct-has-default-font-size';

        ?>
            <?php if (!is_user_logged_in() && $this->storeSettings->get('user_account_creation_mode') === 'user_choice'): ?>
                <div class="fct_allow_create_account_wrapper <?php echo esc_attr($extraClass); ?>">
                    <?php
                        $formRender = new FormFieldRenderer();
                        $label = __('Create an account?', 'fluent-cart');
                        if (!empty($attr_title)) {
                            $label = $attr_title;
                        }
                        $formRender->renderField([
                            'type' => 'checkbox',
                            'id' => 'allow_create_account',
                            'name' => 'allow_create_account',
                            'checkbox_value' => 'yes',
                            'label' => $label,
                            'value' => Arr::get($this->cart->checkout_data, 'form_data.allow_create_account', ''),
                            'wrapper_class' => 'fct_create_account_wrapper',
                        ]);
                    ?>
                </div>
            <?php endif;?>

        <?php
    }

    /**
     * @param bool $withCustomFields Add the basic_info card's custom fields in the card's saved order: inputs next
     *                               to the name/email inputs share their group. Off for the address modal.
     */
    public function renderNameFields($withCustomFields = false)
    {
        $schema = CheckoutFieldsSchema::getNameEmailFieldsSchema($this->cart);
        if (!$withCustomFields) {
            (new FormFieldRenderer())->renderSection($schema);
            return;
        }

        // `name` moves full, first and last name together. A field a filter added moves with the known field after
        // it (the last one when none follows), so the filtered order holds wherever the admin puts them.
        $builtIns = ['name' => [], 'email' => []];
        $pending = [];
        $last = 'email';
        foreach ((array) $schema['fields'] as $key => $field) {
            $known = in_array($key, ['billing_full_name', 'billing_first_name', 'billing_last_name'], true) ? 'name' : ($key === 'billing_email' ? 'email' : '');
            if ($known === '') {
                $pending[] = $field;
                continue;
            }
            $builtIns[$known] = array_merge($builtIns[$known], $pending, [$field]);
            $pending = [];
            $last = $known;
        }
        $builtIns[$last] = array_merge($builtIns[$last], $pending);

        list($before, $group, $after) = $this->splitAtBuiltIn($this->getCardItems('basic_info', $builtIns));
        $this->renderCustomFieldSection('basic_info', $before, 'custom_fields_section_basic_info_top');
        if ($group) {
            $schema['fields'] = $group['fields'];
            (new FormFieldRenderer())->renderSection($schema);
        }
        $this->renderCustomFieldSection('basic_info', $after);
    }

    public function renderB2BToggle()
    {
        // B2B Only Mode renders even hidden-only fields, as condition targets; a toggle with nothing to show does not.
        if (CheckoutFieldsSchema::isB2BOnlyMode()) {
            $this->renderBusinessDetailsSection(true);
            return;
        }

        // A cart-hidden field's slot placeholder counts: a cart change can bring the field back.
        if (!CheckoutFieldsSchema::hasAnyBusinessFields() && !$this->visibleOrNone($this->getCustomFieldItems('business_details'))) {
            return;
        }

        $isB2B = Arr::get($this->cart->checkout_data, 'form_data.is_business', 'no') === 'yes';

        $extraAtts = [
            'data-fluent-cart-b2b-toggle' => 'yes',
            'aria-expanded'               => $isB2B ? 'true' : 'false',
            'aria-controls'               => 'fct_b2b_business_section',
        ];
        ?>
        <div class="fct_b2b_toggle_wrapper fct-has-default-font-size">
            <?php
            (new FormFieldRenderer())->renderField([
                'type'           => 'checkbox',
                'id'             => 'is_business',
                'name'           => 'is_business',
                'checkbox_value' => 'yes',
                'label'          => __('I am purchasing as a business', 'fluent-cart'),
                'value'          => $isB2B ? 'yes' : '',
                'extra_atts'     => $extraAtts,
            ]);
            ?>
        </div>
        <?php
        $this->renderBusinessDetailsSection($isB2B);
    }

    public function renderBusinessDetailsSection($isVisible)
    {
        $hasCompany  = CheckoutFieldsSchema::isCompanyNameEnabled();
        $hasLegalReg = CheckoutFieldsSchema::isLegalRegistrationIdEnabled();
        $hasVat      = CheckoutFieldsSchema::isVatNumberEnabled();
        $hasBuiltIn  = $hasCompany || $hasLegalReg || $hasVat;

        $formData = Arr::get($this->cart->checkout_data, 'form_data', []);
        $builtIn = function ($key, $label, $autocomplete, $isRequired) use ($formData, $isVisible) {
            return function () use ($key, $label, $autocomplete, $isRequired, $formData, $isVisible) {
                $this->renderBusinessInput($key, $label, $autocomplete, $isRequired, Arr::get($formData, $key, ''), $isVisible);
            };
        };
        $extraFields = function () {
            do_action('fluent_cart/checkout/b2b_extra_fields', ['cart' => $this->cart]);
        };
        // The VAT field comes from that action (Tax module), so the action takes the VAT field's place.
        $builtIns = [
            'company_name'          => $hasCompany ? [$builtIn('billing_company_name', __('Company Name', 'fluent-cart'), 'organization', CheckoutFieldsSchema::isCompanyNameRequired())] : [],
            'legal_registration_id' => $hasLegalReg ? [$builtIn('billing_legal_registration_id', __('Legal Registration ID', 'fluent-cart'), 'off', CheckoutFieldsSchema::isLegalRegistrationIdRequired())] : [],
            'vat_number'            => $hasVat ? [$extraFields] : [],
        ];

        // Hidden section: required custom fields wait for the B2B toggle, like the built-in ones.
        $items = array_map(function ($item) use ($isVisible) {
            if (Arr::get($item, 'type') !== 'sub_section') {
                return $item + ['b2b_visible' => (bool)$isVisible];
            }
            foreach ($item['fields'] as $index => $field) {
                if (is_array($field)) {
                    $item['fields'][$index]['b2b_visible'] = (bool)$isVisible;
                }
            }

            return $item;
        }, $this->getCardItems('business_details', $builtIns));

        if (!$hasBuiltIn && !$this->visibleOrNone($items)) {
            $this->renderHiddenInputs($items, ['data-fluent-cart-b2b-section' => '']);
            return;
        }

        $style = $isVisible ? '' : 'display:none';
        $mainDone = false;
        ?>
        <div id="fct_b2b_business_section"
             data-fluent-cart-b2b-section
             class="fct_checkout_form_section fct_b2b_business_section"
             style="<?php echo esc_attr($style); ?>"
             role="group"
             aria-label="<?php esc_attr_e('Business Details', 'fluent-cart'); ?>">
            <div class="fct_form_section_body">
                <?php
                // Inside the toggled section, so the B2B toggle shows and hides them with the built-in fields.
                foreach ($items as $item) {
                    if (Arr::get($item, 'type') !== 'sub_section') {
                        (new FormFieldRenderer())->renderField($item);
                        continue;
                    }
                    // The first group holding a built-in field keeps its plain input group markup.
                    $isMain = !empty($item['built_in']) && !$mainDone;
                    $class = $isMain ? 'fct_checkout_input_group' : 'fct_form_sub_section_wrapper ' . $item['wrapper_class'];
                    echo '<div class="' . esc_attr($class) . '">';
                    foreach ($item['fields'] as $field) {
                        is_callable($field) ? $field() : (new FormFieldRenderer())->renderField($field);
                    }
                    // Without a VAT field, other code using the action still gets it, in the built-in group.
                    if ($isMain && !$hasVat) {
                        $extraFields();
                    }
                    $mainDone = $mainDone || $isMain;
                    echo '</div>';
                }
                // Only custom fields: other code on the action still gets it once.
                if (!$mainDone && !$hasVat) {
                    $extraFields();
                }
                ?>
            </div>
        </div>
        <?php
    }

    private function renderBusinessInput($key, $label, $autocomplete, $isRequired, $value, $isVisible)
    {
        $placeholder = $label . ($isRequired ? ' *' : '');
        ?>
        <div data-fluent-cart-checkout-page-form-input-wrapper
             class="fct_input_wrapper"
             id="<?php echo esc_attr($key); ?>_wrapper"
             data-fct-label="<?php echo esc_attr($placeholder); ?>"
             data-fct-field="input">
            <label for="<?php echo esc_attr($key); ?>" class="sr-only">
                <?php echo esc_html($label); ?>
            </label>
            <input type="text"
                   name="<?php echo esc_attr($key); ?>"
                   id="<?php echo esc_attr($key); ?>"
                   autocomplete="<?php echo esc_attr($autocomplete); ?>"
                   placeholder="<?php echo esc_attr($placeholder); ?>"
                   value="<?php echo esc_attr($value); ?>"
                   aria-label="<?php echo esc_attr($label); ?>"
                   <?php if ($isRequired): ?> data-b2b-required="yes"<?php endif; ?>
                   <?php if ($isRequired && $isVisible): ?> required aria-required="true"<?php endif; ?>
            />
        </div>
        <?php
    }

    public function validateAddressField($config, $fields)
    {

        $type = Arr::get($config, 'type', 'billing'); // billing or shipping

        $customer = CustomerResource::getCurrentCustomer();
        if ($customer) {
            $requirementsFields = CheckoutFieldsSchema::getCheckoutFieldsRequirements(
                $type,
                Arr::get($config, 'product_type'),
                Arr::get($config, 'with_shipping')
            );
            $allowedAddresses = AddressHelper::getCustomerValidatedAddresses($config, $customer);

            if (!empty($allowedAddresses)) {
                $primaryAddress = AddressHelper::getPrimaryAddress(
                    $allowedAddresses,
                    $config,
                    $customer,
                    $type
                );


                $addressLabel = $type === 'billing' ?
                    __('Billing Address', 'fluent-cart') :
                    __('Shipping Address', 'fluent-cart');

                $countries = LocalizationManager::getInstance()->countries();

                return [
                    'address_select' => [
                        'type' => 'address_select',
                        'address_type' => $type,
                        'options' => $allowedAddresses,
                        'title' => $addressLabel,
                        'label' => '',
                        'countries' => $countries,
                        'primary_address' => $primaryAddress,
                        'value' => Arr::get($primaryAddress, 'id'),
                        'requirements_fields' => $requirementsFields
                    ]
                ];
            }

            return $fields;
        }

        return $fields;
    }

    public function renderAddressFields()
    {
        $requireShipping = $this->requireShipping;
        //        $formData = Arr::get($this->cart->checkout_data, 'form_data', []);


        //        $billingAddress = $this->billingAddress;


        //        $billingAddress['type'] = 'billing';
//        $billingAddress['product_type'] = $requireShipping ? 'physical' : 'digital';
//        $billingAddress['with_shipping'] = $requireShipping && Arr::get($formData, 'ship_to_different', '') !== 'yes';
//        $billingAddress['billing_address_id'] = Arr::get($formData, 'billing_address_id', '');

        //        $billingFields = CheckoutFieldsSchema::getAddressBaseFields($billingAddress);

        //        $billingFields = $this->validateAddressField($billingAddress, $billingFields);


        //        foreach ($billingFields as &$field) {
//            if(empty($field['wrapper_atts'])) {
//                $field['wrapper_atts'] = [];
//            }
//            $field['wrapper_atts']['data-fluent-cart-checkout-page-form-input-wrapper'] = '';
//        }

        //        $billingFields = $this->maybeRearrangeAddressFields($billingFields);


        //        $billingFields = apply_filters('fluent_cart/checkout_renderer/billing_fields', $billingFields, [
//                'checkout_renderer' => $this,
//                'cart' => $this->cart
//        ]);


        //        $formRender = new FormFieldRenderer();

        echo '<div class="fct_checkout_billing_and_shipping">';

        $this->renderBillingAddressFields($this->configTitle('billing'));

        if (!$requireShipping) {
            echo '</div>';
            return;
        }

        $this->renderShipToDifferentField(['title' => $this->configTitle('ship_to_different')]);
        do_action('fluent_cart/after_billing_fields_section', ['cart' => $this->cart]);

        $this->renderShippingAddressFields($this->configTitle('shipping'));
        echo '</div>';
    }

    public function renderBillingAddressFields($section_title = '')
    {

        $formData = Arr::get($this->cart->checkout_data, 'form_data', []);
        $requireShipping = $this->requireShipping;
        $billingAddress = $this->billingAddress;

        $billingAddress['type'] = 'billing';
        $billingAddress['product_type'] = $requireShipping ? 'physical' : 'digital';
        $billingAddress['with_shipping'] = $requireShipping && Arr::get($formData, 'ship_to_different', '') !== 'yes';
        $billingAddress['billing_address_id'] = Arr::get($formData, 'billing_address_id', '');
        $billingAddress['order_id'] = $this->cart->order_id ?? null;

        $billingFields = CheckoutFieldsSchema::getAddressBaseFields($billingAddress);

        $billingFields = $this->validateAddressField($billingAddress, $billingFields);

        foreach ($billingFields as &$field) {
            if (empty($field['wrapper_atts'])) {
                $field['wrapper_atts'] = [];
            }
            $field['wrapper_atts']['data-fluent-cart-checkout-page-form-input-wrapper'] = '';
        }

        $billingFields = $this->maybeRearrangeAddressFields($billingFields, 'billing');


        $billingFields = apply_filters('fluent_cart/checkout_renderer/billing_fields', $billingFields, [
            'checkout_renderer' => $this,
            'cart' => $this->cart
        ]);

        do_action('fluent_cart/before_billing_fields_section', ['cart' => $this->cart]);

        $formRender = new FormFieldRenderer();
        $title = __('Billing Address', 'fluent-cart');
        if (!empty($section_title)) {
            $title = $section_title;
        }

        $formRender->renderSection([
            'id' => 'billing_address_section_section',
            'type' => 'section',
            'heading' => $title,
            'fields' => $billingFields,
            'wrapper_atts' => [
                'data-fluent-cart-checkout-page-form-section' => '',
                'role' => 'region',
                'aria-label' => __('Billing Address', 'fluent-cart')
            ]
        ]);
    }

    public function renderShipToDifferentField($atts = [])
    {
        $formRender = new FormFieldRenderer();
        $attr_title = Arr::get($atts, 'title');
        $extraClass = Arr::get($atts, 'wrapper_atts') ? '' : 'fct-has-default-font-size';
        $title = __('Ship to a different address?', 'fluent-cart');
        if (!empty($attr_title)) {
            $title = $attr_title;
        }

        ?>

        <div class="fct_ship_to_different_wrapper <?php echo esc_attr($extraClass); ?>">
            <?php
                $formRender->renderField([
                    'type' => 'checkbox',
                    'id' => 'ship_to_different',
                    'name' => 'ship_to_different',
                    'checkbox_value' => 'yes',
                    'label' => $title,
                    'value' => Arr::get($this->cart->checkout_data, 'form_data.ship_to_different', ''),
                    'extra_atts' => [
                        'data-fluent-cart-ship-to-different-address' => 'yes',
                        'aria-controls' => 'shipping_address_section_section',
                    ],
                ]);
            ?>
        </div>

        <?php
    }

    public function renderShippingAddressFields($section_title = '')
    {
        $formData = Arr::get($this->cart->checkout_data, 'form_data', []);

        $formRender = new FormFieldRenderer();

        $shippingAddress = $this->shippingAddress;
        $shippingAddress['type'] = 'shipping';
        $shippingAddress['product_type'] = 'physical';
        $shippingAddress['shipping_address_id'] = Arr::get($formData, 'shipping_address_id', '');

        $shippingFields = CheckoutFieldsSchema::getAddressBaseFields($shippingAddress);

        $shippingFields = $this->validateAddressField($shippingAddress, $shippingFields);

        $shippingFields = apply_filters('fluent_cart/checkout_renderer/shipping_fields', $shippingFields, [
            'checkout_renderer' => $this,
            'cart' => $this->cart
        ]);

        foreach ($shippingFields as &$field) {
            if (empty($field['wrapper_atts'])) {
                $field['wrapper_atts'] = [];
            }
            $field['wrapper_atts']['data-fluent-cart-checkout-page-form-input-wrapper'] = '';
        }

        $shippingFields = $this->maybeRearrangeAddressFields($shippingFields, 'shipping');

        $title = __('Shipping Address', 'fluent-cart');
        if (!empty($section_title)) {
            $title = $section_title;
        }

        do_action('fluent_cart/before_shipping_fields_section', ['cart' => $this->cart]);
        $formRender->renderSection([
            'id' => 'shipping_address_section_section',
            'type' => 'section',
            'heading' => $title,
            'fields' => $shippingFields,
            'wrapper_atts' => [
                'data-fluent-cart-checkout-page-shipping-fields' => '',
                'style' => Arr::get($this->cart->checkout_data, 'form_data.ship_to_different', '') === 'yes' ? '' : 'display:none',
                'role' => 'region',
                'aria-label' => __('Shipping Address', 'fluent-cart')
            ]
        ]);
        do_action('fluent_cart/after_shipping_fields_section', ['cart' => $this->cart]);
    }

    public function renderOrderNoteField($attr_title = '')
    {
        if (
            !$this->requireShipping &&
            apply_filters('fluent_cart/disable_order_notes_for_digital_products', true, [
                'cart' => $this->cart
            ])
        ) {
            return;
        }

        $noteTitle = __('Leave a Note', 'fluent-cart');
        if (!empty($attr_title)) {
            $noteTitle = $attr_title;
        }
        $fieldId = 'order_notes';

        (new FormFieldRenderer())->renderField([
            'type' => 'textarea',
            'id' => $fieldId,
            'name' => 'order_notes',
            'value' => Arr::get($this->cart->checkout_data, 'form_data.order_notes', ''),
            'aria-label' => __('Order Notes', 'fluent-cart'),
            'placeholder' => __('Notes about your order, e.g. Leave it at my doorstep.', 'fluent-cart'),
            'extra_atts' => [
                'rows' => 4
            ],
            'wrapper_atts' => [
                'data-fct-item-toggle' => '',
                'class' => 'fct-toggle-field fct_order_note'
            ],
            'before_callback' => function ($field) use ($fieldId, $noteTitle) {
                $toggleId = 'order_notes_toggle';
                $wrapperId = 'order_notes_wrapper';
                ?>

            <button type="button" data-fct-item-toggle-control id="<?php echo esc_attr($toggleId); ?>"
                class="fct-toggle-control fct_order_note_toggle" aria-expanded="false"
                aria-controls="<?php echo esc_attr($wrapperId); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none">
                    <path d="M15.6 12.0001L10.2 17.4001V6.6001L15.6 12.0001Z" fill="currentColor" />
                </svg>
                <?php echo esc_html($noteTitle); ?>
            </button>

            <div id="<?php echo esc_attr($wrapperId); ?>" class="fct_toggle-wrapper fct_order_note_wrapper" aria-hidden="true">
                <?php
            },
            'after_callback' => function ($field) {
                echo '</div>';
            }
        ]);

        do_action('fluent_cart/after_order_notes_field', ['cart' => $this->cart]);
    }

    /**
     * Custom fields of one card: 'basic_info', a custom card id, or '' for fields with no card (no heading).
     * Null renders every custom card in saved order, then the no-card fields (block and modal checkout).
     * Business fields render inside renderBusinessDetailsSection(); renderNameFields(true) renders the basic ones.
     *
     * Never call it inside the payment_methods fragment: it is re-rendered and would wipe typed answers.
     */
    public function renderCustomFields($section = null)
    {
        if ($section === null) {
            foreach (CheckoutFieldsSchema::getSectionOrder() as $key) {
                if (!in_array($key, CheckoutFieldsSchema::defaultSectionOrder(), true)) {
                    $this->renderCustomFields($key);
                }
            }
            $section = '';
        }

        if (!in_array($section, CheckoutCustomFieldService::getConditionalSections(), true)) {
            $this->renderCustomFieldSection($section, $this->getCustomFieldItems($section));
            return;
        }

        // Printed even when the card is hidden, so a cart change can bring it back as a fragment.
        ?><div data-fct-custom-card="<?php echo esc_attr($section); ?>" data-fct-visible="<?php echo esc_attr(CheckoutCustomFieldService::getVisibleKey($this->cart, $section)); ?>" style="display:contents"><?php
        $this->renderCustomFieldSection($section, $this->getCustomFieldItems($section));
        ?></div><?php
    }

    // Inner HTML of a conditional custom card's [data-fct-custom-card] wrapper.
    public function getCustomCardFragment($section)
    {
        ob_start();
        $this->renderCustomFieldSection($section, $this->getCustomFieldItems($section));
        return (string) ob_get_clean();
    }

    /**
     * Outer HTML of a [data-fct-cf-slot] field outside custom cards (the field, or its empty placeholder).
     */
    public function getCustomFieldSlot($name)
    {
        $sections = array_column(CheckoutCustomFieldService::getFields(), 'section', 'name');
        foreach ($this->getCustomFieldItems(null) as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                if (!is_array($field) || Arr::get($field, 'wrapper_atts.data-fct-cf-slot') !== $name) {
                    continue;
                }
                if (Arr::get($sections, $name) === 'business_details') {
                    // As renderBusinessDetailsSection() marks it, so the B2B toggle can set `required`.
                    $field['b2b_visible'] = CheckoutFieldsSchema::isB2BOnlyMode() || Arr::get($this->cart->checkout_data, 'form_data.is_business') === 'yes';
                }
                ob_start();
                (new FormFieldRenderer())->renderField($field);
                return (string) ob_get_clean();
            }
        }

        return '';
    }

    private function renderCustomFieldSection($section, array $fields, $id = '')
    {
        if (!$this->visibleOrNone($fields)) {
            $cardAtts = in_array($section, CheckoutCustomFieldService::getConditionalSections(), true) ? CheckoutCustomFieldService::getCardAtts($this->cart, $section) : [];
            unset($cardAtts['collapse']);
            $this->renderHiddenInputs($fields, $cardAtts);
            return;
        }

        $heading = '';
        $subtitle = '';
        $wrapperAtts = [];
        foreach (CheckoutFieldsSchema::getCustomSections() as $card) {
            if ($card['id'] !== $section) {
                continue;
            }
            $subtitle = Arr::get($card, 'subtitle', '');
            if (empty($card['hide_title'])) {
                $heading = esc_html($card['title']);
            } elseif ($card['title'] !== '') {
                // No visible heading; screen readers still get the card's name.
                $wrapperAtts = ['role' => 'region', 'aria-label' => $card['title']];
            }
            if (in_array($section, CheckoutCustomFieldService::getConditionalSections(), true)) {
                $wrapperAtts += CheckoutCustomFieldService::getCardAtts($this->cart, $section);
            }
        }

        $data = [
            'type'         => 'section',
            'id'           => $id ?: ($section === '' ? 'custom_fields_section' : 'custom_fields_section_' . $section),
            'heading'      => $heading,
            'subheading'   => $subtitle,
            'input_group'  => false,
            'fields'       => $fields,
        ];
        if (isset($wrapperAtts['collapse'])) {
            $data['collapse'] = $wrapperAtts['collapse'];
            unset($wrapperAtts['collapse']);
        }
        $data['wrapper_atts'] = $wrapperAtts;

        (new FormFieldRenderer())->renderField($data);
    }

    // [groups before, the first group holding a built-in field, groups after].
    private function splitAtBuiltIn(array $items)
    {
        foreach ($items as $index => $item) {
            if (!empty($item['built_in'])) {
                return [array_slice($items, 0, $index), $item, array_slice($items, $index + 1)];
            }
        }

        return [[], null, $items];
    }

    // A built-in card's fields and its custom fields, in the card's saved order.
    private function getCardItems($section, array $builtIns)
    {
        return CheckoutCustomFieldService::getRenderFields((array) Arr::get($this->cart->checkout_data, 'form_data.custom_fields', []), $section, $builtIns, $this->cart);
    }

    private function getCustomFieldItems($section)
    {
        return CheckoutCustomFieldService::getRenderFields((array) Arr::get($this->cart->checkout_data, 'form_data.custom_fields', []), $section, [], $this->cart);
    }

    // A card of hidden fields only shows nothing, but the page reads its inputs as condition targets.
    private function renderHiddenInputs(array $items, array $atts)
    {
        $items = array_filter($items, function ($item) {
            return Arr::get($item, 'type') === 'hidden';
        });
        if (!$items) {
            return;
        }
        echo '<div style="display:none" ';
        RenderHelper::renderAtts($atts);
        echo '>';
        foreach ($items as $item) {
            (new FormFieldRenderer())->renderField($item);
        }
        echo '</div>';
    }

    private function visibleOrNone(array $fields)
    {
        return array_filter($fields, function ($item) {
            return Arr::get($item, 'type') !== 'hidden';
        }) ? $fields : [];
    }

    public function renderShippingOptions()
    {
        if (!$this->requireShipping) {
            return;
        }

        [$countryCode, $stateCode] = $this->shippingRateLocation();

        $availableShippingMethods = AddressHelper::getShippingMethods($countryCode, $stateCode, null, (array) $this->cart->cart_data);
        $rateSources = AddressHelper::rateSourceState();

        $selectedId = Arr::get($this->cart->checkout_data, 'shipping_data.shipping_method_id', '');

        $selectedId = CartHelper::resolveAutoSelectShippingMethod($this->cart, $availableShippingMethods ?: [], $selectedId);

        // Rates carry their cost, priced against this cart in the checkout currency.
        (new ShippingMethodsRender($availableShippingMethods, $selectedId, $rateSources))->render();
    }

    /**
     * One pending carrier rate source, quoted for the same address as the shown
     * list: its rows to append, and the key of the list they belong to.
     *
     * @return array ['rates_key' => string, 'view' => string, 'rate_ids' => string[],
     *                'list_ids' => string[]|null (the whole list's rate ids; null = unknown)]
     */
    public function getRateSourceFragment(string $carrier, string $source): array
    {
        [$countryCode, $stateCode] = $this->shippingRateLocation();

        $rates = AddressHelper::fetchRateSource($carrier, $source, $countryCode, $stateCode, (array) $this->cart->cart_data);

        ob_start();
        (new ShippingMethodsRender($rates, Arr::get($this->cart->checkout_data, 'shipping_data.shipping_method_id', '')))->renderItems();

        return [
            'rates_key' => AddressHelper::rateSourceState()['key'],
            'view'      => ob_get_clean(),
            'rate_ids'  => array_map('strval', array_column($rates, 'id')),
            'list_ids'  => Arr::get(AddressHelper::rateSourceState(), 'ids'),
        ];
    }

    /**
     * @return array [country, state] the shipping options are listed for.
     */
    protected function shippingRateLocation(): array
    {
        $countryCode = $this->shippingAddress['country'] ?: $this->billingAddress['country'];
        $stateCode = $this->shippingAddress['state'] ?: $this->billingAddress['state'];
        $billingValidations = array_filter(CheckoutFieldsSchema::getCheckoutFieldsRequirements('billing', 'physical'));

        if (!isset($billingValidations['country'])) {
            $countryCode = (new StoreSettings())->get('store_country');
        }

        return [$countryCode, $stateCode];
    }

    /**
     * Get available shipping methods considering cart's shipping classes.
     * This is used by the frontend to display profile-aware methods.
     */
    public function getProfileAwareShippingMethods($countryCode, $stateCode)
    {
        // Get general methods (backward compatible)
        $methods = AddressHelper::getShippingMethods($countryCode, $stateCode);

        if (is_wp_error($methods) || empty($methods)) {
            return $methods;
        }

        return $methods;
    }

    public function renderPaymentMethods($atts = [])
    {
        if (!$this->cart->requirePayment()) {
            return '';
        }

        $activePaymentMethods = PaymentMethods::getActiveMethodInstance($this->cart);
        $hadActiveMethods = !empty($activePaymentMethods);

        $activePaymentMethods = apply_filters('fluent_cart/checkout_active_payment_methods', $activePaymentMethods, [
            'cart' => $this->cart
        ]);

        $selectedPaymentMethod = (string) PaymentMethods::getEffectiveMethod($this->cart, $activePaymentMethods);
        $taxByGateway = PaymentMethods::involvesGatewayTax($this->cart, $activePaymentMethods);

        $checkoutMethodStyle = $this->storeSettings->get('checkout_method_style', 'logo');

        ?>
            <div id="fluent_payment_methods" class="fluent_payment_methods fct-collapse__inner"<?php echo $taxByGateway ? ' data-fct-tax-by-gateway' : ''; ?>>
                <div class="fct_checkout_form_section" aria-labelledby="payment_methods_label" role="radiogroup">
                    <div class="fct_form_section_header">
                        <h2 id="payment_methods_label" class="fct_form_section_header_label">
                            <?php esc_html_e('Payment', 'fluent-cart'); ?>
                        </h2>
                    </div>
                    <div class="fct_form_section_body">
                        <div
                            class="fct_payment_methods_list fct_payment_method_mode_<?php echo esc_attr($checkoutMethodStyle); ?>">
                            <?php if (!empty($activePaymentMethods)): ?>
                                <?php foreach ($activePaymentMethods as $method): ?>
                                    <?php
                                    $isSelected = ($selectedPaymentMethod === $method->getMeta('route'));

                                    $this->renderPaymentMethod($method, [
                                        'selected_id' => $selectedPaymentMethod,
                                        'style' => $checkoutMethodStyle,
                                        'aria_checked' => $isSelected ? 'true' : 'false',
                                        'role' => 'radio'
                                    ]);
                                    ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <?php
                                if ($hadActiveMethods) {
                                    $emptyText = esc_html__('None of the available payment methods can process this order. Please contact the store.', 'fluent-cart');
                                } else {
                                    $emptyText = esc_html__('No Payment method is activated for this site yet.', 'fluent-cart');
                                }
                                if (current_user_can('manage_options')) {
                                    $emptyText .= '<a href="' . esc_url(URL::getDashboardUrl('settings/payments')) . '" target="_blank">' . esc_html__('Activate from settings.', 'fluent-cart') . '</a>';
                                }
                                echo '<div class="fct-empty-state">' . wp_kses_post($emptyText) . '</div>';
                                ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php
    }

    public function renderCheckoutButton($atts = '')
    {

        $placeOrderButtonText = apply_filters('fluent_cart/checkout_page_order_button_text', __('Place order', 'fluent-cart'));
        $attributes = [
            'type' => 'submit',
            'class' => 'fct_place_order_btn large',
            'id' => 'fluent_cart_order_btn',
            'data-fluent-cart-checkout-page-checkout-button' => '',
            'data-value' => $placeOrderButtonText,
            'disabled' => ''
        ];

        // Parse $atts using WordPress shortcode_atts or wp_parse_args
        if (!empty($atts)) {
            // Extract attributes from string
            $parsed = shortcode_parse_atts($atts);

            if (isset($parsed['class'])) {
                $attributes['class'] .= ' ' . $parsed['class'];
                unset($parsed['class']);
            }

            $attributes = array_merge($attributes, $parsed);
        }

        ?>
            <div class="fct_place_order_btn_wrap">
                <button <?php RenderHelper::renderAtts($attributes); ?>>
                    <?php echo esc_html($placeOrderButtonText); ?>
                </button>
            </div>
            <?php
    }

    protected function renderPaymentMethod($method, $config = [])
    {
        $route = $method->getMeta('route');
        $methodTitle = $method->getMeta('title');
        $methodStyle = Arr::get($config, 'style', 'logo');

        $inputAttributes = array_filter([
            'class' => 'form-radio-input',
            'type' => 'radio',
            'name' => '_fct_pay_method',
            'id' => 'fluent_cart_payment_method_' . $route,
            'value' => $route,
            'required' => true,
            'checked' => $route === Arr::get($config, 'selected_id', '') ? 'true' : '',
            'role' => Arr::get($config, 'role', 'radio'),
            'aria-checked' => Arr::get($config, 'aria_checked', 'false'),
        ]);

        $wrapperClass = $methodStyle === 'logo' ? 'fct_payment_method_logo' : 'fct_payment_method';
        // Rendered open, so a fragment refresh does not collapse it until JS runs.
        $activeClass = $route === Arr::get($config, 'selected_id', '') ? ' active' : '';

        $wrapperAttributes = [
            'class' => $wrapperClass . ' ' . 'fct_payment_method_wrapper fct_payment_method_' . $route . $activeClass,
            'tabindex' => '0',
            'role' => 'presentation'
        ];

        ?>
            <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>>
                <span class="fct-payment-method-loader">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="10" opacity="0.2" fill="none" stroke="currentColor" stroke-miterlimit="10"
                            stroke-width="2.5"></circle>

                        <path d="m12,2c5.52,0,10,4.48,10,10" fill="none" stroke="currentColor" stroke-linecap="round"
                            stroke-miterlimit="10" stroke-width="2.5">
                            <animateTransform attributeName="transform" attributeType="XML" type="rotate" dur="0.5s"
                                from="0 12 12" to="360 12 12" repeatCount="indefinite"></animateTransform>
                        </path>
                    </svg>
                </span>

                <input <?php RenderHelper::renderAtts($inputAttributes); ?> />
                <label for="<?php echo esc_attr('fluent_cart_payment_method_' . $route); ?>">
                    <?php
                    if ($methodStyle === 'logo') {
                        $method->prepare('logo', $this->hasSubscription);
                    } else {
                        $method->prepare('radio', $this->hasSubscription);
                    }
                    ?>

                    <?php echo esc_html($methodTitle); ?>
                </label>
                <?php if ($method->getMeta('instructions')): ?>
                    <div class="fct_payment_method_instructions" style="display: none;">
                        <?php echo wp_kses_post($method->getMeta('instructions')); ?>
                    </div>
                <?php endif; ?>
                <?php $skeleton = $method->getCheckoutSkeleton(); ?>
                <div class="fluent-cart-checkout_embed_payment_wrapper<?php echo esc_attr(($skeleton ? ' fct-has-skeleton' : '') . $activeClass); ?>">
                    <?php
                    $pmContext = [
                        'route' => $route,
                        'method_title' => $methodTitle,
                        'method_style' => $methodStyle,
                    ];
                    $paymentMethodClass = '';
                    $paymentMethodClass = apply_filters('fluent_cart/payment_method_list_class', $paymentMethodClass, $pmContext);

                    ?>
                    <div class="<?php echo "fluent-cart-checkout_embed_payment_container fluent-cart-checkout_embed_payment_container_" . esc_attr($route . ' ' . $paymentMethodClass); ?>"
                        aria-hidden="true">
                        <?php do_action(
                            'fluent_cart/checkout_embed_payment_method_content',
                            [
                                'method' => $method,
                                'cart' => $this->cart,
                                'route' => $route
                            ]
                        ); ?>
                    </div>
                    <?php if ($skeleton): ?>
                        <div class="fct-payment-skeleton" aria-hidden="true"><?php echo wp_kses_post($skeleton); ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php
    }

    private function maybeRearrangeAddressFields($fields, $type = 'billing')
    {
        // A store-chosen order stays as is; city and postcode share a row only when adjacent.
        if (CheckoutFieldsSchema::getAddressFieldOrder($type . '_address')) {
            return $this->mergeAdjacentCityPostcode($fields);
        }

        if (isset($fields['city']) && isset($fields['postcode'])) {
            $cityField = $fields['city'];
            $postcodeField = $fields['postcode'];
            unset($fields['city'], $fields['postcode']);
            $fields['city_postal'] = [
                'type' => 'sub_section',
                'wrapper_class' => 'fct_2_columns fct_checkout_city_postcode',
                'fields' => [
                    'city' => $cityField,
                    'postcode' => $postcodeField
                ],
            ];
        }

        if (isset($fields['phone'])) {
            $phoneField = $fields['phone'];
            unset($fields['phone']);
            $fields['phone'] = $phoneField;
        }

        if (isset($fields['company_name'])) {
            $companyField = $fields['company_name'];
            unset($fields['company_name']);
            $fields['company_name'] = $companyField;
        }

        return $fields;
    }

    private function mergeAdjacentCityPostcode($fields)
    {
        $keys = array_keys($fields);
        $cityAt = array_search('city', $keys, true);
        $postcodeAt = array_search('postcode', $keys, true);
        if ($cityAt === false || $postcodeAt === false || abs($cityAt - $postcodeAt) !== 1) {
            return $fields;
        }

        $first = $keys[min($cityAt, $postcodeAt)];
        $second = $keys[max($cityAt, $postcodeAt)];

        $merged = [];
        foreach ($fields as $key => $field) {
            if ($key === $second) {
                continue;
            }
            if ($key === $first) {
                $merged['city_postal'] = [
                    'type'          => 'sub_section',
                    'wrapper_class' => 'fct_2_columns fct_checkout_city_postcode',
                    'fields'        => [
                        $first  => $fields[$first],
                        $second => $fields[$second],
                    ],
                ];
                continue;
            }
            $merged[$key] = $field;
        }

        return $merged;
    }


    public function agreeTerms($atts = [])
    {
        if (!CheckoutFieldsSchema::isTermsVisible()) {
            return;
        }

        $termsText = CheckoutFieldsSchema::getTermsText();
        $sectionId = 'agree_terms_section';
        $extraClass = Arr::get($atts, 'wrapper_atts') ? '' : 'fct-has-default-font-size';
        $title = Arr::get($atts, 'title');

        ?>
            <div class="fct_checkout_form_section <?php echo esc_attr($extraClass); ?>" role="group" aria-labelledby="agree_terms_label" data-fct-checkout-form-section>
                <div class="fct_form_section_body">
                    <div class="fct_checkout_agree_terms">
                        <div>
                            <label for="agree_terms" class="fct_input_label fct_input_label_checkbox">
                                <input data-fluent-cart-agree-terms="yes" type="checkbox" class="fct-input fct-input-checkbox"
                                    id="agree_terms" name="agree_terms" value="yes" required aria-required="true"
                                    aria-label="<?php echo esc_attr($termsText); ?>">
                                <?php
                                if (!empty($title)) {
                                    echo esc_html($title);
                                } else {
                                    echo wp_kses_post($termsText);
                                } ?>
                            </label>
                            <span
                                id="<?php echo esc_attr($sectionId); ?>"
                                data-fluent-cart-checkout-page-form-error=""
                                class="fct_form_error fct_error_<?php echo esc_attr($sectionId); ?>"
                                role="alert"
                                aria-live="polite"
                            ></span>
                        </div>
                    </div>
                </div>
            </div>
        <?php }

    private function renderSummaryFragment()
    {
        (new CartSummaryRender($this->cart))->render(false);
    }
}
