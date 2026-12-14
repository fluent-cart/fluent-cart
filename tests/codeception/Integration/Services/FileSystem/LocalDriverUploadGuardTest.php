<?php

namespace Tests\Integration\Services\FileSystem;

use FluentCart\App\Services\FileSystem\Drivers\Local\LocalDriver;
use FluentCart\Framework\Http\Request\File;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * Paid files in the local storage folder must not be served by a direct URL.
 *
 * The folder had no deny rule and the stored name was `{name}.{ext}__fluent-cart__.{time()}.{ext}`,
 * so a guest could guess it from the product title and the feed's pubDate and skip every paid check.
 */
class LocalDriverUploadGuardTest extends WPTestCase
{
    private string $storageDir;

    private string $uploadedPath = '';

    private array $savedGuards = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->storageDir = wp_get_upload_dir()['basedir'] . '/fluent-cart';
        wp_mkdir_p($this->storageDir);

        // Move existing guard files aside so the upload must write them; tearDown puts them back.
        foreach (['.htaccess', 'index.php'] as $guard) {
            $path = $this->storageDir . '/' . $guard;
            if (file_exists($path)) {
                $this->savedGuards[$path] = file_get_contents($path);
                unlink($path);
            }
        }
    }

    public function tearDown(): void
    {
        if ($this->uploadedPath && file_exists($this->uploadedPath)) {
            unlink($this->uploadedPath);
        }

        foreach (['.htaccess', 'index.php'] as $guard) {
            $path = $this->storageDir . '/' . $guard;
            if (isset($this->savedGuards[$path])) {
                file_put_contents($path, $this->savedGuards[$path]);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function upload(): array
    {
        $tmp = wp_tempnam('fct-guard.txt');
        file_put_contents($tmp, 'PAID_CONTENT');
        $file = new File($tmp, 'paid-guide.txt', 'text/plain');

        $result = (new LocalDriver())->uploadFile($tmp, 'paid-guide.txt', $file);

        $this->assertIsArray($result, 'the upload must succeed');
        $this->uploadedPath = $this->storageDir . '/' . $result['path'];

        return $result;
    }

    public function test_upload_writes_a_deny_rule_and_index_into_the_storage_folder(): void
    {
        $this->upload();

        $this->assertFileExists($this->storageDir . '/.htaccess');
        $this->assertStringContainsString('Require all denied', file_get_contents($this->storageDir . '/.htaccess'));
        $this->assertFileExists($this->storageDir . '/index.php', 'an index.php stops directory listing');
    }

    public function test_uploaded_file_name_is_not_guessable_from_the_upload_time(): void
    {
        $result = $this->upload();

        $this->assertFileExists($this->uploadedPath);
        $this->assertDoesNotMatchRegularExpression('/__fluent-cart__\.\d+\.txt$/', $result['path']);
        $this->assertMatchesRegularExpression('/^paid-guide\.txt__fluent-cart__\.[A-Za-z0-9]{10}\.txt$/', $result['path']);
    }
}
