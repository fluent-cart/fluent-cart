<?php

namespace Tests\Integration\Services;

use FluentCart\Api\Resource\OrderResource;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\App\Services\CheckoutFieldFileCleanup as Cleanup;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * Checkout field uploads go with their order, and the daily sweep deletes old uploads no order lists.
 */
class CheckoutFieldFileCleanupTest extends DatabaseTestCase
{
    private $base;

    public function setUp(): void
    {
        parent::setUp();
        // A private uploads base, so the sweep sees only this test's files.
        $this->base = sys_get_temp_dir() . '/fct-file-cleanup-' . wp_generate_password(8, false, false);
        wp_mkdir_p($this->base);
        add_filter('upload_dir', [$this, 'uploadDir']);
        delete_option(Cleanup::CURSOR_OPTION);
    }

    public function tearDown(): void
    {
        remove_filter('upload_dir', [$this, 'uploadDir']);
        delete_option(Cleanup::CURSOR_OPTION);
        $this->removeTree($this->base);
        parent::tearDown();
    }

    public function uploadDir($dirs)
    {
        $dirs['basedir'] = $this->base;

        return $dirs;
    }

    public function test_deleting_an_order_deletes_its_files_only(): void
    {
        $mine = $this->makeFile('cartA', 'upload');
        $minePdf = $this->makeFile('cartA', 'upload');
        $other = $this->makeFile('cartB', 'upload');
        $order = $this->makeOrder([$mine, $minePdf]);
        $this->makeOrder([$other]);

        $this->assertNotInstanceOf(\WP_Error::class, OrderResource::delete($order->id));

        $this->assertFileDoesNotExist($this->top() . $mine);
        $this->assertFileDoesNotExist($this->top() . $minePdf);
        $this->assertDirectoryDoesNotExist($this->top() . 'cartA', 'The emptied cart folder goes too.');
        $this->assertFileExists($this->top() . $other);
        $this->assertFileExists($this->top() . '.htaccess');
        $this->assertFileExists($this->top() . 'index.php');
    }

    // A renewal copies its parent's answers, so both list the same upload.
    public function test_deleting_an_order_keeps_a_file_another_order_lists(): void
    {
        $shared = $this->makeFile('cartA', 'upload');
        $renewal = $this->makeOrder([$shared]);
        $this->makeOrder([$shared]);

        $this->assertNotInstanceOf(\WP_Error::class, OrderResource::delete($renewal->id));

        $this->assertFileExists($this->top() . $shared);
    }

    public function test_a_crafted_path_deletes_nothing_outside_the_folder(): void
    {
        $outside = $this->base . '/' . str_repeat('a', 32) . '-' . str_repeat('b', 32) . '-victim.png';
        file_put_contents($outside, 'x');
        $guard = $this->makeFile('cartA', 'upload');

        Cleanup::deleteFiles([
            '../' . basename($outside),
            'cartA/../../' . basename($outside),
            $outside,
            'cartA/upload/index.php',
            '.htaccess',
        ]);

        $this->assertFileExists($outside);
        $this->assertFileExists($this->top() . 'cartA/upload/index.php');
        $this->assertFileExists($this->top() . '.htaccess');
        $this->assertFileExists($this->top() . $guard);
    }

    public function test_the_sweep_deletes_only_old_unlisted_files_and_empty_folders(): void
    {
        $old = $this->makeFile('cartA', 'upload', 60);
        $listed = $this->makeFile('cartB', 'upload', 60);
        $new = $this->makeFile('cartC', 'upload');
        $this->makeOrder([$listed], Status::ORDER_ON_HOLD);
        wp_mkdir_p($this->top() . 'cartD/upload');
        file_put_contents($this->top() . 'cartD/upload/index.php', '<?php');

        Cleanup::sweep();

        $this->assertFileDoesNotExist($this->top() . $old);
        $this->assertDirectoryDoesNotExist($this->top() . 'cartA');
        $this->assertDirectoryDoesNotExist($this->top() . 'cartD');
        $this->assertFileExists($this->top() . $listed);
        $this->assertFileExists($this->top() . $new);
        $this->assertFileExists($this->top() . '.htaccess');
        $this->assertFileExists($this->top() . 'index.php');
    }

    public function test_the_sweep_stops_at_its_cap_and_resumes_next_run(): void
    {
        $first = $this->makeFile('cartA', 'upload', 60);
        $second = $this->makeFile('cartB', 'upload', 60);
        $third = $this->makeFile('cartC', 'upload', 60);

        Cleanup::sweep(1);
        $this->assertFileDoesNotExist($this->top() . $first);
        $this->assertFileExists($this->top() . $second);
        $this->assertFileExists($this->top() . $third);

        Cleanup::sweep(1);
        $this->assertFileDoesNotExist($this->top() . $second);
        $this->assertFileExists($this->top() . $third);
    }

    public function test_the_sweep_is_a_no_op_without_the_folder(): void
    {
        Cleanup::sweep();

        $this->assertDirectoryDoesNotExist($this->top());
    }

    public function test_a_sweep_reads_the_order_meta_in_one_pass_whatever_the_batch_count(): void
    {
        $listed = $this->makeFile('cartA', 'upload', 60);
        $this->makeOrder([$listed], Status::ORDER_ON_HOLD);
        $old = [];
        for ($i = 0; $i < 60; $i++) {
            $old[] = $this->makeFile('cartB', 'upload', 60);
        }

        $queries = $this->countMetaQueries(function () {
            Cleanup::sweep();
        });

        $this->assertSame(1, $queries, 'More than 50 candidates still read the meta once.');
        $this->assertFileExists($this->top() . $listed);
        foreach ($old as $file) {
            $this->assertFileDoesNotExist($this->top() . $file);
        }
    }

    public function test_a_sweep_without_old_files_runs_no_meta_query(): void
    {
        $this->makeFile('cartA', 'upload');

        $queries = $this->countMetaQueries(function () {
            Cleanup::sweep();
        });

        $this->assertSame(0, $queries);
    }

    private function countMetaQueries(callable $run): int
    {
        $count = 0;
        $spy = function ($sql) use (&$count) {
            if (strpos($sql, 'fct_order_meta') !== false && strpos($sql, 'custom_fields_data') !== false) {
                $count++;
            }

            return $sql;
        };
        add_filter('query', $spy);
        $run();
        remove_filter('query', $spy);

        return $count;
    }

    private function top(): string
    {
        return Service::getUploadDir()['path'];
    }

    // A stored upload with the guard files I1 writes; $ageDays backdates it.
    private function makeFile(string $cart, string $field, int $ageDays = 0): string
    {
        $dir = $this->top() . $cart . '/' . $field;
        wp_mkdir_p($dir);
        file_put_contents($this->top() . '.htaccess', 'Require all denied');
        foreach ([$this->top(), $this->top() . $cart . '/', $dir . '/'] as $folder) {
            file_put_contents($folder . 'index.php', '<?php');
        }
        $name = wp_generate_password(32, false, false) . '-' . wp_generate_password(32, false, false) . '-photo.png';
        file_put_contents($dir . '/' . $name, 'x');
        if ($ageDays) {
            touch($dir . '/' . $name, time() - $ageDays * DAY_IN_SECONDS);
        }

        return $cart . '/' . $field . '/' . $name;
    }

    private function makeOrder(array $files, string $status = Status::ORDER_CANCELED): Order
    {
        $order = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'status'         => $status,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);
        $order->updateMeta('custom_fields_data', [
            'upload' => [
                'label' => 'Upload',
                'type'  => 'file',
                'value' => array_map(function ($file) {
                    return ['file' => $file, 'name' => 'photo.png', 'size' => 1];
                }, $files),
            ],
        ]);

        return $order;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            is_dir($path) ? $this->removeTree($path) : wp_delete_file($path);
        }
        rmdir($dir);
    }
}
