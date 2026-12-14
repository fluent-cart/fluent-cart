---
name: coding-rules-hooks-filters
description: Active when calling apply_filters, do_action, add_filter, add_action, apply_filters_deprecated, defining a new hook, naming a filter/action, or working with WordPress hooks in this codebase
---

# Hook & Filter Rules

## Arg count rules

**`do_action`** — exactly 2 args: tag + single payload array. Never pass extra context as additional args.

**`apply_filters`** — 2 or 3 args:
- 2 args `($tag, $value)` when no context is needed.
- 3 args `($tag, $value, $context)` when a read-only context array is needed by listeners. The primary filterable value is always the second arg. Listeners must declare `add_filter(..., 10, 2)`.

✓ `do_action` with structured payload:
```php
do_action('fluent_cart/order/created', [
    'order'   => $order,
    'context' => $ctx,
]);
```

✓ `apply_filters` — 2-arg (no context needed):
```php
$total = apply_filters('fluent_cart/cart/calculate_total', $total);
```

✓ `apply_filters` — 3-arg (context array needed):
```php
$rules = apply_filters('fluent_cart/product_request/rules', $rules, [
    'input'   => $this->all(),
    'request' => $this,
]);
```

Listener for 3-arg filter:
```php
add_filter('fluent_cart/product_request/rules', function ($rules, $context) {
    $rules['my_field'] = 'required|sanitizeText';
    return $rules;
}, 10, 2);
```

✗ Never more than 3 args for `apply_filters`, never more than 2 for `do_action`:
```php
apply_filters('fluent_cart/cart/calculate_total', $total, $cart, $customer); // ✗ 4 args
do_action('fluent_cart/order/created', $order, $ctx);                        // ✗ 3 args
```

## Naming format

New hooks: `fluent_cart/<area>/<event_or_subject>` — slash-namespaced, lowercase, snake_case segments.

Examples:
`fluent_cart/cart/calculate_total`
`fluent_cart/order/created`
`fluent_cart/checkout/before_payment`
`fluent_cart/admin/orders/list_query`

Legacy `fluentcart_<name>` underscore-prefixed hooks: keep existing ones; only add NEW hooks in slash format. When renaming an old hook, register both with `apply_filters_deprecated` so existing consumers continue to work.

```php
$value = apply_filters('fluent_cart/order/calculate_total', $payload);
$value = apply_filters_deprecated(
    'fluentcart_calculate_order_total',
    [$payload],
    '1.4.0',
    'fluent_cart/order/calculate_total'
);
```

## Contract

Every `add_filter` / `add_action` declares the SAME arg count as the `apply_filters` / `do_action` it listens to. With the two-arg rule above, that count is always 1 (the payload).

Filters MUST return a value of the same shape they received. Never return `null` from a filter unless the caller treats `null` as a legitimate absence (rare).

When you remove or rename a hook, leave a deprecation bridge in place at least one release cycle. The hook (`enforce-coding-rules.js`) blocks Edit operations that strip an `apply_filters_deprecated(` line.
