# Tax System — Edge Cases

> See [index.md](README.md) for the full file map.

---

## Acknowledged & Handled

| # | Case | Current Behavior |
|---|---|---|
| 1 | Tax-exempt variation | `tax_exempt = 'yes'` → rate resolution returns `[]`, zero tax |
| 2 | EU reverse charge | Valid VIES VAT + cross-border or local opt-in → zero tax; pre-zeroed amounts captured and persisted |
| 3 | Compound tax (Canada QST) | `is_compound = 1` + `priority` → stacks on accumulated tax |
| 4 | Mixed inclusive/exclusive cart | `exclusive_tax_total` separates the exclusive portion; inclusive baked into prices; `tax_behavior=3` |
| 5 | Country change mid-checkout | Full recalc triggered; `exclusive_tax_total` determines cart total adjustment |
| 6 | Zero-total order | Tax calculated on $0 = $0; order tax rate row still written (for audit) |
| 7 | Discount before tax | `taxableAmount = max(0, subtotal - discount_total)` |
| 8 | Rate deleted while in cart | Server-side recalc at placement uses current rates |
| 9 | Postcode range matching | `-` range syntax — numeric only; non-numeric entries matched as literals |
| 10 | Category override specificity | Most-specific location wins (country < state < city < postcode) |
| 11 | Division by zero (inclusive rate) | Guard: `effectiveRate > 0` checked before `(100 + rate)` division |
| 12 | Historical orders without tax_config | Per-surface fallback to aggregate `item.tax_amount` with inclusive/exclusive label |
| 13 | EU OSS mode | Destination country rate from `fct_tax_rates` EU group rows |
| 14 | EU home/specific mode | Virtual `TaxRate` in-memory from `fct_meta` registration; no DB row needed |
| 15 | Legacy `vat_tax_id` / `vat_reverse` | `OrderMetaMigrator` promotes both to `business_info` (idempotent) |
| 16 | VIES `name="---"` | Member-state unavailable → user-friendly message (no reverse charge) |
| 17 | VIES `MS_MAX_CONCURRENT_REQ` | Rate limit message shown; checkout proceeds with B2C rate |
| 18 | Tax rounding mode honored | `tax_rounding` from settings forwarded to `TaxCalculator::__construct()` config |
| 19 | Setup fee tax | Computed separately as `signup_fee_tax`; separate badges/tooltips in checkout |
| 20 | Subscription recurring tax | Frozen from parent order at current state (recalc mode planned in Stage 4) |
| 21 | Shipping override `for_shipping` | `for_shipping = 0` zeros shipping tax without touching product tax |
| 22 | `override_state_tax = yes/no` | `yes` = override replaces all rates; `no` = override replaces only country rate |
| 23 | Admin order = checkout parity | Both paths use `TaxCalculator`; `AdminOrderTaxService` wraps it with same logic |
| 24 | Sentinel row for no-rate orders | `persistTaxRates()` writes `tax_rate_id=0, total_tax=0` when `$taxLines` is empty |
| 25 | Inclusive shipping excluded from payable | `$isShippingInclusive` resolved before `$payableTax`; inclusive shipping routes into `$totalOrderTax` only |
| 26 | Inclusive orders: `shipping_tax` was being zeroed | Fixed: guard is now `if ($taxBehavior !== 2)` so only reverse-charge zeroes the column |
| 27 | Per-rate shipping tax with aggregate fallback | All post-order surfaces loop `shippingTaxLines`; fall back to aggregate when empty (old orders) |
| 28 | Customer profile shipping tax silent drop | Fixed: shipping tax now rendered inside `shouldRender` template with per-rate loop and aggregate fallback |
| 29 | Fee tax not appearing on post-order surfaces | Fixed across two rounds: `fee_tax_lines` now persisted via `CheckoutApi` → `CheckoutProcessor` → `fct_order_meta`; all surfaces updated |
| 30 | Fee tax guard firing for mixed-inclusive orders | Fixed: new guard also accepts sum when it equals `order.tax_total - totalFeeTax` |
| 31 | Dynamic fees used wrong inclusive flag | Fixed: fees now inherit store-level `tax_inclusion` via the standard `TaxCalculator` path |
| 32 | Plan-upgrade proration credit vs. tax base | Fixed: `prorate_credit` written as `checkout_data.prorate_credit` (post-tax), not as cart-item `manual_discount`. Tax charged on full plan price; credit subtracted from payable total after tax. Paddle exception: credit folded into Paddle discount to keep charged total correct. |
| 33 | French overseas territories (GP/MQ/RE) — direct rates ignored | Fixed: `$originalCountry` preserved before territory remap; fallback query for original territory code when state-specific parent row not found. Priority chain: (1) state-specific parent → (2) territory-direct → (3) parent-country. |

---

## Known Gaps (Not Yet Implemented)

| # | Case | Status | Severity |
|---|---|---|---|
| 1 | Block checkout on undetermined tax | Silent $0 | HIGH |
| 2 | Refund tax adjustment rows | Not implemented (Stage 3) | HIGH |
| 3 | Subscription renewal tax recalc | Tax frozen at original rate (Stage 4) | HIGH |
| 4 | US nexus model | Not implemented | HIGH (US merchants) |
| 5 | UK £135 import threshold | No explicit logic | MED |
| 6 | VIES 24h cache | Not implemented — re-validates every time | LOW |
| 7 | EU €10k B2C YTD threshold tracker | Not implemented | LOW |
| 8 | NI dual treatment (EU goods/UK services) | Not implemented | LOW |
| 9 | Multi-currency EUR conversion for OSS | Not implemented | LOW |
| 10 | Cart-level discount pro-rata verification | Logic exists; unverified | MED |
| 11 | `OrderTaxRate.meta` snapshot completeness | Some fields sparse | MED |
