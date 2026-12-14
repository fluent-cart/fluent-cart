---
name: coding-rules-file-uploads
description: Active when handling file uploads — wp_handle_upload, finfo_open, MIME validation, $_FILES, FormData, media library entries, photo galleries, allowed_photo_types, orphaned media cleanup
---

# File Upload & Media Rules

## ALWAYS
Server-side MIME via `finfo_open(FILEINFO_MIME_TYPE)`; pass DETECTED type to `wp_handle_upload`, NEVER the client-claimed `$_FILES['type']`
Restrict via explicit MIME whitelist; per-product/user quotas; `array_slice` cap on batch
Anonymous/unauth uploads must NOT create permanent WP media library entries — stage to a temp area, claim on submit
Anonymous uploader vs logged-in author: never let one identity claim media uploaded under the other
`allowed_photo_types` setting must be enforced server-side at upload time
`array_slice($mediaIds, 0, $cap)` BEFORE processing
Quota count re-checked INSIDE the loop on each iteration
If `cleanupOrphanedMedia` exists, register the cron — orphans accumulate otherwise

## NEVER
Trust `$_FILES['file']['type']` for security decisions
Allow SVG uploads (XSS via embedded scripts)
Skip the `claim` step — let public form submissions delete uploaded media that another user owns
Persist media library rows from unauthenticated requests
Submit form with `media_ids` containing IDs the user removed in the UI

## PATTERNS

✓ Server-validated upload:
```php
$WHITELIST = ['image/jpeg', 'image/png', 'image/webp'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$detected = finfo_file($finfo, $_FILES['file']['tmp_name']);
finfo_close($finfo);

if (!in_array($detected, $WHITELIST, true)) {
    return sendError(['mime' => __('Unsupported file type', 'fluent-cart')], 422);
}
$_FILES['file']['type'] = $detected; // overwrite client claim before WP sees it

$result = wp_handle_upload($_FILES['file'], [
    'mimes' => array_combine(['jpg|jpeg', 'png', 'webp'], $WHITELIST),
    'test_form' => false,
]);
if (!empty($result['error'])) return sendError(['upload' => $result['error']]);
```

✓ Quota inside the loop:
```php
foreach (array_slice($incomingIds, 0, MAX_PER_PRODUCT) as $id) {
    $current = Media::where('product_id', $productId)->count();
    if ($current >= MAX_PER_PRODUCT) break; // re-check each iteration
    Media::create(['product_id' => $productId, 'file_id' => $id]);
}
```

✓ Stage-then-claim pattern (anonymous uploads):
```php
// upload endpoint: write to a temp table with a one-time token + TTL
// submit endpoint: verify the user/session owns those tokens, then move into the real media table
```

