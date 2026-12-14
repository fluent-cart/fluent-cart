# Tax System — Calculation Engine

> See [index.md](README.md) for the full file map.

---

## Entry Points

```
┌─ 1. Address field change ──────────────────────────────────────────────────┐
│  DataWatcher.js (debounce 400ms) → AJAX fc_checkout_action=save_checkout_data
│  → WebCheckoutHandler::patchCheckoutData()
│  → filter: fluent_cart/checkout/before_patch_checkout_data
│  → TaxModule::maybeRecalculateTaxAmount() @priority 10
└────────────────────────────────────────────────────────────────────────────┘

┌─ 2. Cart item change ───────────────────────────────────────────────────────┐
│  Cart::addItem() / removeItem() / updateItem()
│  → action: fluent_cart/cart/cart_data_items_updated
│  → TaxModule::recalculateTax()
└────────────────────────────────────────────────────────────────────────────┘

┌─ 3. Order placement ────────────────────────────────────────────────────────┐
│  wp_ajax_fluent_cart_place_order → CheckoutApi::placeOrder()
│  → action: fluent_cart/checkout/prepare_other_data
│  → TaxModule::storeBusinessInfoOnOrder() @priority 9  ← WRITES fct_order_meta
│  → TaxModule::prepareOtherData() @priority 10         ← WRITES fct_order_tax_rate
└────────────────────────────────────────────────────────────────────────────┘

┌─ 4. Admin order create / edit ──────────────────────────────────────────────┐
│  POST /orders      → OrderResource::updatedPlaceOrder() → applyAdminOrderTax()
│  POST /orders/{id} → OrderResource::update() → reapplyTaxAfterUpdate() (auto)
│  POST /orders/calculate-tax → OrderController::calculateTax() (pure calc, no DB)
│  All → AdminOrderTaxService::calculate() → TaxCalculator → persistTaxRates()
└────────────────────────────────────────────────────────────────────────────┘
```

---

## Rate Resolution (per line item)

`TaxCalculator::setupMaps()` calls `getRatesByLineItem()` for each line:

```
1. variation.other_info.tax_exempt === 'yes'  → [] STOP (no tax)
2. variation.other_info.tax_class (slug)       → load TaxClass by slug
3. product categories                          → getTaxClassByTermIds()
                                                 (fct_tax_classes.meta.categories)
                                                 Returns the single highest-priority match
4. fallback                                    → 'standard' tax class
5. EU country check                            → getEuTaxRates(class_id, slug)
   - OSS mode:      DB rows from fct_tax_rates (country-scoped EU rows)
   - home mode:     getRatesFromRegistrations() → virtual TaxRate in-memory (id = -$classId)
   - specific mode: getRatesFromRegistrations() → virtual TaxRate in-memory
6. Country toggle check                        → TaxManager::isTaxEnabledForCountry(country)
                                                 if disabled: [] STOP (no tax)
7. else                                        → DB: fct_tax_rates WHERE class_id=? AND country=?
                                                 AND (state=? OR NULL/empty)
                                                 AND (city=? OR NULL/empty)
                                                 AND (postcode IN [...] OR NULL/empty)
                                                 ORDER BY priority ASC
```

### Tax Map Key

Changed in 1.3.28: `"productId:variationId"` (was `productId`). Two variants of the same product can now have independently resolved tax rates.

---

## Product-Category Override Specificity Scoring

When a `fct_meta[tax_override]` row exists for the product's category, `scoreOverrideMatch()` picks the most-specific match:

| Matched fields | Score |
|---|---|
| country only | 0 |
| country + state | 1 |
| country + state + city | 2 |
| country + state + city + postcode | 3 |

- Empty override field = "any" (not a constraint)
- Higher score always wins
- `override_state_tax = yes` — override replaces both country and state rates
- `override_state_tax = no` — override replaces country rate only; state rate still applies
- Postcode field supports `-` range syntax (e.g. `9300-9399`); ranges work only for purely numeric bounds

---

## Calculation Formula

```php
taxableAmount = max(0, subtotal - discount_total)   // floor to 0

// compound rate stacks on previous tax
if (is_compound): taxableAmount += accumulated_line_tax_so_far

// $lineInclusive resolved per-line (see Per-Line Inclusive Resolution below)
if (inclusive):  taxAmount = (taxableAmount * rate) / (100 + rate)
else:            taxAmount = (taxableAmount * rate) / 100

taxAmount = roundTax(taxAmount)   // mode-aware
```

Subscriptions compute `recurring_tax` and `signup_fee_tax` separately using the same formula.

> **Prorate credit and upgrade discount are NOT part of `discount_total`.** A plan-upgrade proration credit and the admin-configured upgrade-path discount are intentionally excluded from the cart item's `discount_total`, so `taxableAmount` stays the full plan price. Both are **post-tax** adjustments to the payable total — see edge case #32 in [11-edge-cases.md](11-edge-cases.md). Only genuine discounts (coupons, admin manual discounts) belong in `discount_total` and reduce the tax base.

---

## Per-Line Inclusive Resolution

`inclusive` is **not** a global flag — resolved per line item in `getVariantInclusiveForLineItem()`:

1. `variation.other_info.tax_inclusion === 'included'` → `$lineInclusive = true`
2. `variation.other_info.tax_inclusion === 'excluded'` → `$lineInclusive = false`
3. `''` or missing → `$lineInclusive = $this->inclusive` (store-level setting)

Shipping tax always uses the store-level `$this->inclusive` — it is not per-variation.

---

## Rounding Modes

Controlled by `tax_rounding` in Tax Settings (default `item`).

| Mode | Behaviour |
|---|---|
| `item` (default) | `round(taxAmount, 0, PHP_ROUND_HALF_UP)` per line item |
| `subtotal` | Accumulate raw floats per rate across all items; `round()` once per rate |
| `total` | Accumulate raw floats across all rates and items; single `round()` at end |

---

## Shipping Tax Formula

```php
effectiveRate = rate.for_shipping ?? rate.rate
shippingBase  = shipping_charge
if (is_compound): shippingBase += accumulatedShippingTax
if (inclusive):  shippingTax = (shippingBase * effectiveRate) / (100 + effectiveRate)
else:            shippingTax = (shippingBase * effectiveRate) / 100
```

Guard: `effectiveRate > 0` checked before inclusive division (division-by-zero protection).

---

## Compound Tax (Canada Example)

```
QC order: $100 product
GST 5% (non-compound):  $100 × 5%   = $5.00
QST 9.975% (compound):  $105 × 9.975% = $10.47
Total tax: $15.47
```

Rules:
1. Rates sorted `priority ASC`
2. Non-compound rates apply to bare `taxableAmount`
3. Compound rates apply to `taxableAmount + sum(all previously-applied tax amounts)`
4. Two compound rates at same priority = undefined behavior (admin should warn)

---

## Mixed-Cart (`tax_behavior=3`)

`getTaxBehaviorValue()` inspects every line item's `line_meta.tax_config.inclusive` flag:
- All exclusive → returns `1`
- All inclusive → returns `2`
- At least one differs → returns `3` (mixed)

`getStoreTaxBehaviorValue()` always returns 1 or 2, used for shipping/fee tax decisions.

`getExclusiveTaxTotal()` returns tax only from exclusive (non-inclusive) line items. Used in order total calculation for mixed carts — only the exclusive portion is added to the payment amount.

---

## `TaxModule::persistTaxRates()` Signature

```php
TaxModule::persistTaxRates(
    int   $orderId,
    array $taxLines,             // [['rate_id', 'label', 'tax_amount', 'is_compound'], ...]
    array $taxMeta,              // merged into every fct_order_tax_rate row's meta
    int   $shippingTax = 0,
    array $shippingTaxLines = [] // per-rate breakdown from TaxCalculator::getShippingTaxByRates()
);
```

- **Static method** — callable outside the checkout flow
- Upserts (uses the UNIQUE index on `order_id, tax_rate_id`)
- Removes stale rows for rates no longer in `$taxLines`
- Writes zero-rate sentinel row (`tax_rate_id=0`) when `$taxLines` is empty

**Sum reconciliation:** When exact `$shippingTaxLines` are provided (checkout path), each rate row gets its exact value. The rounding difference between the sum of per-rate values and `$shippingTax` is absorbed into the last rate row. When `$shippingTaxLines` is empty (admin order path), a proportional split is used with the same last-row correction.

---

## `AdminOrderTaxService`

Static `calculate($items, $address)` wraps `TaxCalculator` for admin-created orders (no live cart session). Returns the same shape as checkout tax data. Returns `null` when tax is disabled or the country is missing.
