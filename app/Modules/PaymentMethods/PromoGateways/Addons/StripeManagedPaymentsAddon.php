<?php

namespace FluentCart\App\Modules\PaymentMethods\PromoGateways\Addons;

use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Modules\PaymentMethods\PromoGateways\Addons\AddonGatewaySettings;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Services\PluginInstaller\PaymentAddonManager;
use FluentCart\App\Vite;

/**
 * Install card for the Stripe Managed Payments add-on; the add-on's own gateway replaces it once active.
 */
class StripeManagedPaymentsAddon extends AbstractPaymentGateway
{
    public array $supportedFeatures = [];

    private $addonSlug = 'stripe-managed-payments-for-fluent-cart';
    private $addonFile = 'stripe-managed-payments-for-fluent-cart/stripe-managed-payments-for-fluent-cart.php';

    public function __construct()
    {
        $settings = new AddonGatewaySettings('stripe_managed_payments', 'fluent_cart_payment_settings_stripe_managed_payments');

        $settings->setCustomStyles([
            'light' => [
                'icon_bg'    => '#eef0ff',
                'icon_color' => '#635bff',
            ],
            'dark'  => [
                'icon_bg'    => 'rgba(99, 91, 255, 0.2)',
                'icon_color' => '#a5a1ff',
            ],
        ]);

        parent::__construct($settings);
    }

    public function meta(): array
    {
        return [
            'title'        => 'Stripe Managed Payments',
            'route'        => 'stripe_managed_payments',
            'slug'         => 'stripe_managed_payments',
            'description'  => __('Digital products only. Stripe sells them as merchant of record, collects tax and handles disputes.', 'fluent-cart'),
            'logo'         => Vite::getAssetUrl('images/payment-methods/stripe-mor-badge.svg'),
            'icon'         => Vite::getAssetUrl('images/payment-methods/stripe-icon.svg'),
            'brand_color'  => '#635bff',
            'status'       => false,
            'is_addon'     => true,
            'addon_status' => PaymentAddonManager::getAddonStatus($this->addonSlug, $this->addonFile),
            'addon_source' => [
                'type'      => 'cdn',
                'link'      => 'https://api.fluentcart.com/addons/download/stripe-managed-payments-for-fluent-cart/latest.zip',
                'slug'      => $this->addonSlug,
                'repo_link' => 'https://fluentcart.com/fluentcart-addons',
            ],
        ];
    }

    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
    {
        return null;
    }

    public function handleIPN()
    {
    }

    public function getOrderInfo(array $data)
    {
        return null;
    }

    public function addonNoticeMessage()
    {
        $meta = $this->meta();

        return $this->settings->generateAddonNotice([
            'title'        => __('Stripe Managed Payments', 'fluent-cart'),
            'description'  => __('Digital products only. Stripe sells them as merchant of record. It collects and pays tax and handles disputes for you.', 'fluent-cart'),
            'features'     => [
                __('Stripe collects and pays tax', 'fluent-cart'),
                __('Stripe handles disputes', 'fluent-cart'),
                __('One-time payments and subscriptions', 'fluent-cart'),
                __('Stripe-hosted checkout page', 'fluent-cart'),
            ],
            'icon_path'    => 'M20 4H4c-1.11 0-1.99.89-1.99 2L2 18c0 1.11.89 2 2 2h16c1.11 0 2-.89 2-2V6c0-1.11-.89-2-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z',
            'addon_slug'   => $this->addonSlug,
            'addon_file'   => $this->addonFile,
            'repo_link'    => 'https://fluentcart.com/fluentcart-addons',
            'addon_source' => $meta['addon_source'],
            'footer_text'  => __('Free addon - Click the button above to get started', 'fluent-cart'),
        ]);
    }

    public function fields()
    {
        return [
            'notice' => [
                'value' => $this->addonNoticeMessage(),
                'label' => __('Stripe Managed Payments', 'fluent-cart'),
                'type'  => 'html_attr',
            ],
        ];
    }
}
