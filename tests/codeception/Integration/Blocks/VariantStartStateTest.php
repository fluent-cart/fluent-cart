<?php

namespace Tests\Integration\Blocks;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Services\AdvancedVariationService;
use FluentCart\App\Modules\Templating\Bricks\BricksHelper;
use FluentCart\App\Services\Renderer\ProductRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * The variant a page starts on: the default, else the first in stock. Every block of the product shows it on load.
 */
class VariantStartStateTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    private $soldId;
    private $openId;

    public function setUp(): void
    {
        parent::setUp();
        fluent_cart_update_option('shipping_packages', [
            ['slug' => 'box', 'name' => 'Box', 'type' => 'box', 'length' => 20, 'width' => 15, 'height' => 10, 'dimension_unit' => 'cm', 'weight' => 0.2, 'weight_unit' => 'kg', 'is_default' => true],
        ]);
    }

    public function tearDown(): void
    {
        fluent_cart_update_option('shipping_packages', []);
        parent::tearDown();
    }

    // The first variant by order is sold out, the second is in stock; no default is stored.
    private function productWithSoldOutFirstVariant($defaultId = null): Product
    {
        $physical = ['fulfillment_type' => 'physical', 'other_info' => ['payment_type' => 'onetime', 'package_slug' => 'box', 'weight' => 1, 'weight_unit' => 'kg']];
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])->createWithVariants([
            ['variation_title' => 'Sold', 'sku' => 'VS-SOLD', 'manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK] + $physical,
            ['variation_title' => 'Open', 'sku' => 'VS-OPEN', 'manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK] + $physical,
        ]);
        $this->soldId = (int) $product->variants->firstWhere('variation_title', 'Sold')->id;
        $this->openId = (int) $product->variants->firstWhere('variation_title', 'Open')->id;
        ProductDetail::query()->where('post_id', $product->ID)->update([
            'manage_stock' => 1, 'stock_availability' => Helper::IN_STOCK, 'default_variation_id' => $defaultId === 'sold' ? $this->soldId : null,
        ]);

        return Product::query()->with(['detail', 'variants'])->find($product->ID);
    }

    private function shownVariant(string $html, string $class): array
    {
        $shown = [];
        foreach ($this->elementsWithClass($html, $class) as $element) {
            if (strpos(' ' . $element->getAttribute('class') . ' ', ' is-hidden ') === false && $element->hasAttribute('data-variation-id')) {
                $shown[] = (int) $element->getAttribute('data-variation-id');
            }
        }

        return $shown;
    }

    private function stockClass(string $html): string
    {
        $classes = explode(' ', $this->elementsWithClass($html, 'fct-product-stock')->item(0)->getAttribute('class'));

        return in_array(Helper::OUT_OF_STOCK, $classes, true) ? Helper::OUT_OF_STOCK : Helper::IN_STOCK;
    }

    private function inBuySection(Product $product, string $children): string
    {
        return do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' -->'
            . $children . '<!-- /wp:fluent-cart/buy-section -->');
    }

    private function standalone(Product $product, string $block, array $attributes = []): string
    {
        return do_blocks('<!-- wp:fluent-cart/' . $block . ' ' . wp_json_encode($attributes + [
            'query_type' => 'custom', 'product_id' => (string) $product->ID, 'inside_product_info' => 'no',
        ]) . ' /-->');
    }

    private function withStockModuleOff(callable $callback)
    {
        $saved = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, []);
        ModuleSettings::saveSettings(array_merge((array) $saved, ['stock_management' => ['active' => 'no']]));
        ModuleSettings::getAllSettings(false);

        try {
            return $callback();
        } finally {
            update_option(ModuleSettings::MODULE_SETTINGS_OPTION, $saved, true);
            ModuleSettings::getAllSettings(false);
        }
    }

    private function startingVariantId(Product $product, bool $module): int
    {
        $pick = function () use ($product) {
            return (int) ProductRenderer::startingVariant(Product::query()->with(['detail', 'variants'])->find($product->ID))->id;
        };

        return $module ? $this->withStockModule($pick) : $this->withStockModuleOff($pick);
    }

    // A stale out-of-stock record moves the start only when stock limits sales: the store and the variant manage it,
    // as Place Order checks a tracked variant whatever the product says.
    public function test_stock_moves_the_start_only_when_it_limits_sales(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        foreach ([Helper::PRODUCT_TYPE_SIMPLE_VARIATION, Helper::PRODUCT_TYPE_ADVANCE_VARIATION] as $type) {
            foreach ([true, false] as $module) {
                foreach ([1, 0] as $productStock) {
                    foreach ([1, 0] as $variantStock) {
                        foreach ([true, false] as $stale) {
                            ProductDetail::query()->where('post_id', $product->ID)->update(['variation_type' => $type, 'manage_stock' => $productStock]);
                            ProductVariation::query()->where('id', $this->soldId)->update([
                                'manage_stock' => $variantStock, 'available' => $stale ? 0 : 5, 'stock_status' => $stale ? Helper::OUT_OF_STOCK : Helper::IN_STOCK,
                            ]);
                            $expected = $module && $variantStock && $stale ? $this->openId : $this->soldId;
                            $case = sprintf('%s module=%d product=%d variant=%d stale=%d', $type, $module, $productStock, $variantStock, $stale);
                            $this->assertSame($expected, $this->startingVariantId($product, $module), $case);
                        }
                    }
                }
            }
        }
    }

    // A bundle whose first variant has a sold-out child starts on the next one, but only with the stock module on.
    public function test_a_bundle_skips_a_sold_out_child_only_with_the_stock_module_on(): void
    {
        $child = (new ProductFactory())->createWithVariants([['variation_title' => 'Child', 'sku' => 'VS-CHILD', 'manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK]]);
        $product = $this->productWithSoldOutFirstVariant();
        ProductDetail::query()->where('post_id', $product->ID)->update(['manage_stock' => 0, 'other_info' => wp_json_encode(['is_bundle_product' => 'yes'])]);
        $sold = ProductVariation::query()->find($this->soldId);
        $sold->update(['manage_stock' => 0, 'stock_status' => Helper::IN_STOCK, 'other_info' => array_merge((array) $sold->other_info, ['bundle_child_ids' => [(int) $child->variants->first()->id]])]);

        $this->assertSame($this->openId, $this->startingVariantId($product, true));
        $this->assertSame($this->soldId, $this->startingVariantId($product, false));
    }

    // A bundle starts where Product::stockAllowsSale() sells: module off sells, on checks its own tracked record and its children.
    public function test_a_bundle_starts_by_the_product_stock_rules(): void
    {
        $child = (new ProductFactory())->createWithVariants([['variation_title' => 'Child', 'sku' => 'VS-BCHILD', 'manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK]]);
        $childId = (int) $child->variants->first()->id;
        $product = $this->productWithSoldOutFirstVariant();
        $sold = ProductVariation::query()->find($this->soldId);
        $sold->update(['other_info' => array_merge((array) $sold->other_info, ['bundle_child_ids' => [$childId]])]);
        foreach ([Helper::PRODUCT_TYPE_SIMPLE_VARIATION, Helper::PRODUCT_TYPE_ADVANCE_VARIATION] as $type) {
            foreach ([true, false] as $module) {
                foreach ([1, 0] as $productStock) {
                    foreach ([1, 0] as $variantStock) {
                        foreach ([true, false] as $stale) {
                            foreach ([true, false] as $childIn) {
                                ProductDetail::query()->where('post_id', $product->ID)->update([
                                    'variation_type' => $type, 'manage_stock' => $productStock, 'other_info' => wp_json_encode(['is_bundle_product' => 'yes']),
                                ]);
                                ProductVariation::query()->where('id', $this->soldId)->update([
                                    'manage_stock' => $variantStock, 'available' => $stale ? 0 : 5, 'stock_status' => $stale ? Helper::OUT_OF_STOCK : Helper::IN_STOCK,
                                ]);
                                ProductVariation::query()->where('id', $childId)->update([
                                    'available' => $childIn ? 5 : 0, 'stock_status' => $childIn ? Helper::IN_STOCK : Helper::OUT_OF_STOCK,
                                ]);
                                $ownOk = !$variantStock || !$stale;
                                $expected = !$module || ($childIn && $ownOk) ? $this->soldId : $this->openId;
                                $case = sprintf('%s module=%d product=%d variant=%d stale=%d child_in=%d', $type, $module, $productStock, $variantStock, $stale, $childIn);
                                $this->assertSame($expected, $this->startingVariantId($product, $module), $case);
                            }
                        }
                    }
                }
            }
        }
    }

    // Many sold-out variants before the first in stock cost no query each.
    public function test_finding_the_start_costs_no_query_per_variant(): void
    {
        global $wpdb;
        $counts = [];
        foreach ([1, 10] as $soldOut) {
            foreach ([false, true] as $bundle) {
                $variants = [];
                for ($i = 0; $i < $soldOut; $i++) {
                    $variants[] = ['variation_title' => 'Sold ' . $i, 'sku' => 'VQ-' . $soldOut . '-' . (int) $bundle . '-' . $i, 'manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK];
                }
                $variants[] = ['variation_title' => 'Open', 'sku' => 'VQ-' . $soldOut . '-' . (int) $bundle . '-open', 'manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK];
                $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])->createWithVariants($variants);
                ProductDetail::query()->where('post_id', $product->ID)->update([
                    'manage_stock' => 1, 'stock_availability' => Helper::IN_STOCK, 'default_variation_id' => null,
                    'other_info' => wp_json_encode($bundle ? ['is_bundle_product' => 'yes'] : []),
                ]);
                $openId = (int) ProductVariation::query()->where('post_id', $product->ID)->where('variation_title', 'Open')->value('id');
                $counts[$bundle ? 'bundle' : 'plain'][$soldOut] = $this->withStockModule(function () use ($product, $openId, $wpdb) {
                    $loaded = Product::query()->with(['detail', 'variants'])->find($product->ID);
                    $before = (int) $wpdb->num_queries;
                    $this->assertSame($openId, (int) ProductRenderer::startingVariant($loaded)->id);
                    return (int) $wpdb->num_queries - $before;
                });
            }
        }

        $this->assertSame($counts['plain'][1], $counts['plain'][10], wp_json_encode($counts));
        $this->assertSame($counts['bundle'][1], $counts['bundle'][10], wp_json_encode($counts));
    }

    public function test_with_no_default_every_block_starts_on_the_first_variant_in_stock(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        $open = $this->openId;

        $this->withStockModule(function () use ($product, $open) {
            $section = $this->inBuySection($product, '<!-- wp:fluent-cart/variations /--><!-- wp:fluent-cart/variation-price /-->'
                . '<!-- wp:fluent-cart/product-sku /--><!-- wp:fluent-cart/stock /--><!-- wp:fluent-cart/product-package-description /-->'
                . '<!-- wp:fluent-cart/add-to-cart-button /-->');
            $selected = $this->elementsWithClass($section, 'selected');
            $this->assertSame(1, $selected->length);
            $this->assertSame((string) $open, $selected->item(0)->getAttribute('data-cart-id'));
            $this->assertSame([$open], $this->shownVariant($section, 'fct-product-item-price'));
            $this->assertSame([$open], $this->shownVariant($section, 'fct-product-sku'));
            $this->assertSame([$open], $this->shownVariant($section, 'fct-package-description'));
            $this->assertSame(Helper::IN_STOCK, $this->stockClass($section));
            $this->assertMatchesRegularExpression('#data-fluent-cart-add-to-cart-button[^>]*data-cart-id="' . $open . '"#', $section);

            foreach (['product info' => ['inside_product_info' => 'yes'], 'standalone' => ['query_type' => 'custom', 'product_id' => (string) $product->ID, 'inside_product_info' => 'no']] as $placement => $attributes) {
                $this->assertSame([$open], $this->shownVariant($this->renderProductBlock($product, 'product-sku', $attributes), 'fct-product-sku'), $placement);
                $this->assertSame([$open], $this->shownVariant($this->renderProductBlock($product, 'product-package-description', $attributes), 'fct-package-description'), $placement);
                $this->assertSame(Helper::IN_STOCK, $this->stockClass($this->renderProductBlock($product, 'stock', $attributes)), $placement);
            }
        });
    }

    public function test_a_stored_default_wins_even_when_sold_out(): void
    {
        $product = $this->productWithSoldOutFirstVariant('sold');
        $sold = $this->soldId;

        $this->withStockModule(function () use ($product, $sold) {
            $section = $this->inBuySection($product, '<!-- wp:fluent-cart/variations /--><!-- wp:fluent-cart/product-sku /--><!-- wp:fluent-cart/stock /-->');
            $this->assertSame((string) $sold, $this->elementsWithClass($section, 'selected')->item(0)->getAttribute('data-cart-id'));
            $this->assertSame([$sold], $this->shownVariant($section, 'fct-product-sku'));
            $this->assertSame(Helper::OUT_OF_STOCK, $this->stockClass($section));
        });
    }

    public function test_the_advanced_selector_is_told_the_same_starting_variant(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_ADVANCE_VARIATION, 'manage_stock' => 1])->create();
        $group = AttributeGroup::query()->create(['title' => 'Size', 'slug' => 'size-variant-start']);
        $terms = array_map(function ($title) use ($group) {
            return (int) AttributeTerm::query()->create(['group_id' => (int) $group->id, 'title' => $title, 'slug' => strtolower($title) . '-variant-start'])->id;
        }, ['S', 'L']);
        AdvancedVariationService::syncVariantOption($product->ID, ['options' => [['group_id' => (int) $group->id, 'variants' => $terms]]]);
        $variants = ProductVariation::query()->where('post_id', $product->ID)->orderBy('serial_index')->get();
        $variants->first()->update(['manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK]);
        $start = function () use ($product) {
            $product = Product::query()->with(['detail', 'variants'])->find($product->ID);
            return (int) $this->elementsWithClass($this->withStockModule(function () use ($product) {
                return $this->renderProductBlock($product, 'variations');
            }), 'fct-advanced-variation-wrap')->item(0)->getAttribute('data-default-variation-id');
        };

        ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => null]);
        $this->assertSame((int) $variants->last()->id, $start());

        ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => $variants->first()->id]);
        $this->assertSame((int) $variants->first()->id, $start());
    }

    // A filter can label stock per variant (e.g. "Low Stock"); it must be asked about the variant on show.
    public function test_the_stock_label_comes_from_the_shown_variant(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        $open = $this->openId;
        $label = function ($availability, $data) use ($open) {
            if ((int) $data['variation_id'] === $open) {
                $availability['availability'] = 'Low Stock';
            }
            return $availability;
        };
        add_filter('fluent_cart/product_stock_availability', $label, 10, 2);

        try {
            $html = $this->withStockModule(function () use ($product, $open) {
                return [
                    'section' => $this->inBuySection($product, '<!-- wp:fluent-cart/stock /-->'),
                    'pinned'  => $this->standalone($product, 'stock', ['variant_id' => (string) $open]),
                ];
            });
        } finally {
            remove_filter('fluent_cart/product_stock_availability', $label, 10);
        }

        $this->assertStringContainsString('Low Stock', $html['section']);
        $this->assertStringContainsString('Low Stock', $html['pinned']);
    }

    // The JS leaves a block with its own variant alone on load, and moves it on the first pick.
    public function test_a_block_with_its_own_variant_is_marked_so_page_load_leaves_it(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        $sold = $this->soldId;

        $html = $this->withStockModule(function () use ($product, $sold) {
            return [
                'stock'          => $this->standalone($product, 'stock', ['variant_id' => (string) $sold]),
                'package'        => $this->standalone($product, 'product-package-description', ['variant_id' => (string) $sold]),
                'stock_follows'  => $this->standalone($product, 'stock'),
                'package_follows' => $this->standalone($product, 'product-package-description'),
            ];
        });

        $this->assertSame(1, substr_count($html['stock'], 'data-fct-pinned-variant="' . $sold . '"'));
        $this->assertSame(2, substr_count($html['package'], 'data-fct-pinned-variant="' . $sold . '"'));
        $this->assertSame([$sold], $this->shownVariant($html['package'], 'fct-package-description'));
        $this->assertStringNotContainsString('data-fct-pinned-variant', $html['stock_follows'] . $html['package_follows']);
    }

    // "Default variant" means the variant the page starts on: with no default and the first sold out, the second.
    public function test_the_sale_badge_reads_the_starting_variant(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        $badges = [];
        foreach (['first' => [$this->soldId, $this->openId], 'second' => [$this->openId, $this->soldId]] as $onSale => $ids) {
            ProductVariation::query()->where('id', $ids[0])->update(['item_price' => 8000, 'compare_price' => 10000]);
            ProductVariation::query()->where('id', $ids[1])->update(['item_price' => 10000, 'compare_price' => 0]);
            foreach (['none' => null, 'sold' => $this->soldId] as $default => $defaultId) {
                ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => $defaultId]);
                $loaded = Product::query()->with(['detail', 'variants'])->find($product->ID);
                $badges['sale on ' . $onSale . ', default ' . $default] = $this->withStockModule(function () use ($loaded) {
                    return [
                        // Every variant on sale has a badge now; the shown one is the one not hidden.
                        'block'  => preg_match('/class="[^"]*fct-sale-badge(?![^"]*is-hidden)/', $this->standalone($loaded, 'sale-badge', ['price_source' => 'default_variant'])) === 1,
                        'bricks' => BricksHelper::renderProductBadges($loaded, ['showSaleBadge' => true, 'saleBadgePriceSource' => 'default_variant']) !== '',
                    ];
                });
            }
        }

        $this->assertSame([
            'sale on first, default none'  => ['block' => false, 'bricks' => false],
            'sale on first, default sold'  => ['block' => true, 'bricks' => true],
            'sale on second, default none' => ['block' => true, 'bricks' => true],
            'sale on second, default sold' => ['block' => false, 'bricks' => false],
        ], $badges);
    }

    // A standalone Buy Now set to a variant describes that variant's stock, like Add To Cart, whatever the page starts on.
    public function test_a_standalone_buy_now_describes_its_own_variant(): void
    {
        $product = $this->productWithSoldOutFirstVariant();
        $states = [];
        foreach (['none' => null, 'sold' => $this->soldId] as $default => $defaultId) {
            ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => $defaultId]);
            foreach (['sold' => $this->soldId, 'open' => $this->openId] as $name => $variantId) {
                $html = $this->withStockModule(function () use ($product, $variantId) {
                    return [
                        'buy-now'     => $this->standalone($product, 'buy-now-button', ['variant_ids' => [$variantId]]),
                        'add-to-cart' => $this->standalone($product, 'add-to-cart-button', ['variant_ids' => [$variantId]]),
                    ];
                });
                foreach ($html as $block => $markup) {
                    $states[$block . ' ' . $name . ', default ' . $default] = strpos($markup, 'out-of-stock') !== false;
                }
            }
        }

        foreach ($states as $case => $soldOut) {
            $this->assertSame(strpos($case, ' sold,') !== false, $soldOut, $case);
        }
    }
}
