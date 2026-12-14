# Designing product pages with FluentCart blocks — guide for agents

How to design a product page on the local site (`https://wp.test`) with FluentCart's Gutenberg blocks, what the blocks can do, and how to check the result. Written from the 9 demo pages built on 2026-12-09. Updated 2026-12-10 for the Buy Section inner blocks, the variant load rule, the gallery thumbnail modes, the Variation Selector colours, and the badges and stock states that follow the variant (all on `develop`).

## 1. Rules

1. **Editor only.** Build a page only from blocks and the settings a store owner has in the editor (block settings, Styles tab, core blocks, theme page options). No custom CSS, no `<style>` in Custom HTML blocks, no PHP or JS changes, no theme edits. If a design needs something the blocks cannot do, write it down as a gap (section 9). Do not work around it.
2. **New draft pages only.** Never change existing pages, products, store settings, the theme or plugins. Make new products only when the user asks for them.
3. **Images:** use only free-licence photos (Unsplash, Pexels, Wikimedia Commons). Put the photographer, source URL and licence in the media item's caption. Do not use photos with a visible brand logo.
4. **No copied content.** Use other stores for layout ideas only. Do not copy text, images or branding.
5. **Check before reporting.** Each page must pass the block validator with 0 invalid blocks and render with no PHP warnings (section 7).
6. **Record what you made.** List every page, product, attribute group and media ID you create in your report, so that the user can delete them later.

## 2. Page anatomy

A product page is a normal page with this structure:

```
core/group (section, full width, background colour)
└── fluent-cart/product-info        ← picks the product (query_type "custom" + product_id)
    └── fluent-cart/product-gallery   ← must be a DIRECT child of Product Info
        └── core/columns
            ├── core/column → fluent-cart/gallery-content    (main image)
            │                 fluent-cart/gallery-controls   (thumbnail strip)
            └── core/column → fluent-cart/product-title, fluent-cart/excerpt, …
                              fluent-cart/buy-section
                              ├── fluent-cart/variation-price
                              ├── fluent-cart/variations        (Variation Selector)
                              ├── fluent-cart/quantity
                              ├── fluent-cart/add-to-cart-button
                              └── fluent-cart/buy-now-button
core/group sections below: story, specs, FAQ (core/details), reviews, related products
```

- **Product Info** gives the product to every FluentCart block inside it. Blocks inside take the product from it. Its direct children are limited to a list (core Columns, Heading, Paragraph and most FluentCart product blocks; no core Group). Put your layout in `core/columns`; anything can go inside a column, except Product Gallery.
- **In a code-built tree, set `inside_product_info: "yes"`** on Product Gallery and Buy Section inside a Product Info, as `tools/example-page-tree.js` does. The editor sets it for you; a tree built in code does not.
- **Buy Section, empty:** renders the default layout (picker, price, quantity, Buy Now, Add To Cart), the same as before inner blocks existed. Use it when the design needs no change in the buy box.
- **Buy Section, with inner blocks:** only the inner blocks render, inside the section's container, with the section's product. Any layout block (Group, Row, Stack, Columns, Grid) can go inside, nested at any depth. There is no lock or "customize" step. A Buy Section inside another Buy Section renders nothing.
- **Section-only blocks:** Variation Selector (`fluent-cart/variations`), Variation Price, Bundle Items and Quantity work only inside a Buy Section (any depth). Outside one, the editor does not offer them and they render nothing. You can put two Variation Selectors or two Quantity blocks in one section; they stay in sync.
- **Also inside a Buy Section:** SKU, Stock, Package Description, Add To Cart and Buy Now. They use the section's product and follow the picked variant. See section 3 for how they behave outside.
- **Product Gallery must be a direct child of Product Info.** The editor does not offer it inside a column, a group or any other block. When the page has a gallery, make the gallery the hero container and put the columns inside it (see the tree above).
- **Product Gallery** with no inner blocks shows the default gallery. With inner blocks, its own settings are hidden, and Gallery Content and Gallery Controls take over.
- Any core block (Columns, Group, Grid, Details, Separator, Spacer, Image, Cover) can go between and around FluentCart blocks.
- **Any block can go inside a Product Gallery, including the Buy Section.** Put the whole hero (gallery parts and buy box) in one Product Gallery — see 98915 and 98918.

## 3. Block reference: product page

Every block also has WordPress's standard supports where listed (colour, typography, spacing, border, shadow). Use the block's own settings first, then the Styles tab.

| Block | Where | What you can set |
|---|---|---|
| `product-info` | anywhere | product (`query_type: "custom"`, `product_id`) |
| `product-gallery` | direct child of Product Info only | empty: thumbnail position (left/right/top/bottom), zoom, scrollable strip, max thumbnails, Thumbnails (All images / Selected variation only) |
| `gallery-content` | in Product Gallery, any depth | zoom; Styles: border radius, border width, border colour, background, margin, padding, shadow |
| `gallery-controls` | in Product Gallery, any depth | orientation (horizontal/vertical), scrollable, max thumbnails, Thumbnails mode; Styles: thumbnail size, gap, border radius, border colour, active border colour, margin, padding |
| `product-title`, `excerpt`, `product-description` | in Product Info | colour, typography, spacing, border, shadow |
| `price-range` | in Product Info | colour, typography |
| `buy-section` | in Product Info, on a product page (`query_type: "default"`), or own product (`query_type: "custom"`, `product_id`) | empty = default layout; with inner blocks = your layout. No colour or spacing settings: wrap it in a Group to style the box |
| `variation-price` | in Buy Section | `compare_color/_font_size`, `terms_color/_font_size`, `suffix_color/_font_size`, `sale_color`; plus colour, typography, border |
| `variations` (Variation Selector) | in Buy Section | `button_color`, `button_bg_color`, `button_border_color`, `button_font_size`, `selected_color`, `selected_bg_color`, `selected_border_color`, `tab_color`, `tab_active_color`, `label_color`, `label_font_size` |
| `quantity` | in Buy Section | `show_label`, `label`, `label_color`, `label_font_size`, `input_color`, `button_color`, `button_bg_color`, `border_radius` |
| `bundle-items` | in Buy Section | `title_color/_font_size`, `item_color/_font_size`, `toggle_color/_font_size` |
| `add-to-cart-button`, `buy-now-button` | in a Buy Section, or anywhere with a picked variant (`variant_ids`) | `text`; Buy Now `enable_modal_checkout`; colour, typography, spacing, border, shadow |
| `stock`, `product-sku`, `product-package-description` | in Product Info, in a Buy Section, or standalone (`query_type: "custom"`, `product_id`, `variant_id`) | label/value colours and sizes (Stock: `in_stock_color`, `out_of_stock_color`, `status_font_size`); SKU `show_label`, `label`; package `show_name`, `show_dimensions`, `show_product_weight`, `show_total_weight` |
| `sale-badge`, `sold-out-badge` | in Product Info | colour, typography, border |
| `product-rating`, `product-reviews`, `product-review-summary-group`, `write-a-review-button` | anywhere | product, presets, star colour, layout |
| `related-product` | anywhere | holds a Related Products Loop of product cards |

**Variation Selector look.** The block has no "buttons / swatches / dropdown" setting. Simple variations follow the store's variation view and columns settings. Advanced variations follow each attribute group's type and styling (for example colour swatches, or a dropdown). To get a dropdown, the product's attribute group must use dropdown styling.

**Buy Now and Add To Cart.** Inside a Buy Section they use the section's product, follow the picked variant and quantity, and keep their custom `text` (also after a sold-out pick). Buy Now keeps `enable_modal_checkout`. With no design setting they keep the original FluentCart look (filled Buy Now, outlined Add To Cart); a design setting on the block wins. Outside a section they are unchanged: they need a picked variant and always buy that variant.

**SKU, Stock, Package Description standalone.** The editor shows a product and variation picker. A block with its own variant shows that variant on load, then follows the shopper's picks for the same product.

Full list with supports and attributes, from the block registry:

```bash
cd /Volumes/Projects/wp && wp eval 'foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $n => $b) if (strpos($n,"fluent-cart/")===0) echo $n," | ",implode(",",array_keys((array)$b->attributes)),"\n";'
```

The JSX registration (`resources/admin/BlockEditor/*/…BlockEditor.jsx`) can have more attributes than PHP. When the two differ, the JSX is what the editor saves. The registry shows no attributes for `product-info`, `buy-section`, `product-gallery` and the two buttons; read their JSX.

## 3a. Variants on the page

- **Start variant.** On load every block of a product shows the same variant: the product's stored default; else, when stock limits sales, the first sellable variant; else the first variant. A `?selected=<variation_id>` link starts on that variant instead.
- **Follow the pick.** After the shopper picks, every block of that product follows: price, SKU, stock, package, gallery, buttons, other selectors.
- **Sale badge** follows the variant on show. **Sold Out badge** shows only when no variant sells. The Stock block, the buttons and each variant button use the stock state of the variant on show.
- **Pricing tabs:** a `?selected=` link opens the tab (one-time / subscription) of the linked variant.
- **Quantity** hides for a subscription variant and shows again for a one-time variant. That is intended; do not design around a missing Quantity as a bug.
- **Gallery** opens on the product images when the product has no stored default variant. That is intended.
- **Two products on one page** do not affect each other: each block carries `data-product-id`, and each per-variant element `data-variation-id`. Still give each product its own Product Info or Buy Section.

## 4. Gallery layouts

| Layout | How |
|---|---|
| Classic, thumbnails below | Gallery Content, then Gallery Controls (top margin 14px) |
| Side strip (left or right) | core/columns inside the gallery: narrow column with Gallery Controls (Orientation: vertical), wide column with Gallery Content |
| Three columns: strip, image, buy box | Columns inside the Product Gallery: [Gallery Controls vertical] [Gallery Content] [Buy Section] — layout as on page 98921 |
| Thumbnails in the buy column | Gallery Content in the left column, Gallery Controls in the right column under the Variation Selector — example 98915 |
| Second "detail" image | A second Gallery Content lower in the page. Every Controls strip drives every Content — example 98918 |
| Mosaic | Gallery Controls with a percentage thumbnail size (47%), an 18px gap and max thumbnails 3, so the thumbnails form a grid — example 98920 |
| Only this variant's photos | Gallery Controls `thumbnailMode` (Thumbnails: Selected variation only), or the same setting on an empty Product Gallery. Works when each variant has its own images and those images are not also in the main gallery. Product gallery images always show. A variant with no images shows all |

Gallery Content and Gallery Controls must stay inside a Product Gallery, which must be a direct child of a Product Info.

## 5. Design by product type

| Product type | What to show | Example |
|---|---|---|
| Simple, one-time | No Variation Selector. Price, short pitch, one strong button, trust points | 98874 |
| Simple variations (one option, for example size or bag weight) | Variation Selector as buttons; Variation Price changes with the pick | 98875 |
| Advanced variations (colour × size) | Variation Selector with swatches; per-colour images; Gallery Controls in Selected variation only mode | 98873, 98878, 98921, 98918 |
| Subscription | Variation Price shows the terms ("per month"); explain the billing cycle, trial and cancel terms near the button | 98871 |
| One-time + subscription plans | The Buy Section shows payment tabs (One-time / Subscription); keep the tabs visible high in the buy box | 98920 |
| Bundle | Bundle Items in the Buy Section lists what is inside | — |

## 6. Patterns that worked

- **Hero section:** full-width `core/group` with a soft background colour. Constrained content width of 1200–1280px. Columns about 55/45 (gallery/buy box). On mobile the columns stack.
- **Buy box order:** eyebrow (small uppercase brand or category text) → title → rating → price → short pitch → Variation Selector → Quantity → Add to Cart → Buy Now → 2–3 trust lines (shipping, returns, warranty).
- **Spacing:** use each block's Margin setting (for example Quantity 20px top and 24px bottom, Add to Cart 14px bottom). Do not add empty Spacer blocks between buy blocks.
- **Typography:** set font size, weight, letter spacing and text transform on core blocks. Light weights with big sizes look luxurious. Uppercase eyebrows with 0.2em letter spacing work well.
- **Below the hero:** a story band (image + text columns), a spec list (two-column rows with a bottom border), an FAQ (`core/details`), then reviews and related products.
- **Colours:** pick one background, one ink colour, one muted text colour, one accent. Use the same four everywhere on the page.
- **Block colours are optional.** A block with no colour set follows the store colour settings, then the theme. Set block colours only when the design needs them (for example a dark page). Set them as a group: button text + background + border, and selected text + background + border. One colour alone can leave text unreadable on a dark design. Example: 99619 (dark, block colours) next to 99620 (light, store colours only).
- **Variation Selector colours:** the dropdown, its open list and its options take the block's button colours as a pair. With no block colours they take the store's input colours. Swatches, rows, the dropdown and the payment tabs show the store accent focus ring.

## 7. Workflow and tools

The tools are in `tools/` next to this file. Their dependencies go in `/tmp`, never inside the plugin:

```bash
npm i --prefix /tmp/fc-design-tools jsdom@24.1.3 playwright-core@1.58.2
export NODE_PATH=/tmp/fc-design-tools/node_modules   # every tools/ command needs this
```

**1. Research.** Look at 3–5 real product pages of the same kind. Write down layout ideas only.

**2. Products (only if asked).** Create them through the same REST API the admin uses (`/wp-json/fluent-cart/v2/products`, attribute groups under `/wp-json/fluent-cart/v2/attr/…`; see `app/Http/Routes/api.php`). Upload images to the media library with their credit in the caption. Then set the product gallery and the per-variant images. Publish the product.

**3. Build the page as a block tree, not as hand-written HTML.** Write a JS module that exports `[name, attributes, children]` tuples (see `tools/example-page-tree.js`). Then let WordPress's own serializer write the markup:

```bash
node tools/validate.js /dev/null build path/to/my-page-tree.js /tmp/my-page.html
```

In build mode the validator registers every attribute your tree sets, then checks that each one survives serialization. It must print `dropped attributes 0`.

Hand-written block markup often fails validation. For example, Product Info saves two wrapper `<div>`s: `<div class="wp-block-fluent-cart-product-info my-plugin-product-card"><div class="product-card-inner">…</div></div>`. If they are missing, the editor shows "Block contains unexpected or invalid content".

**4. Validate.** The validator loads WordPress's real block scripts in jsdom and runs the editor's own check:

```bash
node tools/validate.js /tmp/my-page.html          # must end with "invalid 0"
```

The FluentCart block saves in `validate.js` are copies of the real `save()` functions. Update them if a block's save output changes. A block that `validate.js` does not register shows as `INVALID core/missing`; add it to `nullSave` (its JSX `save` returns `null`) or to the `InnerBlocks.Content` list.

**5. Create the draft page.**

```bash
cd /Volumes/Projects/wp && wp post create /tmp/my-page.html --post_type=page --post_status=draft --post_title="Design – Lamp" --porcelain
```

**6. Check the server render.**

```bash
wp eval 'echo do_blocks(get_post_field("post_content", PAGE_ID));' > /tmp/render.html
```

Look for PHP warnings and admin notices. The preview URL is `https://wp.test/?page_id=PAGE_ID&preview=true`.

**7. Screenshot and look at it.** Make a login cookie file, then take screenshots of the product section (1440px wide, 2×). The script hides the admin bar and the floating cart button:

```bash
cd /Volumes/Projects/wp && wp eval '$exp=time()+3*3600; echo json_encode([["name"=>LOGGED_IN_COOKIE,"value"=>wp_generate_auth_cookie(1,$exp,"logged_in"),"domain"=>"wp.test","path"=>"/"],["name"=>"wordpress_sec_".COOKIEHASH,"value"=>wp_generate_auth_cookie(1,$exp,"secure_auth"),"domain"=>"wp.test","path"=>"/"]]);' > /tmp/fc-cookies.json
node dev-docs/product-page-design/tools/screenshot.js 98915:7-Lamp 98918:8-Headphones
```

Look at every screenshot. Fix what looks wrong and take it again. Delete `/tmp/fc-cookies.json` when you finish, because it is a logged-in session.

**8. Check variant switching.** `tools/variant-check.js <url>…` clicks each variant button and each swatch, and after each click prints the thumbnails each strip shows, the active thumbnail and the main images. It marks a click with no gallery change, and exits 1 on a failed click or a script error. It does not open dropdown pickers. `tools/server-html.js <url>…` prints the strip state from the server HTML with JavaScript off. The frontend script loads from the Vite dev server when `config/app.php` is in dev mode (port in `config/vite.json`, 8880). Do not start `npm run dev` yourself; ask the user.

## 8. Demo pages and products (keep them)

| Page | ID | Product |
|---|---|---|
| Velmora (luxury) | 98873 | Velmora Watch 2689, advanced variations |
| Raglan Tee (streetwear) | 98878 | Raglan T-Shirt 2688, advanced variations |
| Coffee variations (DTC) | 98875 | simple variations |
| Subscription | 98871 | subscription |
| Simple (minimal) | 98874 | one-time |
| Sneaker, three-column gallery | 98921 | 98917 |
| Lamp, thumbnails in buy column | 98915 | 98898 |
| Headphones, dark showcase | 98918 | 98899 |
| Coffee subscription mosaic | 98920 | 98914 |
| Dropdown selector, dark, block colours | 99619 | 99617 |
| Dropdown selector, light, store colours | 99620 | 99617 |

The user keeps these pages and their products and media. Do not delete or edit them.

**Do not copy the hero structure of 98873, 98878, 98875, 98871 and 98921.** They were built in code and put the Product Gallery inside a column, which the editor does not allow. They render, but you cannot rebuild them in the editor. Copy 98915, 98918 or 98920, or `tools/example-page-tree.js`. Copy one into a new draft page if you want a starting point.

## 9. Known limits and gaps

Write new gaps here when you find them.

- **Main image box** is square, up to 600px tall, and crops the photo. No aspect-ratio or fit setting.
- **"See more" tile** on the thumbnail strip cannot be styled.
- **Image zoom** works only when FluentCart → Settings → "Enable Zoom in Single Product" is on. It is off by default.
- **Variant photos that are also in the main gallery** count as shared photos, so "Selected variation only" cannot filter them.
- **`?selected=` links:** the thumbnail strip and the pricing tab start on the linked variant, but the main image can stay on the default variant. The a3 Lazy Load plugin on wp.test can also put the old main image back after a swap.
- **Astra theme** underlines product titles that are links.
- **Reviews and Related Products** show the store's real data. On wp.test that is mostly test products; crop them out of screenshots.
- **Shipping, returns and trial text** on the demo pages is placeholder copy.
