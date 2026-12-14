<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeRelation;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Services\Renderer\AdvancedVariationRenderer;
use FluentCart\App\Services\Renderer\PricingTableRenderer;
use FluentCart\App\Services\Renderer\ProductFilterRender;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Renderer\ShopAppRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\ResetsRenderIds;

/**
 * Several products, or one product twice, on one page: every id is unique and every reference finds its element.
 */
class ProductScopedIdsTest extends WPTestCase
{
    use ResetsRenderIds;

    private function subscriptionProduct(string $title)
    {
        return (new ProductFactory())->createWithVariants([
            ['variation_title' => $title . ' once'],
            [
                'variation_title' => $title . ' monthly',
                'payment_type'    => 'subscription',
                'other_info'      => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
            ],
        ]);
    }

    private function load($product)
    {
        return Product::query()->with(['detail', 'variants'])->find($product->ID);
    }

    private function captured(callable $render): string
    {
        ob_start();
        $render();
        return ob_get_clean();
    }

    private function xpath(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();

        return new \DOMXPath($doc);
    }

    private function assertIdsUniqueAndResolved(string $html, array $knownDuplicates = []): \DOMXPath
    {
        $xpath = $this->xpath($html);
        $ids = array_map(function ($node) {
            return $node->value;
        }, iterator_to_array($xpath->query('//@id')));
        $duplicates = array_diff(array_keys(array_filter(array_count_values($ids), function ($count) {
            return $count > 1;
        })), $knownDuplicates);
        $this->assertSame([], array_values($duplicates), 'duplicate ids');

        foreach (['for', 'aria-labelledby', 'aria-controls', 'aria-describedby'] as $attribute) {
            foreach ($xpath->query('//@' . $attribute) as $reference) {
                foreach (preg_split('/\s+/', trim($reference->value)) as $id) {
                    $this->assertContains($id, $ids, $attribute . '="' . $id . '" points at nothing');
                }
            }
        }

        return $xpath;
    }

    public function test_product_pages_and_a_quick_view_label_their_own_title(): void
    {
        $first = $this->load($this->subscriptionProduct('Alpha'));
        $second = $this->load($this->subscriptionProduct('Beta'));
        $render = function ($product) {
            return $this->captured(function () use ($product) {
                (new ProductRenderer($product))->render();
            });
        };

        $html = $render($first) . $render($second) . $render($first);
        // A Quick View is fetched by AJAX into a page that already holds the plain ids.
        add_filter('wp_doing_ajax', '__return_true');
        try {
            $html .= $render($second);
        } finally {
            remove_filter('wp_doing_ajax', '__return_true');
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);

        $pages = $xpath->query('//*[@data-fluent-cart-single-product-page]');
        $this->assertSame(4, $pages->length);
        foreach ($pages as $index => $page) {
            $title = [$first, $second, $first, $second][$index]->post_title;
            $qtyLabel = $xpath->query('.//label[contains(@class, "quantity-title")]', $page)->item(0);
            $qtyInput = $xpath->query('//input[@id="' . $qtyLabel->getAttribute('for') . '"]')->item(0);
            $this->assertSame($page, $xpath->query('ancestor::*[@data-fluent-cart-single-product-page]', $qtyInput)->item(0));
            foreach ($xpath->query('.//*[contains(@class, "fct_buy_section")]', $page) as $section) {
                $label = $xpath->query('//*[@id="' . $section->getAttribute('aria-labelledby') . '"]')->item(0);
                $this->assertSame($page, $xpath->query('ancestor::*[@data-fluent-cart-single-product-page]', $label)->item(0));
                $this->assertSame($title, trim($label->textContent));
            }
        }
    }

    public function test_a_buy_section_without_a_title_has_no_dangling_label(): void
    {
        $product = $this->load($this->subscriptionProduct('Gamma'));
        $html = $this->captured(function () use ($product) {
            (new ProductRenderer($product))->renderBuySection();
        });

        $this->assertStringNotContainsString('aria-labelledby="fct-product-summary-title"', $html);
        $this->assertIdsUniqueAndResolved($html);
    }

    private function productInfo($product, string $children): string
    {
        $GLOBALS['fct_product'] = $product;
        $GLOBALS['post'] = get_post($product->ID);
        try {
            return do_blocks('<!-- wp:fluent-cart/product-info -->' . $children . '<!-- /wp:fluent-cart/product-info -->');
        } finally {
            unset($GLOBALS['fct_product'], $GLOBALS['post']);
        }
    }

    public function test_a_product_info_buy_section_is_labelled_by_its_title_in_any_order(): void
    {
        $first = $this->load($this->subscriptionProduct('Zeta'));
        $second = $this->load($this->subscriptionProduct('Eta'));
        $title = '<!-- wp:fluent-cart/product-title {"inside_product_info":"yes"} /-->';
        $section = '<!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} /-->';
        $postTitle = '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:post-title /--></div><!-- /wp:column --></div><!-- /wp:columns -->';

        $cases = [
            'title first'          => [$first, $title . $section],
            'section first'        => [$second, $section . $title],
            'post title in column' => [$first, $section . $postTitle],
        ];
        $html = '';
        foreach ($cases as $name => list($product, $children)) {
            $html .= '<div data-case="' . $name . '" data-title="' . esc_attr($product->post_title) . '">' . $this->productInfo($product, $children) . '</div>';
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);
        foreach ($xpath->query('//*[@data-case]') as $case) {
            $section = $xpath->query('.//*[contains(@class, "fct_buy_section")]', $case)->item(0);
            $this->assertNotNull($section, $case->getAttribute('data-case'));
            $label = $xpath->query('//*[@id="' . $section->getAttribute('aria-labelledby') . '"]')->item(0);
            $this->assertNotNull($label, $case->getAttribute('data-case') . ': no label');
            $this->assertSame($case, $xpath->query('ancestor::*[@data-case]', $label)->item(0));
            $this->assertSame($case->getAttribute('data-title'), trim($label->textContent));
        }
    }

    public function test_a_product_info_without_a_title_leaves_its_buy_section_unlabelled(): void
    {
        $product = $this->load($this->subscriptionProduct('Theta'));
        $html = $this->productInfo($product, '<!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} /-->');

        $this->assertStringContainsString('fct_buy_section', $html);
        $this->assertStringNotContainsString('aria-labelledby="fct-product-summary-title', $html);
        $this->assertIdsUniqueAndResolved($html);
    }

    public function test_a_title_a_later_filter_empties_does_not_label_the_buy_section(): void
    {
        $product = $this->load($this->subscriptionProduct('Kappa'));
        $section = '<!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} /-->';
        // A visibility plugin hiding titles after FluentCart's own filters.
        add_filter('render_block', function ($content, $parsed) {
            return in_array($parsed['blockName'], ['fluent-cart/product-title', 'core/post-title'], true) ? '' : $content;
        }, 20, 2);

        foreach (['<!-- wp:fluent-cart/product-title {"inside_product_info":"yes"} /-->', '<!-- wp:post-title /-->'] as $title) {
            $html = $this->productInfo($product, $title . $section);
            $this->assertStringContainsString('fct_buy_section', $html);
            $this->assertStringNotContainsString('aria-labelledby="fct-product-summary-title', $html);
            $this->assertIdsUniqueAndResolved($html);
        }
    }

    public function test_pricing_tabs_of_two_sections_link_tab_and_pane(): void
    {
        $product = $this->load($this->subscriptionProduct('Delta'));
        $html = '';
        foreach ([1, 2] as $copy) {
            $html .= $this->captured(function () use ($product) {
                (new ProductRenderer($product))->renderBuySection();
            });
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);
        $tabs = $xpath->query('//*[@role="tab"]');
        $this->assertSame(4, $tabs->length);
        foreach ($tabs as $tab) {
            // Roving tabindex: only the selected tab is in the Tab order.
            $this->assertSame($tab->getAttribute('aria-selected') === 'true' ? '0' : '-1', $tab->getAttribute('tabindex'));
            $pane = $xpath->query('//*[@id="' . $tab->getAttribute('aria-controls') . '"]')->item(0);
            $this->assertSame('tabpanel', $pane->getAttribute('role'));
            $this->assertSame($tab->getAttribute('data-tab'), $pane->getAttribute('data-tab-content'));
            $this->assertSame($tab->getAttribute('id'), $pane->getAttribute('aria-labelledby'));
        }
    }

    public function test_dropdown_selectors_sharing_a_group_get_their_own_listbox(): void
    {
        $size = AttributeGroup::query()->create([
            'title'    => 'Size',
            'slug'     => 'size-' . wp_generate_password(6, false),
            'settings' => ['type' => 'options', 'styling' => 'dropdown'],
        ]);
        $html = '';
        foreach (['S', 'M'] as $copy) {
            $product = (new ProductFactory())->createWithVariants([['variation_title' => 'One'], ['variation_title' => 'Two']]);
            $termIds = [];
            foreach ($product->variants->values() as $index => $variant) {
                $term = AttributeTerm::query()->create(['title' => $copy . $index, 'slug' => 'size-' . $copy . $index . '-' . $size->id, 'group_id' => $size->id]);
                AttributeRelation::query()->create(['group_id' => $size->id, 'term_id' => $term->id, 'object_id' => $variant->id]);
                $termIds[] = $term->id;
            }
            $detail = ProductDetail::query()->where('post_id', $product->ID)->first();
            $detail->variation_type = 'advanced_variations';
            $detail->other_info = ['attribute_config' => [['group_id' => $size->id, 'variants' => $termIds]]];
            $detail->save();
            $product->load('detail', 'variants');
            // The same product twice, then the second product.
            $html .= $this->captured(function () use ($product) {
                (new AdvancedVariationRenderer($product))->render();
                (new AdvancedVariationRenderer($product))->render();
            });
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);
        $this->assertSame(4, $xpath->query('//*[@role="listbox"]')->length);
    }

    public function test_two_shop_filters_and_pagers_keep_ids_apart(): void
    {
        $config = [
            'brand' => ['enabled' => true, 'filter_type' => 'options', 'is_meta' => true, 'label' => 'Brand', 'options' => [['value' => 'acme', 'label' => 'Acme']]],
            'price_range' => ['enabled' => true, 'filter_type' => 'range', 'label' => 'Price'],
        ];
        (new ProductFactory())->create();
        $products = Product::query()->with(['detail', 'variants'])->paginate(10);
        $html = '';
        foreach ([1, 2] as $copy) {
            $html .= $this->captured(function () use ($config, $products) {
                (new ProductFilterRender($config))->render();
                (new ShopAppRenderer($products, ['per_page' => 10, 'paginator' => 'numbers']))->renderPaginator();
            });
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);
        $this->assertSame(2, $xpath->query('//select[@name="per_page"]')->length);
        $this->assertSame(4, $xpath->query('//input[@name="price_range_from" or @name="price_range_to"]')->length);
    }

    public function test_two_pricing_tables_keep_pane_ids_apart(): void
    {
        $product = $this->load($this->subscriptionProduct('Epsilon'));
        $variants = $product->variants->map(function ($variant) {
            return $variant->toArray();
        })->all();
        $html = '';
        foreach ([1, 2] as $copy) {
            $html .= $this->captured(function () use ($variants) {
                (new PricingTableRenderer(['variants' => $variants]))->render();
            });
        }

        $xpath = $this->assertIdsUniqueAndResolved($html);
        $this->assertSame(4, $xpath->query('//*[@data-tab-content="onetime" or @data-tab-content="monthly"]')->length);
        $tabs = $xpath->query('//*[@role="tab"]');
        $this->assertSame(4, $tabs->length);
        foreach ($tabs as $tab) {
            // Roving tabindex: only the selected tab is in the Tab order.
            $this->assertSame($tab->getAttribute('aria-selected') === 'true' ? '0' : '-1', $tab->getAttribute('tabindex'));
            $pane = $xpath->query('//*[@id="' . $tab->getAttribute('aria-controls') . '"]')->item(0);
            $this->assertSame('tabpanel', $pane->getAttribute('role'));
            $this->assertSame($tab->getAttribute('data-tab'), $pane->getAttribute('data-tab-content'));
            $this->assertSame($tab->getAttribute('id'), $pane->getAttribute('aria-labelledby'));
        }
    }

    public function test_the_real_title_keeps_the_plain_id_after_wasted_renders(): void
    {
        $product = $this->load($this->subscriptionProduct('Iota'));
        $withTitle = '<!-- wp:fluent-cart/product-title {"inside_product_info":"yes"} /--><!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} /-->';
        $render = function () use ($product, $withTitle) {
            $this->productInfo($product, $withTitle);
        };
        self::resetIds();

        // A title-less Product Info earlier on the page, and the passes SEO plugins throw away.
        $this->productInfo($product, '<!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} /-->');
        // Only this render runs in the head; the test case restores the hooks.
        remove_all_actions('wp_head');
        add_action('wp_head', $render);
        add_filter('get_the_excerpt', $render);
        do_action('wp_head');
        apply_filters('get_the_excerpt', '', get_post($product->ID));
        remove_filter('get_the_excerpt', $render);

        $xpath = $this->assertIdsUniqueAndResolved($this->productInfo($product, $withTitle));
        $this->assertSame(1, $xpath->query('//*[@id="fct-product-summary-title"]')->length);
        $this->assertSame('fct-product-summary-title', $xpath->query('//*[contains(@class, "fct_buy_section")]')->item(0)->getAttribute('aria-labelledby'));
    }

    public function test_a_block_shop_page_keeps_the_plain_filter_ids(): void
    {
        (new ProductFactory())->create();
        self::resetIds();
        $html = do_blocks('<!-- wp:fluent-cart/products {"enable_filter":true,"filters":{"price_range":{"filter_type":"range","label":"Price","enabled":true}}} -->'
            . '<!-- wp:fluent-cart/shopapp-product-container --><!-- wp:fluent-cart/shopapp-product-filter -->'
            . '<!-- wp:fluent-cart/shopapp-product-filter-filters /-->'
            . '<!-- /wp:fluent-cart/shopapp-product-filter -->'
            . '<!-- wp:fluent-cart/shopapp-product-loader --><!-- wp:fluent-cart/shopapp-product-spinner --><div class="fluent-cart-product-spinner"></div><!-- /wp:fluent-cart/shopapp-product-spinner --><!-- /wp:fluent-cart/shopapp-product-loader -->'
            . '<!-- /wp:fluent-cart/shopapp-product-container --><!-- /wp:fluent-cart/products -->');

        // Rendered once, so the first copy keeps the plain ids; the spinner has no callback and keeps its saved HTML.
        $xpath = $this->assertIdsUniqueAndResolved($html);
        $this->assertSame(1, $xpath->query('//*[@id="price-range-from"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-fluent-cart-product-loader]/*[@class="fluent-cart-product-spinner"]')->length);
    }

    public function test_a_suffixed_id_never_equals_another_plain_id(): void
    {
        self::resetIds();
        $next = (int) wp_unique_id() + 1;
        // Plain "red-N" first, then "red" twice: the suffix must skip red-N.
        $plain = RenderHelper::uniqueId('red-' . $next);
        RenderHelper::uniqueId('red');
        $this->assertNotSame($plain, RenderHelper::uniqueId('red'));

        // Suffixed first, then the same value asked for as a plain id.
        $suffixed = RenderHelper::uniqueId('red');
        $this->assertNotSame($suffixed, RenderHelper::uniqueId($suffixed));
    }
}
