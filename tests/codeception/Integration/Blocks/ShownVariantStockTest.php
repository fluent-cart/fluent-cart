<?php

namespace Tests\Integration\Blocks;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\SoldOutBadgeBlockEditor;
use FluentCart\App\Hooks\Handlers\ShortCodes\Buttons\DirectCheckoutShortcode;
use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeRelation;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\StockManagement\StockManagement;
use FluentCart\App\Services\Renderer\AdvancedVariationRenderer;
use FluentCart\App\Services\Renderer\ProductCardRender;
use FluentCart\App\Services\Renderer\ProductCardSwatchesRenderer;
use FluentCart\App\Services\OrderService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * Every stock state a shopper sees follows the variant on show, by the rules checkout sells by:
 * with the stock module on, a variant that tracks stock needs some whatever the product says, a
 * product that tracks stock must be in stock, and a bundle needs every child.
 */
class ShownVariantStockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    // manage_stock, available, stock_status. 'stale' is an old out-of-stock record on an untracked variant;
    // 'status_out' and 'status_in' are tracked rows whose status disagrees with the count.
    const STATES = [
        'sold'       => [1, 0, Helper::OUT_OF_STOCK],
        'stale'      => [0, 0, Helper::OUT_OF_STOCK],
        'open'       => [1, 5, Helper::IN_STOCK],
        'status_out' => [1, 5, Helper::OUT_OF_STOCK],
        'status_in'  => [1, 0, Helper::IN_STOCK],
    ];

    // Checkout's own answer for one of the variant as stored now (add to cart, then Place Order), plus the
    // product-column rule the storefront adds on purpose (see Product::stockAllowsSale()).
    private function sells(int $variantId, bool $module, int $productStock, string $aggregate = Helper::IN_STOCK): bool
    {
        $checkout = $this->withModule($module, function () use ($variantId) {
            $variant = ProductVariation::query()->with(['product', 'product_detail'])->find($variantId);
            if ($variant->canPurchase() !== true) {
                return false;
            }
            try {
                OrderService::validateProducts([['object_id' => $variantId, 'quantity' => 1, 'title' => 'Shown variant']]);
                return true;
            } catch (\Exception $e) {
                return false;
            }
        });

        return $checkout && !($module && $productStock && $aggregate !== Helper::IN_STOCK);
    }

    private function setState(int $variantId, string $state): void
    {
        list($manage, $available, $status) = self::STATES[$state];
        ProductVariation::query()->where('id', $variantId)->update(['manage_stock' => $manage, 'available' => $available, 'stock_status' => $status]);
    }

    private function withModule(bool $module, callable $callback)
    {
        if ($module) {
            return $this->withStockModule($callback);
        }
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

    private function node(string $html, string $xpath)
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');

        return (new \DOMXPath($dom))->query($xpath)->item(0);
    }

    private function hasClass($node, string $class): bool
    {
        return $node && strpos(' ' . $node->getAttribute('class') . ' ', ' ' . $class . ' ') !== false;
    }

    private function fresh(Product $product): Product
    {
        return Product::query()->with(['detail', 'variants'])->find($product->ID);
    }

    /**
     * What a shopper sees for one product: the variant on show in a Buy Section, standalone buttons
     * for each variant, the card button, card swatches and the Sold Out badge.
     *
     * @return array<string, mixed> 'yes' = can buy, 'no' = sold out, null = not shown
     */
    private function seen(Product $product, array $variantIds): array
    {
        $GLOBALS['fct_product'] = $this->fresh($product);
        $section = do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' -->'
            . '<!-- wp:fluent-cart/variations /--><!-- wp:fluent-cart/add-to-cart-button /--><!-- wp:fluent-cart/buy-now-button /--><!-- wp:fluent-cart/stock /-->'
            . '<!-- /wp:fluent-cart/buy-section -->');
        unset($GLOBALS['fct_product']);

        $selected = $this->node($section, '//*[@data-fluent-cart-product-variant and contains(concat(" ", @class, " "), " selected ")]');
        $stock = $this->node($section, '//*[contains(concat(" ", @class, " "), " fct-product-stock ")]');
        $seen = [
            'shown'           => $selected ? (int) $selected->getAttribute('data-cart-id') : null,
            'section_cart'    => $this->hasClass($this->node($section, '//*[@data-fluent-cart-add-to-cart-button]'), 'out-of-stock') ? 'no' : 'yes',
            'section_buy_now' => $this->node($section, '//*[@data-fluent-cart-direct-checkout-button]')->getAttribute('data-stock-availability') === Helper::IN_STOCK ? 'yes' : 'no',
            'stock_label'     => $stock ? ($this->hasClass($stock, Helper::OUT_OF_STOCK) ? 'no' : 'yes') : null,
        ];

        foreach ($variantIds as $name => $id) {
            $item = $this->node($section, '//*[@data-fluent-cart-product-variant and @data-cart-id="' . $id . '"]');
            $seen['item_' . $name] = $item ? ($item->getAttribute('data-item-stock') === Helper::IN_STOCK ? 'yes' : 'no') : null;
            $cart = do_blocks('<!-- wp:fluent-cart/add-to-cart-button ' . wp_json_encode(['variant_ids' => [(string) $id]]) . ' /-->');
            $seen['cart_' . $name] = $this->hasClass($this->node($cart, '//*[@data-fluent-cart-add-to-cart-button]'), 'out-of-stock') ? 'no' : 'yes';
            // The Buy Now shortcode: the standalone button for its own variant.
            ob_start();
            echo DirectCheckoutShortcode::make()->render(['variation_id' => $id]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            $buyNow = ob_get_clean();
            $seen['buy_now_' . $name] = $this->node($buyNow, '//*[@data-fluent-cart-direct-checkout-button]')->getAttribute('data-stock-availability') === Helper::IN_STOCK ? 'yes' : 'no';
        }

        ob_start();
        (new ProductCardRender($this->fresh($product)))->showBuyButton();
        $seen['card'] = strpos(ob_get_clean(), 'out-of-stock') === false ? 'yes' : 'no';

        // The block registers only when the stock module is on at boot, so call its render.
        $badge = SoldOutBadgeBlockEditor::make()->render(['product_id' => (string) $product->ID]);
        $seen['badge'] = strpos($badge, 'fct-sold-out-badge') === false ? 'yes' : 'no';

        if (count($variantIds) > 1) {
            foreach (ProductCardSwatchesRenderer::rowsForProduct($this->fresh($product))['variants'] as $variant) {
                $seen['swatch_' . array_search($variant['id'], $variantIds, true)] = $variant['in_stock'] ? 'yes' : 'no';
            }
        }

        return $seen;
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    // Two variants A and B, A the stored default; and a one-variant simple product.
    public function test_every_surface_follows_the_shown_variant_by_the_purchase_rules(): void
    {
        $failures = [];
        foreach ([Helper::PRODUCT_TYPE_SIMPLE_VARIATION, Helper::PRODUCT_TYPE_SIMPLE] as $type) {
            $multi = $type === Helper::PRODUCT_TYPE_SIMPLE_VARIATION;
            $product = (new ProductFactory())->withDetailAttributes(['variation_type' => $type])
                ->createWithVariants($multi ? [['variation_title' => 'A'], ['variation_title' => 'B']] : [['variation_title' => 'A']]);
            $ids = ['A' => (int) $product->variants->firstWhere('variation_title', 'A')->id];
            if ($multi) {
                $ids['B'] = (int) $product->variants->firstWhere('variation_title', 'B')->id;
            }

            foreach ([true, false] as $module) {
                foreach ([1, 0] as $productStock) {
                    foreach ([Helper::IN_STOCK, Helper::OUT_OF_STOCK] as $aggregate) {
                        foreach (array_keys(self::STATES) as $stateA) {
                            foreach ($multi ? ['sold', 'open'] : [null] as $stateB) {
                                ProductDetail::query()->where('post_id', $product->ID)->update([
                                    'manage_stock' => $productStock, 'stock_availability' => $aggregate, 'default_variation_id' => $ids['A'],
                                ]);
                                $this->setState($ids['A'], $stateA);
                                $sellsA = $this->sells($ids['A'], $module, $productStock, $aggregate);
                                $sellsAny = $sellsA;
                                if ($multi) {
                                    $this->setState($ids['B'], $stateB);
                                    $sellsB = $this->sells($ids['B'], $module, $productStock, $aggregate);
                                    $sellsAny = $sellsA || $sellsB;
                                }

                                $expected = [
                                    'shown'           => $multi ? $ids['A'] : null,
                                    'section_cart'    => $this->yesNo($sellsA),
                                    'section_buy_now' => $this->yesNo($sellsA),
                                    'stock_label'     => $module && $productStock ? $this->yesNo($sellsA) : null,
                                    'item_A'          => $multi ? $this->yesNo($sellsA) : null,
                                    'cart_A'          => $this->yesNo($sellsA),
                                    'buy_now_A'       => $this->yesNo($sellsA),
                                ];
                                if ($multi) {
                                    $expected += ['item_B' => $this->yesNo($sellsB), 'cart_B' => $this->yesNo($sellsB), 'buy_now_B' => $this->yesNo($sellsB)];
                                }
                                $expected += ['card' => $this->yesNo($sellsAny), 'badge' => $this->yesNo($sellsAny)];
                                if ($multi) {
                                    $expected += ['swatch_A' => $this->yesNo($sellsA), 'swatch_B' => $this->yesNo($sellsB)];
                                }

                                $seen = $this->withModule($module, function () use ($product, $ids) {
                                    return $this->seen($product, $ids);
                                });
                                $case = sprintf('%s module=%d product_stock=%d aggregate=%s A=%s B=%s', $type, $module, $productStock, $aggregate, $stateA, $stateB ?: '-');
                                foreach ($expected as $key => $value) {
                                    if (($seen[$key] ?? null) !== $value) {
                                        $failures[] = $case . ' ' . $key . ': expected ' . var_export($value, true) . ', saw ' . var_export($seen[$key] ?? null, true);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], $failures, count($failures) . " wrong states:\n" . implode("\n", $failures));
    }

    // Bundle: A has a sold-out child, B's child is in stock. The children count only with the stock module on.
    public function test_a_bundle_variant_is_judged_by_its_own_children(): void
    {
        $soldChild = (new ProductFactory())->withVariantAttributes(['manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK])->create();
        $openChild = (new ProductFactory())->withVariantAttributes(['manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK])->create();
        $bundleInfo = function ($child) {
            return ['other_info' => ['payment_type' => 'onetime', 'is_bundle_product' => 'yes', 'bundle_child_ids' => [(int) $child->variants->first()->id]]];
        };
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION, 'other_info' => ['is_bundle_product' => 'yes']])
            ->createWithVariants([['variation_title' => 'A'] + $bundleInfo($soldChild), ['variation_title' => 'B'] + $bundleInfo($openChild)]);
        $ids = ['A' => (int) $product->variants->firstWhere('variation_title', 'A')->id, 'B' => (int) $product->variants->firstWhere('variation_title', 'B')->id];

        $failures = [];
        foreach ([true, false] as $module) {
            foreach ([1, 0] as $productStock) {
                foreach (['open', 'stale'] as $ownA) {
                    foreach ([$ids['A'], null] as $default) {
                        ProductDetail::query()->where('post_id', $product->ID)->update([
                            'manage_stock' => $productStock, 'stock_availability' => Helper::IN_STOCK, 'default_variation_id' => $default,
                        ]);
                        $this->setState($ids['A'], $ownA);
                        $this->setState($ids['B'], 'open');
                        $sellsA = !$module;
                        // No stored default: the page starts on the first variant that sells.
                        $shown = $default || !$module ? 'A' : 'B';
                        $sellsShown = $shown === 'B' || $sellsA;

                        $expected = [
                            'shown'           => $ids[$shown],
                            'section_cart'    => $this->yesNo($sellsShown),
                            'section_buy_now' => $this->yesNo($sellsShown),
                            'item_A'          => $this->yesNo($sellsA),
                            'item_B'          => 'yes',
                            'cart_A'          => $this->yesNo($sellsA),
                            'cart_B'          => 'yes',
                            'buy_now_A'       => $this->yesNo($sellsA),
                            'buy_now_B'       => 'yes',
                            'card'            => 'yes',
                            'badge'           => 'yes',
                            'swatch_A'        => $this->yesNo($sellsA),
                            'swatch_B'        => 'yes',
                        ];
                        $seen = $this->withModule($module, function () use ($product, $ids) {
                            return $this->seen($product, $ids);
                        });
                        $case = sprintf('bundle module=%d product_stock=%d A_own=%s default=%s', $module, $productStock, $ownA, $default ? 'A' : 'none');
                        foreach ($expected as $key => $value) {
                            if (($seen[$key] ?? null) !== $value) {
                                $failures[] = $case . ' ' . $key . ': expected ' . var_export($value, true) . ', saw ' . var_export($seen[$key] ?? null, true);
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], $failures, count($failures) . " wrong states:\n" . implode("\n", $failures));
    }

    // An inactive variant never sells (checkout refuses it), whatever its stock or the stock module says.
    public function test_an_inactive_variant_never_shows_as_for_sale(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'A'], ['variation_title' => 'B']]);
        $ids = ['A' => (int) $product->variants->firstWhere('variation_title', 'A')->id, 'B' => (int) $product->variants->firstWhere('variation_title', 'B')->id];
        // B sorts first, so a page with no stored default must pass over it.
        ProductVariation::query()->where('id', $ids['B'])->update(['item_status' => 'inactive', 'serial_index' => 0]);
        ProductVariation::query()->where('id', $ids['A'])->update(['serial_index' => 1]);

        $failures = [];
        foreach ([true, false] as $module) {
            foreach ([1, 0] as $productStock) {
                foreach (array_keys(self::STATES) as $stateB) {
                    foreach (['A', 'B', null] as $default) {
                        ProductDetail::query()->where('post_id', $product->ID)->update([
                            'manage_stock' => $productStock, 'stock_availability' => Helper::IN_STOCK, 'default_variation_id' => $default ? $ids[$default] : null,
                        ]);
                        $this->setState($ids['A'], 'open');
                        $this->setState($ids['B'], $stateB);
                        $shownSells = $this->yesNo($default !== 'B');
                        $expected = [
                            'shown'           => $default === 'B' ? $ids['B'] : $ids['A'],
                            'section_cart'    => $shownSells,
                            'section_buy_now' => $shownSells,
                            'item_A'          => 'yes',
                            'item_B'          => 'no',
                            'cart_B'          => 'no',
                            'buy_now_B'       => 'no',
                            'card'            => 'yes',
                            'badge'           => 'yes',
                        ];
                        $seen = $this->withModule($module, function () use ($product, $ids) {
                            return $this->seen($product, $ids);
                        });
                        $pricing = $this->withModule($module, function () use ($ids) {
                            return do_shortcode('[fluent_cart_pricing_table variant_ids="' . $ids['B'] . '"]');
                        });
                        $seen['pricing_B'] = strpos($pricing, 'fct-out-of-stock-button') === false ? 'yes' : 'no';
                        $expected['pricing_B'] = 'no';
                        $case = sprintf('inactive B module=%d product_stock=%d B=%s default=%s', $module, $productStock, $stateB, $default ?: 'none');
                        foreach ($expected as $key => $value) {
                            if (($seen[$key] ?? null) !== $value) {
                                $failures[] = $case . ' ' . $key . ': expected ' . var_export($value, true) . ', saw ' . var_export($seen[$key] ?? null, true);
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], $failures, count($failures) . " wrong states:\n" . implode("\n", $failures));
    }

    // The advanced selector's per-variant stock, which the page script reads on every pick.
    public function test_the_advanced_selector_judges_each_variant_by_the_purchase_rules(): void
    {
        $product = (new ProductFactory())->createWithVariants([['variation_title' => 'S'], ['variation_title' => 'L']]);
        $size = AttributeGroup::query()->create(['title' => 'Size', 'slug' => 'size-' . wp_generate_password(6, false)]);
        $termIds = [];
        foreach ($product->variants as $variant) {
            $term = AttributeTerm::query()->create(['title' => $variant->variation_title, 'slug' => 'size-' . strtolower($variant->variation_title) . '-' . $size->id, 'group_id' => $size->id]);
            AttributeRelation::query()->create(['group_id' => $size->id, 'term_id' => $term->id, 'object_id' => $variant->id]);
            $termIds[] = (int) $term->id;
        }
        $detail = ProductDetail::query()->where('post_id', $product->ID)->first();
        $detail->variation_type = Helper::PRODUCT_TYPE_ADVANCE_VARIATION;
        $detail->other_info = ['attribute_config' => [['group_id' => $size->id, 'variants' => $termIds]]];
        $detail->save();
        $small = (int) $product->variants->firstWhere('variation_title', 'S')->id;
        $large = (int) $product->variants->firstWhere('variation_title', 'L')->id;

        $failures = [];
        foreach ([true, false] as $module) {
            foreach ([1, 0] as $productStock) {
                foreach ([Helper::IN_STOCK, Helper::OUT_OF_STOCK] as $aggregate) {
                    foreach (array_keys(self::STATES) as $state) {
                        ProductDetail::query()->where('post_id', $product->ID)->update(['manage_stock' => $productStock, 'stock_availability' => $aggregate]);
                        $this->setState($small, $state);
                        $this->setState($large, 'open');
                        $stock = $this->withModule($module, function () use ($product) {
                            ob_start();
                            (new AdvancedVariationRenderer($this->fresh($product)))->render();
                            preg_match('/data-variant-data="([^"]+)"/', ob_get_clean(), $match);
                            return array_column(json_decode(html_entity_decode($match[1]), true), 'stock', 'title');
                        });
                        $expected = [
                            'S' => $this->sells($small, $module, $productStock, $aggregate) ? Helper::IN_STOCK : Helper::OUT_OF_STOCK,
                            'L' => $this->sells($large, $module, $productStock, $aggregate) ? Helper::IN_STOCK : Helper::OUT_OF_STOCK,
                        ];
                        if ($stock !== $expected) {
                            $failures[] = sprintf('module=%d product_stock=%d aggregate=%s S=%s: saw %s', $module, $productStock, $aggregate, $state, wp_json_encode($stock));
                        }
                    }
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    // The pricing table shortcode's buttons, one variant per column.
    public function test_the_pricing_table_follows_the_purchase_rules(): void
    {
        $product = (new ProductFactory())->createWithVariants([['variation_title' => 'A']]);
        $variantId = (int) $product->variants->first()->id;
        $failures = [];
        foreach ([true, false] as $module) {
            foreach ([1, 0] as $productStock) {
                foreach (array_keys(self::STATES) as $state) {
                    ProductDetail::query()->where('post_id', $product->ID)->update(['manage_stock' => $productStock, 'stock_availability' => Helper::IN_STOCK]);
                    $this->setState($variantId, $state);
                    $html = $this->withModule($module, function () use ($variantId) {
                        return do_shortcode('[fluent_cart_pricing_table variant_ids="' . $variantId . '"]');
                    });
                    $seen = strpos($html, 'fct-out-of-stock-button') === false ? 'yes' : 'no';
                    if ($seen !== $this->yesNo($this->sells($variantId, $module, $productStock))) {
                        $failures[] = sprintf('module=%d product_stock=%d state=%s: saw %s', $module, $productStock, $state, $seen);
                    }
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    // The variant buttons of a bundle with many variants read the children by id once, not once per variant.
    public function test_bundle_variant_buttons_cost_no_query_per_variant(): void
    {
        $child = (new ProductFactory())->withVariantAttributes(['manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK])->create();
        $childId = (int) $child->variants->first()->id;
        $childReads = 0;
        $count = function ($sql) use (&$childReads) {
            if (preg_match('/from `[a-z_]*fct_product_variations` where `id` in/i', $sql)) {
                $childReads++;
            }
            return $sql;
        };
        $counts = [];
        foreach ([2, 10] as $size) {
            $variants = [];
            for ($i = 0; $i < $size; $i++) {
                $variants[] = ['variation_title' => 'V' . $i, 'other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$childId]]];
            }
            $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION, 'other_info' => ['is_bundle_product' => 'yes']])
                ->createWithVariants($variants);
            $counts[$size] = $this->withStockModule(function () use ($product, $count, &$childReads) {
                $GLOBALS['fct_product'] = $this->fresh($product);
                $childReads = 0;
                add_filter('query', $count);
                do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' -->'
                    . '<!-- wp:fluent-cart/variations /--><!-- wp:fluent-cart/add-to-cart-button /--><!-- /wp:fluent-cart/buy-section -->');
                remove_filter('query', $count);
                unset($GLOBALS['fct_product']);
                return $childReads;
            });
        }

        $this->assertSame($counts[2], $counts[10], wp_json_encode($counts));
    }

    // The standalone Buy Now block judges its own variant, not the product's starting one.
    public function test_the_buy_now_block_judges_its_own_variant(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'A'], ['variation_title' => 'B']]);
        $ids = ['A' => (int) $product->variants->firstWhere('variation_title', 'A')->id, 'B' => (int) $product->variants->firstWhere('variation_title', 'B')->id];
        ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => $ids['A']]);

        $seen = [];
        foreach ([['open', 'sold'], ['sold', 'open']] as $states) {
            $this->setState($ids['A'], $states[0]);
            $this->setState($ids['B'], $states[1]);
            $html = $this->withStockModule(function () use ($ids) {
                return do_blocks('<!-- wp:fluent-cart/buy-now-button ' . wp_json_encode(['variant_ids' => [(string) $ids['B']]]) . ' /-->');
            });
            $seen['A=' . $states[0] . ' B=' . $states[1]] = $this->node($html, '//*[@data-fluent-cart-direct-checkout-button]')->getAttribute('data-stock-availability');
        }

        $this->assertSame(['A=open B=sold' => Helper::OUT_OF_STOCK, 'A=sold B=open' => Helper::IN_STOCK], $seen);
    }

    // A product whose only variant is inactive sells nothing, with the stock module off too.
    public function test_a_product_with_no_active_variant_is_sold_out_with_the_module_off(): void
    {
        $product = (new ProductFactory())->create();
        ProductVariation::query()->where('post_id', $product->ID)->update(['item_status' => 'inactive']);

        $seen = $this->withModule(false, function () use ($product) {
            ob_start();
            (new ProductCardRender($this->fresh($product)))->showBuyButton();
            return ['card' => strpos(ob_get_clean(), 'out-of-stock') === false ? 'yes' : 'no', 'sells' => $this->yesNo($this->fresh($product)->stockAllowsSale())];
        });

        $this->assertSame(['card' => 'no', 'sells' => 'no'], $seen);
    }

    // The page never offers a bundle the cart's bundle check refuses. It is stricter where the cart sells a bundle
    // it cannot supply: a sold-out child whose product does not track stock, an inactive child, a deleted one.
    public function test_the_page_never_offers_a_bundle_the_cart_refuses(): void
    {
        $makeChild = function (array $variant, int $productStock) {
            return (new ProductFactory())->withDetailAttributes(['manage_stock' => $productStock])->withVariantAttributes($variant)->create();
        };
        $sold = ['manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK];
        $open = ['manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK];
        $noDetail = $makeChild($open, 0);
        ProductDetail::query()->where('post_id', $noDetail->ID)->delete();
        // child, cart sells, page sells
        $cases = [
            'sold, product tracks'          => [$makeChild($sold, 1), false, false],
            'sold, product does not track'  => [$makeChild($sold, 0), true, false],
            'untracked, stale status'       => [$makeChild(['manage_stock' => 0, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK], 1), true, true],
            'inactive'                      => [$makeChild($open + ['item_status' => 'inactive'], 1), true, false],
            'deleted'                       => [null, true, false],
            'no product detail'             => [$noDetail, false, false],
            'open'                          => [$makeChild($open, 1), true, true],
        ];

        $seen = [];
        $expected = [];
        $this->withStockModule(function () use ($cases, &$seen, &$expected) {
            // The cart's bundle check registers at boot with the stock module on; register it here.
            $module = new StockManagement();
            $module->register(fluentCart());
            try {
                foreach ($cases as $name => list($child, $cartSells, $pageSells)) {
                    $childId = $child ? (int) $child->variants->first()->id : 999999999;
                    $bundle = (new ProductFactory())->withDetailAttributes(['other_info' => ['is_bundle_product' => 'yes']])
                        ->withVariantAttributes(['other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$childId]]])->create();
                    $variant = ProductVariation::query()->with('product.detail')->where('post_id', $bundle->ID)->first();
                    $cart = apply_filters('fluent_cart/variation/can_purchase_bundle', null, ['variation' => $variant, 'quantity' => 1]);
                    $seen[$name] = ['cart' => $this->yesNo($cart === true), 'page' => $this->yesNo($this->fresh($bundle)->stockAllowsSale($variant))];
                    $expected[$name] = ['cart' => $this->yesNo($cartSells), 'page' => $this->yesNo($pageSells)];
                }
            } finally {
                remove_all_filters('fluent_cart/variation/can_purchase_bundle');
                foreach (['order_created', 'shipping_status_changed', 'order_status_changed', 'order_refunded', 'order_paid', 'order_updated'] as $event) {
                    remove_action('fluent_cart/' . $event, [$module, 'manageStockOn' . str_replace(' ', '', ucwords(str_replace('_', ' ', $event)))]);
                }
            }
        });

        $this->assertSame($expected, $seen);
    }
}
