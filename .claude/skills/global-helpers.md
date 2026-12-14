# Global Helpers

Defined in `boot/globals.php`, available everywhere without an import. Read the source for full bodies; signatures + purpose below.

`fluentCart($module = false)` — App container (`\FluentCart\App\App::getInstance()`).
`fluentCartUtil()` — Utility helper (singleton `FluentCartUtilHelper`).
`fluent_cart_api()` — General API singleton (`FluentCartGeneralApi`).

`fluent_cart_get_option($key, $default = false, $cache = true)` — Read from `fct_meta` where `object_type='option'`. Static-cached.
`fluent_cart_update_option($key, $value)` — Upsert into `fct_meta`. Resets the cache.

`fluent_cart_add_log($title, $content, $status = 'info', $otherInfo = [])` — Write to activity log via `ActivityResource`. `$otherInfo` may set `module_name` (order/product/productVariation/user/coupon/subscription), `module_id`, `user_id`, or `trigger_admin_alert_email='yes'` to email the admin.
`fluent_cart_success_log($title, $content, $otherInfo = [])` — Convenience wrapper, status=success.
`fluent_cart_warning_log($title, $content, $otherInfo = [])` — status=warning.
`fluent_cart_error_log($title, $content, $otherInfo = [])` — status=error. **Only logs when `FLUENT_CART_DEV_MODE` is defined and truthy** — silent in production.

`fluent_cart_get_current_product()` — Returns the current `Product` model from `$GLOBALS['fct_product']`, or resolves from `get_post()` if it's a `fluent-products` CPT. `null` otherwise.

Conventions: status accepts `info|success|warning|error`. `module_type` auto-fills as `FluentCart\App\Models\{Ucfirst(module_name)}` when `module_name` is in the allowed list. Filter `fluent_cart/logs/allowed_models` extends the list.
