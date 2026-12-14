<?php

namespace Tests\Integration\Hooks;

use FluentCart\App\Hooks\Handlers\AddonVersionHandler;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * An add-on package that declares "FluentCart requires at least" above the
 * running core is refused while it is being installed or updated.
 */
class AddonVersionHandlerTest extends WPTestCase
{
    private $dirs = [];

    private $trees = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            array_map('unlink', (array) glob($dir . '/*'));
            rmdir($dir);
        }

        if ($this->trees) {
            // A refused package stays unpacked in wp-content/upgrade, as with any refusal at upgrader_source_selection.
            $unpacked = (array) glob(WP_CONTENT_DIR . '/upgrade/fct-test-addon-*', GLOB_ONLYDIR);
            foreach (array_merge($this->trees, $unpacked) as $path) {
                (new \WP_Filesystem_Direct(null))->delete($path, true);
            }
        }
        wp_clean_plugins_cache(false);

        parent::tearDown();
    }

    private function runUpgrader($method, $package, $args = [])
    {
        $skin = new \Automatic_Upgrader_Skin();
        (new \Plugin_Upgrader($skin))->$method($package, $args);

        return $skin->result;
    }

    private function loadUpgrader()
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        WP_Filesystem();

        // upgrader_process_complete runs a WordPress.org update check.
        add_filter('pre_http_request', function ($response, $args, $url) {
            if (strpos($url, 'api.wordpress.org') === false) {
                return $response;
            }

            return ['headers' => [], 'body' => '{"plugins":[],"themes":[],"translations":[],"no_update":[]}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
        }, 10, 3);
    }

    private function pluginSource($version, $requires = '')
    {
        $source = "<?php\n/**\n * Plugin Name: Test Addon\n * Version: " . $version . "\n";
        if ($requires) {
            $source .= ' * FluentCart requires at least: ' . $requires . "\n";
        }

        return $source . " */\n";
    }

    /**
     * Installed copy at 1.0.0 in the plugins folder and a 2.0.0 zip that needs FluentCart 999.
     */
    private function installedAddonAndRefusedZip()
    {
        $slug = 'fct-test-addon-' . strtolower(wp_generate_password(8, false));
        $basename = $slug . '/' . $slug . '.php';

        mkdir(WP_PLUGIN_DIR . '/' . $slug);
        $this->trees[] = WP_PLUGIN_DIR . '/' . $slug;
        file_put_contents(WP_PLUGIN_DIR . '/' . $basename, $this->pluginSource('1.0.0'));
        wp_clean_plugins_cache(false);

        $zipFile = trailingslashit(get_temp_dir()) . $slug . '.zip';
        $this->trees[] = $zipFile;
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE);
        $zip->addFromString($basename, $this->pluginSource('2.0.0', '999.0.0'));
        $zip->close();

        return [$basename, $zipFile];
    }

    private function offerUpdate($basename, $zipFile)
    {
        add_filter('site_transient_update_plugins', function () use ($basename, $zipFile) {
            return (object) [
                'last_checked' => time(),
                'checked'      => [$basename => '1.0.0'],
                'response'     => [$basename => (object) [
                    'slug'        => dirname($basename),
                    'plugin'      => $basename,
                    'new_version' => '2.0.0',
                    'package'     => $zipFile,
                ]],
            ];
        });
    }

    private function installedVersion($basename)
    {
        return get_file_data(WP_PLUGIN_DIR . '/' . $basename, ['version' => 'Version'])['version'];
    }

    private function package(array $headers)
    {
        $dir = trailingslashit(get_temp_dir()) . 'fct-addon-' . wp_generate_password(8, false);
        mkdir($dir);
        $this->dirs[] = $dir;

        file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");

        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= ' * ' . $name . ': ' . $value . "\n";
        }
        file_put_contents($dir . '/test-addon.php', "<?php\n/**\n" . $lines . " */\n");

        return $dir . '/';
    }

    public function test_refuses_package_needing_newer_fluentcart()
    {
        $source = $this->package([
            'Plugin Name'                  => 'Test Addon',
            'Version'                      => '1.3.4',
            'FluentCart requires at least' => '999.0.0',
        ]);

        $result = apply_filters('upgrader_source_selection', $source, $source, null, []);

        $this->assertWPError($result);
        $this->assertSame('fluent_cart_version_required', $result->get_error_code());
        $this->assertSame(
            'Test Addon 1.3.4 requires FluentCart 999.0.0 or newer. You have ' . FLUENTCART_VERSION . '. Update FluentCart first.',
            $result->get_error_message()
        );
    }

    public function test_accepts_package_when_fluentcart_meets_requirement()
    {
        foreach (['0.0.1', FLUENTCART_VERSION] as $requires) {
            $source = $this->package([
                'Plugin Name'                  => 'Test Addon',
                'FluentCart requires at least' => $requires,
            ]);

            $this->assertSame($source, (new AddonVersionHandler())->checkRequiredVersion($source));
        }
    }

    public function test_ignores_package_without_header()
    {
        $source = $this->package(['Plugin Name' => 'Other Plugin', 'Requires Plugins' => 'fluent-cart']);

        $this->assertSame($source, (new AddonVersionHandler())->checkRequiredVersion($source));
    }

    public function test_refuses_package_when_a_later_plugin_file_needs_newer_fluentcart()
    {
        $source = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);
        file_put_contents($source . 'a-loader.php', "<?php\n/**\n * Plugin Name: Loader\n */\n");

        $result = (new AddonVersionHandler())->checkRequiredVersion($source);

        $this->assertWPError($result);
        $this->assertStringStartsWith('Test Addon', $result->get_error_message());
    }

    public function test_refused_update_reactivates_plugin_deactivated_before_install()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $basename = 'fluent-cart/fluent-cart.php';
        $this->assertTrue(is_plugin_active($basename));

        $handler = new AddonVersionHandler();
        $hookExtra = ['plugin' => $basename, 'type' => 'plugin', 'action' => 'update'];
        $handler->rememberActiveState(true, $hookExtra);
        deactivate_plugins($basename, true);

        $source = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);
        $result = $handler->checkRequiredVersion($source, $source, null, $hookExtra);

        $this->assertWPError($result);
        $this->assertTrue(is_plugin_active($basename));
    }

    public function test_reports_when_the_old_version_cannot_be_reactivated()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $basename = 'fct-missing-addon/fct-missing-addon.php';
        update_option('active_plugins', array_merge(get_option('active_plugins', []), [$basename]));

        $handler = new AddonVersionHandler();
        $hookExtra = ['plugin' => $basename, 'type' => 'plugin', 'action' => 'update'];
        $handler->rememberActiveState(true, $hookExtra);
        deactivate_plugins($basename, true);

        $source = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);
        $result = $handler->checkRequiredVersion($source, $source, null, $hookExtra);

        $this->assertWPError($result);
        $this->assertStringContainsString('The installed version could not be reactivated: ', $result->get_error_message());
    }

    public function test_checks_plugin_install_through_base_upgrader()
    {
        $this->loadUpgrader();
        $source = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);

        $result = (new AddonVersionHandler())->checkRequiredVersion($source, $source, new \WP_Upgrader(new \Automatic_Upgrader_Skin()), ['type' => 'plugin', 'action' => 'install']);

        $this->assertWPError($result);
    }

    public function test_ignores_theme_packages()
    {
        $this->loadUpgrader();
        $source = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);

        $result = (new AddonVersionHandler())->checkRequiredVersion($source, $source, new \Theme_Upgrader(new \Automatic_Upgrader_Skin()), ['theme' => 'twentytwentyfive']);

        $this->assertSame($source, $result);
    }

    public function test_reads_package_through_filesystem_api_when_not_local()
    {
        global $wp_filesystem;
        $this->loadUpgrader();

        $real = $this->package(['Plugin Name' => 'Test Addon', 'FluentCart requires at least' => '999.0.0']);
        $remote = new class(null) extends \WP_Filesystem_Direct {
            public $root = '';

            public function wp_content_dir()
            {
                return '/remote/wp-content/';
            }

            public function dirlist($path, $include_hidden = true, $recursive = false)
            {
                return parent::dirlist(str_replace('/remote/', $this->root, $path), $include_hidden, $recursive);
            }

            public function get_contents($file)
            {
                return parent::get_contents(str_replace('/remote/', $this->root, $file));
            }
        };
        $remote->root = trailingslashit(dirname($real));

        $previous = $wp_filesystem;
        $wp_filesystem = $remote;
        try {
            $result = (new AddonVersionHandler())->checkRequiredVersion('/remote/' . basename($real) . '/');
        } finally {
            $wp_filesystem = $previous;
        }

        $this->assertWPError($result);
        $this->assertStringStartsWith('Test Addon', $result->get_error_message());
    }

    public function test_plugin_upgrader_refuses_fresh_install()
    {
        $this->loadUpgrader();
        list($basename, $zipFile) = $this->installedAddonAndRefusedZip();
        (new \WP_Filesystem_Direct(null))->delete(WP_PLUGIN_DIR . '/' . dirname($basename), true);

        $result = $this->runUpgrader('install', $zipFile);

        $this->assertWPError($result);
        $this->assertSame('fluent_cart_version_required', $result->get_error_code());
        $this->assertFileDoesNotExist(WP_PLUGIN_DIR . '/' . $basename);
    }

    public function test_plugin_upgrader_refuses_zip_replacement_and_keeps_old_files()
    {
        $this->loadUpgrader();
        list($basename, $zipFile) = $this->installedAddonAndRefusedZip();

        $result = $this->runUpgrader('install', $zipFile, ['overwrite_package' => true]);

        $this->assertWPError($result);
        $this->assertSame('fluent_cart_version_required', $result->get_error_code());
        $this->assertSame('1.0.0', $this->installedVersion($basename));
    }

    public function test_plugin_upgrader_refuses_update_and_keeps_old_version_active()
    {
        $this->loadUpgrader();
        list($basename, $zipFile) = $this->installedAddonAndRefusedZip();
        $this->assertNull(activate_plugin($basename, '', false, true));
        $this->offerUpdate($basename, $zipFile);

        $result = $this->runUpgrader('upgrade', $basename);

        $this->assertWPError($result);
        $this->assertSame('fluent_cart_version_required', $result->get_error_code());
        $this->assertSame('1.0.0', $this->installedVersion($basename));
        $this->assertTrue(is_plugin_active($basename));
    }

    public function test_plugin_upgrader_refuses_bulk_update_and_keeps_old_version_active()
    {
        $this->loadUpgrader();
        list($basename, $zipFile) = $this->installedAddonAndRefusedZip();
        $this->assertNull(activate_plugin($basename, '', false, true));
        $this->offerUpdate($basename, $zipFile);

        $results = (new \Plugin_Upgrader(new \Automatic_Upgrader_Skin()))->bulk_upgrade([$basename]);

        $this->assertWPError($results[$basename]);
        $this->assertSame('fluent_cart_version_required', $results[$basename]->get_error_code());
        $this->assertSame('1.0.0', $this->installedVersion($basename));
        $this->assertTrue(is_plugin_active($basename));
    }

    public function test_passes_earlier_error_through()
    {
        $error = new \WP_Error('earlier', 'Earlier failure');

        $this->assertSame($error, (new AddonVersionHandler())->checkRequiredVersion($error));
    }
}
