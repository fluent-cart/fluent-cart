<?php

namespace Tests\Integration\Services\Renderer;

use FluentCart\App\Services\Renderer\ProductCardRender;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * An unlinked title printed a second class attribute after the block's own,
 * and the browser kept only the first, so block classes were lost.
 */
class ProductCardTitleClassTest extends WPTestCase
{
    /**
     * @param string $atts
     * @return string
     */
    protected function unlinkedTitle(string $atts): string
    {
        $product = (new ProductFactory())->create(['post_title' => 'Unlinked Title Product']);

        ob_start();
        (new ProductCardRender($product))->renderTitle($atts, ['isLink' => false]);

        return (string) ob_get_clean();
    }

    public function test_block_classes_reach_the_unlinked_title(): void
    {
        $html = $this->unlinkedTitle('class="fct-product-card-title has-text-align-center"');

        $this->assertSame(1, substr_count($html, 'class='));
        $this->assertStringContainsString('<h3 class="fct-product-card-title has-text-align-center">', $html);
    }

    public function test_unlinked_title_without_attributes_keeps_its_class(): void
    {
        $html = $this->unlinkedTitle('');

        $this->assertStringContainsString('<h3 class="fct-product-card-title">Unlinked Title Product</h3>', $html);
    }
}
