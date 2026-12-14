# FluentCart Context

FluentCart is the core WordPress eCommerce plugin. It owns the shared commerce domain, public APIs, database schema, checkout/order lifecycle, tax calculation, receipts, emails, PDFs, and the extension points consumed by FluentCart Pro and third-party addons.

FluentCart uses a **custom database schema** (`fct_*` tables) — it is **not** WooCommerce-compatible. It is built on the WPFluent framework (a Laravel-inspired ORM, router, and DI container). The admin is Vue 3 (Composition API), Gutenberg blocks are React 18, and the public checkout is vanilla JS with fragment-based HTML updates.

## Product boundaries

FluentCart core should own behavior that is shared by all stores:
- checkout and cart lifecycle
- orders, order items, customers, addresses
- tax calculation, persistence, display, and summaries
- shipping calculation and shipment lifecycle
- public shortcodes and merge tags
- receipts, invoices, emails, and PDF-facing shared rendering
- hooks/filters used by Pro and third-party addons

When a behavior is shared across free/pro, implement or expose it from core first. Pro should extend it through hooks, services, filters, options, or composition — never by copying core internals.

## Ownership boundaries (free/pro)

Core provides the canonical implementation for shared concepts. Pro should not need to copy core logic to add premium behavior.

Flag changes that:
- move shared behavior into Pro-only paths
- introduce alternate APIs for the same concept
- make Pro depend on copied internals instead of extension points
- cause checkout/order/email/PDF output to drift for the same data

## Public API contracts

Shortcodes, hooks, REST routes (`fluent-cart/v2`), database schema (`fct_*`), settings keys, merge tags, and template contracts are **public API**. Do not rename, duplicate, or repurpose them without an intentional compatibility plan.

- **REST responses are additive** — never remove or rename response keys; only add.
- **Hooks are a contract** — never reorder or remove hooks; argument counts must match between `do_action`/`apply_filters` and their listeners. Bridge renamed hooks with `apply_filters_deprecated` — do not delete that bridge.
- **Hook style: one array payload** — extra context always travels as a single array, never as extra positional args.
  - `do_action` — exactly 2 args: `do_action($tag, ['order' => $order, 'context' => $ctx])`.
  - `apply_filters` — the filtered value is always the 2nd arg; any context is a single read-only array as the optional 3rd arg (`apply_filters($tag, $value, $contextArray)`), and listeners bind with `add_filter(..., 10, 2)`. Never more than 3 args for a filter, never more than 2 for an action.
  - Naming: `fluent_cart/<area>/<event_or_subject>` — slash-namespaced, lowercase, snake_case.
- **Migrations default to additive** — prefer adding columns/indexes/tables over dropping or repurposing existing ones. A non-additive change is allowed when the PR gives explicit reasoning, and it must ship with fallback support (backfill, default, or compatibility shim) so existing stores keep working.
- **Shortcodes** — ownership follows the plugin: a shortcode that belongs to free stays registered in core, one that belongs to Pro or an addon stays in that plugin. Do not move or re-register a shortcode across the free/pro boundary. Prefer stable names for the same semantic output; update existing behavior when shared output needs improvement; add a new shortcode only for a genuinely distinct user-facing concept. Avoid format-specific duplicates when options/context can extend existing behavior.

## Domain invariants

### Guest checkout customer reuse — intentional product decision

Guest checkout reuses an existing customer with the submitted email, including an account-linked customer. Do not create or select a separate unlinked guest customer merely because the shopper is unauthenticated and the matching customer already belongs to an account. Creating another customer for the same email is not the desired behavior at this time.

This is the explicit decision for the ownership review on PR #2883. The product assumption is that shoppers will use their own email rather than intentionally purchase using someone else's verified email. This is an assumption, not proof of inbox ownership.

Accepted consequence: a guest order and its related resources can be attached to the existing account-linked customer based on email alone and appear in that account's dashboard. Dashboard and saved-address verification gates still apply, but they do not prevent this order assignment. Revisit this tradeoff explicitly before introducing separate guest customers or changing the email-based reuse behavior.

### Shop scroll cursors from before the name-sort update — intentional product decision

PR #3842 added the title number (`sort_title_num`) to the shop's name-sort cursor. A cursor made before that update has only the title and ID, and no sort direction. The shop upgrades such a cursor (it derives the title number from the stored title) and continues the scroll right after its product, so a shopper who is mid-scroll during the update sees no jump and no repeated products.

An old cursor does not say whether it came from Name A-Z or Name Z-A, so it is always continued in the direction of the current request. This is the explicit decision for PR #3842. Restarting every old cursor instead would send each shopper who is mid-scroll at update time back to page 1, and a tab still running the old shop JS would show page 1 twice.

Accepted consequence: if an old cursor is sent with the opposite name direction, the response can repeat or skip products, and `cursor_restarted` stays false. The shop sends no such request: a sort change clears the cursor, and a replaced request is aborted and its response dropped. It needs a tab opened before the update, never reloaded, and still running the old JS, whose sort switches direction while a scroll batch loads; or a hand-made API request. A page reload ends it, because fresh pages carry only new cursors. A cursor from a different sort (keys that are not part of the current order) restarts at page 1 with `cursor_restarted: true`, and the shop replaces its list. Revisit this only if cursors start to carry their sort and direction.

### Block checkout fields — intentional product decision

The block checkout renders its fields through one **Checkout Fields** block (`fluent-cart/checkout-fields`). It uses the same renderer as the shortcode checkout, so every card follows the order saved on Settings → Checkout Fields. The pop-up checkout keeps its own layout.

The old field blocks are deprecated. They stay registered so old pages still open:
- **Checkout Name Fields** renders the full form, like the new block. The form renders once per checkout.
- **Address Fields, Agree Terms and the address child blocks** render nothing when the checkout has a fields block or a name block. A heading or paragraph that a merchant added inside the address block still renders, at the old address block's place, not next to the address card. Its position is not kept.
- **No fields block and no name block:** the first old Address or Terms block renders the full form once.
- **Shipping Methods** renders the shipping options only when it is above the form. Otherwise the form renders them after the address.
- **Custom cards** always render in the form, even when the payment or submit block sits above it.
- The scan reads the checkout's own blocks (columns, groups); a fields or old field block placed inside a synced pattern is not supported.

Hooks: `before_customer_details` / `after_customer_details` wrap the Basic Info card only, as the shortcode always did. The Business Details card has its own pair: `before_business_details` / `after_business_details`.

Accepted consequence: text a merchant changed on the old blocks carries into the form. This covers the terms text, the billing and shipping headings, and the "ship to a different address" label. Block styles set on the old blocks do not carry over: typography, colour, alignment and margin. The form uses the default checkout styles. Do not flag the lost styles of a deprecated block as a regression.

Accepted limit: on Settings → Checkout Fields, Full Name, First Name and Last Name move as one unit (one drag handle), because the checkout renders the name fields together. Moving them one by one is a separate feature. Do not flag the missing handles on First Name and Last Name as a bug.

### Checkout custom field conditions — intentional product decisions

Custom fields and custom cards can show, or be required, by the cart and by another custom field's answer. The page judges field answers live while the shopper types (no request); the server judges everything again at Place Order and is the authority.

- **Answers save once typing is done.** A custom answer is saved when its field changes (loses focus), not while typing. Show/hide and the required star follow the typing on the page only.
- **A hidden field is not written while hidden.** Its cart answer is neither updated nor cleared, its input is disabled so it posts nothing, it is never required, and its answer is not saved with the order. When it shows again, the kept cart answer fills it.
- **An answer finished while shown is saved even if its field hides right after.** The page keeps the answers as they were when the field was finished; if the field is hidden before its save runs, that copy is posted first, then the current form. Accepted consequence: between those two posts the cart briefly holds the other fields' earlier answers; the second post corrects them. Do not flag this as a lost or stale write.
- **Card refresh keeps what the shopper typed.** A conditional custom card is re-rendered from the server only when its server-side part changes (cart rules, rendered fields, server-resolved required). The swap keeps typed answers, a half-typed number or date (the control itself is moved into the new card), focus and caret, and it waits while an IME composition is in progress inside that card. The card swap itself exists since #3819; it is not new to the field-condition work. Accepted limit: an open searchable dropdown in a swapped card closes (its selected value is kept). Do not flag that as data loss.
- **A cart rule that hides a field keeps an unfinished answer in the page only.** When a cart change (item, coupon, address) hides a field while the shopper is still typing in it (no change event yet), the unfinished text is not written to the cart, because the field is hidden on the server and hidden fields are not written. The page keeps the text; when the field shows again the text is put back and saved. A reload in between loses it (the kept cart answer fills the field). Do not flag that as data loss.
- **Uploaded files are guarded by an unguessable path, as in FluentBooking.** Files stay in `uploads/fluent_cart/checkout-fields/` under a keyed cart hash plus random parts; the folder's `.htaccess` deny works on Apache only. On nginx a direct request serves the file, but the path never leaves the server: the checkout sees only an opaque file id, and the admin downloads through `orders/{id}/custom-field-file`. No storage outside the web root and no nginx notice — decided 2026-11-27. Don't flag this as an exposure unless the stored path reaches a response, HTML or log.
- **Remove at checkout deletes the file at once, even after a failed payment.** A shopper retrying a failed payment may change every answer, so files are not blocked either. If the old unpaid order is paid later without a new checkout, its file link returns 404. Accepted 2026-11-27; don't keep the file for that order.
- **URL prefill (`{{get.x}}`) — decided 2026-11-28.** A field's default value may hold `{{get.x}}`; it is resolved once, on the server, on every full checkout render (`AssetLoader::loadCheckoutAssets()`), never on a card/slot fragment refresh. By design:
  - Only `{{get.` is a code; single braces and `{{post.x}}` stay literal. `{` `}` are stripped from URL values, which are also `sanitize_text_field`-ed (so leftover `%xx` is dropped), capped at 255 chars, cleared of script schemes, and skipped when they fail the field's type check.
  - Option matching is exact and case-sensitive (`?size=small` does not pick "Small"). Checkbox, terms and file are never prefilled.
  - A choice value matches whole first (an option may hold a comma). Radio and dropdown never split; multi-select and checkbox-group keep `x[]` items whole and split a plain string on commas only when it is not itself an option.
  - Only an empty cart answer is filled; a typed answer always wins over a later link. A cleared answer refills on the next full render while the URL still has the parameter.
  - A field hidden by its conditions, or in Business Details while not buying as a business, is not filled; it stays empty when it shows later until the next full render with the parameter. A default whose codes find nothing is not stored (a partial result such as `-y` is).
  - A key that is a WordPress public query var (`name`, `p`, `s`, `page`, `author`, `year`, `m`, ...) cannot be used: WordPress routes the request before FluentCart runs.
  - The modal forwards the opening page's query; the link's own keys win. The block editor preview never prefills.
  - `DONOTCACHEPAGE` is set only when a cart exists and a field uses `{{get.`; an empty-cart checkout may still be cached.
  - The value is untrusted: posted answers are validated as usual and never used for price, tax, shipping or permissions.
- **MCP custom field answers — decided 2026-11-30.** MCP `get-order` returns them only when asked with `include: ["custom_fields"]`; no other MCP tool adds them. Admin REST single-order always returns them for the admin order card. Hidden answers are kept, because MCP is admin-only. A file answer is its name, size, `download_url` and `expires_at`. The `download_url` is a signed link, made like product download links (`?fluent-cart=custom-field-file`). It needs no login and opens in a browser. It is valid 7 days by default (filter `fluent_cart/checkout/custom_field_file_link_validity_in_minutes`), and anyone holding it can download the file until then. Each call makes a fresh link. Accepted; don't flag the missing login. The stored file path or name never goes into any output.
- **Pages that pay an order edit custom fields like the address — decided 2026-11-30.** On a locked cart (core pay link `CustomCheckout`; Pro reactivation and early payment, which call `CheckoutCustomFieldService::startFromOrder()` with the parent order) the page starts with the earlier answers: the order being paid, else the order the cart was started from. Place Order saves the posted answers to the order being paid only, also on a retry. Hidden fields keep the earlier answer whatever is posted (none: the default as on a normal checkout). A file field keeps its earlier files still on disk unless a new upload is posted. A field the page did not post (condition-hidden, business card off, removed) keeps its earlier answer. The normal checkout, its retry and background renewals are unchanged.
- **Field conditions apply in every section.** Custom fields in Basic Info, Business Details and no card follow their own show / required rules like fields in custom cards (Business Details fields are still hidden and never required while not buying as a business). Field-answer rules are judged live on the page there too. Those cards hold core inputs and are never re-rendered, so a field there whose rules read the cart (items, coupon, address, customer, payment) is its own refresh slot: its wrapper (`data-fct-cf-slot`, `data-fct-cf-key`) is swapped alone, in place, when its server-side part changes, with the same typing protections as a card swap. A cart-hidden one leaves an empty placeholder so it can come back. Accepted limits: a slot appears and disappears without the open/close animation (a card swap does the same); while every Business Details field is cart-hidden, the B2B toggle still shows and can open an empty section (the fields come back with the cart); a no-card section, or the Basic Info parts above or below the name and email group, holding only cart-hidden fields still prints an empty section.

**Tax and monetary consistency** — tax and totals must agree across every surface for the same data:
- checkout
- order placement
- admin order view/edit
- customer account order view
- receipts/emails
- PDFs/invoices
- refunds/subscriptions where supported

Money values must preserve currency, rounding, discount, shipping, and tax semantics. Do not infer taxable amounts from display strings when persisted structured data exists.

**Technical invariants:**
- **Amounts in cents** — money is stored and computed as integer **cents**; convert with `Helper::toCent()` on the way in and `Helper::toDecimal()` on the way out, never by hand. Note that the **stored representation** (cents) is separate from the **physical column type**:
  - Order and transaction totals (`fct_orders.subtotal`, `tax_total`, `total_amount`, `total_paid`, `total_refund`, `shipping_total`, …) are cents in `BIGINT` columns.
  - Product catalog price columns (`fct_product_variations.item_price` / `compare_price`, `fct_product_details.min_price` / `max_price`) are `double` in the schema **but the write paths still persist cent values** (`ProductVariationController` calls `Helper::toCent()` before saving; the model reads them back with `Helper::toDecimal()`). A `double` column here does **not** mean a decimal-dollar value — treat these as cents.
  - The genuine exceptions are **percentage / ratio fields**, not dollar amounts — e.g. a coupon `amount` of type `percentage` holds the literal percent, not cents.
  - When reviewing any price path, verify the concrete writer/reader for that column before concluding a conversion is missing, doubled, or wrong — do not infer the representation from the column type alone.
- **Timestamps in GMT/UTC** — write dates via `DateTime::gmtNow()`.
- **Event-driven side effects** — dispatch domain events for order/subscription lifecycle changes; do not mutate related records directly.
- **Sanitize all input** — user input flows through Request classes with `rules()` and `sanitize()`.
- **Route-meta permissions** — policies read from `->meta(['permissions' => '...'])` via `hasRoutePermissions()`.

## Architecture invariants

Business logic lives in **services and modules** (`app/Services/`, `app/Modules/`, `api/Resource/`), never in controllers or render layers. Controllers delegate CRUD to Resource classes.

Prefer:
- shared service/formatter classes for repeated business output
- additive migrations
- explicit extension points (hooks, filters, options)
- compatibility-preserving response shapes
- testable pure helpers for calculations and formatting

Avoid:
- duplicated rendering paths for checkout/order/email/PDF
- controller-heavy business logic
- hidden behavior changes to hooks/filters
- public API changes without migration/compat notes

## High-risk areas

Changes here are the most likely to cause silent, cross-surface breakage — verify the user-visible outcome, not just that the code compiles:

- **Tax & pricing** — the calculation and persistence path feeds checkout, admin, account, email, and PDF simultaneously; a change in one must hold in all.
- **Order placement lifecycle** — event-driven; a missed or reordered event silently skips downstream side effects (emails, subscriptions, fulfillment).
- **Hooks & filters** — Pro and addons bind to these; reordering, removing, or changing arg counts breaks consumers outside this repo.
- **Database migrations** — a non-additive migration can corrupt or lose store data, so it needs explicit PR reasoning and fallback support (backfill/default/shim).
- **Checkout (vanilla JS + fragments)** — no Vue/React; fragment HTML must stay in sync with the server render, and the `data-*` attribute contract between PHP renderers and the JS that consumes them must match exactly.

## Changes that must be reviewed brutally

Any diff touching these areas is money-and-trust critical. Do not accept "looks right" or "tests pass" — trace the full path, reproduce the real flow end-to-end, and confirm the exact user-visible and stored outcome before approving:

- **Checkout code** — cart totals, fragment updates, coupon/discount application, address and tax recalculation. A wrong total or a desynced fragment charges the customer the wrong amount.
- **Payment / gateway code** — charge, capture, refund, webhook, and subscription-billing paths. Verify amount, currency, idempotency (no double-charge on retry/webhook replay), and that the order status reflects the real gateway result. Never trust client-supplied amounts — always recompute server-side.
- **Tax & pricing calculation** — recheck every surface (checkout, order, admin, account, email, PDF) for the same input; a rounding or base-amount slip compounds across all of them.
- **Order status & lifecycle transitions** — confirm the correct events fire exactly once and downstream side effects (emails, fulfillment, subscription activation, license/download grants) actually happen.
- **Refunds & partial refunds** — verify the refunded amount, remaining balance, tax portion, and stock/entitlement reversal are all correct.
- **Money handling anywhere** — cents in/out of the DB, currency, and rounding. Any hand-rolled arithmetic instead of `Helper::toCent()` / `Helper::toDecimal()` is a defect.
