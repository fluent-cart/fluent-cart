---
name: coding-rules-requests
description: Active when editing FormRequest classes, app/Http/Requests/**, FluentMetaRequest, request rules() and sanitize() methods, request validation, sanitize_text_field, intval, sanitize_email, or any user-input handling code
---

# Request / Input Sanitization Rules

## ALWAYS
Cast/sanitize every param: `intval`, `absint`, `sanitize_text_field`, `sanitize_email`, `esc_url_raw`, `wp_kses_post`
Files: `finfo_open` server-side detect, pass detected MIME to `wp_handle_upload` — NEVER trust client-supplied MIME
Uploads: explicit MIME whitelist, NO SVG, per-product/user quotas, `array_slice` cap before processing
ANY user-submitted array (media_ids, IDs, items): `array_slice` capped BEFORE processing
Quota checks: re-verify count INSIDE the loop on each iteration, not just before
External API responses written into form fields (e.g. VIES company_name): sanitize before storing
New store-settings keys must be added to `FluentMetaRequest::sanitize()` — otherwise silently dropped
Request body keys match what controller's `$request->get(...)` reads
`FormData` field names match `$request->files()` keys
Scalar vs array distinction: `media_ids` and `media_ids[]` are different — pick one and stick with it

## NEVER
Anonymous/unauth uploads creating permanent WP media library entries
Storing block color attributes raw — they are CSS injection vectors, sanitize via allowlist
Lower-bound-less filters on price (`fluent_cart/cart/item_price`) — clamp to non-negative
`apply_filters` on cart `items_total` allowing arbitrary manipulation — recalculate from items
`intval()` on totals — permits negatives; use `max(0, intval(...))`
`json_encode($value, true)` — `true` is `JSON_HEX_TAG` not depth; use `json_encode($value)`
`intval` on a nullable foreign key — coerces null to 0; use closure `$v ? intval($v) : null`

## ADMIN-AJAX NONCE VERIFICATION
`admin-ajax.php` does NOT auto-verify nonces the way the REST API does. Any `wp_ajax_*` / `wp_ajax_nopriv_*` handler that performs state-changing operations must explicitly verify:
```php
$nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : '';
if (!wp_verify_nonce($nonce, 'fluentcart')) {
    wp_send_json(['message' => __('Invalid nonce', 'fluent-cart')], 403);
    return;
}
```
The JS client must create the nonce with the matching action: `wp_create_nonce('fluentcart')` and send it as `X-WP-Nonce`.

## CONDITIONAL FIELD VALIDATION
Fields that are conditionally required (gated by a checkbox/toggle) must be validated server-side with the same condition — client-side `required` is bypassed by a direct POST.

```php
// BAD — unconditionally validates a field that is only shown conditionally
if (SomeSchema::isFieldRequired('vat_number')) {
    // missing: field may only apply when the user opted in
}

// GOOD — mirrors the toggle condition from the frontend
$isEnabled = Arr::get($data, 'toggle_flag', 'no') === 'yes';
if ($isEnabled && SomeSchema::isFieldRequired('vat_number')) {
    if (empty(Arr::get($data, 'vat_number', ''))) {
        $errors['vat_number']['required'] = __('VAT number is required.', 'fluent-cart');
    }
}
```

## ENUM VALIDATION FOR STRING FLAGS
Yes/no and other fixed-set string fields must be constrained to their valid values — `sanitize_text_field` alone accepts any string:
```php
// BAD — accepts any string value
$sanitizedData[$key] = sanitize_text_field($value);

// GOOD — constrain to known values
$sanitizedData[$key] = $value === 'yes' ? 'yes' : 'no';

// GOOD — for multi-value enums
$allowed = ['pending', 'active', 'cancelled'];
$sanitizedData[$key] = in_array($value, $allowed, true) ? $value : 'pending';
```

## SANITIZE AT POINT OF READ
Sanitize request params immediately when reading — not only inside the branch where the value is eventually stored. Params used in comparisons before a sanitization branch are unguarded:
```php
// BAD — raw value used in comparison before sanitization runs later
$key   = (string) Arr::get($allData, 'data_key');
$value = (string) Arr::get($allData, 'data_value');

// GOOD — sanitize at extraction
$key   = sanitize_text_field((string) Arr::get($allData, 'data_key'));
$value = sanitize_text_field((string) Arr::get($allData, 'data_value'));
```

## PATTERNS

✓ Bounded array input:
```php
$ids = array_slice(array_map('intval', (array) $request->get('media_ids', [])), 0, 50);
```

✓ MIME validation:
```php
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$detected = finfo_file($finfo, $tmpFile);
if (!in_array($detected, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    return sendError(...);
}
$_FILES['file']['type'] = $detected; // override client claim
wp_handle_upload($_FILES['file'], ['mimes' => $whitelist, 'test_form' => false]);
```

✓ Settings sanitize hook:
```php
// FluentMetaRequest::sanitize()
$sanitized['shipping_origin_country'] = sanitize_text_field(Arr::get($input, 'shipping_origin_country', ''));
```

✗ Trust filter without re-clamping:
```php
$total = apply_filters('fluent_cart/items_total', $itemsTotal, $cart);
$total = intval($total); // negative passes through
```

