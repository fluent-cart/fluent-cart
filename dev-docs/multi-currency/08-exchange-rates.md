# Multi-Currency — Exchange Rates

> See [README.md](README.md) for the full file map.

---

## Meaning and storage

A rate is units of the quote currency per **1** base unit. Stored only in `fct_currency_rates` (append-only), which belongs to FluentCart Pro; core resolves rates through a filter and keeps none ([02-database-schema.md](02-database-schema.md)). A rate is written only if `CurrencySnapshot::storableRate()` accepts it: numeric, greater than zero **after** rounding to 12 decimals, at most 12 integer digits — exactly what `DECIMAL(24,12)` stores, checked on the normalized decimal string (no float rounding decides it). Anything else is refused (`invalid_rate`), so a tiny input can never be saved as 0 and replace a working rate. Rate `1` means the base currency only.

## `ExchangeRateService` (core)

| Method | Does |
|---|---|
| `current($quote, $context)` | `{rate, rate_id, source, margin, effective_at}` from `fluent_cart/currency/exchange_rate` (core passes `null`), then the margin; `null` without a valid rate — callers refuse the currency, never fall back to 1. Without Pro every non-base currency is `null` |
| `primeRates($quotes)` | fires `fluent_cart/currency/prime_rates` so the store loads many rates in one query |
| `flushCache()` | fires `fluent_cart/currency/rates_flushed` |

## `RateStore` (FluentCart Pro, `app/Modules/MultiCurrency/RateStore.php`)

| Method | Does |
|---|---|
| `storedRate()` | answers `fluent_cart/currency/exchange_rate` at priority 5 with the active row; an array from an earlier callback passes through |
| `activeRow($quote)` / `activeRows($quotes)` | newest row with `effective_at <= now` for (base, quote), memoised per request; `activeRows()` reads the uncached ones in one query |
| `record($quote, $rate, $source, $args)` | validates (`storableRate()`), applies the sanity band to automated rates, inserts a row, flushes caches, fires `rate_changed`; `WP_Error` `invalid_currency` / `invalid_rate` / `rate_out_of_band` / `rates_unavailable` |
| `history($quote, $limit)` | recent rows for the History dialog |
| `isStale($row, $maxAgeHours)` | for the stale-feed warning |
| `movesTooFar($previous, $next)` | sanity band check |
| `flushCache()` | per-request memo; runs on `fluent_cart/currency/rates_flushed` |

Not registered when core still ships `FluentCart\App\Models\CurrencyRate` (a pre-release core reads the table itself).

## Sources

| Source | Where | How |
|---|---|---|
| Manual | Pro (settings API) | merchant enters `1 USD = [ ] GBP`; each save is a new row (`created_by` = user) |
| ECB | Pro `EcbRateProvider` (slug `ecb`) | opt-in as the rate provider; daily feed `eurofxref-daily.xml`; non-EUR bases use cross rates `(EUR→quote) ÷ (EUR→base)`; Action Scheduler hook `fluent_cart_pro/currency/refresh_ecb_rates` daily at 16:00 UTC (after the ECB's ~16:00 CET publication) while multi-currency is on and ECB is the provider — scheduled / unscheduled on settings save (which also refreshes at once) and `admin_init`, and unscheduled when Pro is deactivated; rows go through `record()` (sanity band applies); the screen shows ECB's "reference rates, for information only" note |
| Paid intraday feed | — | not built; would register through `fluent_cart/currency/rate_providers` and write with `record()` |

## Safeguards

| Safeguard | Rule |
|---|---|
| Margin | in `ExchangeRateService::current()`, before the rate is frozen. Default: a `manual` row keeps its own margin (`0` unless an `exchange_rate` filter supplies one); a feed row while the provider setting is **manual** gets `0` (the margin field is hidden then, so a leftover feed row is never marked up unseen); a feed row while a feed is selected gets `MultiCurrencySettings::rateMargin()` (0–10%). Filter `fluent_cart/currency/fx_margin`. The frozen order rate is the rate after margin |
| Sanity band | an automated rate moving more than 10% from the previous row is not activated (`rate_out_of_band`, action `rate_rejected`, activity log); filter `fluent_cart/currency/rate_sanity_band`. Manual rates are not banded |
| Stale feed | settings warn when an automated rate has not updated for 3+ days; selling continues at the last good rate — never falls back to 1 |
| Rate changed | `fluent_cart/currency/rate_changed` fires for page-cache purges |
| Base currency lock | changing the store currency is refused while multi-currency is on and orders exist (`MultiCurrencySettings::guardBaseCurrencyChange()`) |

## Old orders without a rate

Orders placed in another currency before multi-currency existed stay `legacy_unknown`. No rate is looked up for them afterwards: they stay out of converted totals, and reports show how many were left out.

## ECB history (Pro)

Pro's ECB provider answers `fluent_cart/currency/historical_rate` for the accounting export's dated ECB columns ([11-accounting-export.md](11-accounting-export.md)):

- `apply_filters(null, {base, quote, date: 'Y-m-d'})` returns `{rate, source}` (the rate that day), `null` (no rate that day, never guessed) or a `WP_Error` (the provider could not answer at all). A provider that receives an array or a `WP_Error` from an earlier one returns it unchanged.
- ECB walks back up to 7 days to the last publication. History is `eurofxref-hist.xml`, downloaded at most once per request; a parsed series is cached per pair for 12 h (`fct_ecb_hist_{BASE}_{QUOTE}`), an empty series too (the feed does not publish that currency). A failed download or broken feed is returned as a `WP_Error`, remembered for the rest of that request only, and **never cached**.

ECB does not publish every currency (no BDT, for example); those can only be entered manually.

## Settlement (payout) rate

Not recorded. Stripe and PayPal charge in the presentment currency; a conversion happens only at payout when the merchant's account settles in another currency, which the merchant reconciles in the gateway dashboard.
