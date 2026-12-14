<?php

namespace FluentCart\Api;

use FluentCart\Framework\Support\Arr;

class ModuleSettings
{

    const MODULE_SETTINGS_OPTION = 'fluent_cart_modules_settings';

    public static function isActive($moduleName = '')
    {
        $allSettings = self::getAllSettings();

        return Arr::get($allSettings, $moduleName . '.active') === 'yes';
    }

    public static function fileds()
    {
        return apply_filters('fluent_cart/module_setting/fields', [], []);
    }

    public static function saveSettings(array $data)
    {
        return update_option(static::MODULE_SETTINGS_OPTION, $data, true);
    }

    public static function getAllSettings($cached = true)
    {
        static $settings;
        if (isset($settings) && $cached) {
            return $settings;
        }

        $savedSettings = get_option(static::MODULE_SETTINGS_OPTION, []);

        if (!$savedSettings || !is_array($savedSettings)) {
            $savedSettings = [];
        }

        $defaults = apply_filters('fluent_cart/module_setting/default_values', [], []);

        foreach ($defaults as $key => $value) {
            if (!isset($savedSettings[$key])) {
                $savedSettings[$key] = $value;
            } else {
                $savedSettings[$key] = wp_parse_args(Arr::get($savedSettings, $key, []), $value);
            }
        }

        $settings = $savedSettings;

        return $settings;
    }

    /**
     * Every staff role loads the admin bootstrap, so it carries only what the admin JS
     * reads. Credentials stay behind the is_super_admin settings/modules route.
     */
    public static function getAdminAppSettings(): array
    {
        $extraKeys = [
            'reviews'          => ['enable_star_rating', 'star_rating_required', 'show_verified_badge', 'enable_photo_reviews'],
            'stock_management' => ['enable_advanced_inventory'],
        ];

        $adminSettings = [];
        foreach (static::getAllSettings() as $module => $values) {
            if (!is_array($values)) {
                continue;
            }
            $adminSettings[$module] = Arr::only($values, array_merge(['active'], Arr::get($extraKeys, $module, [])));
        }

        return $adminSettings;
    }

    public static function getSettings($key = null)
    {
        $settings = static::getAllSettings();
        if ($key) {
            return Arr::get($settings, $key);
        }

        return $settings;
    }

    public static function validKeys(): array
    {
        return array_keys(static::fileds());
    }

}
