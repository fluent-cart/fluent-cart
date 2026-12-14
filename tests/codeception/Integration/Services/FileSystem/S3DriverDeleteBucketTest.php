<?php

namespace Tests\Integration\Services\FileSystem;

use FluentCart\App\Models\Meta;
use FluentCart\App\Modules\StorageDrivers\S3\S3Settings;
use FluentCart\App\Services\FileSystem\Drivers\S3\S3Driver;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The store's S3 credentials may reach buckets the store never configured, so a
 * delete must only ever reach the configured bucket.
 */
class S3DriverDeleteBucketTest extends WPTestCase
{
    private const STORE_BUCKET = 'fct-store-bucket';
    private const SIBLING_BUCKET = 'fct-private-sibling-bucket';
    private const PATH = 'files/manual.pdf';

    private array $requests = [];

    public function setUp(): void
    {
        parent::setUp();

        S3Settings::$cachedSettings = null;
        fluent_cart_update_option('fluent_cart_storage_settings_s3', [
            'is_active'   => 'yes',
            'auth_method' => 'db',
            'access_key'  => 'AKIAFCTTESTACCESSKEY',
            'secret_key'  => 'fct-test-secret-key',
            'bucket'      => self::STORE_BUCKET,
            'region'      => 'us-east-1',
        ]);
        S3Settings::$cachedSettings = null;

        Meta::query()->where('meta_key', 'fct_s3_region')->delete();
        Meta::query()->create([
            'meta_key'   => 'fct_s3_region',
            'meta_value' => [
                self::STORE_BUCKET   => 'us-east-1',
                self::SIBLING_BUCKET => 'us-east-1',
            ],
        ]);

        $this->requests = [];
        add_filter('pre_http_request', function ($pre, $args, $url) {
            $this->requests[] = ['method' => $args['method'] ?? 'GET', 'url' => $url];
            return ['headers' => [], 'body' => '', 'response' => ['code' => 204, 'message' => 'No Content']];
        }, 10, 3);
    }

    public function tearDown(): void
    {
        remove_all_filters('pre_http_request');
        S3Settings::$cachedSettings = null;

        parent::tearDown();
    }

    public function test_delete_refuses_a_bucket_the_store_did_not_configure(): void
    {
        $result = (new S3Driver())->deleteFile(self::PATH, self::SIBLING_BUCKET);

        $this->assertWPError($result);
        $this->assertSame([], $this->requests, 'no request may reach S3 for a bucket the store did not configure');
    }

    public function test_delete_after_a_foreign_bucket_download_targets_the_configured_bucket(): void
    {
        $driver = new S3Driver();
        $driver->getSignedDownloadUrl(self::PATH, self::SIBLING_BUCKET);

        $driver->deleteFile(self::PATH);

        $this->assertSame([[
            'method' => 'DELETE',
            'url'    => 'https://' . self::STORE_BUCKET . '.s3.us-east-1.amazonaws.com/' . self::PATH,
        ]], $this->requests);
    }
}
