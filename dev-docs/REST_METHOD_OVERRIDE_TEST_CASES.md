# REST method override and path traversal: test cases

Covers PR #3751 (client-side guards only; the server-side method-override guard was removed on review). Run on a **test site only**: the destructive cases delete a product.

## Setup

- Pretty permalinks (Settings > Permalinks, not "Plain"). The traversal needs them.
- A Contributor user and an Admin user. Use a private window for each login.
- DevTools > Network open, filter `fluent-cart`.
- For the destructive cases, make a throwaway product and note its ID as `<ID>`.
  `wp post create --post_type=fluent-products --post_status=publish --post_title="QA target" --porcelain`

Use the `fluent-cart/product-image` block in test posts. Other blocks may show "invalid content" when saved as a bare comment.

## A. Product blocks (Layer 2)

| # | Contributor saves this block | Admin opens the post in Visual mode | Expected |
|---|---|---|---|
| A1 | `<!-- wp:fluent-cart/product-image {"product_id":"../products/<ID>?_method=DELETE"} /-->` | Network list | No DELETE. A failed request to `products/0` only. Product `<ID>` still exists. |
| A2 | `<!-- wp:fluent-cart/product-image {"product_id":"../coupons"} /-->` | Network list | No request to `/coupons`. A request to `products/0` only. |
| A3 | `<!-- wp:fluent-cart/product-image {"product_id":"<ID>"} /-->` | Network list | One normal GET to `products/<ID>`. The block shows the product. |
| A4 | Same as A1 with ids `0123`, `" 123"`, `123/../x` | Network list | Each requests `products/0`, never a path with `../`. |

Repeat A1 with `product-title`, `product-sku`, `sale-badge`, `related-products`, `product-gallery` and `product-reviews` if they are available on the site. Each patched block uses the same check.

**PricingTable (PUT):** save a `fluent-cart/product-pricing-table` block whose `variationsData` has the key `../../products/<ID>/x`. Edit a description in the editor. Expected: no PUT request is sent for that key.

## C. Admin route params (Layer 2)

Open each link as an Admin. Hostile value: `..%2Fproducts%2F<ID>%3F_method%3DDELETE%23`.

| # | Link | Expected |
|---|---|---|
| C1 | `admin.php?page=fluent-cart#/coupons/add_or_edit_coupon/<hostile>` | No route matches. No request to `products/<ID>`. Product stays. |
| C2 | `#/coupons/add_or_edit_coupon/1` | The coupon page opens as before. |
| C3 | `#/dynamic_pricing/<hostile>/edit` | No route matches. |
| C4 | `#/email_notifications/<hostile>/` | No route matches. |
| C5 | `#/integrations/<hostile>/<hostile>` and `#/global_integrations/<hostile>/<hostile>` | No route matches. |
| C5b | Add-on keys with a dot: `#/integrations/vendor.provider`, an email notification `vendor.notice`, a payment method design page `vendor.gateway` | Each route matches. A key that is only dots, or holds `/ ? # \ % & ;`, matches no route. |
| C6 | `#/shipping/zone/<hostile>/edit`, `#/shipping/shipping_classes/<hostile>/edit`, `#/shipping/carriers/<hostile>` | No route matches. |
| C7 | `#/order_bump/<hostile>/view`, `#/order_bump/design/<hostile>/edit` | No route matches. |
| C8 | `#/tax_rates_country_single/<hostile>/<hostile>` | No route matches. |
| C9 | Valid links for each screen: a shipping zone, a shipping class, a carrier, a tax country page (for example `US` / `country`), an email notification, a PDF template, a payment method design page, an order bump | Each opens as before. |

C9 matters: a pattern that is too strict leaves a valid link on a blank screen.

## D. Regression checks

- Admin edits that use PUT, PATCH or DELETE (edit a product, delete a coupon, update a shipping zone) still work. The admin app sends these as POST with the override header.
- Block editor: add a Product Image block by choosing a product in the picker. It loads the product.
- A block with no product chosen shows its placeholder (it now requests `products/0` where it used to request `products/`).
- Product single page and the shop page load on the frontend.

## E. Automated

```
npm test -- wp-cli
npm test -- js block-safe-product-id admin-route-params
```

`npm test -- js` has 3 failing tests in `order-address-card-refresh.mount.test.js` that also fail on `develop`.

## F. Rest.js URL guard

The request helper (`resources/admin/utils/http/Rest.js`, used by the admin and the customer portal) refuses a URL that leaves the REST base, has a `.` or `..` segment, an encoded slash or backslash, `#`, or carries `_method`, `_jsonp` or `_envelope`. It rejects with `{data: {message: 'Invalid REST route.', code: 'fcart_invalid_rest_route'}, status_code: 0}` and sends nothing.

It also refuses `;` and any other character the server lists in PHP's `arg_separator.input` (sent to the page as `fluentCartRestVars.rest.query_separators`), because PHP splits the query on each of them and the browser only on `&`.

The refusals are covered by `tests/js/admin-rest-route-guard.test.js` (pretty and plain permalinks, every verb, `upload()`, a custom base). Manual checks need a build or the Vite dev server that includes this change:

| # | Action | Expected |
|---|---|---|
| F1 | Open any admin list, edit a record, delete a record | Work as before. |
| F2 | Product > Fluent Player video tab (uses a custom REST base) | Search and load still work. |
| F3 | Customer portal: open an order and a subscription | Load as before. |
| F4 | In DevTools > Sources, put a breakpoint where a screen calls `Rest.get` and change the route to `../coupons`, then resume | No request in Network. The screen shows an error, not a blank notice. |

## Known gaps (not covered by this PR)

Customer portal routes, Pro licensing routes, and the same guard in the add-on `Rest.js` copies (Pro, product-feed, subscriptions).
