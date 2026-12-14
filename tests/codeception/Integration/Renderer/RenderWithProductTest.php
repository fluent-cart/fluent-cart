<?php

namespace Tests\Integration\Renderer;

use FluentCart\App\Services\Renderer\RenderHelper;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * RenderHelper::renderWithProduct(): the product is current while the callback runs,
 * the parent's product is readable there, and the outer state comes back afterwards.
 */
class RenderWithProductTest extends WPTestCase
{
    private $product;
    private $other;

    public function setUp(): void
    {
        parent::setUp();
        $this->product = (new ProductFactory())->create();
        $this->other = (new ProductFactory())->create();
    }

    public function test_the_product_and_parent_are_current_inside_and_restored_after(): void
    {
        $GLOBALS['fct_product'] = $this->other;
        $GLOBALS['post'] = get_post($this->other->ID);

        $seen = RenderHelper::renderWithProduct($this->product, function () {
            return [
                fluent_cart_get_current_product()->ID,
                get_the_ID(),
                RenderHelper::parentProduct('buy_section'),
                RenderHelper::parentProduct('product_gallery'),
            ];
        }, 'buy_section');

        $this->assertSame([$this->product->ID, $this->product->ID, $this->product, null], $seen);
        $this->assertSame($this->other, $GLOBALS['fct_product']);
        $this->assertSame($this->other->ID, $GLOBALS['post']->ID);
        $this->assertNull(RenderHelper::parentProduct('buy_section'));
    }

    public function test_an_exception_still_restores_the_outer_state(): void
    {
        unset($GLOBALS['fct_product']);

        try {
            RenderHelper::renderWithProduct($this->product, function () {
                throw new \RuntimeException('child failed');
            }, 'buy_section');
            $this->fail('The exception should reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('child failed', $exception->getMessage());
        }

        $this->assertArrayNotHasKey('fct_product', $GLOBALS);
        $this->assertNull(RenderHelper::parentProduct('buy_section'));
    }

    public function test_a_nested_parent_restores_the_outer_one(): void
    {
        $seen = RenderHelper::renderWithProduct($this->product, function () {
            $inner = RenderHelper::renderWithProduct($this->other, function () {
                return [
                    fluent_cart_get_current_product()->ID,
                    RenderHelper::parentProduct('buy_section')->ID,
                    RenderHelper::parentProduct('product_gallery')->ID,
                ];
            }, 'product_gallery');

            return [$inner, fluent_cart_get_current_product()->ID, RenderHelper::parentProduct('product_gallery')];
        }, 'buy_section');

        $this->assertSame([[$this->other->ID, $this->product->ID, $this->other->ID], $this->product->ID, null], $seen);
        $this->assertNull(RenderHelper::parentProduct('buy_section'));
    }
}
