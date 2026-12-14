<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Modules\MultiCurrency\Services\StorefrontPrice;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariationPrice;

/**
 * The Variation Price block: one price root per variant, for the current product.
 */
class VariationPriceBlockTest extends WPTestCase
{
    use RendersVariationPrice;

    public function test_a_simple_one_time_product_shows_its_price_and_a_higher_compare_price(): void
    {
        $product = (new ProductFactory())
            ->withVariantAttributes(['item_price' => Helper::toCent(20), 'compare_price' => Helper::toCent(25)])
            ->create();

        $html = $this->renderVariationPrice($product);

        $this->assertStringContainsString(esc_html(StorefrontPrice::format(Helper::toCent(20))), $html);
        $this->assertStringContainsString('<del>' . esc_html(StorefrontPrice::format(Helper::toCent(25))) . '</del>', $html);
    }

    public function test_a_subscription_variant_shows_its_terms(): void
    {
        $product = (new ProductFactory())->withVariantAttributes([
            'payment_type' => 'subscription',
            'other_info'   => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ])->create();

        $terms = $product->variants->first()->getSubscriptionTermsText(true);
        $html = $this->renderVariationPrice($product);

        $this->assertNotSame('', $terms);
        $this->assertStringContainsString('fct-subscription-terms', $html);
        // The block splits the amount from the terms words, so compare the visible text.
        $this->assertStringContainsString(html_entity_decode($terms), preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags($html))));
    }

    public function test_subscription_amount_compare_price_and_tax_label_sit_outside_the_terms_spans(): void
    {
        $product = (new ProductFactory())->withVariantAttributes([
            'item_price'    => Helper::toCent(20),
            'compare_price' => Helper::toCent(25),
            'payment_type'  => 'subscription',
            'other_info'    => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ])->create();
        $suffix = static function () {
            return 'incl. tax';
        };
        add_filter('fluent_cart/product/price_suffix_atts', $suffix);
        try {
            $html = $this->renderVariationPrice($product);
        } finally {
            remove_filter('fluent_cart/product/price_suffix_atts', $suffix);
        }

        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');
        $xpath = new \DOMXPath($dom);
        $insideTerms = 'ancestor::*[contains(concat(" ", @class, " "), " fct-subscription-terms ")]';

        $amount = $xpath->query('//span[@class="fct-price-amount"]');
        $this->assertSame(1, $amount->length);
        $this->assertSame(html_entity_decode(StorefrontPrice::format(Helper::toCent(20))), $amount->item(0)->textContent);
        $this->assertSame(0, $xpath->query('//span[@class="fct-price-amount"][' . $insideTerms . ']')->length);
        $this->assertStringContainsString('per', $xpath->query('//span[@class="fct-subscription-terms"]')->item(0)->textContent);
        // The compare amount and the tax label keep their own spans, never inside the terms.
        $this->assertSame(1, $xpath->query('//span[@class="fct-compare-price"][not(' . $insideTerms . ')]')->length);
        $this->assertSame(1, $xpath->query('//span[@class="fct_price_suffix"][not(' . $insideTerms . ')]')->length);
        $this->assertStringNotContainsString(html_entity_decode(StorefrontPrice::format(Helper::toCent(25))), $xpath->query('//span[@class="fct-subscription-terms"]')->item(0)->textContent);
    }

    public function test_a_variation_price_filter_that_adds_markup_keeps_it_and_the_amount_outside_the_terms(): void
    {
        $product = (new ProductFactory())->withVariantAttributes([
            'item_price'   => Helper::toCent(20),
            'payment_type' => 'subscription',
            'other_info'   => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ])->create();
        $amount = esc_html(StorefrontPrice::format(Helper::toCent(20)));
        $wrap = static function ($html) use ($amount) {
            return str_replace($amount, '<strong>' . $amount . '</strong>', $html);
        };
        add_filter('fluent_cart/single_product/variation_price', $wrap);
        try {
            $html = $this->renderVariationPrice($product);
        } finally {
            remove_filter('fluent_cart/single_product/variation_price', $wrap);
        }

        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');
        $xpath = new \DOMXPath($dom);
        $insideTerms = 'ancestor::*[contains(concat(" ", @class, " "), " fct-subscription-terms ")]';

        $this->assertSame(1, $xpath->query('//strong/span[@class="fct-price-amount"]')->length);
        $this->assertSame(html_entity_decode($amount), $xpath->query('//span[@class="fct-price-amount"]')->item(0)->textContent);
        $this->assertSame(0, $xpath->query('//span[@class="fct-price-amount"][' . $insideTerms . ']')->length);
        $this->assertStringContainsString('per', $xpath->query('//span[@class="fct-subscription-terms"]')->item(0)->textContent);
    }

    public function test_a_filter_that_splits_the_amount_across_tags_still_gives_it_the_amount_class(): void
    {
        $product = (new ProductFactory())->withVariantAttributes([
            'item_price'   => Helper::toCent(20),
            'payment_type' => 'subscription',
            'other_info'   => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ])->create();
        $amount = esc_html(StorefrontPrice::format(Helper::toCent(20)));
        $plain = html_entity_decode($amount);
        $html = $this->renderVariationPriceWithPriceFilter($product, static function ($html) use ($amount, $plain) {
            return str_replace($amount, '<span>' . esc_html(mb_substr($plain, 0, 1)) . '</span>' . esc_html(mb_substr($plain, 1)), $html);
        });

        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');
        $xpath = new \DOMXPath($dom);
        $amountNodes = $xpath->query('//span[@class="fct-price-amount"]');

        $this->assertSame(1, $amountNodes->length);
        $this->assertStringContainsString($plain, $amountNodes->item(0)->textContent);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", @class, " "), " fct-subscription-terms ")][contains(., "' . $plain . '")]')->length);
    }

    public function test_each_variant_root_names_its_product_and_variation_and_only_the_default_is_visible(): void
    {
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small', 'item_price' => Helper::toCent(10)],
            ['variation_title' => 'Large', 'item_price' => Helper::toCent(15)],
        ]);
        ProductDetail::query()->where('post_id', $product->ID)->update(['variation_type' => 'simple_variations']);
        $variantIds = $product->variants->sortBy('serial_index')->pluck('id')->values()->all();

        $roots = $this->variationPriceRoots($this->renderVariationPrice($product));

        $this->assertSame(2, $roots->length);
        foreach ($roots as $index => $root) {
            $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
            $this->assertSame((string) $variantIds[$index], $root->getAttribute('data-variation-id'));
            $this->assertStringContainsString('fluent-cart-product-variation-content', $root->getAttribute('class'));
            // The first variant by serial order is the default.
            $this->assertSame($index !== 0, strpos($root->getAttribute('class'), 'is-hidden') !== false);
        }
    }

    public function test_the_price_gate_hides_the_block_and_the_price_hooks_fire_when_shown(): void
    {
        $product = (new ProductFactory())->create();
        $before = did_action('fluent_cart/product/single/before_price_block');

        $this->assertSame(1, $this->variationPriceRoots($this->renderVariationPrice($product))->length);
        $this->assertSame($before + 1, did_action('fluent_cart/product/single/before_price_block'));

        add_filter('fluent_cart/product/show_price', '__return_false');
        try {
            $this->assertSame(0, $this->variationPriceRoots($this->renderVariationPrice($product))->length);
        } finally {
            remove_filter('fluent_cart/product/show_price', '__return_false');
        }
    }

    public function test_part_styles_go_on_the_variant_root_as_safe_css_variables(): void
    {
        $product = (new ProductFactory())
            ->withVariantAttributes(['item_price' => Helper::toCent(20), 'compare_price' => Helper::toCent(25)])
            ->create();

        $roots = $this->variationPriceRoots($this->renderVariationPrice($product, [
            'compare_color'     => '#ff0000',
            'compare_font_size' => '14px',
            'terms_color'       => 'red;}body{display:none',
            'suffix_font_size'  => '1rem;}body{display:none',
        ]));

        $root = $roots->item(0);
        $style = $root->getAttribute('style');
        $this->assertStringContainsString('is-on-sale', $root->getAttribute('class'));
        $this->assertStringContainsString('--fct-vp-compare-color:#ff0000', $style);
        $this->assertStringContainsString('--fct-vp-compare-size:14px', $style);
        $this->assertStringNotContainsString('display', $style);
        $this->assertStringNotContainsString('--fct-vp-terms-color', $style);
        $this->assertStringNotContainsString('--fct-vp-suffix-size', $style);
    }
}
