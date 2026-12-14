<?php

namespace FluentCart\App\Hooks\Handlers;

use FluentCart\Framework\Support\Arr;

class AddonVersionHandler
{
    const HEADER = 'FluentCart requires at least';

    private $wasActive = [];

    public function register()
    {
        add_filter('upgrader_pre_install', [$this, 'rememberActiveState'], 9, 2);
        add_filter('upgrader_source_selection', [$this, 'checkRequiredVersion'], 10, 4);
    }

    /**
     * Plugin_Upgrader::upgrade() deactivates the plugin at priority 10 of this
     * filter, and does not reactivate it when the package is refused.
     */
    public function rememberActiveState($response, $hookExtra = [])
    {
        $plugin = is_array($hookExtra) ? (string) ($hookExtra['plugin'] ?? '') : '';
        if ($plugin && function_exists('is_plugin_active') && is_plugin_active($plugin)) {
            $this->wasActive[$plugin] = is_plugin_active_for_network($plugin);
        }

        return $response;
    }

    /**
     * Refuses an unpacked plugin package where any plugin file declares a higher
     * "FluentCart requires at least" than the installed core. Runs before WordPress
     * removes the installed copy, so a refused update keeps the old version.
     */
    public function checkRequiredVersion($source, $remoteSource = null, $upgrader = null, $hookExtra = [])
    {
        if (is_wp_error($source) || !is_string($source)) {
            return $source;
        }

        if ($upgrader && !$upgrader instanceof \Plugin_Upgrader && Arr::get($hookExtra, 'type') !== 'plugin') {
            return $source;
        }

        $plugin = null;
        foreach ($this->readPluginHeaders($source) as $data) {
            if (empty($data['name']) || empty($data['requires'])) {
                continue;
            }

            if (!$plugin || version_compare($data['requires'], $plugin['requires'], '>')) {
                $plugin = $data;
            }
        }

        if (!$plugin) {
            return $source;
        }

        $requires = sanitize_text_field($plugin['requires']);

        // FLUENTCART_VERSION is stale when core was updated earlier in this request (bulk or auto-update).
        $installed = get_file_data(FLUENTCART_PLUGIN_FILE_PATH, ['version' => 'Version']);
        $installed = $installed['version'] ? $installed['version'] : FLUENTCART_VERSION;

        $basename = is_array($hookExtra) ? (string) ($hookExtra['plugin'] ?? '') : '';
        $wasActive = isset($this->wasActive[$basename]);
        $networkWide = $wasActive && $this->wasActive[$basename];
        unset($this->wasActive[$basename]);

        if (version_compare($installed, $requires, '>=')) {
            return $source;
        }

        $message = sprintf(
            /* translators: 1: Add-on name, 2: Add-on version, 3: Required FluentCart version, 4: Installed FluentCart version */
            __('%1$s %2$s requires FluentCart %3$s or newer. You have %4$s. Update FluentCart first.', 'fluent-cart'),
            sanitize_text_field($plugin['name']),
            sanitize_text_field($plugin['version']),
            $requires,
            $installed
        );

        if ($wasActive && !is_plugin_active($basename)) {
            $restored = activate_plugin($basename, '', $networkWide, true);
            if (is_wp_error($restored)) {
                $message = sprintf(
                    /* translators: 1: Version error message, 2: Activation error message */
                    __('%1$s The installed version could not be reactivated: %2$s', 'fluent-cart'),
                    $message,
                    $restored->get_error_message()
                );
            }
        }

        return new \WP_Error('fluent_cart_version_required', $message);
    }

    /**
     * Headers of each top-level PHP file in the unpacked package. Reads through
     * WP_Filesystem when the package is not reachable as a local path (FTP, SSH).
     */
    private function readPluginHeaders($source)
    {
        global $wp_filesystem;

        $headers = [
            'name'     => 'Plugin Name',
            'version'  => 'Version',
            'requires' => self::HEADER,
        ];

        $directory = $source;
        if ($wp_filesystem && is_object($wp_filesystem)) {
            $directory = str_replace($wp_filesystem->wp_content_dir(), trailingslashit(WP_CONTENT_DIR), $source);
        }

        if (is_dir($directory)) {
            return array_map(function ($file) use ($headers) {
                return get_file_data($file, $headers);
            }, (array) glob(trailingslashit($directory) . '*.php'));
        }

        if (!$wp_filesystem || !is_object($wp_filesystem)) {
            return [];
        }

        $list = $wp_filesystem->dirlist($source);
        $found = [];
        foreach (is_array($list) ? $list : [] as $name => $entry) {
            if (Arr::get($entry, 'type') !== 'f' || substr($name, -4) !== '.php') {
                continue;
            }

            $content = substr((string) $wp_filesystem->get_contents(trailingslashit($source) . $name), 0, 8 * KB_IN_BYTES);
            $content = str_replace("\r", "\n", $content);
            $data = [];
            foreach ($headers as $key => $header) {
                $pattern = '/^(?:[ \t]*<\?(?:php)?)?[ \t\/*#@]*' . preg_quote($header, '/') . ':(.*)$/mi';
                $data[$key] = preg_match($pattern, $content, $match) && $match[1] ? _cleanup_header_comment($match[1]) : '';
            }
            $found[] = $data;
        }

        return $found;
    }
}
