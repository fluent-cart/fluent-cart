<?php
/**
 * Every staff role loads the admin page, so its bootstrap data must not carry module credentials.
 * Full module settings stay behind the is_super_admin settings/modules route.
 */

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Hooks\Handlers\MenuHandler;

return [
    [
        'id'            => 'admin-bootstrap-module-secrets',
        'name'          => 'The admin bootstrap carries module flags but no Turnstile secret key',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () {
            $secret = 'fct-test-' . FcTest::uniq() . '-secret';
            $stored = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, []);
            $settings = function () use ($stored, $secret) {
                $value = is_array($stored) ? $stored : [];
                $value['turnstile'] = ['active' => 'yes', 'site_key' => 'fct-test-site-key', 'secret_key' => $secret];
                $value['reviews']['active'] = 'yes';
                return $value;
            };
            $captured = null;
            $capture = function ($data) use (&$captured) {
                $captured = $data;
                return $data;
            };
            $previous = get_current_user_id();

            add_filter('pre_option_' . ModuleSettings::MODULE_SETTINGS_OPTION, $settings);
            add_filter('fluent_cart/admin_app_data', $capture, PHP_INT_MAX);
            try {
                ModuleSettings::getAllSettings(false);
                wp_set_current_user(1);
                (new MenuHandler())->enqueueAssets();
            } finally {
                remove_filter('pre_option_' . ModuleSettings::MODULE_SETTINGS_OPTION, $settings);
                remove_filter('fluent_cart/admin_app_data', $capture, PHP_INT_MAX);
                ModuleSettings::getAllSettings(false);
                wp_set_current_user($previous);
            }

            FcTest::assert(is_array($captured), 'enqueueAssets() built the admin bootstrap');
            FcTest::assert(strpos(wp_json_encode($captured), $secret) === false, 'The Turnstile secret key is not in the admin bootstrap');
            FcTest::assertSame('yes', $captured['modules_settings']['turnstile']['active'], 'The Turnstile on/off flag still reaches the admin JS');
            FcTest::assertSame('yes', $captured['modules_settings']['reviews']['active'], 'The reviews flag the Reviews route reads still reaches the admin JS');
        },
    ],
];
