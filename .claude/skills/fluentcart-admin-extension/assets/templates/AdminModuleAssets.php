<?php

namespace MyPlugin\App\Hooks\Handlers;

/**
 * Puts this plugin's screens into FluentCart's admin app.
 *
 * Replace MY_PLUGIN_* constants, the handle, the module name, the permission
 * and the text domain. Call register() once the plugin has booted.
 */
class AdminModuleAssets
{
    // FLUENTCART_MODULE_API this plugin's bundle was built against.
    const MIN_MODULE_API = 1;

    const HANDLE = 'my_plugin_admin_my_feature';

    public function register(): void
    {
        if (!$this->coreSupportsModules()) {
            add_action('admin_notices', [$this, 'showCoreTooOldNotice']);
            return;
        }

        add_action('fluent_cart/loading_app', [$this, 'enqueue']);
        add_filter('fluent_cart/admin_translations', [$this, 'addTranslations'], 10, 2);
        add_filter('fluent_cart/global_admin_menu_items', [$this, 'addMenuItem'], 10, 2);
    }

    private function coreSupportsModules(): bool
    {
        return defined('FLUENTCART_MODULE_API') && FLUENTCART_MODULE_API >= static::MIN_MODULE_API;
    }

    public function enqueue(): void
    {
        $baseUrl = MY_PLUGIN_URL . 'assets/admin-modules/';

        wp_enqueue_style(static::HANDLE, $baseUrl . 'my-feature.css', [], MY_PLUGIN_VERSION);
        wp_enqueue_script(static::HANDLE, $baseUrl . 'my-feature.js', [], MY_PLUGIN_VERSION, true);

        add_filter('script_loader_tag', function ($tag, $handle) {
            if ($handle !== static::HANDLE) {
                return $tag;
            }

            return str_replace('<script ', '<script type="module" ', $tag);
        }, 10, 2);
    }

    public function addTranslations($translations, $args = [])
    {
        // Core wins for strings both maps have.
        return array_merge(require MY_PLUGIN_DIR . 'app/Services/admin-translation.php', (array)$translations);
    }

    public function addMenuItem($items, $args)
    {
        $baseUrl = isset($args['base_url']) ? $args['base_url'] : admin_url('admin.php?page=fluent-cart#/');

        $items['my_feature'] = [
            'label'      => __('My Feature', 'my-plugin'),
            'link'       => $baseUrl . 'my-feature',
            // Same slug as the route meta.permission and the read endpoints.
            'permission' => ['orders/view'],
        ];

        return $items;
    }

    public function showCoreTooOldNotice(): void
    {
        if (!current_user_can('update_plugins')) {
            return;
        }

        echo '<div class="notice notice-warning"><p>' . esc_html__('My Plugin needs a newer FluentCart. Update FluentCart to use its admin screens.', 'my-plugin') . '</p></div>';
    }
}
