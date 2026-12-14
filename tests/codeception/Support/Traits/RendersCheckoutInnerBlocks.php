<?php

namespace Tests\Support\Traits;

use FluentCart\App\Hooks\Handlers\BlockEditors\Checkout\InnerBlocks\InnerBlocks;
use FluentCart\App\Services\Renderer\CheckoutRenderContext;
use ReflectionProperty;
use Tests\Support\Factory\CartFactory;

/**
 * Checkout inner blocks bound to a one-item cart, rendered inside a checkout render pass, and a
 * recorder for the hooks the checkout fields fire.
 */
trait RendersCheckoutInnerBlocks
{
    protected function checkoutCart(array $item = [])
    {
        return (new CartFactory())->create(['cart_data' => [CartFactory::makeCartItem(array_merge(['unit_price' => 2999], $item))]]);
    }

    protected function checkoutInnerBlocks($cart = null): InnerBlocks
    {
        $cart = $cart ?: $this->checkoutCart();
        $innerBlocks = new InnerBlocks();
        $property = new ReflectionProperty(InnerBlocks::class, 'cart');
        $property->setAccessible(true);
        $property->setValue($innerBlocks, $cart);
        return $innerBlocks;
    }

    // Every hook the checkout fields fire, to record.
    protected function checkoutFieldHooks(): array
    {
        return [
            'fluent_cart/before_customer_details',
            'fluent_cart/after_customer_details',
            'fluent_cart/before_business_details',
            'fluent_cart/checkout/b2b_extra_fields',
            'fluent_cart/after_business_details',
            'fluent_cart/before_billing_fields',
            'fluent_cart/checkout_renderer/billing_fields',
            'fluent_cart/before_billing_fields_section',
            'fluent_cart/after_billing_fields_section',
            'fluent_cart/checkout_renderer/shipping_fields',
            'fluent_cart/before_shipping_fields_section',
            'fluent_cart/after_shipping_fields_section',
        ];
    }

    // Records each named hook as it fires; returns the list by reference.
    protected function &recordCheckoutHooks(array $hooks): array
    {
        $fired = [];
        foreach ($hooks as $hook) {
            add_filter($hook, function ($value = null) use ($hook, &$fired) {
                $fired[] = $hook;
                return $value;
            });
        }
        return $fired;
    }

    protected function renderInCheckoutPass(callable $callback, array $meta = []): string
    {
        return CheckoutRenderContext::rendering(null, $meta, $callback);
    }
}
