# Dummy Products System

Dummy products let developers and merchants seed realistic product data from the FluentCart admin UI. This document covers the full flow from JSON schema to DB insertion so an AI agent can add new dummy product categories without touching the UI code.

---

## How it works end-to-end

1. Admin opens **Products → Add Dummy Product** modal.
2. The modal reads `window.AppConfig.dummy_product_info` (populated by the `fluent_cart/dummy_product_info` filter).
3. Merchant picks a category and clicks **Create Products**.
4. The Vue component calls `POST fluent-cart/v2/products/create-dummy` for each product index (0…count-1), one at a time.
5. `ProductController::createDummyProducts` delegates to `DummyProductService::create($category, $index)`.
6. The service reads `dummies/{category}.json`, picks the item at `$index`, and calls `insert()`.

---

## Registering a new category

Add an entry to the `fluent_cart/dummy_product_info` filter in `app/Hooks/filters.php`:

```php
add_filter('fluent_cart/dummy_product_info', function ($info) {
    $infos = [
        'my-category' => [
            'title'    => __("My Category", 'fluent-cart'),
            'count'    => "0",          // auto-filled from JSON file length
            'category' => 'my-category', // must match the JSON filename (without .json)
            'icon'     => 'Palette',    // icon name from resources/admin/Bits/Components/Icons/
        ],
        // ...existing entries...
    ];

    // The loop below auto-counts products from each JSON file — do not remove it
    foreach ($infos as $key => $info) {
        $filePath = FLUENTCART_PLUGIN_PATH . 'dummies' . DIRECTORY_SEPARATOR . $key . '.json';
        if (file_exists($filePath)) {
            $products = json_decode(file_get_contents($filePath), true);
            $infos[$key]['count'] = count($products);
        }
    }

    return $infos;
});
```

The `category` key must exactly match the JSON filename: `dummies/my-category.json`.

---

## JSON file location

```
dummies/
  mens-shoes.json         # simple_variations
  menswear.json           # simple_variations
  AdvancedVariations.json # advanced_variations (attribute-based)
```

---

## JSON schema

Every JSON file is a **top-level array** of product objects. One object = one product inserted per API call.

### Common fields (all variation types)

```jsonc
{
  "post_title":   "Product Name",
  "post_excerpt": "Short description.",
  "post_content": "Long description.",
  "categories":   ["Category A", "Category B"],  // wp taxonomy: product-categories

  "gallery": [
    "https://cdn.example.com/image.jpg"           // CDN URLs → id: null (no WP sideload)
    // OR local WP upload URLs → sideloaded into media library
  ],

  "detail": {
    "fulfillment_type":    "physical",     // or "digital"
    "manage_stock":        "1",
    "variation_type":      "simple_variations",  // or "advanced_variations"
    "stock_availability":  "in-stock",
    "min_price":           "2499",         // cents
    "max_price":           "3499"          // cents
  }
}
```

---

### simple_variations — manual variant list

Use when you define each variant explicitly (e.g. shoe sizes with individual images).

```jsonc
{
  // ...common fields...
  "detail": {
    "variation_type": "simple_variations"
    // ...
  },

  "variants": [
    {
      "variation_title": "Size 10",
      "stock_status":    "in-stock",
      "payment_type":    "onetime",
      "total_stock":     "100",
      "available":       "100",
      "item_price":      "4000",   // cents
      "compare_price":   "5000",   // cents
      "fulfillment_type":"physical",
      "manage_stock":    "1",
      "images": ["https://cdn.example.com/size10.jpg"],
      "other_info": { "payment_type": "onetime" }
    }
    // ...more variants
  ]
}
```

`variants` maps directly to `ProductVariation` rows. Images are sideloaded into the WP media library (no CDN mode for simple variations).

---

### advanced_variations — attribute-based cartesian product

Use when variants are generated from a combination of attribute groups (color × size × material, etc.). The service computes the full cartesian product automatically.

```jsonc
{
  // ...common fields...
  "detail": {
    "variation_type": "advanced_variations"
    // ...
  },

  "default_variant_data": {
    "item_price":    2999,    // cents — applied to every generated variant
    "compare_price": 3499,
    "total_stock":   100,
    "available":     100,
    "stock_status":  "in-stock"
  },

  "attribute_options": [
    {
      "group": { "slug": "material", "title": "Material", "type": "text" },
      "terms": [
        { "slug": "cotton",    "title": "Cotton" },
        { "slug": "polyester", "title": "Polyester" }
      ]
    },
    {
      "group": { "slug": "tshirt-color", "title": "T-Shirt Color", "type": "color" },
      "terms": [
        { "slug": "clay-cream",  "title": "Clay Cream",  "color": "#E8D5C4", "url": "https://cdn/swatch.jpg" },
        { "slug": "mocha-taupe", "title": "Mocha Taupe", "color": "#8B7355" }
      ]
    },
    {
      "group": { "slug": "size", "title": "Size", "type": "text" },
      "terms": [
        { "slug": "s", "title": "S" },
        { "slug": "m", "title": "M" },
        { "slug": "l", "title": "L" }
      ]
    }
  ],

  // Which groups determine which image to show (order matters — joins with "/")
  "image_key_groups": ["material", "tshirt-color"],

  // Keys are "{group1-slug}/{group2-slug}" — one entry per unique image combination.
  // Size is excluded from the key so all sizes sharing the same material+color
  // use the same URL, but each variant still receives its own image metadata row.
  "variant_images": {
    "cotton/clay-cream":    ["https://cdn/cotton/clay-cream.jpg"],
    "cotton/mocha-taupe":   ["https://cdn/cotton/mocha-taupe.jpg"],
    "polyester/clay-cream": ["https://cdn/polyester/clay-cream.jpg"]
  },

  // Optional: override item_price/compare_price per group key combination.
  // Omit entirely to use default_variant_data prices for all variants.
  "price_key_groups": ["material"],
  "variant_prices": {
    "cotton":    { "item_price": 2499, "compare_price": 2999 },
    "polyester": { "item_price": 2999, "compare_price": 3499 }
  }
}
```

#### attribute_options — group object

| Field | Required | Notes |
|---|---|---|
| `group.slug` | Yes | Looked up in `fct_atts_groups`. If not found, the group is created. |
| `group.title` | Required when creating | Used as the display name for a new group. |
| `group.type` | Optional | Stored in `settings.type` on the group row (e.g. `"color"`, `"text"`). |

**System groups** (material, size, weight, etc.) already exist in the DB after plugin install — you only need `slug`. **Custom groups** (e.g. `tshirt-color`) need `title` so they can be created on first run.

#### attribute_options — term fields

| Field | Required | Notes |
|---|---|---|
| `slug` | Yes | Looked up within the group. Created if missing. |
| `title` | Required when creating | Display name for a new term. |
| `color` | Optional | Hex code stored in `settings.color`. |
| `url` | Optional | Swatch image URL stored in `settings.url`. |

#### image_key_groups + variant_images

`image_key_groups` lists the group slugs whose term slugs form the image lookup key (joined with `/`). Groups not in this list (e.g. `size`) are excluded from the key — so a single `variant_images` entry covers all sizes that share the same material+color. The service calls `attachImageToVariant` for **every** variant whose resolved key has an entry, so each variant (including sibling sizes) receives its own image metadata record.

#### price_key_groups + variant_prices (optional)

Works identically to `image_key_groups`/`variant_images` but drives per-variant pricing instead of images. Omit both fields to apply `default_variant_data` prices to every variant.

```jsonc
// Price by material only — all colors/sizes of the same material share one price
"price_key_groups": ["material"],
"variant_prices": {
  "leather": { "item_price": 4499, "compare_price": 5999 },
  "nylon":   { "item_price": 6999, "compare_price": 8999 },
  "metal":   { "item_price": 9999, "compare_price": 12999 }
}

// Price by size only
"price_key_groups": ["size"],
"variant_prices": {
  "xl": { "item_price": 6900, "compare_price": 8900 },
  "m":  { "item_price": 4900, "compare_price": 5900 },
  "xs": { "item_price": 3500, "compare_price": 4500 }
}

// Price by size + material (multi-group key joined with "/")
"price_key_groups": ["size", "material"],
"variant_prices": {
  "xl/metal":   { "item_price": 6900, "compare_price": 8900 },
  "xl/plastic": { "item_price": 3900, "compare_price": 4900 }
}
```

`default_variant_data` is always applied first; a matching `variant_prices` entry then overrides only `item_price` and `compare_price`. Stock fields (`total_stock`, `available`, `stock_status`) always come from `default_variant_data`.

---

## CDN images vs WP media sideload

| Mode | When | Behaviour |
|---|---|---|
| **WP sideload** | `simple_variations` variant images, or `gallery` images when not `advanced_variations` | `media_sideload_image` called; image stored in WP media library; `id` = attachment ID |
| **CDN mode** | `advanced_variations` product gallery + all variant images | `id: null` stored; no WP media call; URL passed directly to the frontend |

CDN mode is automatic for `advanced_variations` — no extra config needed.

---

## Key files

| File | Role |
|---|---|
| `dummies/*.json` | Product seed data |
| `app/Services/Async/DummyProductService.php` | Core insertion logic |
| `app/Services/Async/ImageAttachService.php` | Image attach (WP sideload + CDN mode) |
| `app/Services/AdvancedVariationService.php` | Cartesian variant generation |
| `app/Hooks/filters.php` | `fluent_cart/dummy_product_info` filter — registers categories in UI |
| `app/Http/Controllers/ProductController.php` | `createDummyProducts()` — thin delegate |
| `app/Http/Routes/api.php:220` | `POST /products/create-dummy` route |

---

## Adding a new advanced_variations dummy — checklist

- [ ] Create `dummies/{Category}.json` — top-level array, one product per element
- [ ] Set `"variation_type": "advanced_variations"` in `detail`
- [ ] Define `attribute_options` with `group` object + `terms` array
- [ ] Set `image_key_groups` to the groups that differentiate images (exclude size if sizes share images)
- [ ] Populate `variant_images` with one entry per unique image key combination — every variant with a matching key receives its own metadata row
- [ ] *(Optional)* Add `price_key_groups` + `variant_prices` if prices differ by any attribute group; omit to use `default_variant_data` for all variants
- [ ] Register the category in `filters.php` under `fluent_cart/dummy_product_info`
- [ ] Use CDN URLs in `gallery` and `variant_images` — no WP upload needed
