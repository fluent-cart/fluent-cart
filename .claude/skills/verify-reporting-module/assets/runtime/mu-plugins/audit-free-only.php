<?php
// Pro stays active in the stored option. A request with cookie fc_audit_free_only=1,
// or a process with env FC_AUDIT_FREE_ONLY=1, sees active_plugins without Pro, so
// WordPress never loads it. Must-use plugins load before regular plugins.

const FC_AUDIT_PRO_PLUGIN = 'fluent-cart-pro/fluent-cart-pro.php';

function fc_audit_free_only(): bool
{
    return getenv('FC_AUDIT_FREE_ONLY') === '1'
        || (isset($_COOKIE['fc_audit_free_only']) && $_COOKIE['fc_audit_free_only'] === '1');
}

if (fc_audit_free_only()) {
    add_filter('option_active_plugins', function ($plugins) {
        return array_values(array_diff((array) $plugins, [FC_AUDIT_PRO_PLUGIN]));
    }, 1);

    // A Free-only request must not persist Pro's removal into the stored option.
    add_filter('pre_update_option_active_plugins', function ($value) {
        global $wpdb;
        $stored = maybe_unserialize($wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins')
        ));
        if (is_array($stored) && in_array(FC_AUDIT_PRO_PLUGIN, $stored, true) && !in_array(FC_AUDIT_PRO_PLUGIN, (array) $value, true)) {
            $value = array_values(array_merge((array) $value, [FC_AUDIT_PRO_PLUGIN]));
        }
        return $value;
    }, 1);

    // send_headers fires only on front-end requests; admin, REST, and login need the header here.
    if (!headers_sent() && PHP_SAPI !== 'cli') {
        header('X-FC-Audit-Free-Only: 1');
    }
}
