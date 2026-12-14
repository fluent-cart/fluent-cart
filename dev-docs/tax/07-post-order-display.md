# Tax System — Post-Order Display

> Covers tax display on all surfaces after an order is placed: thank-you page, receipt/PDF, transactional emails, customer account, and shortcode/invoice.
> See [index.md](README.md) for the full file map.

---

## Shared Display Logic

All surfaces share the same fallback chain for item-level tax display:

```
1. If order has fct_order_tax_rate rows with line_meta.tax_config.rates
   → use per-rate breakdown (one pill per rate per item)
2. Else if item.tax_amount > 0
   → show aggregate pill: "Tax (Incl.)" or "Tax (Excl.)"
3. Else
   → skip item-level tax display
```

`TaxSummaryHelper::computeTaxSummary(Order $order)` is the canonical source for tax summary computation across all PHP surfaces. See [06-admin-display.md](06-admin-display.md) for the full shape it returns.

---

## Thank-You Page (`ThankYouRender.php`)

**Item-level tax pills:**
- One colored pill per rate: `{Label} ({Rate}%)` badge + `incl. $X` or `+ $X` amount
- Reverse charge: amount shown with strikethrough + 0.6 opacity

**Tax summary section:**
- "Included in item prices" (muted, only if > 0)
- "Added on products" (bold, only if > 0)
- Per-fee rows from `feeTaxLines` — one row per fee with a non-zero tax amount. Label: `"Added on {fee label}"` (exclusive, bold) or `"Included in {fee label}"` (inclusive, muted). Empty array for fee-less orders.
- Shipping tax — **per-rate rows** from `shippingTaxLines` when available (e.g. `"Tax (20%) on shipping"` → `$2.00`), styled muted (inclusive) or bold (exclusive). Falls back to single `"Included in shipping prices"` / `"Added on shipping"` aggregate row for old orders.
- "Total payable tax" (bold) — includes exclusive fee tax
- "Total tax in this order" (muted) — visible only when `inclusiveTax > 0 || inclusiveFeeTax > 0`
- Reverse charge: muted shipping row with strikethrough (only if `reversedShippingTax > 0`), then "Tax reversed: $X" or "Charge reversed"
- Note below: `* Tax to be paid on reverse charge basis` (reverse charge only)

**Store VAT shown** from `primary_order_tax_rate.meta.store_vat_number`.

**Order total area:**
- `renderTaxTotal()` — "Tax" or "Total Tax" label + amount (or "Tax reversed: $X")
- `renderShippingTax()` — separate "Shipping Tax" row if `shipping_tax > 0`

---

## Receipt / PDF (`ReceiptRenderer.php`)

Same structure as thank-you page but in table-in-table PDF-safe HTML:
- Inline colors (no external CSS)
- `text-decoration:line-through;opacity:0.6` for reversed amounts
- `renderTaxRatePills()` returns HTML string (not echoed)
- `TaxSummaryHelper::computeTaxSummary()` handles the breakdown computation
- Per-fee rows from `feeTaxLines` rendered between "Added on products" and shipping rows; exclusive rows in `#334155`, inclusive (muted) rows in `#94a3b8`
- Shipping tax: per-rate loop over `shippingTaxLines` with aggregate fallback

---

## Transactional Emails (`items_table.php`)

**Item-level pills:**
```
TAX_LABEL (19%) · incl. $1.90
```
- Inline style badges: green/amber bg
- Setup-fee pills shown separately as "Setup Fee — TAX_LABEL (rate%)"

**Email tax summary:**
- Same row labels as thank-you page
- "TAX" heading (uppercase, muted)
- Contained in light gray box (`rgb(249,250,251)`)
- Per-fee rows from `feeTaxLines` rendered between "Added on products" and shipping rows (inline-color pattern)
- Shipping tax: per-rate loop over `shippingTaxLines` with aggregate fallback
- Reverse charge: conditional note below

**Subscription email (`subscription_item.php`):** Aggregate only (no per-rate breakdown). Shows "Tax reversed" or tax amount row.

---

## Customer Account Order (`customer-profile/Vue/SingleOrder.vue`)

Same pill structure as admin view. Falls back to aggregate when `tax_summary` is absent (historical orders).

**Fee tax rows:** loops `order.tax_summary.feeTaxLines` between "Added on products" and shipping rows; each non-zero fee line shows `"Added on {label}"` or `"Included in {label}"`.

**Shipping tax inside `shouldRender` block:** loops `order.tax_summary.shippingTaxLines` (per-rate) when non-empty; falls back to single `"Included in shipping prices"` / `"Added on shipping"` row using `order.tax_summary.shippingTax`.

**`display_shipping_tax_lines` fallback:** `v-if="order.shipping_tax > 0 && !(order.tax_summary?.shouldRender)"` renders aggregate "Shipping Tax" for orders that predate the `shouldRender` path entirely.

---

## Shortcode / Invoice PDF (`OrderParser.php`)

Used by the shortcode parser to render order totals in invoice and print-to-PDF layouts. Builds the tax summary as a concatenated HTML string (no separate view file).

**Tax summary rows** (same row order as thank-you page):
- "Included in item prices" — only if `inclusiveTax > 0`
- "Added on products" — only if `exclusiveTax > 0`
- Per-fee rows from `feeTaxLines` — one row per fee with non-zero tax amount
- "Added on shipping" / "Included in shipping prices" — **aggregate row only** (no per-rate breakdown in this renderer)
- "Total payable tax" — only if `payableTax > 0`
- "Total tax in this order" — when `inclusiveTax > 0 || inclusiveFeeTax > 0`

Reverse charge: "Tax reversed" row (or "Charge reversed" when total = 0) replaces all the above.

---

## Reverse Charge Rendering Rules (All Post-Order Surfaces)

- **Customer-facing label: `VAT/Tax ID`** — do NOT use "EU VAT" (field is globally collected)
- Never gate the "Bill To" block on `fulfillment_type === 'physical'` — hides declaration for digital reverse-charge orders
- Render VAT value once via `Order::getCustomerTaxNumber()` — not both legacy and normalized
- Reverse charge declaration: `Order::getBusinessInfo()['reverse_charge_declaration']`
- When formatting a price inside an HTML label, decode entities first (`&#36;100.00` → `$100.00`)
