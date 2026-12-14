<?php

namespace FluentCart\App\Modules\Templating;

use FluentCart\Api\CurrencySettings;
use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\UtmHelper;
use FluentCart\App\Hooks\Cart\CartLoader;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Models\Cart;
use FluentCart\App\Modules\MultiCurrency\Services\CartCurrency;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\Renderer\ProductFilterRender;
use FluentCart\App\Services\TemplateService;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\App\Services\URL;
use FluentCart\App\Vite;
use FluentCart\App\Services\Renderer\CartRenderer;
use FluentCart\Framework\Support\Arr;
use FluentCart\Api\Resource\FrontendResource\CartResource;

class AssetLoader
{
    static $loadedAssets = [];
    protected static bool $frontendAssetsRequired = false;

    protected static bool $checkoutAssetsLoaded = false;

    /** @var Cart|null The cart fluentcart_checkout_vars was last localized from. */
    protected static $localizedCheckoutCart = null;

    /**
     * Test seam: forget which checkout assets and cart were already handled.
     */
    public static function resetCheckoutAssetsRuntimeCache(): void
    {
        self::$checkoutAssetsLoaded = false;
        self::$localizedCheckoutCart = null;
    }

    public static function markFrontendAssetsRequired(): void
    {
        self::$frontendAssetsRequired = true;
    }

    public static function isFrontendAssetsMarked(): bool
    {
        return self::$frontendAssetsRequired;
    }

    public static function shouldLoadGlobalFrontendAssets(): bool
    {
        $shouldLoad = true;

        return (bool) apply_filters('fluent_cart/frontend_assets/should_load_global', $shouldLoad, [
            'page_type'             => TemplateService::getCurrentFcPageType(),
            'is_marked'             => self::isFrontendAssetsMarked(),
            'is_fluentcart_context' => self::isFluentCartContext(),
            'is_instant_checkout'   => (bool) App::request()->get(Helper::INSTANT_CHECKOUT_URL_PARAM),
            'is_modal_checkout'     => App::request()->get('fluent-cart') === 'modal_checkout',
        ]);
    }

    public static function isFluentCartContext(): bool
    {
        if (self::isFrontendAssetsMarked()) {
            return true;
        }

        $pageType = TemplateService::getCurrentFcPageType();
        if (in_array($pageType, [
            'single_product',
            'product_taxonomy',
            'shop',
            'cart',
            'checkout',
            'registration',
            'login'
        ], true)) {
            return true;
        }

        if (App::request()->get(Helper::INSTANT_CHECKOUT_URL_PARAM)) {
            return true;
        }

        return App::request()->get('fluent-cart') === 'modal_checkout';
    }

    public static function register()
    {
        add_action('wp_enqueue_scripts', [self::class, 'enqueueAssets']);
        add_action('template_redirect', [self::class, 'markOrderReviewPageNoIndex']);
    }

    /**
     * The store's chosen order-review page is reached from an email with a
     * bearer credential in its URL and must not be indexed. The shortcode
     * renders inside the page body, after wp_head() has already printed the
     * robots tag, so the page has to be flagged before the head — here, once
     * the main query knows which page it is.
     *
     * @return void
     */
    public static function markOrderReviewPageNoIndex()
    {
        if (TemplateService::getCurrentFcPageType() === 'order_review') {
            add_filter('wp_robots', 'wp_robots_no_robots');
        }
    }

    public static function enqueueAssets()
    {
        $pageType = TemplateService::getCurrentFcPageType();

        switch ($pageType) {
            case 'single_product':
                self::loadSingleProductAssets();
                break;
            case 'product_taxonomy':
            case 'shop':
                self::loadProductArchiveAssets();
                break;
            case 'customer_dashboard':
                self::loadCustomerDashboardGlobalAssets();
                break;
            case 'cart':
                self::loadCartAssets();
                break;
            case 'checkout':
                self::loadCheckoutAssets();
                break;
            case 'order_review':
                // The store's chosen review page: enqueued here, in the head,
                // rather than mid-body by the shortcode, so the form and the
                // page do not paint unstyled first.
                self::loadReviewSubmissionFormAssets();
                Vite::enqueueStyle('fluent-cart-order-review', 'public/order-review/order-review.scss');
                break;
            default:
                return;
        }
    }

    // Shared between the full single-product bundle and the review-form-only
    // one, so a form rendered either way is enqueued under one handle and
    // localized with one array.
    const REVIEW_FORM_SCRIPT_HANDLE = 'fluent-cart-review-form';
    const REVIEW_FORM_STYLE_HANDLE = 'fluent-cart-reviews';

    /**
     * Just enough to run a review form: the form script, the review
     * stylesheet, and the strings the script reads.
     *
     * A review page is not a product page. loadSingleProductAssets() also
     * carries gallery zoom, the single-product behaviour, the review list,
     * the product-card assets and the add-to-cart and direct-checkout
     * styles — none of which a standalone form uses, and all of which every
     * visitor to that page would download and execute.
     *
     * Idempotent, and idempotent against the full bundle too: both enqueue
     * the same file under REVIEW_FORM_SCRIPT_HANDLE, so whichever runs
     * second is dropped by WordPress rather than loading the script twice
     * and giving every form two controllers.
     */
    public static function loadReviewSubmissionFormAssets()
    {
        self::markFrontendAssetsRequired();

        if (wp_script_is(self::REVIEW_FORM_SCRIPT_HANDLE, 'enqueued')) {
            return;
        }

        // Through the same helper the full bundle uses, so the version and
        // the localization are stamped on identically.
        Vite::enqueueAllScripts(
            [
                [
                    'source'       => 'public/single-product/ReviewForm.js',
                    'dependencies' => [],
                    'inFooter'     => true,
                    'handle'       => self::REVIEW_FORM_SCRIPT_HANDLE,
                ],
            ],
            self::REVIEW_FORM_SCRIPT_HANDLE,
            [
                'fluentcart_review_vars' => static::reviewJsVars(),
            ]
        );

        Vite::enqueueStyle(
            self::REVIEW_FORM_STYLE_HANDLE,
            'public/single-product/reviews.scss'
        );

        /**
         * The review form's assets are on this page. An add-on that extends
         * the form (Pro's photo upload) enqueues its own script and styles
         * here, so a surface that loads the form without being a product
         * page — the customer dashboard, the order-review page — gets them
         * too. Fired once per request, when the assets are first enqueued.
         *
         * @param array $context empty for now; the single payload every
         *                       action carries, so listeners keep one
         *                       signature as context is added
         */
        do_action('fluent_cart/review/submission_form_assets_loaded', []);
    }

    /**
     * @return array
     */
    public static function reviewJsVars(): array
    {
        $reviewVars = [
            // Threaded replies (customer replies + multiple store replies)
            // are a Pro capability, off by default. The frontend uses this to
            // decide whether to render the reviewer reply form in the modal.
            'trans' => [
                'no_reviews'        => __('No reviews yet. Be the first to write a review!', 'fluent-cart'),
                'verified_purchase' => __('Verified Purchase', 'fluent-cart'),
                'rating_required'   => __('Please select a rating', 'fluent-cart'),
                'photo_preview'     => __('Photo preview', 'fluent-cart'),
                /* translators: %s: number of attachments still behind the + */
                'view_more_attachments' => __('View %s more attachments', 'fluent-cart'),
                'content_required'  => __('Please write a review', 'fluent-cart'),
                'name_required'     => __('Please enter your name', 'fluent-cart'),
                'email_required'    => __('Please enter your email', 'fluent-cart'),
                'submitting'        => __('Submitting...', 'fluent-cart'),
                'submit_review'     => __('Submit Review', 'fluent-cart'),
                'store_reply'       => __('Store Reply', 'fluent-cart'),
                'reviewer'          => __('Reviewer', 'fluent-cart'),
                'reply'             => __('Reply', 'fluent-cart'),
                'view_reply'        => __('View Reply', 'fluent-cart'),
                'review_thread'     => __('Review Thread', 'fluent-cart'),
                'no_replies'        => __('No replies yet.', 'fluent-cart'),
                'close'             => __('Close', 'fluent-cart'),
                'all'               => __('All', 'fluent-cart'),
                'prev'              => __('Prev', 'fluent-cart'),
                'next'              => __('Next', 'fluent-cart'),
                'prev_page'         => __('Previous page', 'fluent-cart'),
                'next_page'         => __('Next page', 'fluent-cart'),
                /* translators: 1: the page this segment goes to, 2: how many there are. */
                'slider_page_of'    => __('Page %1$s of %2$s', 'fluent-cart'),
                'read_more'         => __('Read more', 'fluent-cart'),
                'show_less'         => __('Show less', 'fluent-cart'),
                'load_error'        => __('Unable to load reviews. Please try again later.', 'fluent-cart'),
                'edit_review'       => __('Edit your review', 'fluent-cart'),
                /* translators: %d: star rating */
                'rated_out_of'      => __('Rated %d out of 5', 'fluent-cart'),
                /* translators: 1: current step, 2: total steps */
                'step_x_of_y'       => __('Step %1$s of %2$s', 'fluent-cart'),
                'rating_poor'       => __('Poor', 'fluent-cart'),
                'rating_average'    => __('Average', 'fluent-cart'),
                'rating_good'       => __('Good', 'fluent-cart'),
                'rating_very_good'  => __('Very Good', 'fluent-cart'),
                'rating_excellent'  => __('Excellent', 'fluent-cart'),
                'rating_step_hint'  => __('Rate this product', 'fluent-cart'),
                'details_step_hint' => __('Tell us more', 'fluent-cart'),
                'photos_step_hint'  => __('Photos are optional', 'fluent-cart'),
            ],
        ];

        return apply_filters('fluent_cart/review/js_vars', $reviewVars);
    }

    /** The single product page's scripts and styles, its reviews section's included. For what shows reviews. */
    public static function loadSingleProductAssets()
    {
        self::markFrontendAssetsRequired();
        self::loadSingleProductBundle(true);
    }

    /**
     * The single product bundle without its reviews section: gallery, zoom, buy section and buttons.
     * For product parts and cards (their Quick View opens the buy section), which show no reviews.
     */
    public static function loadSingleProductAssetsWithoutReviews()
    {
        self::markFrontendAssetsRequired();
        self::loadSingleProductBundle(false);
    }

    /**
     * The handles stay the bundle's own, so a page that needs the reviews section after the rest is
     * loaded adds only the review files. Each part checks the queue, not a flag, so it follows resets.
     */
    private static function loadSingleProductBundle(bool $withReviews)
    {
        $prefix = 'fluent-cart-single-product-page';
        if (!wp_script_is($prefix . '_1', 'enqueued')) {
            self::loadProductCardAssets();
            $singlePageScripts = [
                [
                    'source'       => 'public/single-product/xzoom/xzoom.js',
                    'dependencies' => [],
                    'inFooter'     => true,
                ],
                [
                    'source'       => 'public/single-product/SingleProduct.js',
                    'dependencies' => [],
                    'inFooter'     => true
                ],
            ];
            $localizeData = [
                'fluentcart_review_vars' => static::reviewJsVars(),
                'fluentcart_single_product_vars' => [
                    'trans'                      => TransStrings::singleProductPageString(),
                    'cart_button_text'           => apply_filters('fluent_cart/product/add_to_cart_text', __('Add To Cart', 'fluent-cart'), []),
                    // App::storeSettings()->get('cart_button_text', __('Add to Cart', 'fluent-cart')),
                    'out_of_stock_button_text'   => apply_filters('fluent_cart/product/out_of_stock_text', __('Not Available', 'fluent-cart'), []),

                    'buy_now_button_text'        => apply_filters('fluent_cart/product/buy_now_button_text', __('Buy Now', 'fluent-cart'), []),
                    'in_stock_status'            => Helper::IN_STOCK,
                    'out_of_stock_status'        => Helper::OUT_OF_STOCK,
                    'enable_image_zoom'          => (new StoreSettings())->get('enable_image_zoom_in_single_product'),
                    'enable_image_zoom_in_modal' => (new StoreSettings())->get('enable_image_zoom_in_modal')
                ]
            ];
            Vite::enqueueAllScripts($singlePageScripts, $prefix, $localizeData);

            // Files other loaders also queue use those loaders' handles, so WordPress prints each once.
            $singlePageStyles = [
                ['source' => 'public/single-product/single-product.scss', 'handle' => 'fluentcart-single-product-css', 'media' => 'all'],
                ['source' => 'public/single-product/similar-product.scss', 'handle' => 'fluentcart-similar-product-css', 'media' => 'all'],
                ['source' => 'public/product-card/style/product-card.scss', 'handle' => 'fluentcart-product-card-page-css', 'media' => 'all'],
                ['source' => 'public/single-product/xzoom/xzoom.css', 'handle' => 'fluentcart-zoom-css', 'media' => 'all'],
                ['source' => 'public/buttons/add-to-cart/style/style.scss', 'handle' => 'fluentcart-add-to-cart-btn-css', 'media' => 'all'],
                ['source' => 'public/buttons/direct-checkout/style/style.scss', 'handle' => 'fluentcart-direct-checkout-btn-css', 'media' => 'all'],
            ];
            Vite::enqueueAllStyles($singlePageStyles, $prefix);
        }

        if (!$withReviews || wp_script_is($prefix . '_2', 'enqueued')) {
            return;
        }
        Vite::enqueueAllScripts([
            [
                'source'       => 'public/single-product/Reviews.js',
                'dependencies' => [],
                'inFooter'     => true,
                'handle'       => $prefix . '_2',
            ],
            [
                'source'       => 'public/single-product/ReviewForm.js',
                'dependencies' => [],
                'inFooter'     => true,
                // Named, not numbered, so loadReviewSubmissionFormAssets() enqueueing
                // the same file lands on the same handle and WordPress drops
                // the second one.
                'handle'       => self::REVIEW_FORM_SCRIPT_HANDLE,
            ]
        ], $prefix);
        Vite::enqueueAllStyles([['source' => 'public/single-product/reviews.scss', 'handle' => $prefix . '_2', 'media' => 'all']], $prefix);
    }

    public static function loadAddToCartCss()
    {
        self::markFrontendAssetsRequired();
        Vite::enqueueStyle('fluentcart-add-to-cart-btn-css', 'public/buttons/add-to-cart/style/style.scss');
    }

    public static function loadModalCheckoutAssets()
    {
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }

        $isLoaded = true;

//        $scripts = [
//            'source'       => 'public/checkout/ModalCheckoutHandler.js',
//            'dependencies' => [],
//            'inFooter'     => true
//        ];

        Vite::enqueueStyle(
            'fluentcart-modal-checkout-css',
            'public/checkout/style/modal-checkout.scss'
        );

//        Vite::enqueueAllScripts($scripts, 'fluent-cart-modal-checkout');
    }

    public static function loadProductCardAssets()
    {
        self::markFrontendAssetsRequired();
        // The queue, not a static flag, so it follows a reset queue.
        if (wp_script_is('fluent-cart-product-card-js', 'enqueued')) {
            return;
        }
        Vite::enqueueStyle('fluentcart-product-card-page-css', 'public/product-card/style/product-card.scss');
        Vite::enqueueStyle(
            'fluent-cart-sold-out-badge',
            'admin/BlockEditor/SoldOutBadge/style/sold-out-badge-block-editor.scss'
        );
        Vite::enqueueStyle(
            'fluent-cart-sale-badge',
            'admin/BlockEditor/SaleBadge/style/sale-badge-block-editor.scss'
        );
        Vite::enqueueScript(
            'fluent-cart-product-card-js',
            'public/product-card/product-card.js',
            [],
            null,
            true
        );
    }

    public static function loadProductArchiveAssets()
    {
        self::markFrontendAssetsRequired();
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;
        static::loadProductCardAssets();

        $app = App::getInstance();
        $slug = $app->config->get('app.slug');
        Vite::enqueueStyle(
            'fluentcart-product-card-page-css',
            'public/product-card/style/product-card.scss'
        );

        Vite::enqueueStyle(
            'fluentcart-single-product-css',
            'public/single-product/single-product.scss'
        );
        Vite::enqueueStyle(
            'fluentcart-similar-product-css',
            'public/single-product/similar-product.scss'
        );
        Vite::enqueueStyle(
            'fluentcart-add-to-cart-btn-css',
            'public/buttons/add-to-cart/style/style.scss'
        );
        Vite::enqueueStyle(
            'fluentcart-direct-checkout-btn-css',
            'public/buttons/direct-checkout/style/style.scss'
        );
        Vite::enqueueStyle(
            $slug . '-fluentcart-product-page-css',
            'public/product-page/style/shop-app.scss',
        );
        Vite::enqueueStaticStyle(
            $slug . '-fluentcart-product-filter-slider-css',
            'public/lib/nouislider/nouislider-15.7.1.css',
        );


        ob_start();
        ProductFilterRender::renderResponsiveFilter();
        $responsiveFilterWrapper = ob_get_clean();

        $assetsPath = $app['url.assets'];


        Vite::enqueueScript(
            $slug . '-fluentcart-product-page-js',
            'public/product-page/ShopApp.js',
            []
        )->with([
            'fluentcart_shop_vars' => [
                'rest'                         => Helper::getRestInfo(),
                'shop'                         => Helper::shopConfig(),
                'currency_settings'            => CurrencySettings::get(),
                'checkout_page'                => (new StoreSettings)->getCheckoutPage(),
                'cart_image'                   => $assetsPath . 'images/cart.svg',
                'cart_driver'                  => Helper::getCartDriver(),
                'responsive_filter_wrapper'    => $responsiveFilterWrapper,
                'is_admin_bar_showing'         => is_admin_bar_showing(),
                'responsive_filter_breakpoint' => apply_filters('shop_app_responsive_filter_breakpoint', 768)
            ],
            'fluentCartRestVars'   => [
                'rest'    => Helper::getRestInfo(),
                'ajaxurl' => admin_url('admin-ajax.php')
            ]
        ]);
        Vite::enqueueStaticScript(
            $slug . '-fluentcart-product-filter-slider',
            'public/lib/nouislider/nouislider-15.7.1.min.js',
            [$slug . '-fluentcart-product-page-js']
        );
        Vite::enqueueScript(
            'fluentcart-zoom-js',
            'public/single-product/xzoom/xzoom.js',
            []
        );

        Vite::enqueueScript(
            'fluentcart-single-product-js',
            'public/single-product/SingleProduct.js',
            []
        )->with([
            'fluentcart_single_product_vars' => [
                'trans'                    => TransStrings::singleProductPageString(),
                'cart_button_text'         => apply_filters('fluent_cart/product/add_to_cart_text', __('Add To Cart', 'fluent-cart'), []),
                // App::storeSettings()->get('cart_button_text', __('Add to Cart', 'fluent-cart')),
                'out_of_stock_button_text' => apply_filters('fluent_cart/product/out_of_stock_button_text', __('Not Available', 'fluent-cart'), []),
                'buy_now_button_text'      => apply_filters('fluent_cart/product/buy_now_button_text', __('Buy Now', 'fluent-cart'), []),
                'in_stock_status'          => Helper::IN_STOCK,
                'out_of_stock_status'      => Helper::OUT_OF_STOCK,
                'enable_image_zoom'        => (new StoreSettings())->get('enable_image_zoom_in_single_product')
            ]
        ]);
    }

    public static function loadCustomerDashboardGlobalAssets()
    {
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;
        Vite::enqueueStyle('fluent-cart-customer-profile-global',
            'public/customer-profile/style/customer-profile-global.scss',
        );
    }

    public static function loadCustomerDashboardAssets()
    {
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;
        Vite::enqueueStyle('fluentcart-customer-css',
            'public/customer-profile/style/customer-profile.scss'
        );

        // My Reviews opens the storefront review form in a modal, fetched
        // per product; the form's own script and stylesheet have to be on
        // the page before that markup arrives.
        if (\FluentCart\Api\ModuleSettings::isActive('reviews')) {
            self::loadReviewSubmissionFormAssets();
        }

        // wp-i18n: this bundle pulls in the admin translator transitively
        // (Start.js -> @/Bits/common.js -> @/utils/translator/Translator.js),
        // which resolves strings through window.wp.i18n.
        Vite::enqueueScript(
            'fluentcart-customer-js',
            'public/customer-profile/Start.js',
            ['wp-i18n', 'wp-hooks']
        )->with(CustomerProfileHandler::getLocalizationData());

        /**
         * Enqueue additional customer-dashboard assets — the hook an add-on
         * uses to ship the JS backing a portal section it registers through
         * `fluent_cart/customer_portal/profile_sections`.
         */
        do_action('fluent_cart/customer_dashboard/enqueue_assets');
    }

    public static function loadCartAssets()
    {
        self::markFrontendAssetsRequired();
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;
        $app = fluentCart();
        $slug = $app->config->get('app.slug');
        Vite::enqueueStaticScript(
            $slug . '-fluentcart-toastify-notify-style',
            'public/lib/toastify/toastify-js-1.12.0.js',
            [$slug . '-app',]
        );

        Vite::enqueueStaticStyle(
            $slug . '-fluentcart-toastify-notify-js',
            'public/lib/toastify/toastify.min-1.12.0.css',
        );

        $cart = CartHelper::getCart(null, false);

        $isInstantCheckout = (bool) App::request()->get(Helper::INSTANT_CHECKOUT_URL_PARAM);

        $cartItemLayout = '';
        $emptyCartLayout = '';

        if (!App::request()->get(Helper::INSTANT_CHECKOUT_URL_PARAM)) {
            $cartItems = Arr::get(CartResource::getStatus(), 'cart_data', []);
            $cartRenderer = new CartRenderer($cartItems);

            ob_start();
            $cartRenderer->renderDummyItems();
            $cartItemLayout = ob_get_clean();
            ob_start();

            $cartRenderer->renderEmpty();

            $emptyCartLayout = ob_get_clean();
        }

        Vite::enqueueScript(
            $slug . '-app',
            'public/globals/FluentCartApp.js',
            []
        )->with([
            'fluentCartRestVars'     => [
                'rest'    => Helper::getRestInfo(),
                'ajaxurl' => admin_url('admin-ajax.php'),
            ],
            // Frontend block strings are extracted into the checkout map; ship it on every page.
            'fluentcart_frontend_vars' => [
                'trans' => TransStrings::checkoutPageString(),
            ],
            'fluentcart_drawer_vars' => [
                'placeholder_image'    => Helper::getProductPlaceholderUrl(),
                'cart_item_layout'     => $cartItemLayout,
                'empty_cart_layout'    => $emptyCartLayout,
                'cart_driver'          => Helper::getCartDriver(),
                'cart_image'           => Vite::getAssetUrl('images/cart.svg'),
                'currency_settings'    => CurrencySettings::get(),
                'has_active_cart'      => !!$cart,
                'is_drawer_hidden'     => CartLoader::shouldHideCartDrawer(),
                'is_admin_bar_showing' => is_admin_bar_showing(),
                'cart_item_count'      => $isInstantCheckout ? 0 : ($cart ? count($cart->cart_data ?? []) : 0),
                'cart_total_quantity'  => $isInstantCheckout ? 0 : ($cart ? array_sum(array_map(function ($item) { return (int) ($item['quantity'] ?? 1); }, $cart->cart_data ?? [])) : 0),
            ],
            'fluentcart_utm_vars'    => [
                'allowed_keys'     => UtmHelper::allowedUtmParameterKey(),
                'internal_domains' => UtmHelper::getInternalDomains()
            ]
        ]);

        Vite::enqueueStyle(
            $slug . '-fluentcart-drawer',
            'public/cart-drawer/cart-drawer.scss',
        );

        Vite::enqueueStyle(
            $slug . '-global-styles',
            'public/globals/style.scss',
        );
    }

    public static function loadCheckoutAssets($cart = null)
    {
        self::markFrontendAssetsRequired();

        if (self::$checkoutAssetsLoaded) {
            // The Checkout page loads these in <head> from the shopper's cart; a
            // block rendering from another cart (an add-on's) must re-localize.
            if ($cart instanceof Cart) {
                CheckoutCustomFieldService::prefillCart($cart, App::request()->query());
                self::localizeCheckoutData($cart);
            }
            return;
        }

        if (!$cart) {
            $cart = CartHelper::getCart();
        }

        static::loadCartAssets();

        if (!$cart) {
            return;
        }

        // Every full checkout render (shortcode, block, builders, modal) comes through here; fragments do not.
        CheckoutCustomFieldService::prefillCart($cart, App::request()->query());

        // Claim "loaded" only once there is actually something to load. Setting
        // it above the cart check let an early caller — one running on
        // wp_enqueue_scripts, before a cart exists — consume the guard and
        // return, after which the real call enqueued nothing and the checkout
        // shipped with no JS at all. loadCartAssets() carries its own guard, so
        // reaching it more than once costs nothing.
        self::$checkoutAssetsLoaded = true;

        Vite::enqueueAllStyles(
            [
                [
                    'source' => 'public/checkout/style/checkout.scss',
                ],
                [
                    'source' => 'public/components/select/style/style.scss',
                ]
            ],
            'checkout-page'
        );
        $scripts = [
            [
                'source'       => 'public/checkout/FluentCartCheckout.js',
                'dependencies' => ['fluent-cart-app'],
                'inFooter'     => true,
                'handle'       => 'fct-checkout'
            ],
            [
                'source'       => 'public/orderbump/orderbump.js',
                'dependencies' => ['fluent-cart-app'],
                'inFooter'     => true,
                'handle'       => 'fct-orderbump'
            ]
        ];
        Vite::enqueueAllScripts($scripts, 'fct-checkout');

        self::localizeCheckoutData($cart);
    }

    private static function localizeCheckoutData(Cart $cart)
    {
        if (self::$localizedCheckoutCart === $cart) {
            return;
        }
        self::$localizedCheckoutCart = $cart;
        $countryCode = (string)Arr::get($cart->checkout_data, 'form_data.billing_country');
        $countryInfo = [];
        if (!empty($countryCode)) {
            $countryInfo[$countryCode] = LocalizationManager::getCountryInfoFromRequest(null, $countryCode);
            $shippingCountryCode = (string)Arr::get($cart->checkout_data, 'form_data.shipping_country');
            if (Arr::get($cart->checkout_data, 'form_data.ship_to_different') === 'yes' && $shippingCountryCode !== $countryCode) {
                $countryInfo[$shippingCountryCode] = LocalizationManager::getCountryInfoFromRequest(null, $shippingCountryCode);
            }
        }


        //if url has cart hash then it's an instant checkout
        $hasInstantCheckout = App::request()->get(Helper::INSTANT_CHECKOUT_URL_PARAM);
        $hasModalCheckout = App::request()->get('fluent-cart') === 'modal_checkout';
        $isInstantCheckout = 'no';
        if ($hasInstantCheckout || $hasModalCheckout) {
            $isInstantCheckout = 'yes';
        }

        $checkoutErrorNotices = Arr::get($cart->checkout_data, '__checkout_error_notices', []);
        if ($checkoutErrorNotices) {
            $checkoutData = is_array($cart->checkout_data) ? $cart->checkout_data : [];
            unset($checkoutData['__checkout_error_notices']);
            $cart->checkout_data = $checkoutData;

            // Clearing a consumed notice must not be what first writes the cart
            // row. An unsaved cart has no stored notices to clear anyway, so the
            // guard only ever skips a write that would have created a row as a
            // side effect of rendering.
            if ($cart->exists) {
                $cart->save();
            }
        }

        $data = [
            'fluentcart_checkout_vars' => [
                'rest'                                         => Helper::getRestInfo(),
                'ajaxurl'                                      => admin_url('admin-ajax.php'),
                'is_all_digital'                               => !$cart->requireShipping(),
                'is_cart_locked'                               => $cart->checkout_data['is_locked'] ?? 'no',
                'disable_coupons'                              => $cart->checkout_data['disable_coupons'] ?? 'no',
                'notices'                                      => array_values($checkoutErrorNotices),
                'payment_methods_with_custom_checkout_buttons' => apply_filters('fluent_cart/payment_methods_with_custom_checkout_buttons', []),
                'tax_settings'                                 => (new TaxModule())->getSettings(),
                'submit_button'                                => [
                    'text' => __('Place Order', 'fluent-cart'),
                ],
                'trans'                                        => TransStrings::checkoutPageString(),
                'payments_trans'                               => TransStrings::paymentsString(),
                'cart_hash'                                    => $cart->cart_hash,
                // The currency this page's prices are shown in; sent back with
                // the order so a currency changed in another tab is caught
                'currency'                                     => CurrencySettings::get('currency'),
                // ...and the quote (currency and rate) they were priced at,
                // so a rate refreshed in another tab is caught too
                'quote_revision'                               => CartCurrency::quoteRevision($cart),
                'is_instant_checkout'                          =>  $isInstantCheckout,
                'is_modal_checkout'                            =>  $hasModalCheckout ? 'yes' : 'no',
                // Contact fields a live carrier quotes with; saving them re-quotes once all are filled.
                'shipping_quote_fields'                        => $cart->requireShipping() ? [
                    'billing'  => array_merge([], ...array_values(AddressHelper::quoteContactFields(false))),
                    'shipping' => array_merge([], ...array_values(AddressHelper::quoteContactFields(true))),
                ] : [],
                // A carrier that builds its own request may quote from any of these; saving one re-quotes.
                'shipping_quote_form_fields'                   => $cart->requireShipping() && AddressHelper::carriersBuildRequests()
                    ? array_keys(AddressHelper::quoteFormFields()) : [],

            ],
            'fluentcart_checkout_info' => [
                'baseUrl'                => site_url(),
                'rest_url'               => Helper::getRestInfo()['url'],
                'checkout_nonce'         => wp_create_nonce('fluentcart'),
                'ajax_url'               => admin_url('admin-ajax.php'),
                'is_user_logged_in'      => is_user_logged_in(),
                'is_admin'               => current_user_can('manage_options'),
                'has_subscription'       => $cart->hasSubscription(),
                'rest'                   => Helper::getRestInfo(),
                'order_confirmation_url' => admin_url('admin-ajax.php?action=fluent_cart_place_order'),
                'order_information_url'  => URL::getApiUrl('/checkout/get-order-info'),
                'custom_checkout_url'    => URL::getApiUrl('/checkout'),
                'redirect_url'           => (new StoreSettings())->getCheckoutPage(),
                'store_country'          => (new StoreSettings())->get('store_country'),
                'country_info'           => $countryInfo,
                'is_zero_payment'        => $cart->isZeroPayment() ? 'yes' : 'no'
            ]
        ];

        // Apply filters to allow modules to modify localized data
        $data = apply_filters('fluent_cart/checkout/localize_data', $data, $cart);

        foreach ($data as $key => $datum) {
            wp_localize_script('fct-checkout', $key, $datum);
        }
    }

    private static function markAssetLoaded($handle)
    {
        self::$loadedAssets[$handle] = true;
    }

    public static function enqueueProductInfoFrontendStyles()
    {
        self::markFrontendAssetsRequired();
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;
        // Enqueue frontend styles for the product info block
        Vite::enqueueStyle(
            'fluentcart-single-product-css',
            'public/single-product/single-product.scss'
        );

        // Enqueue related component styles
        Vite::enqueueStyle(
            'fluentcart-add-to-cart-btn-css',
            'public/buttons/add-to-cart/style/style.scss'
        );

        Vite::enqueueStyle(
            'fluentcart-direct-checkout-btn-css',
            'public/buttons/direct-checkout/style/style.scss'
        );
    }


    public static function enqueueThankYouPageAssets()
    {
        Vite::enqueueStyle(
            'fluentcart-thank-you-css',
            'public/receipt/style/thank_you.scss',
        );
    }

    public static function loadMiniCartAssets()
    {
        self::markFrontendAssetsRequired();
        static $isLoaded = false;
        if ($isLoaded) {
            return;
        }
        $isLoaded = true;

        $app = fluentCart();
        $slug = $app->config->get('app.slug');

        Vite::enqueueStyle(
            $slug . '-mini-cart',
            'public/cart-drawer/mini-cart.scss',
        );
    }

}
