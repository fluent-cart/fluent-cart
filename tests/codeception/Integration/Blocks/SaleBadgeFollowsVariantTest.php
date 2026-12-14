<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\ShopApp\InnerBlocks\InnerBlocks;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Services\Renderer\ProductCardLayoutPresets;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\RestTestCase;
use Tests\Support\Traits\BuildsProductCardPresets;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * A "default variant" Sale Badge prints one badge per variant on sale, so the variant switch shows the one on show.
 */
class SaleBadgeFollowsVariantTest extends RestTestCase
{
    use RendersVariantMetaBlocks;
    use BuildsProductCardPresets;

    private const SWITCH_LOADED = 'fluent_cart/advanced_variation/enqueue_assets';

    private $soldId;
    private $openId;

    // The first variant is sold out, the second in stock: with no default the page starts on the second.
    private function product(array $sale, $default = null): Product
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])->createWithVariants([
            ['variation_title' => 'Sold', 'sku' => 'SB-SOLD-' . wp_rand(), 'manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK],
            ['variation_title' => 'Open', 'sku' => 'SB-OPEN-' . wp_rand(), 'manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK],
        ]);
        $this->soldId = (int) $product->variants->firstWhere('variation_title', 'Sold')->id;
        $this->openId = (int) $product->variants->firstWhere('variation_title', 'Open')->id;
        // Sold 20% off, Open 50% off, when on sale.
        $compare = [$this->soldId => 10000, $this->openId => 20000];
        foreach ($compare as $id => $comparePrice) {
            $onSale = in_array($id === $this->soldId ? 'sold' : 'open', $sale, true);
            ProductVariation::query()->where('id', $id)->update(['item_price' => 8000 + ($id === $this->openId ? 2000 : 0), 'compare_price' => $onSale ? $comparePrice : 0]);
        }
        ProductDetail::query()->where('post_id', $product->ID)->update([
            'manage_stock' => 1, 'stock_availability' => Helper::IN_STOCK, 'default_variation_id' => $default === 'sold' ? $this->soldId : null,
        ]);

        return Product::query()->with(['detail', 'variants'])->find($product->ID);
    }

    private function placements(Product $product, array $attributes = []): array
    {
        $badge = '<!-- wp:fluent-cart/sale-badge ' . wp_json_encode($attributes + ['show_percentage' => true]) . ' /-->';

        return $this->withStockModule(function () use ($product, $badge, $attributes) {
            return [
                'buy section'  => do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' -->'
                    . $badge . '<!-- /wp:fluent-cart/buy-section -->'),
                'product info' => $this->renderProductBlock($product, 'sale-badge', $attributes + ['show_percentage' => true]),
                'standalone'   => do_blocks('<!-- wp:fluent-cart/sale-badge ' . wp_json_encode($attributes + ['show_percentage' => true, 'product_id' => (string) $product->ID]) . ' /-->'),
            ];
        });
    }

    // [variation id => [shown, text]] for every badge printed.
    private function badges(string $html): array
    {
        $badges = [];
        foreach ($this->elementsWithClass($html, 'fct-sale-badge') as $element) {
            $hidden = strpos(' ' . $element->getAttribute('class') . ' ', ' is-hidden ') !== false;
            // `hidden` too, so it stays hidden until the badge stylesheet loads.
            $this->assertSame($hidden, $element->hasAttribute('hidden'), 'hidden attribute matches is-hidden');
            $badges[(int) $element->getAttribute('data-variation-id')] = [!$hidden, trim($element->textContent)];
        }

        return $badges;
    }

    public function test_every_variant_on_sale_gets_a_badge_and_only_the_starting_one_shows(): void
    {
        $cases = [
            'sale on both, no default'   => [['sold', 'open'], null, ['sold' => [false, '-20%'], 'open' => [true, '-50%']]],
            'sale on both, default sold' => [['sold', 'open'], 'sold', ['sold' => [true, '-20%'], 'open' => [false, '-50%']]],
            'sale on sold, no default'   => [['sold'], null, ['sold' => [false, '-20%']]],
            'sale on sold, default sold' => [['sold'], 'sold', ['sold' => [true, '-20%']]],
            'sale on open, no default'   => [['open'], null, ['open' => [true, '-50%']]],
            'sale on open, default sold' => [['open'], 'sold', ['open' => [false, '-50%']]],
            'no sale'                    => [[], null, []],
        ];
        foreach ($cases as $case => [$sale, $default, $expected]) {
            $product = $this->product($sale, $default);
            $ids = ['sold' => $this->soldId, 'open' => $this->openId];
            $expectedById = [];
            foreach ($expected as $name => $state) {
                $expectedById[$ids[$name]] = $state;
            }
            foreach ($this->placements($product) as $placement => $html) {
                $this->assertSame($expectedById, $this->badges($html), $case . ' / ' . $placement);
                // The variant switch finds its product's badges by these.
                foreach ($this->elementsWithClass($html, 'fct-sale-badge') as $badge) {
                    $this->assertSame((string) $product->ID, $badge->getAttribute('data-product-id'), $case . ' / ' . $placement);
                    $this->assertStringContainsString('fluent-cart-product-variation-content', $badge->getAttribute('class'), $case . ' / ' . $placement);
                }
            }
        }
    }

    // One variant, "any variant" and cards keep the single badge they always had.
    public function test_a_single_variant_best_discount_and_cards_keep_one_untagged_badge(): void
    {
        $simple = (new ProductFactory())->createWithVariants([['variation_title' => 'Only', 'sku' => 'SB-ONLY-' . wp_rand()]]);
        ProductVariation::query()->where('post_id', $simple->ID)->update(['item_price' => 8000, 'compare_price' => 10000]);
        $simple = Product::query()->with(['detail', 'variants'])->find($simple->ID);
        $multi = $this->product(['sold', 'open']);
        $card = get_comment_delimited_block_content('fluent-cart/product-card', [
            'template_version' => 1, 'card_layout' => 'classic', 'query_type' => 'custom', 'product_id' => $multi->ID,
        ], $this->cardPresetMarkup(ProductCardLayoutPresets::all()['classic']['template']));

        $loopAttributes = ['wp_client_id' => 'sale-badge-loop'];
        $loop = new \WP_Block(parse_blocks(get_comment_delimited_block_content('fluent-cart/shopapp-product-loop', $loopAttributes, $card))[0], ['fluent-cart/per_page' => 100]);
        [$cardHtml, $loopHtml] = $this->withStockModule(function () use ($card, $loop, $loopAttributes) {
            return [do_blocks($card), (new InnerBlocks())->renderProductLoop($loopAttributes, '', $loop)];
        });
        $html = ['card' => $cardHtml];
        foreach ($this->placements($simple) as $placement => $markup) {
            $html['simple / ' . $placement] = $markup;
        }
        foreach ($this->placements($multi, ['price_source' => 'best_discount']) as $placement => $markup) {
            $html['best discount / ' . $placement] = $markup;
        }

        foreach ($html as $case => $markup) {
            $badges = $this->elementsWithClass($markup, 'fct-sale-badge');
            $this->assertSame(1, $badges->length, $case);
            $this->assertFalse($badges->item(0)->hasAttribute('data-variation-id'), $case);
            $this->assertStringNotContainsString('is-hidden', $badges->item(0)->getAttribute('class'), $case);
        }
        // A loop card shows its own product; no loop badge is tied to a variant.
        $this->assertStringContainsString('fct-sale-badge', $loopHtml);
        foreach ($this->elementsWithClass($loopHtml, 'fct-sale-badge') as $badge) {
            $this->assertFalse($badge->hasAttribute('data-variation-id'));
        }
    }

    // Emails, feeds and REST previews have no variant switch: one badge, the starting variant's.
    public function test_with_nothing_to_switch_the_variant_the_badge_is_one_untagged_badge(): void
    {
        $product = $this->product(['sold', 'open']);
        $badge = '<!-- wp:fluent-cart/sale-badge ' . wp_json_encode(['show_percentage' => true, 'product_id' => (string) $product->ID]) . ' /-->';
        // As in a request where no product part loaded the variant switch.
        $savedCount = $GLOBALS['wp_actions'][self::SWITCH_LOADED] ?? null;
        unset($GLOBALS['wp_actions'][self::SWITCH_LOADED]);
        try {
            $html = ['no variant switch' => $this->withStockModule(function () use ($badge) {
                return do_blocks($badge);
            })];
            // A feed reader runs no script, even when the page part queued one.
            $GLOBALS['wp_query']->is_feed = true;
            $html['feed'] = $this->placements($product)['product info'];
        } finally {
            $GLOBALS['wp_query']->is_feed = false;
            $GLOBALS['wp_actions'][self::SWITCH_LOADED] = $savedCount;
        }

        foreach ($html as $case => $markup) {
            $badges = $this->elementsWithClass($markup, 'fct-sale-badge');
            $this->assertSame(1, $badges->length, $case);
            $this->assertFalse($badges->item(0)->hasAttribute('data-variation-id'), $case);
            $this->assertSame('-50%', trim($badges->item(0)->textContent), $case);
        }
    }

    // Runs $render as a request where no product part has loaded the variant switch yet.
    private function beforeAnyProductPart(callable $render)
    {
        $savedCount = $GLOBALS['wp_actions'][self::SWITCH_LOADED] ?? null;
        unset($GLOBALS['wp_actions'][self::SWITCH_LOADED]);
        try {
            return $this->withStockModule($render);
        } finally {
            $GLOBALS['wp_actions'][self::SWITCH_LOADED] = $savedCount;
        }
    }

    // A badge printed before the Buy Section still follows picks: the page loads the switch whatever the order.
    public function test_a_badge_before_the_buy_section_prints_one_badge_per_variant(): void
    {
        $product = $this->product(['sold', 'open']);
        $badge = '<!-- wp:fluent-cart/sale-badge ' . wp_json_encode(['show_percentage' => true, 'product_id' => (string) $product->ID]) . ' /-->';
        $buySection = '<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' --><!-- /wp:fluent-cart/buy-section -->';
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_content' => $badge . $buySection]);
        $expected = [$this->soldId => [false, '-20%'], $this->openId => [true, '-50%']];

        try {
            // A page, and the product page itself (a block theme template may put the badge first).
            foreach (['page' => get_permalink($page), 'product page' => get_permalink($product->ID)] as $case => $url) {
                $this->go_to($url);
                $html = $this->beforeAnyProductPart(function () use ($badge, $buySection) {
                    return do_blocks($badge . $buySection);
                });
                // The Buy Section holds no badge, so every badge here is the one printed first.
                $this->assertSame($expected, $this->badges($html), $case);
            }
        } finally {
            $this->go_to(home_url('/'));
        }
    }

    // An email sent from a product page after its parts loaded the switch, and an editor preview of the product: one badge.
    public function test_emails_and_rest_previews_print_one_badge(): void
    {
        $product = $this->product(['sold', 'open']);
        $badge = '<!-- wp:fluent-cart/sale-badge ' . wp_json_encode(['show_percentage' => true, 'product_id' => (string) $product->ID]) . ' /-->';
        $parse = function ($parsed, $content) {
            return do_blocks($content);
        };

        add_filter('fluent_cart/parse_email_block_content', $parse, 10, 2);
        try {
            $this->go_to(get_permalink($product->ID));
            do_action(self::SWITCH_LOADED);
            $email = $this->withStockModule(function () use ($badge) {
                return apply_filters('fluent_cart/parse_email_block_content', '', $badge, []);
            });
        } finally {
            remove_filter('fluent_cart/parse_email_block_content', $parse, 10);
            $this->go_to(home_url('/'));
        }
        // One untagged badge, the starting variant's.
        $this->assertSame(1, $this->elementsWithClass($email, 'fct-sale-badge')->length);
        $this->assertSame([0 => [true, '-50%']], $this->badges($email));

        // The block attributes live in JS only, so the preview takes its product from post_id.
        $request = new \WP_REST_Request('GET', '/wp/v2/block-renderer/fluent-cart/sale-badge');
        $request->set_param('context', 'edit');
        $request->set_param('post_id', $product->ID);
        $rest = (string) ($this->beforeAnyProductPart(function () use ($request) {
            return $this->dispatchRequest($request)->get_data();
        })['rendered'] ?? '');
        $badges = $this->elementsWithClass($rest, 'fct-sale-badge');
        $this->assertSame(1, $badges->length);
        $this->assertFalse($badges->item(0)->hasAttribute('data-variation-id'));
    }

    // An inactive variant is never shown on the page, so it gets no badge.
    public function test_an_inactive_advanced_variant_gets_no_badge(): void
    {
        $product = $this->product(['sold', 'open']);
        ProductDetail::query()->where('post_id', $product->ID)->update(['variation_type' => Helper::PRODUCT_TYPE_ADVANCE_VARIATION]);
        ProductVariation::query()->where('id', $this->soldId)->update(['item_status' => 'inactive']);
        do_action(self::SWITCH_LOADED);

        $html = $this->withStockModule(function () use ($product) {
            return do_blocks('<!-- wp:fluent-cart/sale-badge ' . wp_json_encode(['show_percentage' => true, 'product_id' => (string) $product->ID]) . ' /-->');
        });

        $this->assertSame([$this->openId => [true, '-50%']], $this->badges($html));
    }

    // The block editor previews the variant the product page starts on: alone, and in the Products, Carousel and Related lists.
    public function test_the_editor_product_payloads_name_the_starting_variant(): void
    {
        $term = (int) wp_insert_term('Sale Badge ' . wp_generate_password(6, false), 'product-categories')['term_id'];
        $anchor = (new ProductFactory())->create();
        wp_set_object_terms($anchor->ID, [$term], 'product-categories');

        foreach ([null => 'openId', 'sold' => 'soldId'] as $default => $expected) {
            $product = $this->product(['sold', 'open'], $default ?: null);
            wp_set_object_terms($product->ID, [$term], 'product-categories');
            $requests = [
                'product'  => ['/fluent-cart/v2/products/' . $product->ID, ['with' => ['block_product_detail']], 'product'],
                'carousel' => ['/fluent-cart/v2/products/fetchProductsByIds', ['productIds' => [$product->ID], 'with' => ['detail', 'variants']], 'products.0'],
                'products' => ['/fluent-cart/v2/public/products', ['include_ids' => [$product->ID], 'allow_out_of_stock' => 1], 'products.products.data.0'],
                'related'  => ['/fluent-cart/v2/products/' . $anchor->ID . '/related-products', ['related_by_categories' => 1], 'products.0'],
            ];

            foreach ($requests as $case => [$route, $params, $path]) {
                $request = new \WP_REST_Request('GET', $route);
                foreach ($params as $key => $value) {
                    $request->set_param($key, $value);
                }
                $data = $this->withStockModule(function () use ($request) {
                    return rest_get_server()->response_to_data($this->dispatchRequest($request), false);
                });
                $payload = \FluentCart\Framework\Support\Arr::get(json_decode(wp_json_encode($data), true), $path, []);

                $this->assertSame((int) $product->ID, (int) ($payload['ID'] ?? 0), $case);
                $this->assertSame($this->{$expected}, (int) ($payload['starting_variation_id'] ?? 0), $case . ', default ' . ($default ?: 'none'));
            }
            wp_set_object_terms($product->ID, [], 'product-categories');
        }
    }
}
