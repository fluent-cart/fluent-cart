# Radar field + module mapping

Always fetch live IDs (`radar-list-products`, `radar-list-modules`, `radar-list-members`) — names
below are for matching, IDs drift.

## Fields (`radar-create-issue`)

| Field | Value |
|---|---|
| `product_id` | FluentCart core **and** Pro → "FluentCart". Detect from the report; ask if ambiguous. |
| `title` | `[<label>] <finding title>`, under 255 chars. |
| `type` | `bug`. `audit` for needs-review items, or when asked. `blocker` only when asked (it always blocks the release — never pair it with `blocks_release: false`). |
| `severity` | `critical` / `high` / `medium` / `low`. Normalize `MED` → `medium`. Included informational items → `low`, original wording kept. Missing, conflicting or CVSS-only → propose with a reason, or ask. Never silently default. |
| `status` | `reported` for active/unspecified. needs-review → `investigating`. dismissed → `wont_fix`. fixed → `fixed`. Report-derived, not verified. |
| `module_id` | From the table below. Omit if nothing matches. |
| `customer_impact` | Baseline: critical/high → `high`, medium → `medium`, low → `low`. Depart from it when the stated effect justifies it and say why — e.g. a medium that leaks personal data or paid files is `high`. A privileged-role prerequisite does not by itself mean no impact. |
| `blocks_release` | `false` unless asked. |
| `release_id` | Unset unless asked. A blocking issue without one targets the next release. |
| `assignee_id` | Unset. Module owner is a suggestion only. |
| `external_url` | A real issue/advisory/PR link. **Never an mdread `#k=` link** (the fragment is the decryption key), never a local path or exploit URL. Omit when there isn't one. |
| `description` | Readable write-up: defect, prerequisites, impact, fix, tests, reported limitations. **HTML-rendered — escape `<` and `>`.** |
| `report` | Full finding Markdown, verbatim, plus your triage notes kept visibly separate. 500 KB max. |
| `notes` | Plain text: source filename + SHA-256, label, audited revision, module/impact rationale, and that it's an unverified import. |

## Path → FluentCart module

Match the feature that owns the defect, not every incidental caller. Prefer the most specific
match; for cross-module findings pick the owning sink and note the secondary module.

| Module | Matches |
|---|---|
| Payment Gateways | `app/Modules/PaymentMethods`, `app/Services/Payments`, `app/Services/CustomPayment`, `PaymentMethodController`, Stripe/PayPal/Paddle/Mollie/Authorize.Net/Paystack/Airwallex, webhook/IPN **receipt** + signature verification, gateway confirmation/binding |
| Checkout | `app/Services/CheckoutService`, `api/Checkout/CheckoutApi`, `CheckoutController`, `CheckoutFieldsController`, `WebCheckoutHandler`, `app/Modules/Turnstile`, order bump, checkout pricing |
| Cart | `CartController`, frontend cart, `FrontendControllers`, cart ownership/session |
| Subscriptions & Renewals | `app/Modules/Subscriptions`, `app/Modules/StoreManagedRenewal`, `RenewalController`, `PlanUpgradeService`, `SubscriptionResource`, dunning, billing interval |
| Orders & Refunds | `app/Services/OrderService`, `OrderController`, `OrderResource`, `OrderOperationResource`, status transitions, refunds, order route binding |
| Coupons & Discounts | `app/Modules/Coupon`, `app/Services/Coupon`, `CouponsController`, `CouponResource` |
| Tax | `app/Modules/Tax`, `app/Services/Tax`, `Tax*Controller`, EU VAT |
| Multi-Currency | `app/Modules/MultiCurrency`, `MultiCurrencyController`, conversion, accounting export |
| Integrations | `app/Modules/Integrations`, `app/Modules/IntegrationActions`, `app/Modules/ProductIntegration`, `IntegrationController`, MailChimp/FluentCRM/FluentCommunity/FluentSupport, Pro `WebhookConnect`/`WPUserConnect`, webhook **delivery** to an attacker-chosen URL (SSRF) |
| Customer Identity | `app/Services/CustomerIdentity`, guest/customer binding, identity verification, login / `wp_signon`, auth rate-limiting |
| WooCommerce Migrator | `app/Modules/WooCommerceMigrator` |
| Dashboard & Reports | `app/Modules/ReportingModule`, `app/Services/Report`, `Http/Controllers/Reports`, `DashboardController`, report export |
| Products & Variations | `ProductController`, `ProductVariationController`, `AttributesController`, `Product*Resource`, `app/Models/BatchQuery/Batch`, product/variant SQL |
| Inventory & Stock | `app/Modules/StockManagement`, Pro `AdvancedInventory` |
| Customers & Customer Portal | `CustomerController`, `CustomerResource`, `CustomerAddressResource`, `OrderAddress`, customer dashboard, addresses, profile object checks |
| Shipping | `app/Modules/Shipping`, zones/methods/rates |
| Email Notifications | `app/Services/Email`, `Mailer`, `EmailNotificationController`, templates |
| Storefront & Gutenberg Blocks | `app/Modules/Templating`, `app/Services/Theme`, `app/Services/Renderer`, `app/Services/Widgets`, `TemplateController`, blocks/widgets/shortcodes |
| Product Reviews | `app/Modules/Reviews`, `app/Services/Reviews`, `ProductReviewController` |
| Settings & Onboarding | `SettingsController`, `ModuleSettingsController`, `OnboardingController`, Pro `app/Services/Onboarding`, installer |
| File Storage & Downloads | `app/Modules/StorageDrivers`, `app/Services/FileSystem/Drivers` (`S3Driver`, `LocalDriver`, `R2`), `StorageController`, `ProductDownloadablesController`, `FileUploadController`, `FileDownloader`, download URLs / tokens / signed cloud URLs / path traversal |
| Activity Logs, Notes & Labels | `ActivityController`, `NotesController`, `LabelController` |
| MCP / AI | `app/Modules/MCP`, `McpSettingsController`, MCP abilities/transport |

Common cases: download URL or signed S3/R2 link → **File Storage & Downloads**. Webhook *delivery*
SSRF → **Integrations**; webhook *receipt* signature → **Payment Gateways**. Login / credential
rate-limit → **Customer Identity**. Bulk product/variant SQL → **Products & Variations**.

No match (generic helper, model concern, dev CLI) → leave `module_id` unset and say why.
