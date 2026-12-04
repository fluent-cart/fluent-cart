<?php

namespace Tests\Integration\Services;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Services\ProductReviewService;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * A non-positive ID (0, from an invalid block ID) must answer "not enabled", not throw from the
 * bool return type. Only 0 reproduced the 500; a negative ID was wrongly reported as enabled.
 */
class ReviewEnabledForInvalidIdTest extends WPTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        ModuleSettings::saveSettings(['reviews' => ['active' => 'yes']]);
        ModuleSettings::getAllSettings(false);
        ProductReviewService::resetRuntimeCache();
    }

    public function tearDown(): void
    {
        ProductReviewService::resetRuntimeCache();
        parent::tearDown();
    }

    public function test_zero_id_is_not_enabled_without_an_error()
    {
        $this->assertFalse(ProductReviewService::isReviewEnabledForProduct(0));
    }

    public function test_negative_id_is_not_enabled()
    {
        $this->assertFalse(ProductReviewService::isReviewEnabledForProduct(-5));
    }
}
