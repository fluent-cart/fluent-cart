# Tax System — EU VAT & Reverse Charge

> See [index.md](README.md) for the full file map.

---

## Three EU VAT Modes

| Mode | Rate source | DB rows needed |
|---|---|---|
| `oss` (One-Stop Shop) | `fct_tax_rates` (EU group rows written by OSS sync) | Yes |
| `home` | `fct_meta[eu_vat_registration]` for home country | No (virtual `TaxRate`) |
| `specific` | `fct_meta[eu_vat_registration]` for customer country | No (virtual `TaxRate`) |

Virtual `TaxRate` in-memory: `id = -$taxClassId` (negative to avoid DB collisions).

---

## Reverse Charge Logic

```
Valid EU VAT number (VIES) + (local_reverse_charge = 'yes' OR customer ≠ store country)
→ capture shipping_tax → reverse_charge_shipping_tax (before zeroing)
→ zero out tax_total + shipping_tax
→ store validated VAT info in checkout_data.tax_data.{valid, vat_number, country, name}
→ write reverse_charge_shipping_tax to checkout_data.tax_data (for checkout display)
→ persist to fct_order_meta.business_info.{tax_number_validated=true, ...}
→ persist reverse_charge_original_shipping_tax + reverse_charge_original_tax_total to fct_order_tax_rate.meta (for post-order display)
```

`local_reverse_charge` default: `'yes'` (changed from `'no'` in 1.3.28 upgrade).

---

## VIES Validation

- Fires on "Apply" button click, not at order placement
- `TaxModule::handleVatValidation()` → SOAP to EU VIES API
- AJAX actions: `fluent_cart_validate_vat` (logged-in + logged-out)
- After success: fragment-replace `[data-fluent-cart-checkout-page-tax-wrapper]` inner content only
- Connection timeout: 10s

**VIES edge cases:**

| Scenario | Behavior |
|---|---|
| `name="---"` | Member-state temporarily unavailable → user-friendly message |
| `MS_MAX_CONCURRENT_REQ` fault | Rate limit message; checkout proceeds with B2C rate |
| `SoapFault` | Generic "temporarily unavailable" |
| VIES down at order time | Apply B2C rate; mark `vat_validation_pending` |

**VIES security:** Returns 422 if `checkout_data`/`form_data` empty, or if billing/shipping/store country is not EU.

**VAT autofill:** VIES response may autofill the company-name input but must NOT dispatch a synthetic `change` event — it triggers a second `save_checkout_data` request that destabilizes the UI.

### Third-Party Validation Hook

```php
apply_filters('fluent_cart/tax/validate_eu_vat_number', null, [
    'country_code' => $code,
    'vat_number'   => $number,
])
// Return null      → SOAP VIES (default)
// Return array     → treat as successful validation
// Return WP_Error  → forward error to customer
```

---

## EU VAT Registration API

| Method | Action |
|---|---|
| `TaxManager::getEuVatRegistrations()` | All registrations from `fct_meta` |
| `TaxManager::getEuVatRegistration($country)` | Single registration by country |
| `TaxManager::saveEuVatRegistration($country, $data)` | Upsert |
| `TaxManager::deleteEuVatRegistration($country)` | Hard delete |

**Never write `country_registrations` in settings directly** — always go through `TaxManager`.

`TaxModule::getSettings()` injects `getEuVatRegistrations()` back into `eu_vat_settings.country_registrations` so consumers that read settings see the legacy shape.

---

## French Overseas Territories

Territory remap: GP → `country='FR', state='GP'`. If no state-specific FR+GP row exists in the DB, the calculator falls back to the original territory code (GP) before using the parent-country rate (FR).

Priority chain: (1) state-specific parent row (FR+GP) → (2) territory-direct row (GP) → (3) parent-country row (FR).

---

## Backward Compatibility

| Legacy field | Current field | Migration |
|---|---|---|
| `fct_order_tax_rate.meta['vat_reverse']` | `fct_order_meta['business_info']` | `OrderMetaMigrator::migrateVatReverseToBusinessInfo()` |
| `fct_order_meta['vat_tax_id']` | `fct_order_meta['business_info'].tax_number` | `OrderMetaMigrator::migrateVatTaxIdToBusinessInfo()` |
| `wp_options country_registrations` blob | `fct_meta` rows | `EuVatRegistrationMigrator` |

`Order::getCustomerTaxNumber()` checks `business_info.tax_number` first, then falls back to `vat_tax_id`. Historical orders that failed migration continue working via the fallback.
