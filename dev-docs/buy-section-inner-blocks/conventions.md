# Buy Section inner blocks — conventions

This is the contract for each agent that builds one Buy Section inner block. Read it, then only the files it cites.
**Decision (2026-12-09, user — replaces the 2026-12-08 "Buy Section stays as it is" decision):** the Buy Section is an inner-blocks container with no lock state. Empty, it renders the default layout exactly as before (saved pages unchanged). With inner blocks, its children are the layout: any block, nested at any depth (core Columns/Group/Grid included). See §5.

Line numbers were checked on `develop` @ `10763d33a7` (2026-12-08). Lines move, so find code by its symbol and check the line before you rely on it.

---

## 1. Design controls (rule 1)

**Pattern: WordPress core block `supports`. FluentCart has no shared style-controls component, no CSS-variable layer and nothing extra in the base class.**

1. In PHP, override `supports()` in the BlockEditor subclass. `BlockEditor::init()` passes it to `register_block_type()`. See `app/Hooks/Handlers/BlockEditors/BlockEditor.php:89-115`. The default is only `renaming/innerBlocks/align`, at `BlockEditor.php:195-202`.
2. In JS, put the **same** `supports` object in `registerBlockType()`. Keep the two copies in sync by hand.
3. In the PHP render, put the result of `get_block_wrapper_attributes(['class' => '...'])` on the block's root element. WordPress turns the saved style attributes into classes and inline style there. Outside a block render (shortcode, builder), use `RenderHelper::getBlockWrapperAttributes()` (`app/Services/Renderer/RenderHelper.php:36-49`). It falls back to plain attributes.
4. `BlockEditor::render_block()` prints the global-styles preset fallback once per page (`BlockEditor.php:232-267`), so preset colour classes work even in themes that strip global styles.

**Examples to copy:**

| Kind | Block | PHP supports | JS supports | Wrapper use |
|---|---|---|---|---|
| Text with the full set (typography, text/bg/link/gradient colour, margin+padding, border, shadow) | Price Range | `PriceRangeBlockEditor.php:29-67` | `resources/admin/BlockEditor/PriceRange/PriceRangeBlockEditor.jsx:154-189` | `PriceRangeBlockEditor.php:135-137` |
| Text that is variation-aware (one root per variant) | Product SKU | `ProductSkuBlockEditor.php:24-57` | `ProductSku/ProductSkuBlockEditor.jsx:186+` | `ProductSkuBlockEditor.php:121-126` → `ProductRenderer::renderSku()` `ProductRenderer.php:854-905` |
| Container that is variation-aware | Package Description | `ProductPackageDescriptionBlockEditor.php:22-55` | — | `ProductPackageDescriptionBlockEditor.php:108-114` → `PackageDescriptionRenderer.php:116-131` puts the wrapper attributes on **each** variant root and adds `fluent-cart-product-variation-content` + `data-variation-id` |
| Button | Buy Now | `Buttons/BuyNowButtonBlockEditor.php:34-58` | — | `ProductRenderer.php:1632-1638` |

Pitfalls:
- `StockBlock` puts the wrapper attributes on an **inner** `<div>`. The outer `.fct-product-stock` gets none (`ProductRenderer.php:837-851`). Put them on the outer root.
- `PackageDescriptionRenderer` copies the whole wrapper string onto every variant root. If the block has an anchor `id`, that id repeats on the page. Leave `anchor` out of supports, or strip the id.
- The Buy Section itself calls no `get_block_wrapper_attributes` (`BuySectionBlockEditor.php:57-86`). Today it has no design controls, and its `align` support never reaches the markup.
- Sub-element colours (for example a separate compare-price colour) need a custom control. The only precedent is `ColorPickerField` (`resources/admin/BlockEditor/Components/ColorPickerField.jsx`), used in `PricingTable/InspectorSettings.jsx:158`. Prefer one block per element so core supports are enough.

---

## 2. Product + variation scoping (rule 2)

### 2.1 How variant switching works today

- Entry: `FluentCartSingleProduct.init(root)` runs one instance per `[data-fluent-cart-product-pricing-section]` (`resources/public/single-product/SingleProduct.js:726-736`). That root is the **container**, printed by `ProductRenderer::renderBuySectionWrapperStart()` (`ProductRenderer.php:285-290`) with `data-product-id`.
- Everything below is looked up **only inside the container** (`SingleProduct.js:54-67`): variant buttons `[data-fluent-cart-product-variant]`, quantity, add-to-cart and buy-now buttons, item price, payment type, thumbnails. **So an inner block that needs this JS (variations, quantity, buttons, tabs) must render inside the container.**
- Click → `#handleVariationChange()` (`SingleProduct.js:339-425`) → `selectVariation(id)` (`:427-441`):
  - It hides every `.fluent-cart-product-variation-content[data-variation-id]` in the "product scope", then removes `is-hidden` from the ones whose `data-variation-id` matches.
  - It dispatches `window` `CustomEvent('fluentCartSingleProductVariationChanged', {detail:{productId, variationId}})`.
- The "product scope" is `container.closest('.fct-product-summary') || container.closest('.product-info-block-wrapper') || container.parentElement` (`SingleProduct.js:363, 428, 486`). The same chain appears in `AdvancedVariationSelector.js:683-686, 743-746`.
- Elements outside the container get their updates in these ways:
  - **SKU, Package, price, bundle:** server-rendered once per variant with `fluent-cart-product-variation-content` + `data-variation-id` + `is-hidden` (SKU `ProductRenderer.php:885-895`, package `PackageDescriptionRenderer.php:116-131`, price `ProductRenderer.php:1287-1297`, bundle `:1318-1320`). The scope-wide hide/show above toggles them. SKU text is also rewritten (`SingleProduct.js:393-401`).
  - **Stock:** the text and class of the first `[data-fluent-cart-product-stock]` in scope are rewritten (`SingleProduct.js:478-512`).
  - **Gallery:** `ImageGallery` listens to the window event and **filters by `detail.productId`** (`ImageGallery.js:283-301`). The gallery root has `data-product-id` (`ProductRenderer.php:749-755`). Advanced variations also send `fluentCartAdvVariationImageChanged` (`AdvancedVariationSelector.js:207`), which is filtered the same way (`ImageGallery.js:303-306`).
  - **Elementor add-on (outside this repo):** `../fluent-cart-elementor-blocks/assets/single-product-sync.js` listens to the same event. It updates **every** SKU, stock, package, variation-content and button element on the page that is outside a pricing section or card, and it **ignores `productId`**. It reads `data-package-info` (rendered at `ProductRenderer.php:1910`).
- Advanced variations: `SingleProduct` hands the work to `window.FluentCartVariationControllers.advanced` (`SingleProduct.js:82-89`; registered by `advanced-variation-public.js`). The renderer and handler live in **free core**, not Pro: `app/Hooks/Handlers/AdvancedVariationHandler.php:135-150` (`fluent_cart/product/render_advanced_variation`) and `:63` (`fluent_cart/product/gallery_variation_data`). The wrap `.fct-advanced-variation-wrap` has `data-product-id` (`AdvancedVariationRenderer.php:193-201`).
- Payment-type tabs: `Tab.js` is scoped to the container (`tab/Tab.js:11-15, 119-146`).

### 2.2 Leaks and bugs (found while reading, not fixed)

| # | Where | Problem |
|---|---|---|
| L1 | `SingleProduct.js:428-433` (also `:363, :486`, `AdvancedVariationSelector.js:683-686, 743-756`) | The `parentElement` fallback: a Buy Section that sits in a plain column or group uses that parent as its scope. The "hide all variation-content" step then hides **another product's** price, SKU or package in the same parent, because their ids never match. In the opposite case, a SKU or Stock block placed outside the parent is never updated. **Partly fixed in the Price block slice:** the hide/show in `selectVariation()` and the advanced selector's reset skips variation content whose `data-product-id` differs (content without the attribute behaves as before). The scope itself is unchanged, so a block outside the parent is still never updated. |
| L2 | `AdvancedVariationSelector.js:593` + `SingleProduct.js:80` | `window.fluentCartSingleProduct` holds the **last** instance created. With two products on a page, product A's advanced selector calls `selectVariation()` on product B, so B's elements change and the event carries B's productId. **Fixed in the Price block slice:** `SingleProduct` passes itself as `init(wrap, owner)`; the selector falls back to the global only when no owner is passed. |
| L3 | `ImageGallery.js:86-89` | The scope is `closest('[data-fluent-cart-single-product-page]') \|\| document`. The block layouts (Product Info) have no such root, so it reads the **first** `[data-primary-group-id]` on the page, which may belong to another product. |
| L4 | `SingleProduct.js:394`, `:487` | SKU and stock use `querySelector` (first match in scope). With two products in one scope, the wrong one is updated. |
| L5 | `SingleProduct.js:548` | Stock for the quantity cap comes from a `document.querySelector` on the variant id. Low risk: the id is globally unique, but a duplicate render of the same product matches the first copy. |
| L6 | Event payload | `fluentCartSingleProductVariationChanged` carries only `productId`. When the same product renders twice (page + carousel + quick view), every gallery for that product reacts. The Elementor sync ignores productId completely. |
| L7 | `ProductRenderer.php:1405, 1422` | `id="fct-product-qty-input"` repeats once per Buy Section. Tab pane `id` = payment-type key (`:2090`, `aria-controls` `:2068`) repeats across products. |
| L8 | `ProductInfoBlockEditor.php:84` | `.product-info-block-wrapper` (the scope for blocks) has **no `data-product-id`**. The SKU wrapper (`ProductRenderer.php:888`) and stock wrapper (`:837`) have none either. |
| B1 | `SingleProduct.js:67, 191` | `#pricingSection = findOneInContainer('[data-fluent-cart-product-pricing-section]')`, but the container *is* that element, so the result is always `null`. `:196` reads `.dataset` on a NodeList. |
| B2 | `SingleProduct.js:417-424`, `:443-455` | Dead code. The selectors are never rendered, and `updateGalleryByVariation` on this class is never called. |
| B3 (fixed inside a Buy Section) | `BuyNowButtonBlockEditor` → `ProductRenderer::renderBuyNowButtonBlock()` `:1595-1617` | The block's `data-url` is a **full** URL (`...item_id=X&quantity=1`). The in-section JS appends `cartId&quantity=` to `data-url` (`SingleProduct.js:247, 263`), so the block button **produces a broken URL inside a pricing section**. The section button uses a bare `...item_id=` (`:1516`). |
| B4 (fixed inside a Buy Section; outside unchanged by decision) | Buy Now / Add To Cart blocks | They need a fixed `variant_ids[0]` and print an admin notice without one (`Buttons/BuyNowButtonBlockEditor.php:89-97`, `AddToCartButtonBlockEditor.php:81-90`). There is no "current product / selected variant" mode. |

### 2.3 Proposed scoping contract (for user approval)

1. **Product root.** Every product container prints `data-fct-product-root data-product-id="{ID}"`: Buy Section root, Product Info wrapper (fixes L8), single-product page, card, carousel slide. The Buy Section root also prints a per-render `data-fct-section-id` from `wp_unique_id('fct-bs-')`.
2. **Every element an inner block renders** carries `data-product-id="{ID}"` on its block root. Variation-specific roots also keep `fluent-cart-product-variation-content` + `data-variation-id="{variantId}"` + `is-hidden` when not the default (as in `renderVariantPricingWrapperStart()`, `ProductRenderer.php:1287-1297`).
3. **JS show/hide**: scope = `container.closest('[data-fct-product-root]:not([data-fluent-cart-product-pricing-section])') || document`. Inside that scope, touch only elements whose `data-product-id` equals this product **and** whose `data-variation-id` belongs to this product's variant set. Never use the `parentElement` fallback (fixes L1, L4).
4. **Event**: keep the name `fluentCartSingleProductVariationChanged` on `window`, so the Elementor add-on and ImageGallery keep working. Add to `detail`: `sectionId` and `root` (the scope element). A listener ignores the event unless `detail.productId` matches its own `data-product-id` **and** (when `detail.root` is set) `detail.root.contains(itself)`. An element outside any root falls back to the productId match only.
5. The advanced selector calls the instance that owns its container, not `window.fluentCartSingleProduct` (fixes L2). Keep the global only as a back-compat alias.
6. Ids: anything printed per section (qty input, tab panes) is suffixed with the section id (fixes L7).
7. Selectors to keep for back-compat (builders and the Elementor add-on depend on them): `data-fluent-cart-product-pricing-section`, `fluent-cart-product-variation-content`, `data-variation-id`, `is-hidden`, `data-fluent-cart-product-item-price`, `data-fluent-cart-product-stock`, `data-fluent-cart-product-sku`, `data-fluent-cart-package-description`, `data-fluent-cart-add-to-cart-button`, `data-fluent-cart-direct-checkout-button`, `data-fluent-cart-product-variant`.

---

## 3. Price section specifics (first block)

### 3.1 Where the price is printed today

- **The Buy Section calls only `renderItemPrice()`** (`ProductRenderer.php:333`), never `renderPrices()`. `renderPrices()` (price range or simple price, `:1031-1123`) runs only in the full template `render()` (`:247-273`).
- `renderItemPrice()` (`:1165-1223`):
  - gate `price` (`:1170`)
  - **returns early for `simple` + no subscription** (`:1174-1176`). A simple one-time product shows **no price in today's Buy Section**; the separate Price Range block shows it.
  - fires `fluent_cart/product/single/before_price_block` (scope `product_variant_price`, `:1178-1182`)
  - loops over all variants (`:1184-1208`). When `shouldRenderPriceInPriceSection()` is true, it prints one root per variant: `<div class="fct-product-item-price fluent-cart-product-variation-content [is-hidden]" data-fluent-cart-product-item-price data-variation-id aria-live="polite" role="status">` (`:1287-1297`).
    - product has no subscription: compare price + price text
    - product has a subscription: an inner `<div class="fct-product-payment-type fluent-cart-product-variation-content" data-fluent-cart-product-payment-type data-variation-id>` (`:1193-1202`) wraps the compare price + text.
  - **then prints the bundle list for every variant** (`:1211-1213`) **inside the price hooks**
  - fires `after_price_block` (`:1218-1222`).
- `shouldRenderPriceInPriceSection()` (`:1225-1241`): `simple_variations` with view `text|both` and **column `one`** prints the price on each variant row instead (`renderVariationItem` `:1953-1968`, subscription terms `:1945-1947` via `renderSubscriptionInfo` `:2008-2027`). Every other case prints it in the price section. View and column types come from the store settings plus the filters `fluent_cart/single_product/variation_view_type` and `variation_column_type` (`:72-83`).
- Price text: `applyVariationPriceFilter()` (`:1243-1258`):
  - `onetime` → `StorefrontPrice::format($variant->item_price)`; otherwise `$variant->getSubscriptionTermsText(true)`
  - passed through the filter `fluent_cart/single_product/variation_price` (escaped, then `wp_kses_post`)
  - then the action `fluent_cart/product/after_price` (scope `product_variant_price`)
  - then `RenderHelper::renderPriceSuffix()` → `<span class="fct_price_suffix">` from the filters `fluent_cart/product/price_suffix_context` / `price_suffix_atts` (`RenderHelper.php:18-34`). The Tax module uses these for the tax label (`app/Modules/Tax/TaxModule.php:190-201`).
- Compare price: `renderVariationComparePrice()` (`:1274-1285`) prints `<span class="fct-compare-price"><span class="fct-sr-only">Original price:</span><del>…</del></span>`. **It does not check `compare_price > item_price`**, unlike the variant rows (`:1876-1878`) and `renderPrices()` (`:1050-1053`). This is a consistency bug; do not copy it.

### 3.2 Pricing types found

| Type | How it is detected | Text built by |
|---|---|---|
| One-time | `variant->payment_type !== 'subscription'` (`ProductRenderer.php:141-145`) | `StorefrontPrice::format()` |
| Subscription | `payment_type === 'subscription'`; `other_info` gets payment_type/repeat_interval/times/trial_days/manage_setup_fee (`ProductVariation.php:92-107`) | `ProductVariation::getSubscriptionTermsText()` (`:374-393`) → `Helper::getSubscriptionTermText()` (`Helper.php:1090-1230`): "$X per month", "$X per 3 months" |
| Installment | subscription + `other_info.installment === 'yes'` **and Pro active** (`ProductVariation.php:97`, tab grouping `ProductRenderer.php:178-181, 204-206`) | same helper, `times > 0` → "$X/month for N months" or "$X per … for N cycles" (`Helper.php:1167-1196`) |
| Trial | `trial_days > 0` | prefix "N days free then …" (`Helper.php:1208-1216`) |
| Signup fee | `other_info.signup_fee` + `signup_fee_name` | suffix "+ $F one-time {label}" (`Helper.php:1219-1227`) |
| Compare price | `variant->compare_price` | a separate `<del>`. It is passed into the terms helper as `compare_price` but **the helper never uses it** (`Helper.php:1124`) |
| Price suffix / tax label | filters above | `RenderHelper::renderPriceSuffix()` |
| Multi-currency | every amount goes through `StorefrontPrice` (`app/Modules/MultiCurrency/Services/StorefrontPrice.php:26, 55`) | in the visitor's currency |

Other price-related points:
- Tabs group by `other_info.group_pricing_by` = `repeat_interval` (default) | `payment_type` | `none` (`ProductRenderer.php:159-245`).
- `fluent_cart/product/display_price` fires only in `renderPrices()`'s simple branch (`:1045`).
- The variant-row class `fct_sub_has_installment` reads `other_info.has_installment` (`:1917`), a key nothing writes. Treat it as dead.

### 3.3 Variation types

- `simple`: one variant. With no subscription, no price prints in the Buy Section. With a subscription, the terms print.
- `simple_variations`: as described above, including the inline-row exception.
- `advanced_variations`: the same per-variant price roots are printed server-side for **every** combination. The selector shows one root through `selectVariation()` (`AdvancedVariationSelector.js:592-594`). On an unresolved selection it hides all variation-content and shows `.fct-price-range` again (`:743-752`).

### 3.4 What the JS changes on a variant switch

The JS writes no price text. It only toggles `is-hidden` on `.fluent-cart-product-variation-content[data-variation-id]` (§2.1). **The Price block must therefore print one root per variant**, each with `fluent-cart-product-variation-content` + `data-variation-id` + `data-product-id`, with `get_block_wrapper_attributes()` merged in (Package Description pattern).

---

## 4. Registering a block

1. **PHP class** `app/Hooks/Handlers/BlockEditors/BuySection/<Name>BlockEditor.php extends BlockEditor`. Copy `PriceRangeBlockEditor.php` for: `$editorName`, `getScripts()` (JSX path), `getStyles()`, `localizeData()` (key `fluent_cart_<editor_name>_data` via `getLocalizationKey()`), `supports()`, `ancestor()` / parent, `render()`.
   - A block previewed with `wp.serverSideRender` must declare every attribute in PHP `blockAttributes()`: the `/wp/v2/block-renderer` route answers `400 rest_invalid_param` for an attribute the PHP schema lacks (checked on wp.test).
   - A group of children can instead be one class registering many blocks with `parent`. See `Cart/InnerBlocks/InnerBlocks.php:76-95` (registered from `CartBlockEditor::init()` `:27-32`). It shares one renderer per request (`:56-66`).
2. **Register** it in `app/Hooks/actions.php`. The Buy Section line is `:73`. Stock is registered only when the stock module is on (`:109-110`); the Stock inner block must follow the same rule.
3. **Classmap**: `vendor/composer/autoload_real.php:34` calls `setClassMapAuthoritative(true)` on this branch. A new class must be added to **both** `vendor/composer/autoload_classmap.php` and `vendor/composer/autoload_static.php` (see the BuySection entries at `autoload_classmap.php:140` and `autoload_static.php:175`). If it is missing, it fails silently.
4. **Vite entry**: add the JSX and SCSS to `inputs` in `vite.config.mjs` (BuySection at `:117-118`, Cart inner blocks at `:186-187`). Do not run `npm run dev` or `npm run build` without asking.
5. **Strings**: JSX uses `blocktranslate('literal')` (`resources/admin/BlockEditor/BlockEditorTranslator.js`), map `app/Services/Translations/block-editor-translation.php`, then `npm run translate:all`. Literals only (lint: `tests/wp-cli/lint/translation-map-integrity.php`).
6. **Assets**: call `AssetLoader::loadSingleProductAssetsWithoutReviews()` in render (as `BuySectionBlockEditor.php:59`), plus `do_action('fluent_cart/advanced_variation/enqueue_assets')` (`:80`) for the variation block.

## 5. Parent / child and back-compat (built 2026-12-09)

**Buy Section** (`BuySectionBlockEditor.php` + `BuySection/BuySectionBlockEditor.jsx`):
- No lock and no `template_version`. The editor always renders `InnerBlocks` (`templateLock={false}`, no template, button appender) inside `SingleProductDataProvider`. While it has no children it also shows the old preview and the hint "Add blocks to build your own layout. Leave it empty to show the default layout." `save` returns `<InnerBlocks.Content/>`; an old self-closing block parses the same.
- Render: no `WP_Block` or no inner blocks → `renderBuySection()` exactly as before. Otherwise `canRenderBuySection()` (the `buy_section` gate + "nothing purchasable" checks, shared with `renderBuySection()`) → `renderBuySectionWrapperStart()` → children → `renderBuySectionWrapperEnd()`. Children stay inside the container, so `SingleProduct.js` binds them with no JS change.
- Children render through `skipInnerBlocks()` + a Product Card-style loop: the section's product is set as the current product (post globals + `fct_product`, restored in `finally`) and the block context `fluent-cart/buy_section` (`BlockEditor::BUY_SECTION_CONTEXT`) is passed down. WordPress forwards it through any nesting. `BlockEditor::useContext()` declares it by default; a block that overrides `useContext()` must add it to see it.

**Child rules:**
- `BlockEditor::insideBuySection($block)` tells a block it sits in a section; `buySectionProduct()` returns the section's product (or, on REST editor previews only, the `product_id` the preview sends). Editor side: `useInsideBuySection(clientId)` (`Components/insideProductInfo.js`).
- **Buy-Section-only blocks** (unreleased when this was built): Variations, Variation Price, Bundle Items, Quantity have `ancestor: ['fluent-cart/buy-section']` (PHP + JS, any depth) and no product picker. The Variations block no longer prints its own `data-fluent-cart-product-pricing-section` — a nested container would double-bind the JS.
- **Released blocks keep their placements:** SKU, Stock, Package Description. Inside a section they behave as inside Product Info (section product).
- **Buy Now / Add To Cart:** inside a section they use the section's product and its default variant, the section JS keeps them on the picked variant and quantity, the picker is hidden and `variant_ids` cleared. Buy Now's `data-url` is the bare `...item_id=` form there. They default to the original section button look; a design setting set on the block wins. Outside a section they are byte-identical to before. Their restricted-parent list (`Buttons/Components/restrictedPlacement.js`) does not apply inside a section, so they also work in a section placed in Product Info.
- **Quantity block** (`BuySection/QuantityBlockEditor.php`): reuses `renderQuantity($atts)` (same gate, hooks and hiding), unique input id from `wp_unique_id`, label show/hide + text, part colours + radius.

**Back-compat:** an empty Buy Section (every page saved before this) renders byte-identical. Standalone Variations / Variation Price / Bundle Items blocks saved outside a section during development now render nothing (never released).

## 6. Render gates and hooks each section must keep firing

`RenderGate::SECTIONS` (`app/Services/Renderer/RenderGate.php:51-61`) are `image`, `title`, `excerpt`, `price`, `quantity`, `actions`, `add_to_cart_button`, `buy_now_button`, `buy_section`. Filters: `fluent_cart/product/show_{section}` + `show_section` (`:91-110`). Buttons use `shouldRenderPurchaseButton()` (`:124-131`).

| Section | Gate | Hooks |
|---|---|---|
| Container | `buy_section` (`ProductRenderer.php:308`) | `fluent_cart/advanced_variation/enqueue_assets` |
| Variations / tabs | — | `fluent_cart/product/render_advanced_variation` (`:353`), `single/before_variant_item` / `after_variant_item` (`:1149-1158`, `:2102-2114`), view/column filters (`:72-83`) |
| Price | `price` (`:1170`) | `single/before_price_block`, `single/after_price_block`, `product/after_price`, `single_product/variation_price`, price-suffix filters |
| Bundle | (inside the price hooks today) | — |
| Quantity | `quantity` (`:1375`); hidden for subscription-only or sold-individually products (`:1379-1383`) | `single/before_quantity_block` / `after_quantity_block` (`:1399, :1448`) |
| Buttons | `actions` + per-button (`:1458, :1475, :1658`) | `single/before_actions_block` / `after_actions_block` (`:1462, :1468`), `product/buy_now_button_text`, `product/add_to_cart_text` |

Hook payloads go through `RenderContext::decorate()` (`app/Services/Renderer/RenderContext.php:107-115`).

## 7. Editor preview pattern

- Fetch with `apiFetch` from `rest.url + '/products/' + safeProductId(id)` with `with: ['block_product_detail']`, guarded by an `isStale` flag (`BuySection/BuySectionBlockEditor.jsx:91-136`). That returns detail + variants (`ProductController.php:181-188`). Variants include `formatted_total` (`ProductVariation.php:118-122`); detail includes `formatted_min_price` / `formatted_max_price` (`ProductDetail.php:61`).
- Inside a parent, read the product from `useSingleProductData(true)`.
- Mark placement with `syncInsideProductInfo()` (`Components/insideProductInfo.js`). It does not add an undo step. **Caveat:** outside a container it also forces `query_type: 'custom'`, so a block that keeps a Default/Custom choice (as the Buy Section does) cannot use it; set only `inside_product_info` with `__unstableMarkNextChangeAsNotPersistent()` instead (see `VariationPrice/VariationPriceBlockEditor.jsx`). The Buy Section still calls `setAttributes` during render (`BuySectionBlockEditor.jsx:86`); do not copy that.
- **There is no subscription-terms text in REST.** The Buy Section preview hardcodes `$` and `/100` (`BuySectionBlockEditor.jsx:200`). **Resolved:** the Price block previews with `wp.serverSideRender` (precedent: `ProductReviewForm/ProductReviewFormBlockEditor.jsx`), with `skipBlockSupportAttributes` so the design styles on `useBlockProps()` are not applied a second time inside the markup. `Components/ServerSidePreview.jsx` is a fixed 600px-high iframe, unsuited to one line of text.

## 8. Tests

- `npm test -- wp-cli` covers no block registration. Its static tier runs `php -l` + lints (`tests/wp-cli/README.md:15`). A block with no new route touches **no manifest**. The translation lint applies to the JSX strings.
- Codeception integration tests:
  - Block tests go in `tests/codeception/Integration/Blocks/`. Model: `ProductQuickViewBlockTest.php` (renders through `do_blocks('<!-- wp:fluent-cart/... /-->')`, `tests/codeception/Support/Traits/RendersProductQuickView.php:17`; registry `ancestor` assertion `:41-48`).
  - Gate tests go in `tests/codeception/Integration/Services/Renderer/ProductRenderGateTest.php`, which already covers the buy-section gate at `:298`.
- JS tests (vitest): `tests/js/`. Model: `tests/js/buy-section-source-control.test.js`. There is **no** test for the `SingleProduct.js` variant switch; only `advanced-variation-unreachable-combination.test.js` touches the selector.
- Tests to write per block:
  - (a) a legacy `<!-- wp:fluent-cart/buy-section /-->` renders the same markup as before
  - (b) the child root carries `data-product-id` + `data-variation-id`, and `is-hidden` sits on non-default variants
  - (c) the gate and hooks still fire
  - (d) two products on one page do not cross (JS test)

## NOT VERIFIED

- Product Gallery block internals beyond the render call (`ProductGalleryBlockEditor.php:113`). It has no `get_block_wrapper_attributes` (grep found none). Its supports were not read.
- ProductSwatches (`ProductSwatchesBlockEditor.php`) is the product-**card** swatch block (`ProductCardSwatchesRenderer`). Its render was not read.
- Sale and sold-out badges are product-level, not variant-aware: Sale uses `default_variant|best_discount` (`SaleBadgeBlockEditor.php:112-115`), Sold Out uses `detail.stock_availability` (`SoldOutBadgeBlockEditor.php:124`). Their JS and markup were not read.
- Whether Pro adds listeners on `fluentCartSingleProductVariationChanged` or the pricing-section selectors: Pro was not searched beyond `AdvancedVariationHandler`. The Bricks and Divi add-ons were not searched.
- The Product Carousel and Related Product child render loops (`ProductCarousel/InnerBlocks/InnerBlocks.php:276-400`) were not read for their product-scope markup.
- Whether `.fct-product-summary` exists in the block templates (FSE single-product template) was not checked.
