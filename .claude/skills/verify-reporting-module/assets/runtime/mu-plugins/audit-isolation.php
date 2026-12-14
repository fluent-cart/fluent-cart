<?php
// The audit clone sends no mail, makes no outbound HTTP calls, and runs no background queue.
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', function () {
    return new WP_Error('audit_offline', 'Outbound requests are disabled in the report audit clone');
}, 1);
add_filter('action_scheduler_allow_async_request_runner', '__return_false');
