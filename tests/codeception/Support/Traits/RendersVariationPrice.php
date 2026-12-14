<?php

namespace Tests\Support\Traits;

use FluentCart\App\Models\Product;

/**
 * Renders the Variation Price block for the current product and finds its variant roots.
 */
trait RendersVariationPrice
{
    protected function renderVariationPrice(Product $product, array $attributes = []): string
    {
        $GLOBALS['fct_product'] = Product::query()->with(['detail', 'variants'])->find($product->ID);

        try {
            // The block renders only inside a Buy Section.
            return do_blocks('<!-- wp:fluent-cart/buy-section --><!-- wp:fluent-cart/variation-price ' . ($attributes ? wp_json_encode($attributes) . ' ' : '') . '/--><!-- /wp:fluent-cart/buy-section -->');
        } finally {
            unset($GLOBALS['fct_product']);
        }
    }

    protected function renderVariationPriceWithPriceFilter(Product $product, callable $filter): string
    {
        add_filter('fluent_cart/single_product/variation_price', $filter);
        try {
            return $this->renderVariationPrice($product);
        } finally {
            remove_filter('fluent_cart/single_product/variation_price', $filter);
        }
    }

    protected function variationPriceRoots(string $html): \DOMNodeList
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');

        return (new \DOMXPath($dom))->query('//div[contains(concat(" ", @class, " "), " fct-variation-price ")]');
    }
}
