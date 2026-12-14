# Multi-Currency — Hooks & Extension Points

> See [README.md](README.md) for the full file map.

---

## Hooks fired by multi-currency

| Hook | Type | Value / payload | Context | Fired in |
|---|---|---|---|---|
| `fluent_cart/currency/enabled_currencies` | filter | `string[]` codes | `{base_currency}` | `MultiCurrencySettings::currencyCodes()` |
| `fluent_cart/currency/rate_providers` | filter | `[slug => label]`, default `['manual' => 'Enter rates manually']` | — | `MultiCurrencySettings::rateProviders()` |
| `fluent_cart/currency/rate_provider_notes` | filter | `[slug => note]` | — | `MultiCurrencySettings::rateProviderNotes()` |
| `fluent_cart/currency/rate_lock_ttl` | filter | `int` minutes (from settings) | — | `MultiCurrencySettings::rateLockSeconds()` |
| `fluent_cart/currency/settings_saved` | action | `{settings}` | — | `MultiCurrencySettings::save()` |
| `fluent_cart/currency/exchange_rate` | filter | `null` in; return `{rate, rate_id, source, margin, effective_at}` (raw rate before margin) or `null`; a non-positive rate counts as none. Core stores no rates: Pro's `RateStore::storedRate()` answers at priority 5 with the stored row, so a provider at 10 can replace it | `{base, quote, context}` | `ExchangeRateService::current()` |
| `fluent_cart/currency/fx_margin` | filter | `float` percent. Default: a `manual` rate's own margin (0); 0 for a feed rate while the provider setting is manual; else the store margin | `{base, quote}` | `ExchangeRateService::current()` |
| `fluent_cart/currency/prime_rates` | action | `{base, quotes: string[]}` — load these rates in one query before `current()` is called for each | — | `ExchangeRateService::primeRates()` (from `CurrencyContext::selectableCurrencies()`); Pro `RateStore::primeRates()` listens |
| `fluent_cart/currency/rates_flushed` | action | `[]` — drop cached rates | — | `ExchangeRateService::flushCache()`; Pro `RateStore` listens |
| `fluent_cart/currency/rate_sanity_band` | filter | `float` (default `0.10`) | — | Pro `RateStore::movesTooFar()` |
| `fluent_cart/currency/rate_rejected` | action | `{base, quote, rate, source, previous}` | — | Pro `RateStore::record()` |
| `fluent_cart/currency/rate_changed` | action | `{rate: CurrencyRate, previous: CurrencyRate|null}` (Pro model) | — | Pro `RateStore::record()` |
| `fluent_cart/currency/historical_rate` | filter | `null` in; return `{rate, source}` (rate that day), `null` (no rate that day) or `WP_Error` (provider could not answer — the export stops asking for that request). Pass an array or `WP_Error` from an earlier provider through unchanged. Answered by Pro's ECB provider; the export uses only answers with source `ecb` | `{base, quote, date: 'Y-m-d' (UTC)}` | Pro `AccountingExportService` (`base` = `EUR`) |
| `fluent_cart/currency/resolve_for_request` | filter | `string` currency (default the base) | `{country}` (from `HTTP_CF_IPCOUNTRY`) | `CurrencyContext::resolve()` |
| `fluent_cart/currency/rounding_rules` | filter | `[rule => label]` | — | `RoundingRules::options()` |
| `fluent_cart/currency/rounding_rule` | filter | `int` rounded cents (result floored at 0) | `{raw_amount, currency, rule, charm}` — no price / fee flag; `charm` is `none` from `apply()` | `RoundingRules::apply()` / `price()` |
| `fluent_cart/currency/transaction_mismatch` | action | `{transaction, order}` | — | `CurrencySnapshot::applyToNewTransaction()` |
| `fluent_cart/currency_switcher/render` | filter | `null`; return a string to replace the switcher markup | `{atts, currencies: string[], current}` — `atts` are the shortcode's, or the block's after its allowlist | `CurrencySwitcher::render()` (shortcode and block; not asked when fewer than 2 currencies are selectable) |
| `fluent_cart/currency_switcher/editor_preview` | filter | `{style: 'select'|'button', currencies: [{code, symbol, name}]}`; a plugin that replaces the frontend markup sets `style` to `button` and adds a `flag` URL per currency | — | `CurrencySwitcherBlockEditor::localizeData()` (admin) |
| `fluent_cart/currency_switcher/dropdown_enabled` (Pro) | filter | `bool` (default `true`); `false` keeps core's select and hides the dropdown | — | Pro `CurrencyDropdown::isAvailable()`, `editorPreview()` |
| `fluent_cart/currency_switcher/button_html` (Pro) | filter | the shortcode/block button; keep `data-fluent-cart-currency-switcher` on the clickable element | `{currency, display, show_flag, show_symbol, flag_position, atts}` | Pro `CurrencyDropdownRenderer::renderButton()` |
| `fluent_cart/currency_switcher/dropdown_html` (Pro) | filter | the whole dropdown panel; keep `data-fluent-cart-currency-dropdown` on it | `{currencies, current, items_html}` | Pro `CurrencyDropdownRenderer::getHtml()` |
| `fluent_cart/currency_switcher/item_html` (Pro) | filter | one dropdown row; keep `data-fluent-cart-currency-option="CODE"` on the link. A switcher with `list_*` options rewrites or removes `.fct-currency-dropdown-label` (setting the link's `aria-label` when removed) and removes `.fct-currency-dropdown-flag` elements, or moves them after the label, when it opens the panel | `{currency, is_current, url}` | Pro `CurrencyDropdownRenderer::renderItem()` |
| `fluent_cart/accounting_export/row` (Pro) | filter | one export row (array) | `{order, tax_line}` | `AccountingExportService::row()` |

## Existing hooks multi-currency changed or uses

| Hook | Change |
|---|---|
| `fluent_cart/global_currency_setting` | Now also applied to **keyed** reads (`CurrencySettings::get('currency')`); before, it ran only for the full array. Third-party filters on it now reach gateways and helpers that read a single key — the hook's documented intent. Core's own callback `MultiCurrencyModule::presentCurrency()` swaps `currency`, `currency_sign` and `is_zero_decimal` for a presentment visitor. |
| `fluent_cart/coupon/resolve_coupons` | `CouponCurrency::convert()` at priority 99 converts fixed amounts / thresholds on unsaveable copies |
| `fluent_cart/cart/cart_data_items_updated` | `CartCurrency::afterSave()` fires it with scope `currency_repriced` (`scope_data` = the new lock) after a re-price, so tax and shipping listeners recalculate |
| `fluent_cart/admin_app_data` | Pro adds `addon_report_sidebar` (Reports → Export item) for users with `reports/export` |
| `fluent_cart/loading_app` | Pro enqueues `accounting-export/accounting-export.js` |
| `fluent_cart_routes` (JS, `wp.hooks`) | the accounting-export entry adds the `reports_export` child route |

## Example: a live feed provider

```php
add_filter('fluent_cart/currency/rate_providers', function ($providers) {
    $providers['my_feed'] = __('My FX feed', 'my-plugin');
    return $providers;
});

// On your own schedule, when my_feed is the selected provider (needs FluentCart Pro):
$result = \FluentCartPro\App\Modules\MultiCurrency\RateStore::record('GBP', '0.791234', 'my_feed');
if (is_wp_error($result)) {
    // invalid_rate: not storable in DECIMAL(24,12)
    // rate_out_of_band: moved > 10% — the old rate stays active
}
```

## Example: charm pricing ending in .90

```php
add_filter('fluent_cart/currency/rounding_rule', function ($rounded, $context) {
    if ($context['currency'] === 'EUR' && $context['rule'] === 'up_1') {
        return max(0, $rounded - 10); // €40.00 → €39.90
    }
    return $rounded;
}, 10, 2);
```
