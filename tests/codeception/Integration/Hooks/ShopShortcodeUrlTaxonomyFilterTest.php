<?php

namespace Tests\Integration\Hooks;

use FluentCart\App\App;
use FluentCart\App\Hooks\Handlers\ShortCodes\ShopAppHandler;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * A category or brand in the URL (reload, Back, a shared link) must not
 * replace the filter settings, so "Show empty" off still hides empty terms.
 */
class ShopShortcodeUrlTaxonomyFilterTest extends WPTestCase
{
    /** @var int */
    private $fullCategoryId;

    /** @var string */
    private $emptyCategoryName;

    /** @var int */
    private $fullBrandId;

    /** @var string */
    private $emptyBrandName;

    public function setUp(): void
    {
        parent::setUp();

        $this->fullCategoryId = (int) wp_insert_term('Url Filter Shoes', 'product-categories')['term_id'];
        $this->emptyCategoryName = 'Url Filter Empty Category ' . uniqid();
        wp_insert_term($this->emptyCategoryName, 'product-categories');

        $this->fullBrandId = (int) wp_insert_term('Url Filter Acme', 'product-brands')['term_id'];
        $this->emptyBrandName = 'Url Filter Empty Brand ' . uniqid();
        wp_insert_term($this->emptyBrandName, 'product-brands');

        $productId = (int) (new ProductFactory())->create(['post_title' => 'Url Filter Product'])->ID;
        wp_set_object_terms($productId, [$this->fullCategoryId], 'product-categories');
        wp_set_object_terms($productId, [$this->fullBrandId], 'product-brands');
    }

    public function tearDown(): void
    {
        App::request()->set('filters', null);
        parent::tearDown();
    }

    private function render(array $urlFilters): string
    {
        App::request()->set('filters', $urlFilters);

        $settings = [
            'enabled'     => true,
            'filter_type' => 'options',
            'is_meta'     => true,
            'multiple'    => false,
            'show_empty'  => false,
        ];

        return (new ShopAppHandler())->handelShortcodeCall([
            'enable_filter'  => true,
            'custom_filters' => ['enabled' => true, 'taxonomies' => ['product-categories', 'product-brands']],
            'filters'        => [
                'enabled'            => true,
                'product-categories' => $settings + ['label' => 'Shop by category'],
                'product-brands'     => $settings + ['label' => 'Shop by brand'],
            ],
        ]);
    }

    public function test_show_empty_off_hides_empty_terms_without_url_filters(): void
    {
        $output = $this->render([]);

        $this->assertStringNotContainsString($this->emptyCategoryName, $output);
        $this->assertStringNotContainsString($this->emptyBrandName, $output);
    }

    public function test_a_category_in_the_url_keeps_show_empty_off(): void
    {
        $output = $this->render(['product-categories' => (string) $this->fullCategoryId]);

        $this->assertStringNotContainsString($this->emptyCategoryName, $output);
        $this->assertStringContainsString('Url Filter Product', $output);
    }

    public function test_a_brand_in_the_url_keeps_show_empty_off(): void
    {
        $output = $this->render(['product-brands' => [(string) $this->fullBrandId]]);

        $this->assertStringNotContainsString($this->emptyBrandName, $output);
        $this->assertStringContainsString('Url Filter Product', $output);
    }

    public function test_a_category_in_the_url_still_filters_the_products(): void
    {
        $otherCategoryId = (int) wp_insert_term('Url Filter Other', 'product-categories')['term_id'];
        $otherProductId = (int) (new ProductFactory())->create(['post_title' => 'Url Filter Other Product'])->ID;
        wp_set_object_terms($otherProductId, [$otherCategoryId], 'product-categories');

        $output = $this->render(['product-categories' => (string) $otherCategoryId]);

        $this->assertStringContainsString('Url Filter Other Product', $output);
        $this->assertStringNotContainsString('Url Filter Product<', $output);
    }
}
