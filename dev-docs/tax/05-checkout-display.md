# Tax System — Checkout Display (Customer-Facing)

> Covers all tax UI elements shown during the checkout flow: VAT field, per-item badges/tooltips, and the order summary tax box.
> See [index.md](README.md) for the full file map.

---

## VAT / Tax Number Field

Rendered by `TaxModule::renderTaxField()` → `VatFieldRenderer::render()`.

```html
<div class="fct_tax_field" data-fluent-cart-checkout-page-tax-wrapper>
  <div class="fct_tax_input_wrapper">
    <input type="text" name="fct_billing_tax_id" id="fct_billing_tax_id"
           data-fluent-cart-checkout-page-tax-id
           data-b2b-required="yes|no"
           aria-required="true|false"
           readonly?  /* added when VAT is already validated */
           placeholder="Enter VAT / Tax ID" />
    <!-- EU countries only: -->
    <button data-fluent-cart-checkout-page-tax-apply-btn>Apply</button>
    <!-- after validation: -->
    <button data-fluent-cart-tax-remove-btn>Remove</button>
  </div>
  <span data-fluent-cart-checkout-page-tax-loading class="fct_tax_loading" role="status"></span>
  <span data-fluent-cart-checkout-page-form-error class="fct_form_error" role="alert"></span>
  <div class="fct_vat_valid_note is-hidden?" data-fluent-cart-tax-valid-note-wrapper>
    <span><!-- reverse charge warning if still taxed --></span>
    <div class="fct_vat_declaration_note_wrapper">
      <textarea name="fct_vat_declaration_note" data-fluent-cart-vat-declaration-note></textarea>
    </div>
  </div>
</div>
```

- VAT field shown to **all customers worldwide** (not just EU). Controlled by `CheckoutFieldsSchema::isVatNumberEnabled()`.
- **Apply button** appears only when billing/shipping country is an EU country.
- VIES validation fires on Apply click → AJAX `fluent_cart_validate_vat` → fragment-replace inner content of `[data-fluent-cart-checkout-page-tax-wrapper]`.
- **Fragment replacement rule:** only replace `[data-fluent-cart-checkout-page-tax-wrapper]` inner content via `VatFieldRenderer::renderInner()` — never render the outer wrapper again or the section heading duplicates.
- **Label: `VAT/Tax ID`** — do NOT use "EU VAT" (field is globally collected).

---

## B2B Section

The VAT/Tax ID field is rendered inside a collapsible B2B section triggered by "I am purchasing as a business" checkbox.

- Toggle shows/hides: Company Name, Legal Registration ID, VAT/Tax ID as a unified group
- `is_business` stored in `cart.checkout_data.form_data`
- Toggle visibility is suppressed when all three business fields are disabled in admin settings
- Toggling OFF after a VAT reverse-charge was applied: `tax_data.valid` is cleared (resets to "Apply" state) while the VAT number is preserved for prefill on re-enable
- `is_business` change triggers server-side tax recalculation; payment methods fragment only reloads when the tax total actually changes

---

## Tax Breakdown Display Modes

Controlled by the `checkout_tax_breakdown_display` setting:

| Value | Badges shown | Tooltip shown |
|---|---|---|
| `both` (default) | Yes | Yes |
| `label` | Yes | No |
| `tooltip` | No | Yes |

The summary-level tax breakdown rows (e.g. `Tax (90%) on $105.26`) are unchanged in all modes. All UX treatment is applied only at the **product row level** inside the Order Summary.

---

## Line-Item Tax Badges (Element A)

Rendered by `TaxModule::renderCheckoutLineItemTaxLabel()` hooked on `fluent_cart/cart/line_item/footer_start`.

```html
<div class="fct_item_tax_badges">
  <!-- one row per rate -->
  <div class="fct_item_tax_badge_row">
    <span class="fct_item_tax_badge is-inclusive|is-exclusive">
      {Label} ({Rate}%)
    </span>
    <span class="fct_item_tax_badge_amount is-inclusive|is-exclusive [is-reversed]">
      incl. $1.90  |  + $1.90
    </span>
  </div>
</div>
```

**Colors:**
- `is-inclusive` → green (`#EAF3DE` bg / `#3B6D11` text)
- `is-exclusive` → amber (`#FAEEDA` bg / `#854F0B` text)
- `is-reversed` → line-through + 0.6 opacity (reverse charge orders)

Shown only when `checkout_tax_breakdown_display` is `both` or `label`.

**Pill placement reference:**
```
Mode 1 (label only):
[thumb] Product name                    $200.00
        ● Incl. VAT (90%)

Mode 2 (tooltip only):
[thumb] Product name                    $200.00  ⓘ
                                        VAT incl.

Mode 3 (both):
[thumb] Product name                    $200.00  ⓘ
        ● Incl. VAT (90%)               VAT incl.
```

---

## Line-Item Tax Tooltip (Element B)

Rendered by `TaxModule::renderCheckoutLineItemTaxTooltip()` hooked on `fluent_cart/cart/line_item/after_total`.

```html
<div class="fct_item_tax_hint">
  <button class="fct_item_tax_hint_button" aria-describedby="fct-item-tax-tooltip-{uid}">ⓘ</button>
  <div class="fct_item_tax_tooltip" id="fct-item-tax-tooltip-{uid}" role="tooltip">
    <span class="fct_item_tax_tooltip_heading">About this price</span>
    <!-- per rate: -->
    <span class="fct_item_tax_tooltip_line">Base: $10.00</span>
    <span class="fct_item_tax_tooltip_line">VAT (19%): $1.90</span>
    <span class="fct_item_tax_tooltip_line is-total">Total: $11.90</span>
  </div>
</div>
```

Shown only when `checkout_tax_breakdown_display` is `both` or `tooltip`.

**Tooltip style specs:**
- Icon: 14×14px circle, 0.5px border, 9px font, muted color
- Tooltip: white bg, 0.5px border, 190px wide, 12px font, line-height 1.6
- Position: below-right of icon, z-index above summary card

---

## Setup Fee Tax Badges / Tooltip

- Badges: `TaxModule::renderCheckoutSetupFeeTaxLabel()` on `fluent_cart/cart/line_item/after_setup_fee_info`
- Tooltip: `TaxModule::renderCheckoutSetupFeeTaxTooltip()` on `fluent_cart/cart/line_item/setup_fee_price_info`
- Same HTML structure as line-item equivalents; data sourced from `signup_fee_tax_config`

---

## Tax Summary Box (Order Summary Panel)

Rendered by `TaxModule::renderTaxSummaryBox()` on `fluent_cart/checkout/before_summary_total`.

```html
<li class="fct_tax_summary_li" data-fct-tax-summary>
  <div class="fct_tax_summary_box">
    <div class="fct_tax_summary_header">
      <span class="fct_tax_summary_heading">TAX</span>
      <button aria-describedby="fct-tax-summary-tooltip-{uid}">ⓘ</button>
    </div>
    <div class="fct_tax_summary_rows">
      <!-- one or more: -->
      <div class="fct_tax_summary_row [--muted] [--total]">
        <span>Included in item prices</span>
        <span>$1.90</span>
      </div>
      <div class="fct_tax_summary_row">
        <span>Added on products</span>
        <span>$2.00</span>
      </div>
      <div class="fct_tax_summary_row">
        <span>Added on shipping</span>
        <span>$0.38</span>
      </div>
      <div class="fct_tax_summary_row --total">
        <span>Total payable tax</span>
        <span>$2.38</span>
      </div>
      <div class="fct_tax_summary_row --muted">
        <span>Total tax in this order</span>
        <span>$4.28</span>
      </div>
    </div>
  </div>
</li>
```

**Rows shown/hidden:**
- "Included in item prices" — only if inclusive tax > 0
- "Added on products" — only if exclusive product tax > 0
- "Added on shipping" / "Included in shipping prices" — only if `shipping_tax > 0`
- "Total payable tax" — exclusive + shipping tax (what the customer actually pays extra)
- "Total tax in this order" — total including inclusive (informational; hidden when all tax is exclusive)
- On reverse charge: muted shipping row with strikethrough (only if `reverse_charge_shipping_tax > 0`), then "Tax reversed" row + the reversed total (or "Charge reversed" if 0)

---

## JS Files Involved

| File | Role |
|---|---|
| `resources/public/checkout/TaxService.js` | VIES validation UI, fragment sync, declaration note |
| `resources/public/checkout/DataWatcher.js` | Address field watcher, B2B toggle handler |

**`TaxService.js` key behaviors:**
- `syncFromServerState()` — restores VAT-valid state after fragment replacement (reads `data-vat-valid` attribute)
- `syncBillingCompanyName()` — fills company name from VIES response without triggering a re-save
- Declaration note textarea: debounced `change` listener saves `fct_vat_declaration_note` via `saveCustomerData`
- Guard: returns early if Apply button absent (non-EU checkout)
- VAT autofill: VIES response may autofill company-name input but must NOT dispatch a synthetic `change` event — it triggers a second `save_checkout_data` request that destabilizes the UI

**`DataWatcher.js` key behaviors:**
- `billing_legal_registration_id` added to watched fields
- `is_business` B2B toggle: delegated `change` listener + `handleB2BToggle()`
- `fct_billing_tax_id`: auto-save on `change` for non-EU contexts (no Apply button)
