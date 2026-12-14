# Multi-Currency — Configuration

> See [README.md](README.md) for the full file map.

---

## Settings screen

FluentCart → Settings → **Multi-Currency** (`resources/admin/Modules/Settings/MultiCurrencySettings.vue`, route `settings/multi-currency`).

| Card | Fields |
|---|---|
| Sell in more than one currency | enable switch; base currency (locked note when orders exist) |
| Exchange rates | rate source (Manual / ECB in Pro); provider note; margin (0–10%, shown only while a feed is the source); stale-feed warning |
| Currencies | per currency: rate (`1 USD = [ ] GBP`, Set rate, History), **Pricing** (adjustment %, rounding, charm, preview "100 USD sells at …" at the shopper's rate, margin included), Remove; add a currency |
| Rate changes | how long converted prices keep the previous rate, in minutes (0–1440, default 0 = new rate at once) |

## Option `multi_currency_settings`

| Key | Type | Default | Validation (`MultiCurrencySettings::normalize()`) |
|---|---|---|---|
| `enabled` | `yes` / `no` | `no` | |
| `currencies` | list of `{code, rounding, charm, adjustment}` | `[]` | code must be a supported currency, not the base, not three-decimal (KWD, BHD…), no duplicates; unknown rounding / charm → `none`; adjustment clamped to −50 … 100 |
| `rate_lock_minutes` | int | 0 | 0 … 1440 |
| `rate_provider` | slug | `manual` | must be a registered provider |
| `rate_margin` | float | 0 | 0 … 10, 2 decimals |

Saving fires `fluent_cart/currency/settings_saved` (`{settings}`); Pro's ECB provider uses it to schedule or unschedule its refresh. The screen does not allow saving until the settings have loaded, so a half-loaded form can never overwrite them.

## REST endpoints

Registered by FluentCart Pro (`fluent-cart-pro/app/Modules/MultiCurrency/Http/routes.php`, controller `MultiCurrencyController`); without Pro these routes do not exist. All under `fluent-cart/v2`, policy `StoreSettingsPolicy`, permission `store/settings`.

| Method | Route | Body / params | Returns |
|---|---|---|---|
| GET | `settings/multi-currency` | — | `settings`, `base_currency`, `base_currency_locked`, `available_currencies` (`code`, `label`, `sign`, `decimals`), `rounding_options`, `charm_options`, `rate_providers`, `rate_provider_notes`, `rates` (active row per currency, from Pro's `RateStore`) |
| POST | `settings/multi-currency` | any of `enabled`, `currencies[]`, `rate_lock_minutes`, `rate_provider`, `rate_margin` (request `MultiCurrencySettingsRequest`); keys not sent keep their saved value | the same payload + `message`; 422 on an invalid currency |
| GET | `settings/multi-currency/rates` | `currency` | `{currency, rates[]}` history |
| POST | `settings/multi-currency/rates` | `currency`, `rate` (string, keeps 12 decimals; request `CurrencyRateRequest`) | `{message, rate}`; 422 with the message of `invalid_currency` / `invalid_rate` / `rates_unavailable` (rates table not installed yet; manual rates are not banded) |

Pro accounting export routes: [11-accounting-export.md](11-accounting-export.md).

Admin create order: `OrderResource::updatedPlaceOrder()` accepts `currency`; the Create Order screen's picker is fed by `MultiCurrencyAdmin::orderCurrencies()`.
