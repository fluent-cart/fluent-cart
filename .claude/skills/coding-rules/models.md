---
name: coding-rules-models
description: Active when editing app/Models/**, defining $fillable, $casts, $table, model accessors, relations, scopes, mass-assignment fields, model factories, or any Eloquent-style model class extending FluentCart\App\Models\Model
---

# Model Rules

## ALWAYS
Extend `FluentCart\App\Models\Model`
`$table` matches migration table name (with `fct_` prefix)
`$fillable` matches migration column names exactly — no extras, no missing
`$casts` types match column types (`integer` for BIGINT, `boolean` for TINYINT, `array` for JSON)
Anything passed to `create()` array MUST be in `$fillable`
Same meta key string for write, read, and delete paths
Nullable foreign keys (e.g. `shipping_class`): cast with closure `$value ? intval($value) : null`, NOT raw `intval`
Read field from the same place the request writes it (top-level vs `other_info.*`)

## NEVER
Trust fields (user_id, status, is_verified, is_admin) accepted via mass-assignment from request — exclude from `$fillable` or strip before `create()`
Read-only accessor that performs UPDATE — accessors must NOT mutate
Read helper that fires `do_action` as a side effect — that triggers observers
Replace `ORDER BY` clauses with PHP hash iteration — preserve deterministic SQL ordering
Bulk raw SQL bypasses model hooks and `updated_at` — use the model
Non-atomic counters (`recalculateProductRating`-style) — use atomic UPDATE or DB transaction
Subscription/relation lookup that bypasses direct foreign key

## PATTERNS

✓ Nullable FK cast:
```php
protected $casts = [
    'shipping_class' => self::class . '::nullableInt', // or use closure in accessor
];
public function getShippingClassAttribute($value) {
    return $value ? intval($value) : null;
}
```

✓ Atomic counter update:
```php
$model->newQuery()->where('id', $id)->update(['count' => DB::raw('count + 1')]);
```

✗ Non-atomic counter:
```php
$row = Model::find($id);
$row->count = $row->count + 1; // race condition
$row->save();
```

✓ Storage/read parity (other_info JSON):
```php
// write:
$variant->other_info = array_merge($variant->other_info ?? [], ['weight' => $w]);
// read (must match):
$weight = Arr::get($variant->other_info, 'weight');
```

