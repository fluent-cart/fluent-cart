<?php

namespace Tests\Integration\Checkout;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Models\ShippingMethod;
use FluentCart\App\Modules\Tax\TaxCalculator;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CouponFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\ShippingMethodFactory;
use Tests\Support\Factory\ShippingZoneFactory;
use Tests\Support\Factory\TaxRateFactory;
use Tests\Support\Traits\BuildsTaxFixtures;

/**
 * A pop-up reload with a coupon must price the shipping again, as the main checkout does.
 */
class InstantCheckoutReloadShippingTest extends DatabaseTestCase
{
    use BuildsTaxFixtures;

    private $module;

    public function setUp(): void
    {
        parent::setUp();

        $this->enableTax('excluded');
        $this->resetTaxRuntimeState();
        TaxCalculator::resetCache();
        $this->module = new TaxModule();
        $this->module->register();

        (new TaxRateFactory())->create([
            'class_id' => (int) $this->ensureStandardTaxClass()->id,
            // A country no other test taxes, so a leftover rate cannot add to this one.
            'country'  => 'IS',
            'rate'     => '10',
            'name'     => 'VAT',
        ]);
    }

    public function tearDown(): void
    {
        $this->removeModuleHooks();
        wp_set_current_user(0);
        unset($_COOKIE['fct_instant_cart_hash']);
        CartResource::resetCartCache();
        delete_option('fluent_cart_tax_configuration_settings');
        parent::tearDown();
    }

    public function test_a_reload_with_a_coupon_prices_the_shipping_again(): void
    {
        wp_set_current_user(0);
        $variationId = (int) (new ProductFactory())
            ->withDetailAttributes(['fulfillment_type' => 'physical'])
            ->withVariantAttributes([
                'item_price'       => 1000,
                'manage_stock'     => 0,
                'fulfillment_type' => 'physical',
                'other_info'       => ['payment_type' => 'onetime', 'tax_class' => 'standard', 'tax_inclusion' => 'excluded'],
            ])->create()->variants->first()->id;

        $zone = (new ShippingZoneFactory())->create(['region' => 'IS']);
        $method = (new ShippingMethodFactory())->create([
            'zone_id'  => (int) $zone->id,
            'type'     => 'flat_rate',
            'amount'   => 5,
            'settings' => ['configure_rate' => 'per_order'],
        ]);
        $coupon = (new CouponFactory())->createPercentage(['amount' => 50]);

        // The first visit: the shopper picked a country and the pop-up saved a 5.00 shipping charge.
        $first = CartResource::generateCartForInstantCheckout($variationId, 1);
        $first->checkout_data = [
            'form_data'     => ['billing_country' => 'IS', 'ship_to_different' => 'no'],
            'shipping_data' => ['shipping_method_id' => (int) $method->id, 'shipping_charge' => 500],
        ];
        $first->save();
        $first->applyCoupon([$coupon->code]);
        $_COOKIE['fct_instant_cart_hash'] = $first->cart_hash;

        // The store raises the rate before the shopper reloads.
        ShippingMethod::query()->where('id', $method->id)->update(['amount' => 8]);

        $again = CartResource::generateCartForInstantCheckout($variationId, 1);
        ob_start();
        (new ModalCheckoutRenderer($again))->renderForm();
        ob_end_clean();

        $this->assertSame(800, (int) Arr::get($again->checkout_data, 'shipping_data.shipping_charge'), 'The reload prices the shipping again');
        $this->assertSame(500, (int) Arr::get($again->cart_data, '0.discount_total'), 'The reload keeps the coupon discount');
    }

    private function removeModuleHooks(): void
    {
        global $wp_filter;
        foreach ($wp_filter as $hookName => $hook) {
            foreach ($hook->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $callback) {
                    $fn = $callback['function'];
                    $owned = is_array($fn) && isset($fn[0]) && $fn[0] === $this->module;
                    if (!$owned && $fn instanceof \Closure) {
                        $owned = (new \ReflectionFunction($fn))->getClosureThis() === $this->module;
                    }
                    if ($owned) {
                        remove_filter($hookName, $fn, $priority);
                    }
                }
            }
        }
    }
}
