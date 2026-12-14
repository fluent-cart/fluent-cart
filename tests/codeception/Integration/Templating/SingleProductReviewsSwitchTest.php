<?php

namespace Tests\Integration\Templating;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Modules\Templating\TemplateActions;
use FluentCart\App\Services\ProductReviewService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * "Show Reviews In Single Page" turns off the reviews FluentCart appends to the
 * product page. A Product Reviews block the merchant placed is not that section.
 */
class SingleProductReviewsSwitchTest extends WPTestCase
{
    private $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $modules = ModuleSettings::getAllSettings();
        $modules['reviews']['active'] = 'yes';
        $modules['reviews']['reviews_enabled'] = 'yes';
        ModuleSettings::saveSettings($modules);
        ModuleSettings::getAllSettings(false);
        ProductReviewService::resetRuntimeCache();

        $this->productId = (int) (new ProductFactory())->create([
            'post_title'   => 'ReviewSwitch ' . wp_generate_password(6, false),
            'post_status'  => 'publish',
            'post_content' => '<p>Description</p>',
        ])->ID;
        $this->go_to(get_permalink($this->productId));
        $GLOBALS['post'] = get_post($this->productId);

        add_filter('fluent_cart/single_product_page/show_reviews', '__return_false');
    }

    protected function tearDown(): void
    {
        remove_filter('fluent_cart/single_product_page/show_reviews', '__return_false');
        ProductReviewService::resetRuntimeCache();
        parent::tearDown();
    }

    public function test_switching_reviews_off_removes_the_appended_reviews_section(): void
    {
        // Called directly: a block theme never hooks the append.
        ob_start();
        (new TemplateActions())->renderProductReviews($this->productId);
        $appended = ob_get_clean();

        $this->assertStringNotContainsString('fct-product-reviews-section', $appended, 'no appended reviews section');
    }

    public function test_switching_reviews_on_appends_the_reviews_section(): void
    {
        remove_filter('fluent_cart/single_product_page/show_reviews', '__return_false');

        ob_start();
        (new TemplateActions())->renderProductReviews($this->productId);
        $appended = ob_get_clean();

        $this->assertStringContainsString('fct-product-reviews-section', $appended, 'the appended reviews section renders');
    }

    public function test_a_placed_product_reviews_block_renders_with_the_switch_off(): void
    {
        $this->assertTrue(is_singular('fluent-products'), 'the product page is the current query');

        $html = do_blocks(
            '<!-- wp:fluent-cart/product-reviews -->'
            . '<!-- wp:fluent-cart/product-review-summary-group -->'
            . '<!-- wp:fluent-cart/product-review-summary /-->'
            . '<!-- wp:fluent-cart/write-a-review-button /-->'
            . '<!-- /wp:fluent-cart/product-review-summary-group -->'
            . '<!-- wp:fluent-cart/product-review-list /-->'
            . '<!-- /wp:fluent-cart/product-reviews -->'
        );

        $this->assertStringContainsString('fct-review-summary-block', $html, 'the rating summary renders');
        $this->assertStringContainsString('fct-reviews-summary-write-btn', $html, 'the Write a Review button renders');
        $this->assertStringContainsString('fct-product-reviews-section', $html, 'the review list renders');
    }
}
