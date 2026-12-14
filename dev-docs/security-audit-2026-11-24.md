# Security audit — FluentCart 2.3.3 + FluentCart Pro 2.3.3

**Audit date:** 2026-11-24
**Audit mode:** hybrid (static review plus authorized runtime on community.lab)
**Audit purpose:** full-audit
**Evidence perspective:** worktree (clean) over the commits listed below
**Auditor:** Claude Code with the `wp-plugin-security` skill (7 parallel class reviewers + lead verification)

> **Confidential.** This file describes unpatched vulnerabilities. Do not commit it to a
> public branch, the public mirror, or a PR description until the fixes ship.

## Executive summary

The audit covered FluentCart core and Pro: the REST API (about 500 unique routes),
nopriv AJAX, the web-route dispatcher, blocks and shortcodes, payment gateways and webhooks,
the customer portal, the licensing server, integrations, files, and the release ZIPs.

The two most serious issues are both reachable by a **FluentCart staff role that is not a
WordPress administrator**:

1. **F-01 (HIGH):** the advanced filter on every admin list runs any model method named in
   the request. A read-only `worker` can `TRUNCATE` store tables and `wp_users`, and can read
   password hashes through a boolean oracle. I proved the method call and the hash oracle over HTTP.
2. **F-02 (HIGH):** a FluentCart `manager` can give itself the WordPress `editor` role and the
   FluentCart `super_admin` role through the "WP User" integration feed.

No anonymous path leads to code execution, SQL injection, or a stored XSS that runs script.
Anonymous and subscriber runtime sweeps found no admin route that answers a low-privilege caller.

Three payment items are rated HIGH candidates but stay **needs-review**, because each depends on
gateway behaviour that only a sandbox payment can prove (PayPal payee, PayPal plan override,
Paddle `custom_data`).

### Active severity counts

| Critical | High | Medium | Low | Informational | Total active |
|---:|---:|---:|---:|---:|---:|
| 0 | 2 | 7 | 8 | 0 | 17 |

Only confirmed active vulnerabilities are counted. 0 fixed/remediated, 12 needs-review, and
33 hardening items are listed separately.

## Scope and provenance

| Component ID | Name/version | Canonical root | Revision/dirty state | Relationship / activation | Release artifact |
|---|---|---|---|---|---|
| core | FluentCart 2.3.3 | /Users/jewel/packages/github-repos/fluent-cart | worktree over `1badaea127` (develop); clean | required | `builds/fluent-cart-2.3.3.zip` (file list inspected) |
| pro | FluentCart Pro 2.3.3 | /Users/jewel/packages/github-repos/fluent-cart-pro | worktree over `4b121b7822` (develop); clean | requires core | `builds/fluent-cart-pro-2.3.3.zip` (file list inspected) |

**In scope:** first-party PHP, admin and public JS **source**, block editor source, route
registration, the WPFluent framework request/policy/ORM code that the routes depend on, and
the release ZIP file lists.
**Out of scope:** separate add-on plugins (builder add-ons, add-on gateways), fluentcart.com
servers (update server, Stripe Connect broker), third-party gateway behaviour.
**Limitations:** no payment, order, refund, or settings change was made on the lab. All
financial findings are static traces. `npm audit` / `composer audit` were not run (they send
the dependency list to third parties).
**Existing worktree changes:** none in either repo; nothing was changed by the audit except this file.

## Architecture and attacker model

**Architecture:** WPFluent router on the WP REST API (`fluent-cart/v2`), policies per route group,
a custom permission system (`_fluent_cart_admin_role` user meta, Pro roles), nopriv AJAX for
checkout, a `?fluent-cart=` web-route dispatcher, ~28 dynamic blocks, shortcodes, Action
Scheduler jobs, gateway webhooks, a public licensing API (Pro), an MCP module, and a Vue 3 admin SPA.

| Actor/credential | How obtained | Intended authority | Surfaces reachable |
|---|---|---|---|
| Anonymous visitor | none | browse, cart, checkout, pay | public REST, nopriv AJAX, web routes, webhooks, license API |
| Customer (subscriber) | registers or buys | own orders, subscriptions, licenses, downloads | `customer-profile/*`, portal actions |
| Contributor | site role | drafts only | block attributes, previews |
| FluentCart `worker` / `accountant` | assigned by a WP admin (Pro) | read-only store views | admin list routes with `*/view` |
| FluentCart `manager` | assigned by a WP admin (Pro) | manage store, no `store/sensitive` | products, orders, customers, coupons, integrations |
| FluentCart `super_admin` (non-WP-admin) | assigned by a WP admin (Pro) | all store permissions except `is_super_admin` routes | plus `store/sensitive` |
| WordPress administrator | site owner | everything | everything |

A FluentCart role can sit on any WordPress user, including a Subscriber. This makes the
staff → WordPress boundary a real trust boundary (F-01, F-02, F-03).

## Default and assessed configuration

| Setting | Product default | Assessed value (lab) | Security consequence |
|---|---|---|---|
| `user_account_creation_mode` | `all` | default | enables F-05 |
| `auto_login_after_account_creation` | `yes` | default | enables F-05 |
| `require_customer_email_verification` | `yes` | `no` | F-05 still applies with `yes` (new account is never marked unverified) |
| Pro `wp_user` integration | registered, enabled | enabled (global + product scope) | enables F-02 |
| `using_faker` | `false` | `false` | Faker routes off |
| MCP module | off unless enabled | not exercised | — |
| Review mode | not `anyone` | default | F-14 needs `anyone` |

## Supported-version matrix

| WordPress | PHP | Declared support | Tested locally | Security-relevant difference | Evidence mode / affected |
|---|---|---|---|---|---|
| 7.1.5 | 8.4.25 | PHP ≥ 7.4 | yes (community.lab, single site) | none found that changes a conclusion | runtime for F-01; static for the rest |
| older WP (pre-6.x) | 7.4 | declared | no | `wp_generate_uuid4()` used `mt_rand()` on old WP, weakening uuid-based bearer links (needs-review N-07) | static |

Multisite was not tested.

## Public entry-point and authorization coverage

### Reconciled counts

| Component | Source kind | REST (unique) | AJAX | admin-post | render | jobs/CLI | other | Reviewed / total |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| core + pro | first-party (live router) | 504 | 18 (9 nopriv) | 0 | 8 shortcodes, 28 blocks | 47 jobs, 1 CLI | web-route dispatcher, gateway listeners, license API | all route groups mapped; see gaps |

The REST count comes from reflecting the live WPFluent router on the lab (504 unique
method+path rows; WP's route index lists 1,452 handler entries because of aliases).

### Authorization matrix (by policy)

| Effective policy | Routes | Check | Status |
|---|---:|---|---|
| ProductPolicy / OrderPolicy / CustomerPolicy / Coupon / Integration / Review / Label / Dashboard / OrderBump / AccountingExport / License | ~200 | `hasRoutePermissions()` on route meta | reviewed; F-01 sits behind `*/view` here |
| StoreSettingsPolicy | 61 | route meta; gateway/storage/MCP settings need `is_super_admin` | reviewed, no secret leak to staff |
| ReportPolicy | 56 | `reports/view` | reviewed |
| StoreSensitivePolicy | 54 | `store/sensitive` only; **ignores meta** | F-04 |
| AdminPolicy | 36 | `manage_options` | reviewed |
| CustomerFrontendPolicy | 31 | logged in + not unverified | reviewed; object scope holds |
| PublicPolicy | 22 | open | reviewed; only public data |
| LicenseReport / SavedViews / AdvanceFilter / User | 13 | custom | reviewed |

**Not reviewed / conditional gaps:** builder integrations under `app/Modules/Templating/**`;
Pro email block renderers beyond the shared SmartCode parser; ~80 `sprintf` returns in the
review-list and media-carousel inner blocks (attribute reads checked only); S3/R2 signing
in depth; subscription trial/signup-fee math; multisite.

**Uncovered paths:** none known; extension-filter routes added by third-party plugins are out of scope.

## Confirmed active vulnerabilities

### F-01 — Advanced filter runs any model method from the request (TRUNCATE, password-hash oracle)

**Component/revision:** core (sink) / worktree over `1badaea127`; pro enables the path
**Class/severity/confidence:** CWE-470, CWE-89, CWE-200 / HIGH / high
**Lowest attacker role:** FluentCart `worker` or `accountant`. Any WP user (for example a Subscriber) can hold either role. Both include `orders/view`.
**Prerequisites/preconditions:** Pro active (the advanced filter runs only with Pro).
**Verification mode:** static-trace, authorized-runtime

- **Registration:** `core:app/Http/Routes/api.php:540-543` (`GET orders`, `OrderPolicy`, meta `orders/view`).
- **Authentication:** WP REST cookie + `X-WP-Nonce` or application password.
- **Actor authorization:** `core:app/Services/Permission/PermissionManager.php:65-99` gives `orders/view` to `worker` and `accountant`.
- **Object authorization:** not applicable. The flaw is that the request chooses the method and column, not the object.
- **Source-to-sink:** `core:app/Services/Filter/BaseFilter.php:432-433` copies `relation` and `column` from the request. Nothing checks them against the option catalog. `core:app/Services/Filter/Concerns/HandleRelationalFilter.php:19-60` passes them to `has()` / `whereHas()`. `core:vendor/wpfluent/framework/src/WPFluent/Database/Orm/Concerns/QueriesRelationships.php:883` runs `$this->getModel()->{$relation}()`. An unknown name goes through `Model::__call` to the query builder (`truncate`, `count`, `dd`). The same sink is reached from every `*Filter::fromRequest()` list, Pro DataExport, and Pro saved-view replay.

**Runtime proof (community.lab):** I used a throwaway Subscriber and gave it the FluentCart `worker` role. I removed the role afterwards.
- `relation=count` returned HTTP 500 `Call to a member function getRelationExistenceQuery() on int`. The method named in the request ran.
- `relation=customer.wpUser, column=user_pass, operator=contains, value=$` returned `total=4`. The same request with an impossible value returned `total=0`. The hash oracle works.
- `truncate` was not run.

**Impact:** a read-only staff member can wipe orders, customers, `wp_users` and any other table a relation reaches. They can also read administrator password hashes one character at a time and crack them offline.
**Limitations:** cracking a hash depends on password strength. I traced the destructive call in source but did not run it.
**Recommended fix:** build each filter item from the option catalog in `BaseFilter::parseSearchGroups()`:
- Take `filter_type`, `relation` and `column` from the catalog entry.
- Keep only `operator` and `value` from the request.
- Drop any source pair that is not in the catalog.

Pro `SourceReportFilterService::normalizeItem()` already works this way. This one change covers REST lists, DataExport and saved-view replay.
**Regression tests:**
- A `worker` sends `relation=truncate`, `relation=count`, or `relation=customer.wpUser&column=user_pass`. Each is rejected and no query runs.
- A catalog relation still filters.
- A saved view with a forged relation is refused.

### F-02 — FluentCart Manager gives itself WordPress roles and FluentCart super_admin through the WP User feed

**Component/revision:** pro (sink) + core (routes) / worktree
**Class/severity/confidence:** CWE-269, CWE-915 / HIGH / high
**Lowest attacker role:** FluentCart `manager`. The role needs `products/edit` or `integrations/manage`.
**Prerequisites/preconditions:**
- Pro is active and the `wp_user` integration is on (the default).
- The manager places one paid order. A $0 product or a 100% coupon works, and the manager can create both.

**Verification mode:** static-trace (read-only runtime checks of the role list and the integration state)

- **Registration:** `core:app/Http/Routes/api.php:364-366` (global feed, `integrations/manage`) and `core:app/Http/Routes/api.php:970-972` (product feed, `products/edit`).
- **Authentication:** WP REST cookie + nonce.
- **Actor authorization:** `core:app/Services/Permission/PermissionManager.php:24-63` gives the manager both permissions. No `promote_users` or `manage_options` check exists on the path.
- **Object authorization:** the manager's own customer row is linked to their account, so `$isEmailMatch` is false (`pro:app/Modules/Integrations/WPUserConnect.php:196-200`) and both writes below run.
- **Source-to-sink:**
  - `core:app/Modules/Integrations/IntegrationHelper.php:53-90` checks the feed's keys, not its values, and the feed is stored as sent.
  - `pro:app/Modules/Integrations/WPUserConnect.php:157-166` refuses only the literal `administrator` role.
  - `pro:app/Modules/Integrations/WPUserConnect.php:218-240` writes every meta key in the map with `update_user_meta()`. `_fluent_cart_admin_role = super_admin` passes the smart-code step unchanged.
  - `pro:app/Modules/Integrations/WPUserConnect.php:242-251` calls `set_role()` or `add_role()`.

**Impact:**
- The manager becomes a WordPress Editor. On a single site, Editor has `unfiltered_html`, so the manager can put script in a post and take over an admin session.
- The manager also becomes a FluentCart `super_admin`.
- If a third-party role has `promote_users` or `manage_options`, the manager can take that role and get direct site takeover.
- Combined with F-03, the same feed can demote an administrator.

**Limitations:** no feed was saved and no order was placed on the lab.
**Recommended fix:**
- Require `promote_users` (or `manage_options`) to save a `wp_user` feed.
- Allow only roles that lack `manage_options`, `promote_users`, `edit_users` and `unfiltered_html`.
- Block meta keys ending in `capabilities` or `user_level`, plus `session_tokens` and `_fluent_cart_admin_role`.
- Never run the feed against a user who has `manage_options`.

**Regression tests:**
- A manager saves a feed with `user_role=editor` → 403.
- An admin saves the same feed → allowed.
- A feed that maps `_fluent_cart_admin_role` → refused.

### F-03 — `customers/manage` links any WordPress account (including admins) to a customer and rewrites its profile

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-639, CWE-915 / MEDIUM / high
**Lowest attacker role:** FluentCart `manager`
**Prerequisites/preconditions:** Pro roles. For the attach route, the target account has no customer row, which is true for most admins.
**Verification mode:** static-trace

- **Registration:** `core:app/Http/Routes/api.php:789-791` (`POST customers/{id}/attachable-user`). `PUT customers/{id}` is a second path.
- **Authentication:** WP REST cookie + nonce.
- **Actor authorization:** `customers/manage` only.
- **Object authorization:** missing. `core:app/Http/Requests/AttachUserRequest.php:17-35` checks only that the target user exists. There is no `edit_user` check and no check of the target's capabilities.
- **Source-to-sink:**
  - `core:app/Http/Controllers/CustomerController.php:442-476` sets `$customer->user_id` from the request.
  - `core:app/Http/Requests/CustomerRequest.php:77` and `core:app/Models/Customer.php:39` let `PUT` mass-assign `user_id`.
  - `core:api/Resource/CustomerResource.php:517-563` then calls `wp_update_user` on the linked account.

**Impact:** store staff can change an administrator's names, nicename, display name and URL. They can also point account-based features (F-02, LMS and community enrolment) at an administrator.
**Limitations:** email changes are blocked for non-admins, so this alone does not take over an account.
**Recommended fix:**
- Require `current_user_can('edit_user', $target)`.
- Refuse a target with `manage_options` unless the caller has it.
- Remove `user_id` from `CustomerRequest::sanitize()`.

The frontend path at `core:api/Resource/CustomerResource.php:165` already makes the `edit_user` check.
**Regression tests:**
- A manager attaches an admin account → 403.
- A manager sends a `PUT` with `user_id` → the field is ignored.
- An admin attaches the same account → allowed.

### F-04 — StoreSensitivePolicy ignores route meta: `is_super_admin` PDF and seller routes are open to `store/sensitive`

**Component/revision:** core (policy) + pro (routes) / worktree
**Class/severity/confidence:** CWE-863 / MEDIUM / high
**Lowest attacker role:** a non-WP-admin user who holds the FluentCart `super_admin` role
**Prerequisites/preconditions:** Pro active.
**Verification mode:** static-trace, authorized-runtime (read-only router reflection)

- **Registration:** `pro:app/Http/Routes/api.php:54-90` registers 11 `settings/pdf-templates/*` routes with meta `is_super_admin`.
- **Authentication:** WP REST cookie + nonce.
- **Actor authorization:** `core:app/Http/Policies/StoreSensitivePolicy.php:9-16` checks only `store/sensitive` and never reads the meta.
- **Object authorization:** not applicable (store-wide settings).
- **Source-to-sink:** `pro:app/Http/Controllers/PdfTemplateProController.php:225-286` (`saveSellerDetails`) saves `seller_bank_iban` and the legal details. `pro:app/Http/Controllers/PdfTemplateProController.php:95-120` stores `pdf_structure` raw.

**Impact:** a non-admin can change the IBAN and legal details printed on every customer invoice. This enables payment-redirection fraud.
**Limitations:** I did not prove what the raw `pdf_structure` markup does when it renders.
**Recommended fix:** make `StoreSensitivePolicy` enforce route meta when it is present, or move these routes to `AdminPolicy`. Sanitize `pdf_structure` on save.
**Regression tests:**
- A non-admin `super_admin` user sends `POST settings/pdf-templates/seller-details` → 403.
- A WP admin sends it → allowed.

### F-05 — Guest checkout signs the buyer in to a new account under any unused email (account pre-takeover)

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-287, CWE-640 / MEDIUM / high
**Lowest attacker role:** anonymous
**Prerequisites/preconditions:**
- Default settings.
- No WP user and no order exist for the target email.
- The attacker completes one paid order (a $0 product makes it free), and payment is confirmed inside the attacker's own browser request.

**Verification mode:** static-trace

- **Registration:** the checkout place-order path. `core:app/Listeners/Order/OrderPaid.php:24` runs on the paid event.
- **Authentication:** none. The buyer is a guest.
- **Actor authorization:** `core:app/Listeners/Order/OrderPaid.php:37` creates the account when `user_account_creation_mode = all`, the default at `core:api/StoreSettings.php:88`.
- **Object authorization:** missing. `core:app/Listeners/Order/OrderPaid.php:43` checks only for other orders. Nothing proves the buyer owns the email.
- **Source-to-sink:**
  - `core:app/Listeners/Order/OrderPaid.php:58-63` calls `AuthService::makeLogin()`, which sets a remember-me cookie (`core:app/Services/AuthService.php:151-155`).
  - The new account is never marked unverified, so `core:app/Http/Policies/CustomerFrontendPolicy.php:12` admits it to the portal.

**Impact:**
- The attacker holds a session on an account with the victim's email and can set a password.
- The victim's later guest orders attach to the same customer row. The attacker then sees their orders, addresses, downloads and license keys.
- Integrations keyed on the WP user (LMS, community, CRM) treat the attacker as the victim.

**Limitations:** WordPress sends the victim a new-user email, and the victim can take the account back with a password reset.
**Recommended fix:** do not auto-login an account whose email is unproven. Either call `EmailVerificationService::markUnverified()` on accounts created from checkout, or skip `makeLogin()` for guests and rely on the set-password email.
**Regression tests:**
- A guest checkout with a fresh email creates the account but sets no auth cookie, or the account is marked unverified.
- A logged-in buyer's flow is unchanged.

### F-06 — Paid renewal orders bypass the subscription check on downloads

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-285, CWE-840 / MEDIUM / high
**Lowest attacker role:** a customer with at least one paid renewal
**Prerequisites/preconditions:** a subscription product that has files and no license, and a subscription that has ended.
**Verification mode:** static-trace (the lab has no renewal orders)

- **Registration:** `core:app/Http/Routes/frontend_routes.php:65` (`GET customer-profile/downloads`).
- **Authentication:** logged in, under `CustomerFrontendPolicy`.
- **Actor authorization:** the caller must be a customer.
- **Object authorization:** `core:app/Http/Controllers/WebController/FileDownloader.php:82-92` runs `hasAccessValidity()` only when `$order->subscriptions` is not empty. `core:app/Models/Order.php:210-213` keys `subscriptions()` on `parent_order_id`, so a renewal order has no subscriptions and falls through to `$canBeDownloaded = true`.
- **Source-to-sink:** `core:app/Http/Controllers/FrontendControllers/CustomerProfileController.php:569-588` signs one link that carries both the parent and the renewal order ids.

**Impact:** the customer keeps permanent download access to subscription files after the subscription ends, including every later version.
**Limitations:** licensed products are protected by the Pro `can_be_downloaded` filter.
**Recommended fix:** in `FileDownloader`, resolve the subscription through `parent_id ?: id` before the validity check.
**Regression tests:**
- Paid parent + paid renewal + expired subscription → download refused.
- Active subscription → download allowed.

### F-07 — Local-storage product files sit in public uploads with no deny file

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-552, CWE-425 / MEDIUM / medium
**Lowest attacker role:** anonymous, with a known or guessed file name
**Prerequisites/preconditions:** the store uses the Local driver, and the web server serves `wp-content/uploads` directly.
**Verification mode:** static-trace (no local-driver files exist on the lab)

- **Registration:** a direct web-server request to `/wp-content/uploads/fluent-cart/<name>`.
- **Authentication:** none.
- **Actor authorization:** none, because the request bypasses PHP.
- **Object authorization:** none, because the signed download route is skipped.
- **Source-to-sink:**
  - `core:app/Services/FileSystem/Drivers/Local/LocalDriver.php:41-55` creates `uploads/fluent-cart` with no `.htaccess` or `index.php`. No file in core or Pro writes a deny rule.
  - `core:app/Services/FileSystem/Drivers/Local/LocalDriver.php:147` names each file `<name>__fluent-cart__.<unix time>.<ext>`.

**Impact:**
- A buyer who sees the file name keeps a direct URL. That URL skips revocation, refunds and download limits.
- Others can guess the name from the product's publish date.
- Paid goods leak.

**Limitations:** an nginx site with no rule for `uploads` behaves the same way. A host with a deny rule is not affected.
**Recommended fix:**
- Store the files outside the web root, or write a deny-all `.htaccess` and an `index.php` when the directory is created.
- Use a random part in the file name instead of the upload time.
- Document the nginx deny rule.

**Regression tests:**
- After an upload, `.htaccess` and `index.php` exist in the directory.
- The stored name has a random part.

### F-08 — Coupon email restriction checks the cart email, not the order email

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-863 / MEDIUM / high
**Lowest attacker role:** anonymous or any customer
**Prerequisites/preconditions:** a coupon with `email_restrictions`, and an attacker who knows one allowed address or the domain pattern.
**Verification mode:** static-trace

- **Registration:** nopriv AJAX `fluent_cart_checkout_routes` (`save_checkout_data`, `apply_coupon`) and place-order.
- **Authentication:** public checkout nonce.
- **Actor authorization:** none needed (public checkout).
- **Object authorization:** the cart is bound to the device cookie, which is correct. The flaw is the email check.
- **Source-to-sink:**
  - `core:app/Hooks/Cart/WebCheckoutHandler.php:935-937` sets `$cart->email` from `billing_email`.
  - `core:app/Services/Coupon/DiscountService.php:373-389` checks the restriction against `$this->cart->email`.
  - `core:api/Checkout/CheckoutApi.php:259` replaces the cart email with the real customer email after the re-check at `core:api/Checkout/CheckoutApi.php:112`.
  - `core:api/Checkout/CheckoutApi.php:374` builds the discount lines without re-checking.

**Impact:** partner, staff, student and "issued to you" coupons work for anyone who names one allowed address once.
**Limitations:** the attacker must know an allowed address or domain.
**Recommended fix:** re-validate coupons after `core:api/Checkout/CheckoutApi.php:259`, or resolve the email the way Pro `ConditionResolver::checkoutEmail()` does.
**Regression tests:** a restricted coupon applied with an allowed cart email, then an order placed under another email → coupon removed or order refused.

### F-09 — Tax uses the saved checkout country while the order address comes from the place-order request

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-840 / MEDIUM / medium
**Lowest attacker role:** anonymous
**Prerequisites/preconditions:** tax is on, and the rates differ by country or state.
**Verification mode:** static-trace

- **Registration:** place-order (REST and nopriv AJAX).
- **Authentication:** public checkout nonce.
- **Actor authorization:** none needed.
- **Object authorization:** the cart is bound to the device cookie, which is correct. The flaw is the address check.
- **Source-to-sink:**
  - `core:app/Modules/Tax/TaxModule.php:1298-1311` reads the saved `form_data` country.
  - `core:api/Checkout/CheckoutApi.php:475-494` keeps the saved country, state and postcode on purpose, and tax is recalculated at `core:api/Checkout/CheckoutApi.php:291`.
  - `core:api/Checkout/CheckoutApi.php:899-940` builds the order addresses from the request.

**Impact:** the buyer pays a low-tax jurisdiction's tax while the goods ship elsewhere. The merchant owes the difference.
**Limitations:** I did not place a real order to prove it.
**Recommended fix:** at place-order, refuse or reload the checkout when the submitted tax fields differ from `form_data`.
**Regression tests:** save country A, then place an order with country B → refused or tax recalculated for B.

### F-10 — Stripe portal card update and gateway switch use Stripe ids from the request

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-639 / LOW / medium
**Lowest attacker role:** a customer with a Stripe subscription
**Prerequisites/preconditions:**
- The attacker must know a victim's `sub_` id (update path) or `cus_` and `pm_` ids (switch path).
- These ids are random, and no customer-facing response shows them to another customer.
- Severity rises to MEDIUM or HIGH if any response ever exposes them.

**Verification mode:** static-trace

- **Registration:** `core:app/Http/Routes/frontend_routes.php:92` and `core:app/Http/Routes/frontend_routes.php:94`.
- **Authentication:** logged-in customer.
- **Actor authorization:** `CustomerFrontendPolicy`.
- **Object authorization:** the local subscription is scoped to the caller, but the Stripe ids come from the request instead of that row.
- **Source-to-sink:** `core:app/Modules/PaymentMethods/StripeGateway/UpdateCustomerPaymentMethod.php:27` and `core:app/Modules/PaymentMethods/StripeGateway/UpdateCustomerPaymentMethod.php:45-46` load the Stripe subscription named in the request. `core:app/Modules/PaymentMethods/StripeGateway/SwitchCustomerMethod.php:60` takes `customer_id` from the request.

**Impact:** an attacker can replace another customer's card so that the victim's renewals fail, or bill a victim's saved card.
**Limitations:** the attacker must already know the victim's Stripe ids.
**Recommended fix:** take every vendor id from the authorized local subscription row, never from `$data`.
**Regression tests:** a request with another customer's `vendor_subscription_id` → the id is ignored, and the caller's own subscription is used.

### F-11 — Portal card verification and its rate limit are client-optional (card-testing oracle)

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-307 / LOW / high
**Lowest attacker role:** a customer with a Stripe subscription
**Prerequisites/preconditions:** Stripe is on, and the portal card update is allowed.
**Verification mode:** static-trace

- **Registration:** `core:app/Http/Routes/frontend_routes.php:92`.
- **Authentication:** logged-in customer.
- **Actor authorization:** `CustomerFrontendPolicy`.
- **Object authorization:** the caller's own subscription.
- **Source-to-sink:** `core:app/Modules/PaymentMethods/StripeGateway/UpdateCustomerPaymentMethod.php:50-56` runs `verifyPaymentMethod()` and its rate limit only when the client sends `verification_status=verify`. The card attach runs either way.

**Impact:** a customer can test stolen cards against the merchant's Stripe account with no limit. This puts the merchant's Stripe account at risk.
**Limitations:** the merchant loses no money directly.
**Recommended fix:** always apply the rate limit before any attach, and decide on verification server-side.
**Regression tests:** six attaches in a minute without `verification_status` → rate-limited.

### F-12 — Stock decrement is a non-atomic read-modify-write (oversell)

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-362 / LOW / high
**Lowest attacker role:** anonymous buyer
**Prerequisites/preconditions:** stock management is on, and orders arrive at the same time.
**Verification mode:** static-trace

- **Registration:** place-order, which fires the stock hook.
- **Authentication:** public checkout.
- **Actor authorization:** none needed.
- **Object authorization:** not applicable.
- **Source-to-sink:** `core:app/Modules/StockManagement/StockManagement.php:169-175` computes `$item->available - $quantity` and writes it back as an absolute value, clamped at 0.

**Impact:** two buyers of the last unit both succeed, and stock counts drift.
**Limitations:** the two requests must arrive at the same time.
**Recommended fix:** use `UPDATE ... SET available = available - %d WHERE id = %d AND available >= %d`, and fail the order when no row changes.
**Regression tests:** two parallel orders for the last unit → one succeeds and one fails.

### F-13 — Coupon use limit is check-then-increment, and retries spend extra uses

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-362, CWE-840 / LOW / high
**Lowest attacker role:** anonymous
**Prerequisites/preconditions:** a coupon with `max_uses`.
**Verification mode:** static-trace

- **Registration:** place-order.
- **Authentication:** public checkout, limited to 5 place-order attempts per 60 seconds per IP.
- **Actor authorization:** none needed.
- **Object authorization:** not applicable.
- **Source-to-sink:** `core:app/Services/Coupon/DiscountService.php:726-731` checks the limit. `core:app/Helpers/CheckoutProcessor.php:627-666` increments `use_count` on every place-order, including retries.

**Impact:** a limited coupon can be used more times than its cap when orders arrive together. An anonymous visitor can use up a limited coupon with unpaid orders.
**Limitations:** the IP rate limit slows the exhaustion.
**Recommended fix:** reserve a use with a conditional `UPDATE` and release it on failure, or count the use only when payment succeeds.
**Regression tests:** retrying the same cart does not increase `use_count`. Parallel orders never exceed `max_uses`.

### F-14 — Guest review email is never proven ("anyone" review mode)

**Component/revision:** core / worktree
**Class/severity/confidence:** CWE-287 / LOW / medium
**Lowest attacker role:** anonymous
**Prerequisites/preconditions:** review mode is `anyone`, which is not the default.
**Verification mode:** static-trace

- **Registration:** the public review submit route.
- **Authentication:** none.
- **Actor authorization:** none.
- **Object authorization:** missing. `core:app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php:475-498` identifies the guest by the typed email and checks it only with `is_email`.
- **Source-to-sink:** the typed email is matched against all reviews, including those of logged-in customers.

**Impact:** an attacker can block a real customer's review ("already submitted"), place text in that customer's My Reviews, and make the approval email go to a third party.
**Limitations:** only stores that use `anyone` mode are affected.
**Recommended fix:** match logged-in users on `user_id` or `customer_id` only, and match guest rows only against other guest rows.
**Regression tests:** a guest review with a registered customer's email does not appear in that customer's My Reviews.

### F-15 — Staging-site detection uses substrings, so production sites skip the activation limit

**Component/revision:** pro / worktree
**Class/severity/confidence:** CWE-840 / LOW / high
**Lowest attacker role:** a customer with a valid license key
**Prerequisites/preconditions:** Pro licensing is used.
**Verification mode:** static-trace, authorized-runtime (read-only `wp eval`)

- **Registration:** the public license API `activate_license` call.
- **Authentication:** the license key.
- **Actor authorization:** key holder.
- **Object authorization:** the license is checked. The site count is not enforced for "local" sites.
- **Source-to-sink:** `pro:app/Modules/Licensing/Services/LicenseHelper.php:551-646` uses substring checks. `pro:app/Modules/Licensing/Hooks/Handlers/LicenseApiHandler.php:241-244` skips the limit for a local site. On the lab, `shop.testbrand.com`, `blog.localnews.com`, `dev.acme.com` and `example.com/dev` all count as local.

**Impact:** a 1-site license can activate any number of production sites, so the store loses revenue.
**Limitations:** no data is exposed.
**Recommended fix:** match whole labels and exact TLDs, drop the path rule, and cap local activations per license.
**Regression tests:** `shop.testbrand.com` → not local. `site.test` → local.

### F-16 — License check returns the buyer's full name, and an activation hash alone returns the license key

**Component/revision:** pro / worktree
**Class/severity/confidence:** CWE-359 / LOW / high
**Lowest attacker role:** anyone who holds a key or an activation hash, such as an admin of a client site
**Prerequisites/preconditions:** Pro licensing is used.
**Verification mode:** static-trace

- **Registration:** the public license API `check_license` call.
- **Authentication:** the license key or the activation hash.
- **Actor authorization:** key or hash holder.
- **Object authorization:** `pro:app/Modules/Licensing/Services/LicenseHelper.php:250-262` looks up the hash without comparing `site_url`.
- **Source-to-sink:** `pro:app/Modules/Licensing/Services/LicenseHelper.php:702-706` returns `customer_name` unmasked. `pro:app/Modules/Licensing/Hooks/Handlers/LicenseApiHandler.php:73` returns `license_key`.

**Impact:** people who are not the buyer learn the buyer's full name. A hash from one site returns a key that works on any site.
**Limitations:** the caller needs a hash or a key to start.
**Recommended fix:** mask the name, do not return the key to a caller who sent only a hash, and bind each hash to its own site.
**Regression tests:** a hash-only `check_license` response contains no `license_key`, and the name is masked.

### F-17 — Webhook feed headers and URLs (API tokens) go to read-only roles

**Component/revision:** core (routes) + pro (webhook) / worktree
**Class/severity/confidence:** CWE-200 / LOW / medium
**Lowest attacker role:** FluentCart `worker` or `accountant`
**Prerequisites/preconditions:** a webhook feed with custom headers exists.
**Verification mode:** static-trace

- **Registration:** `core:app/Http/Routes/api.php:346-361` (`GET integration/global-feeds*`, meta `integrations/view`).
- **Authentication:** WP REST cookie + nonce.
- **Actor authorization:** `integrations/view`.
- **Object authorization:** not applicable (store-wide feeds).
- **Source-to-sink:** `core:app/Http/Controllers/IntegrationController.php:94-126` returns the whole feed. `pro:app/Modules/Integrations/WebhookConnect.php:116-123` sends those header values as request headers.

**Impact:** view-only staff can read third-party API tokens and call the receiving service directly.
**Limitations:** only stores with header-authenticated webhooks are affected.
**Recommended fix:** mask header values and URL query strings unless the caller has `integrations/manage`. Keep the stored value when a masked value comes back on save.
**Regression tests:** a `worker` GET shows masked headers. An admin save with a masked value keeps the secret.

## Items requiring manual review

| ID | Component/revision | Candidate | Missing evidence | How to resolve | Priority |
|---|---|---|---|---|---|
| N-01 | core / worktree | **PayPal one-time confirm and capture webhook never check payee or the stored order id** (`core:app/Modules/PaymentMethods/PayPalGateway/PayPal.php:311-372`; `core:app/Modules/PaymentMethods/PayPalGateway/Processor.php:295` stores `paypal_order_id`, never compared). HIGH if real. | whether PayPal lets a buyer create an order with the store client id and a foreign `payee` | sandbox test; fix is cheap anyway: require `payId === meta.paypal_order_id` and check `payee.merchant_id` | P0 |
| N-02 | core / worktree | **PayPal subscription created in the browser; `plan_overridden` and renewal amounts never checked** — renew at 0.01 and keep licenses. HIGH if real. | PayPal sandbox with an inline plan override | reject `plan_overridden === true`; compare each renewal amount/currency to `getCurrentRenewalAmount()` | P0 |
| N-03 | pro / worktree | **Paddle `subscription.activated` binds by client-settable `custom_data` hash** (`pro:app/Modules/PaymentMethods/PaddleGateway/Webhook/IPN.php:421-491`); cheap Paddle sub attached to an expensive local one; old sub cancelled. HIGH if real. | whether Paddle.js accepts `customData` on a client-opened checkout | require the stored expected transaction id and plan id before binding | P0 |
| N-04 | core / worktree | Stripe Connect `success` callback and legacy `ff_stripe_connect` have no local `state` check (CSRF re-point of store keys). MEDIUM, HIGH if broker does not bind. | broker behaviour at api.fluentcart.com | add a random stored `state`, `hash_equals()` on return; remove legacy path | P1 |
| N-05 | core / worktree | Self-registered email trusted to claim guest customer records (`core:api/Resource/CustomerResource.php:436-493`). MEDIUM. | depends on the site's registration plugins | mark accounts unverified on `user_register` when a guest row with that email exists | P1 |
| N-06 | core / worktree | Product Loop block: a Contributor preview overwrites the live shop's paginated markup (`core:app/Hooks/Handlers/BlockEditors/ShopApp/InnerBlocks/InnerBlocks.php:929` `|| true`; read at `core:app/Http/Controllers/ShopController.php:173-182`). HTML injection, no script proven. MEDIUM. | whether nested dynamic blocks in the stored markup render an attribute unescaped | key on post id + hash; write only for published, non-preview renders; remove `|| true` | P1 |
| N-07 | core / worktree | Order uuid is both the displayed order number and a never-expiring receipt credential (PII). LOW. | design decision | separate random access token, uuid for display only | P2 |
| N-08 | pro / worktree | Subscription reactivation changes state on a plain GET link (CSRF; uuid needed). LOW. | uuid leakage paths | confirm page with nonce or POST | P2 |
| N-09 | pro / worktree | `get_license_version` returns unpublished licensed products to anyone (`pro:app/Modules/Licensing/Hooks/Handlers/LicenseApiHandler.php:401-463`). LOW. | lab has no draft licensed product | add a published-status predicate | P2 |
| N-10 | core / worktree | `is_custom` instant checkout builds a $0 cart from an empty object and skips `canPurchase()` (`core:app/Http/Routes/WebRoutes.php:108-124`). LOW. | whether `place_order` accepts the phantom line | `if (!$variation) return;` before the cast | P2 |
| N-11 | pro / worktree | Update packages issued from a license key alone (no activation/site check). LOW. | may be intended for the CDN | require an active activation at download time | P3 |
| N-12 | pro / worktree | Mollie browser return starts the vendor subscription before the first payment is paid. LOW. | Mollie sandbox | create the subscription only on `paid`/`authorized` | P3 |

These are not in the active counts.

## Hardening recommendations

| ID | Component | Recommendation | Risk reduced | Priority |
|---|---|---|---|---|
| H-01 | core | `Helper::encryptKey` uses AES-256-CTR with no MAC and a hardcoded fallback key (`core:app/Helpers/Helper.php:887-918`); use authenticated encryption (sodium) and fail when no key exists | tampering with stored secrets | P2 |
| H-02 | core | REST `plugin_exception` responses include file path and line (seen in F-01 runtime); return a generic message outside `WP_DEBUG` | path disclosure | P2 |
| H-03 | core | Advanced filter builds an action hook name from the request (`core:app/Services/Filter/BaseFilter.php:888`); fixed by F-01's catalog rule | future subscriber abuse | with F-01 |
| H-04 | pro | Delete dead `OutsideInstaller::installFromOutside` (downloads any URL, extracts unchecked) | latent RCE gadget | P2 |
| H-05 | core/pro | Notices use `dangerouslyUseHTMLString: true` everywhere (`core:resources/admin/utils/Notify.js:31` and peers); default to text | future stored XSS in admin | P2 |
| H-06 | core | Admin address blocks use `v-html` on fields that are safe only because they were cleaned on save; render as text | future stored XSS | P3 |
| H-07 | core | Customer Profile `colors` attribute accepts any CSS property; allow only `--fct-*` + hex colours | CSS injection by Contributor | P3 |
| H-08 | pro | Licensing router params lack `(\d+)` patterns | client path injection (blocked by REST guard) | P4 |
| H-09 | core/pro | Delete dead sinks: `PublicRest.js`, `AllTickets.vue` `v-html`, `ViewLicense.vue` log `v-html` | revival risk | P4 |
| H-10 | core | Customer row auto-create stores city/state/postcode/country unsanitized (`core:api/Resource/CustomerResource.php:455-466`) | future XSS | P3 |
| H-11 | core | Switch-payment-method does not check the target against `switchablePaymentMethods()` | business-rule bypass | P3 |
| H-12 | pro | Customer license list has no `per_page` cap | load | P4 |
| H-13 | core | Coupon apply has no attempt limit and distinct error texts | coupon guessing | P2 |
| H-14 | pro | License key in GET URLs and package tokens; no throttle on license API | key leakage to logs | P2 |
| H-15 | pro | Review-photo cleanup capped at 100/day | storage growth | P4 |
| H-16 | core | Login route sets the auth cookie again after `wp_signon()`; user-enumerating error text; no throttle | 2FA plugin bypass, enumeration | P2 |
| H-17 | core | AJAX `get_order_info` calls a method on null for an unknown gateway | error noise | P4 |
| H-18 | core | Instant-checkout cart-reuse query uses `==` (broken); fixing only the operator would leak guest checkout data | latent PII leak | P3 |
| H-19 | pro | Hardcoded `fluent-cart-pro_encryption_key` filter returns `abcdefghijklmnop` (`pro:app/Hooks/filters.php:10-13`); delete | latent forgeable crypto | P2 |
| H-20 | core | PayPal partner onboarding uses a constant PKCE verifier and seller nonce | weak OAuth binding | P3 |
| H-21 | core | Framework `Async` handler would call any `Class@method` behind a nonce (unreachable today) | latent RCE gadget | P3 |
| H-22 | pro | Add-on installs not checked with the Ed25519 `UpdateVerifier` used for Pro itself | supply chain | P2 |
| H-23 | core | Role removal never removes `fluent_cart_admin` cap: inverted `if (!has_cap)` at `core:app/Services/Permission/PermissionManager.php:305-307` | stale staff menu access | P2 |
| H-24 | core | `permissions_type => 'all'` evaluated as "any" (`core:app/Http/Policies/Policy.php:53-57`) | future route over-grant | P3 |
| H-25 | core | Faker GET routes change state with no nonce (off in releases) | dev-only CSRF | P4 |
| H-26 | pro | Paddle unsigned-webhook fallback on by default; 401 body echoes entity status | oracle, silent no-auth mode | P3 |
| H-27 | pro | Authorize.Net ARB activation dedups with a transient | double ARB schedule | P3 |
| H-28 | core | Confirmation paths do not compare charge currency (except remote sync) | future multi-currency underpay | P3 |
| H-29 | core/pro | Stripe/Mollie/Paddle ids put into API paths without a format regex | path confusion on vendor API | P3 |
| H-30 | core | Stripe dispute-lost bookkeeping is check-then-write | double `total_paid` decrement | P4 |
| H-31 | pro | Authorize.Net webhook verification runs on every POST site-wide | unexpected surface | P3 |
| H-32 | core | Coupon/address/notice and similar `v-html` peers: adopt an ESLint rule banning `v-html` without a sanitizer | regression prevention | P3 |
| H-33 | core | Core ships both `package-lock.json` and `yarn.lock`; keep one | dependency drift | P4 |

## Fixed or remediated findings

| ID | Baseline evidence | Working-tree/release fix evidence | Verification | Peer paths checked |
|---|---|---|---|---|
| — | No prior audit in this format exists. The earlier `orWhere('email')` customer rebind described in `dev-docs/CUSTOMER_IDENTITY_BINDING_AUDIT.md` is gone (`core:api/Resource/CustomerResource.php:429-440`). | current source | static-trace | email-claim flow, email change marking |

## Dependencies and reachability

| Dependency/advisory | Component/version | Installed | Shipped/loaded | Vulnerable API/config used | Attacker influence | Compiled code present | Disposition |
|---|---|---|---|---|---|---|---|
| action-scheduler 3.9.3 | core | yes | yes | no known advisory | — | PHP | no issue |
| wpfluent/framework 2.12.7 | core | yes | yes | ORM `__call` forwarding is the F-01 sink | yes (F-01) | PHP | fix in plugin (F-01) |
| Emogrifier (scoped) | core | yes | yes | not pinned/verified | low | PHP | not reviewed in depth |
| JS runtime deps (vue 3.5.18, element-plus 2.14.7, swiper 12.0.3, lodash 4.18.1, papaparse 5.5.3) | core/pro | yes | bundled | none known to the reviewer | — | minified | `npm audit` not run |
| `vendor/composer/installed.json` | core | yes | shipped | lists dev packages (faker) not shipped | none | — | version disclosure only |

## Artifact inventory

| Component/path | Git state | Size/SHA-256 | Development deployment | Proven in release | Exposure conclusion |
|---|---|---|---|---|---|
| core `builds/fluent-cart-2.3.3.zip` | build output | not hashed | — | file list inspected | no source maps, tests, `dev/`, FakerRoutes, dev-docs, `.env`, `.git` |
| pro `builds/fluent-cart-pro-2.3.3.zip` | build output | not hashed | — | file list inspected | no third-party PHP; autoloader only |
| core `dev-docs/` (incl. this report) | tracked | — | repo only | not in ZIP | keep this report off public branches |

## Negative assurance

Reviewed with no confirmed issue under the stated limits: anonymous REST/AJAX authorization,
customer-portal object scope (orders, subscriptions, addresses, licenses, saved cards), SQL
identifier handling outside the advanced filter, report SQL, file upload/download/path
traversal, deserialization, SSRF (Pro webhook guard), SmartCode/template injection, gateway
webhook signature checks (all fail closed), server-side price/discount/shipping recomputation,
refund authorization, MCP tool permissions, Pro self-update signature checks, signed download
URLs, and the release ZIP contents. This is not a guarantee that no vulnerability exists.

## Positive controls

| Control | Evidence | What it establishes |
|---|---|---|
| Anonymous GET sweep (180 parameterless routes) | only 9 public routes returned 200 (checkout helpers, public products/search/views, public reviews); every admin route 401 | REST policies run for anonymous callers |
| Subscriber GET sweep (180 routes) | only public data plus the caller's own empty `customer-profile/*` data | staff routes deny plain users |
| Worker without filter | `GET orders` → 200 with normal results | the F-01 proof differs only by the forged filter |
| Signed downloads | HMAC-SHA256 with `hash_equals`, `valid_till` enforced | download links cannot be forged |
| Webhook guard | Pro `WebhookUrlGuard` blocks private ranges, pins DNS, no redirects | outbound integrations resist SSRF |
| Pro self-update | Ed25519 manifest, slug/version/SHA-256 checks | update channel is authenticated |

## Verification performed

- Locator: `wp-sec-scan.sh` v2.4 on both roots (core 3,386 files scanned of 40,350 discovered; Pro scanned separately). Hits triaged by class reviewers.
- Semgrep (skill rules): core 2,974 files scanned, 1,057 results, 3 errors; Pro 749 files, 245 results, 0 errors. Small high-signal groups triaged by the lead.
- Static traces: seven class reviews (public surface, customer portal, payments/commerce, admin authorization, injection/files/SSRF, XSS/client, licensing/integrations/supply chain). The lead re-read the source for F-01, F-02, F-03, F-04, F-05, F-06, F-07, N-01, N-06.
- Authorized runtime on https://community.lab (WP 7.1.5, PHP 8.4.25, FluentCart + Pro 2.3.3 symlinked to these repos):
  - route listing; anonymous and Subscriber GET sweeps (`wp-sec-runtime.sh`);
  - F-01 proof with a throwaway user `wpsec-sub` given the `worker` role, non-destructive methods only;
  - read-only `wp eval` checks (role lists, integration state, `isLocalSite()`, `using_faker`, query SQL).
- Cleanup: the `worker` role meta was removed, the user and its application password were deleted, and the auto-created customer row (no orders, no addresses) was deleted. No orders, payments, settings, or other users were touched.
- Not performed: any payment, refund, order, coupon, feed save, `truncate`, gateway sandbox test, `npm audit` / `composer audit`.

## Remediation order

1. **F-01** — one catalog allowlist in `BaseFilter::parseSearchGroups()`; closes table wipe and hash oracle for every staff role.
2. **F-02 + F-03** — gate the WP User feed on `promote_users`, allowlist roles/meta; add `edit_user` checks to customer↔user linking.
3. **N-01, N-02, N-03** — run the three gateway sandbox tests; N-01's fix (compare `payId` with stored `paypal_order_id`) is small enough to ship now.
4. **F-05** — stop auto-login for unproven emails (also closes most of N-05).
5. **F-04, F-06, F-07** — StoreSensitivePolicy meta, renewal download gate, local storage deny file.
6. **F-08, F-09** — coupon email and tax country re-validation at place-order.
7. LOW items F-10 to F-17, then N-04 to N-12.
8. Hardening H-01 to H-33; add a CI rule against `v-html`/`dangerouslyUseHTMLString` without a sanitizer and against request-derived relation/column names.

## Retest checklist

- [ ] F-01: worker sends `relation=count`, `relation=customer.wpUser&column=user_pass` → rejected, no query; catalog filters still work; saved-view replay rejected.
- [ ] F-02: manager cannot save a `wp_user` feed; admin can; feed refuses `editor`-class roles and protected meta keys.
- [ ] F-03: manager cannot attach or `PUT user_id` to an admin account.
- [ ] F-04: non-admin `super_admin` role gets 403 on `settings/pdf-templates/*`.
- [ ] F-05: guest checkout with an unused email creates the account but does not sign in (or marks it unverified).
- [ ] F-06: expired subscription with paid renewal → download refused.
- [ ] F-07: direct URL to an uploaded local file returns 403.
- [ ] F-08 / F-09: coupon and tax re-validated against the final email and address.
- [ ] Recheck peers: every `*Filter::fromRequest()`, DataExport, saved views; every gateway confirm path.
- [ ] Re-run `npm test -- wp-cli`, the locator, and Semgrep; confirm no lab data remains changed.

## Audit limitations

- Payment findings are static; three HIGH candidates need gateway sandbox tests.
- No destructive or mutating runtime proof was made; F-01's `truncate` path is traced, not run.
- Multisite, older WordPress versions, and PHP 7.4 were not run.
- Builder integrations, Pro email block renderers, part of the inner-block `sprintf` returns, S3/R2 signing, and subscription trial/signup-fee math were not reviewed in depth.
- Dependency advisories were checked from lockfile versions only; no registry audit was run.
- Separate add-on plugins and fluentcart.com services are out of scope.
