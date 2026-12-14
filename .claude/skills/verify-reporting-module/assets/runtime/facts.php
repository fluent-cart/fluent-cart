<?php
global $wpdb;
$settings = maybe_unserialize(get_option('fluent_cart_store_settings'));
$plugins = [];
if (!function_exists('get_plugins')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$installed = get_plugins();
foreach ((array) get_option('active_plugins') as $plugin) {
    $plugins[] = ['plugin' => $plugin, 'loaded' => isset($installed[$plugin]), 'version' => $installed[$plugin]['Version'] ?? null];
}
$columns = $wpdb->get_results($wpdb->prepare(
    'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME, ORDINAL_POSITION',
    $wpdb->esc_like($wpdb->prefix . 'fct_') . '%'
), ARRAY_N);
echo json_encode([
    'php' => PHP_VERSION,
    'database_server' => $wpdb->get_var('SELECT VERSION()'),
    'database_time_zone' => $wpdb->get_var('SELECT @@time_zone'),
    'database_system_time_zone' => $wpdb->get_var('SELECT @@system_time_zone'),
    'wordpress' => get_bloginfo('version'),
    'wp_db_version' => (int) get_option('db_version'),
    'timezone_string' => get_option('timezone_string'),
    'gmt_offset' => get_option('gmt_offset'),
    'wp_timezone' => wp_timezone_string(),
    'php_default_timezone' => date_default_timezone_get(),
    'store_currency' => is_array($settings) ? ($settings['currency'] ?? null) : null,
    'active_plugins' => $plugins,
    'free_only_filter' => function_exists('fc_audit_free_only') && fc_audit_free_only(),
    'fluent_cart_db_version' => get_option('_fluent_cart_db_version'),
    'fluent_cart_pro_db_version' => get_option('_fluentcart_pro_db_version'),
    'home' => home_url(),
    'table_prefix' => $wpdb->prefix,
    'fct_schema' => ['tables' => count(array_unique(array_column($columns, 0))), 'sha256' => hash('sha256', json_encode($columns))],
]);
