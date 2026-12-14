---
name: coding-rules-name-address
description: Active when editing customer name fields, billing/shipping addresses, address book, OrderAddress, CustomerAddresses, address forms, name modes (split vs single), wp_update_user, address autosave, profile edit
---

# Name & Address Rules

This domain has specific bugs that have repeatedly slipped through. Treat these as hard rules.

## ALWAYS
Last-name-only checkout: persist the surname in `last_name`, not `first_name`
First-name-only checkout: leave `last_name` empty/null — NEVER fabricate one
Split-name fields wired into modal autosave path
Physical-goods same-address orders: write a complete billing address record (don't shortcut shipping → billing)
`address_book_key` UNIQUE constraint at the DB level — race-prone otherwise
Profile address edit: UPDATE the existing row, never INSERT a new one
Checkout: write address rows for the role(s) the user actually selected (billing, shipping, or both — not always both)
Legacy delete-by-id keeps removing paired billing+shipping rows — preserve the legacy semantic
`tax_id` collected on the form: ensure write paths persist it (don't leave it as a phantom field)
`meta` column in `fct_order_addresses` (and similar): include in `$fillable` and migration so phone/company/tax_id survive saves
`use_for_billing` / `use_for_shipping`: read user's stored preference — never hardcode
When name fields change, refresh the split-name metadata so it doesn't go stale

## NEVER
Remove `wp_update_user` without a replacement — admin name edits go missing otherwise
`handleNameModeChange` clobbers admin-saved state on every fetch — guard against stomping
Read address from one column and write to a different one

## PATTERNS

✓ Mode-aware name persistence:
```php
if ($nameMode === 'single') {
    [$first, $last] = $this->splitName($payload['name']);
    $address->first_name = $first;
    $address->last_name = $last;
} else {
    $address->first_name = sanitize_text_field($payload['first_name'] ?? '');
    $address->last_name = sanitize_text_field($payload['last_name'] ?? ''); // empty if not provided, never fabricated
}
```

✓ Update vs insert in profile edit:
```php
$address = CustomerAddresses::where('customer_id', $customerId)
    ->where('address_book_key', $key)
    ->first();
if ($address) {
    $address->fill($input)->save();   // update
} else {
    CustomerAddresses::create($input + ['address_book_key' => $key]); // insert
}
```

