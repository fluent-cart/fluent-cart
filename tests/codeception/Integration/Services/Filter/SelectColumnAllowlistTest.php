<?php

namespace Tests\Integration\Services\Filter;

use FluentCart\Api\Resource\ProductVariationResource;
use FluentCart\App\Models\ProductReview;
use FluentCart\App\Services\Filter\CustomerFilter;
use FluentCart\App\Services\Filter\ReviewFilter;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\ProductFactory;

/**
 * The `select` request parameter reaches the query builder, which does not
 * escape double quotes. Only real model columns may get through.
 */
class SelectColumnAllowlistTest extends DatabaseTestCase
{
    private const PAYLOAD = 'id" , (SELECT 4242) , "id';

    public function test_filter_drops_injected_select_items()
    {
        (new CustomerFactory())->create();

        $rows = CustomerFilter::make(['select' => [self::PAYLOAD]])->paginate()->items();

        $this->assertNotEmpty($rows);
        $this->assertStringNotContainsString('4242', json_encode($rows));
    }

    public function test_filter_keeps_real_columns()
    {
        (new CustomerFactory())->create(['email' => 'keep@example.com']);

        $rows = CustomerFilter::make(['select' => ['id', 'email', self::PAYLOAD]])->paginate()->items();

        $first = $rows[0]->toArray();
        $this->assertSame('keep@example.com', $first['email']);
        $this->assertArrayNotHasKey('(SELECT 4242)', $first);
        $this->assertArrayNotHasKey('first_name', $first);
    }

    public function test_variation_resource_drops_injected_select_items()
    {
        $product = (new ProductFactory())->create();
        $ids = $product->variants->pluck('id')->all();

        $result = ProductVariationResource::get(['variant_ids' => $ids, 'select' => [self::PAYLOAD, ['id']]]);

        $this->assertNotEmpty($result['variants']);
        $this->assertStringNotContainsString('4242', json_encode($result['variants']));
    }

    public function test_variation_resource_keeps_block_editor_columns()
    {
        $product = (new ProductFactory())->create();
        $ids = $product->variants->pluck('id')->all();

        $result = ProductVariationResource::get([
            'variant_ids' => $ids,
            'select'      => ['id', 'other_info', 'variation_title'],
        ]);

        $row = $result['variants'][0]->toArray();
        $this->assertArrayHasKey('other_info', $row);
        $this->assertArrayHasKey('variation_title', $row);
        $this->assertArrayNotHasKey('sku', $row);
    }

    public function test_filter_keeps_real_columns_outside_fillable()
    {
        (new CustomerFactory())->create();

        $rows = CustomerFilter::make(['select' => ['id', 'created_at']])->paginate()->items();

        $this->assertArrayHasKey('created_at', $rows[0]->toArray());
    }

    public function test_variation_resource_keeps_real_columns_outside_fillable()
    {
        $product = (new ProductFactory())->create();
        $ids = $product->variants->pluck('id')->all();

        $result = ProductVariationResource::get(['variant_ids' => $ids, 'select' => ['id', 'created_at']]);

        $this->assertArrayHasKey('created_at', $result['variants'][0]->toArray());
    }

    public function test_allowed_selects_filter_adds_a_non_fillable_column()
    {
        $review = new ProductReview(['post_id' => 1]);
        $review->status = 'approved';
        $review->save();
        $args = ['select' => ['id', 'status']];

        $before = ReviewFilter::make($args)->paginate()->items()[0]->toArray();
        $this->assertArrayNotHasKey('status', $before);

        $add = function ($columns) {
            $columns[] = 'status';
            return $columns;
        };
        add_filter('fluent_cart/reviews_allowed_selects', $add);
        try {
            $after = ReviewFilter::make($args)->paginate()->items()[0]->toArray();
        } finally {
            remove_filter('fluent_cart/reviews_allowed_selects', $add);
        }

        $this->assertSame('approved', $after['status']);
    }
}
