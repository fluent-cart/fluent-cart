<?php

namespace FluentCart\App\Services;

use FluentCart\App\App;
use FluentCart\App\Models\OrderMeta;
use FluentCart\App\Services\FileSystem\StoragePath;
use FluentCart\Framework\Support\Arr;

/**
 * Deletes checkout field uploads with their order, and daily sweeps old uploads that no order kept.
 */
class CheckoutFieldFileCleanup
{
    const RUN_CAP = 500;

    const CURSOR_OPTION = '_fluent_cart_checkout_files_sweep_cursor';

    // Relative paths of the orders being deleted, read before their meta goes.
    private static $pending = [];

    public function register(): void
    {
        add_action('fluent_cart/order_before_delete', [self::class, 'collectOrderFiles']);
        add_action('fluent_cart/order_deleted', [self::class, 'deleteCollected']);
        add_action('fluent_cart/renewal_order_deleted', [self::class, 'deleteCollected']);
        add_action('fluent_cart/scheduler/daily_tasks', [self::class, 'runDaily']);
    }

    public static function collectOrderFiles($data): void
    {
        $order = Arr::get($data, 'order');
        if (!$order) {
            return;
        }

        $ids = array_filter((array) Arr::get($data, 'connected_order_ids')) ?: [$order->id];
        $metas = OrderMeta::query()->whereIn('order_id', $ids)->where('meta_key', 'custom_fields_data')->get();

        $files = [];
        foreach ($metas as $meta) {
            foreach ((array) $meta->meta_value as $answer) {
                if (is_array($answer) && Arr::get($answer, 'type') === 'file') {
                    foreach ((array) Arr::get($answer, 'value') as $entry) {
                        if (is_array($entry) && is_string(Arr::get($entry, 'file'))) {
                            $files[] = $entry['file'];
                        }
                    }
                }
            }
        }

        if ($files) {
            self::$pending[$order->id] = $files;
        }
    }

    // After the delete commits, so a rolled back delete keeps its files.
    public static function deleteCollected($data): void
    {
        $order = Arr::get($data, 'order');
        if (!$order || empty(self::$pending[$order->id])) {
            return;
        }

        $files = self::$pending[$order->id];
        unset(self::$pending[$order->id]);
        self::deleteFiles($files);
    }

    /**
     * Deletes stored uploads by their path inside the upload folder, unless another order still lists them.
     * A path that leaves the folder or is not a stored upload name is skipped.
     */
    public static function deleteFiles(array $relativePaths): void
    {
        $top = CheckoutCustomFieldService::getUploadDir()['path'];
        $paths = [];
        foreach ($relativePaths as $file) {
            $path = StoragePath::contain($top, $file);
            if ($path !== '' && preg_match(CheckoutCustomFieldService::STORED_FILE, basename($path)) && is_file($path)) {
                $paths[] = $path;
            }
        }

        self::deleteUnreferenced(array_unique($paths), false);
    }

    public static function runDaily(): void
    {
        self::sweep();
    }

    /**
     * Deletes uploads older than the grace period that no order lists, then empty folders. Looks at about
     * $cap files per run and goes on from the last cart folder next run.
     */
    public static function sweep(int $cap = self::RUN_CAP): void
    {
        $top = CheckoutCustomFieldService::getUploadDir()['path'];
        if (!is_dir($top)) {
            return;
        }

        $cursor = (string) get_option(self::CURSOR_OPTION, '');
        $cutoff = time() - self::getGraceDays() * DAY_IN_SECONDS;

        $old = [];
        $done = [];
        $next = '';
        $checked = 0;
        // scandir() sorts by name, so the cursor resumes where the last run stopped.
        foreach ((array) scandir($top) as $folder) {
            if (!is_string($folder) || $folder[0] === '.' || strcmp($folder, $cursor) <= 0 || !is_dir($top . $folder)) {
                continue;
            }
            if ($checked >= $cap) {
                $next = end($done);
                break;
            }

            foreach ((array) glob($top . $folder . '/*/*') as $path) {
                if (!is_string($path) || !preg_match(CheckoutCustomFieldService::STORED_FILE, basename($path))) {
                    continue;
                }
                $checked++;
                if (is_file($path) && filemtime($path) < $cutoff) {
                    $old[] = $path;
                }
            }
            $done[] = $folder;
        }

        update_option(self::CURSOR_OPTION, (string) $next, false);

        self::deleteUnreferenced($old, true);

        foreach ($done as $folder) {
            foreach ((array) glob($top . $folder . '/*', GLOB_ONLYDIR) as $dir) {
                self::removeEmptyFolders($dir);
            }
            self::removeEmptyFolders($top . $folder);
        }
    }

    /**
     * Grace before an unlisted upload is deleted: carts are deleted after old_carts_days without an update
     * (DailyScheduler), and a deleted cart can no longer check out. A week more covers a late last update.
     * shortcut: counted from the upload time, not the cart's last update, so a cart kept alive past the
     * grace loses its files and the shopper uploads again; check live carts if that is reported.
     */
    public static function getGraceDays(): int
    {
        return max(1, (int) apply_filters('fluent_cart/cleanup/old_carts_days', 30)) + 7;
    }

    // $scan reads all the meta once (a sweep); otherwise a LIKE lookup per 50 files (one order's files).
    private static function deleteUnreferenced(array $paths, bool $scan): void
    {
        if (!$paths) {
            return;
        }

        $referenced = $scan ? self::scanReferenced(array_map([self::class, 'getKey'], $paths)) : [];
        foreach (array_chunk($paths, 50) as $chunk) {
            $referenced = $scan ? $referenced : self::getReferenced($chunk);
            foreach ($chunk as $path) {
                if (!isset($referenced[self::getKey($path)])) {
                    wp_delete_file($path);
                    self::removeEmptyFolders(dirname($path));
                }
            }
        }
    }

    /**
     * Keys that any order's answers list, from one pass over the meta rows in id order. A LIKE per key
     * would scan the unindexed meta_value once per batch.
     *
     * @return array key => true
     */
    private static function scanReferenced(array $keys): array
    {
        $referenced = [];
        $last = 0;
        do {
            $rows = App::db()->table('fct_order_meta')
                ->select('id', 'meta_value')
                ->where('meta_key', 'custom_fields_data')
                ->where('id', '>', $last)
                ->orderBy('id')
                ->limit(500)
                ->get();

            foreach ($rows as $row) {
                $last = $row->id;
                foreach ($keys as $key) {
                    if (strpos((string) $row->meta_value, $key) !== false) {
                        $referenced[$key] = true;
                    }
                }
            }
        } while (count($rows) === 500);

        return $referenced;
    }

    /**
     * Keys of these uploads that any order's answers list, in one query.
     *
     * @return array key => true
     */
    private static function getReferenced(array $paths): array
    {
        $keys = array_map([self::class, 'getKey'], $paths);
        if (!$keys) {
            return [];
        }

        // Keys are letters, digits and a dash, so they are safe inside LIKE.
        $values = App::db()->table('fct_order_meta')
            ->where('meta_key', 'custom_fields_data')
            ->where(function ($query) use ($keys) {
                foreach ($keys as $key) {
                    $query->orWhere('meta_value', 'LIKE', '%' . $key . '%');
                }
            })
            ->pluck('meta_value');

        $referenced = [];
        foreach ($values as $value) {
            foreach ($keys as $key) {
                if (strpos((string) $value, $key) !== false) {
                    $referenced[$key] = true;
                }
            }
        }

        return $referenced;
    }

    // The random "<id>-<secret>-" start of a stored name, unique to one upload.
    private static function getKey(string $path): string
    {
        return substr(basename($path), 0, 66);
    }

    // Removes $dir and its parents while they hold only index.php; never the top folder.
    private static function removeEmptyFolders(string $dir): void
    {
        $top = realpath(CheckoutCustomFieldService::getUploadDir()['path']);
        for ($dir = realpath($dir); $top && $dir && strpos($dir, $top . DIRECTORY_SEPARATOR) === 0; $dir = dirname($dir)) {
            if (array_diff((array) scandir($dir), ['.', '..', 'index.php'])) {
                return;
            }
            wp_delete_file($dir . '/index.php');
            if (!rmdir($dir)) {
                return;
            }
        }
    }
}
