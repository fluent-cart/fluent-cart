<?php

namespace Tests\Integration\Http;

use FluentCart\Api\Resource\ProductResource;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\RestTestCase;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * Every payload a block editor previews products from carries the storefront's stock verdict, so the
 * preview never falls back to the raw stock column: stock_allows_sale (cards, badges) and
 * start_allows_sale (the variant a product page starts on, for the Stock block in a Buy Section).
 */
class EditorStockPayloadTest extends RestTestCase
{
    use RendersVariantMetaBlocks;

    protected bool $rebuildRestServerPerDispatch = true;

    const SOLD = ['manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK];
    const OPEN = ['manage_stock' => 1, 'available' => 5, 'stock_status' => Helper::IN_STOCK];

    private function get(string $route, array $params = []): array
    {
        $request = new \WP_REST_Request('GET', '/fluent-cart/v2/' . $route);
        $request->set_query_params($params);
        $response = $this->dispatchRequest($request);
        $this->assertSame(200, $response->get_status(), $route . ': ' . wp_json_encode($response->get_data()));

        return json_decode(wp_json_encode($response->get_data()), true);
    }

    private function rows($list): array
    {
        return isset($list['data']) ? $list['data'] : (array) $list;
    }

    // name => [stock_allows_sale, start_allows_sale] for the named products found in $rows.
    private function flags(array $rows, array $ids): array
    {
        $seen = [];
        foreach ($rows as $row) {
            $name = array_search((int) $row['ID'], $ids, true);
            if ($name !== false) {
                $seen[$name] = [$row['stock_allows_sale'] ?? 'missing', $row['start_allows_sale'] ?? 'missing'];
            }
        }
        ksort($seen);

        return $seen;
    }

    /**
     * stale: the product column says in stock, its one variant is tracked at 0.
     * default_sold: the stored default is sold out, the other variant sells.
     * bundle: the bundle's own stock is open, its child is sold out.
     */
    private function products(int $term): array
    {
        $factory = new ProductFactory();
        $stale = $factory->withDetailAttributes(['manage_stock' => 1])->withVariantAttributes(self::SOLD)->create();
        $defaultSold = $factory->withDetailAttributes(['manage_stock' => 1, 'variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'A'] + self::SOLD, ['variation_title' => 'B'] + self::OPEN]);
        ProductDetail::query()->where('post_id', $defaultSold->ID)->update(['default_variation_id' => $defaultSold->variants->firstWhere('variation_title', 'A')->id]);
        $child = $factory->withDetailAttributes(['manage_stock' => 1])->withVariantAttributes(self::SOLD)->create();
        $bundle = (new ProductFactory())->createBundle([(int) $child->variants->first()->id]);
        $open = (new ProductFactory())->create();

        $ids = ['stale' => $stale->ID, 'default_sold' => $defaultSold->ID, 'bundle' => $bundle->ID, 'open' => $open->ID];
        foreach (array_merge(array_values($ids), [$child->ID]) as $id) {
            wp_set_object_terms($id, [$term], 'product-categories');
        }

        return array_map('intval', $ids);
    }

    public function test_every_editor_payload_carries_the_storefront_verdict(): void
    {
        $term = (int) wp_insert_term('Editor Stock ' . wp_generate_password(6, false), 'product-categories')['term_id'];
        $ids = $this->products($term);
        $anchor = (new ProductFactory())->create();
        wp_set_object_terms($anchor->ID, [$term], 'product-categories');
        $expected = ['bundle' => [false, false], 'default_sold' => [true, false], 'open' => [true, true], 'stale' => [false, false]];

        $seen = $this->withStockModule(function () use ($ids, $anchor) {
            $seen = [];
            // Shop App editor.
            $data = $this->get('public/products', ['include_ids' => array_values($ids), 'allow_out_of_stock' => 1, 'per_page' => 20]);
            $seen['public/products'] = $this->flags($this->rows($data['products']['products']), $ids);
            // Product Carousel editor.
            $data = $this->get('products/fetchProductsByIds', ['productIds' => array_values($ids)]);
            $seen['fetchProductsByIds'] = $this->flags($this->rows($data['products']), $ids);
            // Related Products editor.
            $data = $this->get('products/' . $anchor->ID . '/related-products', ['related_by_categories' => 1, 'posts_per_page' => 24]);
            $seen['related-products'] = $this->flags($data['products'], $ids);
            // Product pickers, then the single-product fetch of every product editor.
            $data = $this->get('products', ['with' => ['block_picker'], 'per_page' => 50]);
            $seen['block_picker'] = $this->flags($this->rows($data['products']), $ids);
            $rows = [];
            foreach ($ids as $id) {
                $rows[] = $this->get('products/' . $id, ['with' => ['block_product_detail']])['product'];
            }
            $seen['block_product_detail'] = $this->flags($rows, $ids);

            return $seen;
        });

        $this->assertSame(array_fill_keys(array_keys($seen), $expected), $seen);
    }

    // The filtered-variants lookup must not carry verdicts: a filtered relation cannot tell whether the product sells.
    public function test_the_filtered_variant_lookup_carries_no_verdict(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['manage_stock' => 1, 'variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'A'] + self::SOLD, ['variation_title' => 'B'] + self::OPEN]);
        $soldId = (int) $product->variants->firstWhere('variation_title', 'A')->id;

        $row = $this->withStockModule(function () use ($product, $soldId) {
            return ProductResource::findByProductAndVariants(['product_id' => $product->ID, 'variant_ids' => [$soldId]])->toArray();
        });

        $this->assertNull($row['stock_allows_sale'] ?? null);
        $this->assertNull($row['start_allows_sale'] ?? null);
    }

    // A Shop App page of bundles reads every bundle's children in one query, however many bundles it holds.
    public function test_a_page_of_bundles_reads_the_children_once(): void
    {
        $child = (new ProductFactory())->withVariantAttributes(self::OPEN)->create();
        $childReads = 0;
        $count = function ($sql) use (&$childReads) {
            if (preg_match('/from `[a-z_]*fct_product_variations` where `id` in/i', $sql)) {
                $childReads++;
            }
            return $sql;
        };

        $counts = [];
        foreach ([2, 10] as $size) {
            $ids = [];
            for ($i = 0; $i < $size; $i++) {
                $ids[] = (int) (new ProductFactory())->createBundle([(int) $child->variants->first()->id])->ID;
            }
            $counts[$size] = $this->withStockModule(function () use ($ids, $count, &$childReads) {
                $childReads = 0;
                add_filter('query', $count);
                $data = $this->get('public/products', ['include_ids' => $ids, 'per_page' => 20]);
                remove_filter('query', $count);
                $this->assertCount(count($ids), array_filter($this->rows($data['products']['products']), function ($row) {
                    return $row['stock_allows_sale'] === true;
                }));
                return $childReads;
            });
        }

        $this->assertSame([2 => 1, 10 => 1], $counts);
    }
}
