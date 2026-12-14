# Workflow: Frontend

Read this when working on the admin SPA, public storefront, Gutenberg blocks, or Vite build system.

## Key Files

### Admin SPA
- `resources/admin/bootstrap/app.js` — Main Vue 3 entry point
- `resources/admin/Modules/Application.vue` — Root component (Composition API)
- `resources/admin/routes.js` — Vue Router configuration (50+ routes)
- `resources/admin/mixin/useAppMixin.js` — Global REST client + utilities

### Public Storefront
- `resources/public/` — 79 JavaScript files across checkout, cart, product pages
- `resources/public/checkout/` — 19 files for checkout flow
- `resources/public/customer-profile/` — Customer dashboard

### Gutenberg Blocks
- `app/Hooks/Handlers/BlockEditors/` — PHP block registration (13+ blocks)
- `resources/public/gutenberg/gutenberg.js` — Frontend block registration

### Build
- `vite.config.mjs` — Vite 6 configuration (163+ entry points)
- `config/vite.json` — Dev server config (host, port 8880)
- `app/Vite.php` — PHP asset loading (dev/prod modes)

## Admin SPA Architecture

**Stack:** Vue 3, Composition API (`<script setup>`), Element Plus, Vue Router 4

### Entry & Initialization
```
resources/admin/bootstrap/app.js
  → Creates Vue app
  → Installs: Router, Element Plus, Directives (v-loading, v-animate)
  → Global properties: appVars (from AppConfig.get())
  → Mixes in: useAppMixin() (REST client, translations, formatters)
  → Mounts to: #fluent_cart_plugin_app
```

### Router (50+ routes)

| Section | Route Prefix | Key Components |
|---------|-------------|----------------|
| Dashboard | `/` | Dashboard overview |
| Orders | `/orders` | AllOrders, SingleOrder, CreateOrder |
| Products | `/products` | AllProducts, EditProduct, ProductIntegrations |
| Customers | `/customers` | AllCustomers, SingleCustomer |
| Reports | `/reports` | 11 sub-routes (Overview, Sales, Orders, Revenue, etc.) |
| Settings | `/settings` | 20+ sub-routes (Store, Pages, Payments, Tax, Roles, etc.) |
| Coupons | `/coupons` | Coupon management |
| Integrations | `/integrations` | Third-party integrations |
| Logs | `/logs` | Activity logs |
| Onboarding | `/onboarding` | Setup wizard |

**Dynamic routes:** Payment gateway and storage driver routes are injected via `AppConfig.get('payment_routes')` and `AppConfig.get('storage_driver_routes')`.

### Root Component Pattern (Composition API)
```vue
<script setup>
import {onMounted, ref, watch, computed} from "vue";
import {useRoute} from "vue-router";

defineOptions({ name: 'DashboardApplication' })

const route = useRoute()
const currentUrl = ref('')

onMounted(() => {
    jQuery('.notice:not(.fluent-cart)').remove();
    currentUrl.value = window.location.href;
});

watch(() => route.fullPath, () => {
    currentUrl.value = window.location.href;
});
</script>
```

### Permission Gating in Components
```vue
<UserCan permission="customers/view">
    <el-table :data="customers">...</el-table>
</UserCan>

<UserCan permission="customers/manage">
    <el-button type="primary">{{ translate("Add Customer") }}</el-button>
</UserCan>
```

## Global Mixin (useAppMixin)

**File:** `resources/admin/mixin/useAppMixin.js`

Provides to all components:

```javascript
// REST API calls
this.$get('route', { params })    // GET fluent-cart/v2/route
this.$post('route', data)         // POST
this.$put('route', data)          // PUT (via method override)
this.$del('route', data)          // DELETE (via method override)

// Translations
translate('String')               // i18n translation
translate('Hello %s', name)       // With sprintf interpolation

// Formatting
this.formatMoney(amountInCents, currency)
this.formatNumber(number)
this.formatCents(cents)

// Address helpers
this.getAddress(addressObject)
this.getOrderAddress(order, type)
```

## REST Client

**File:** `resources/admin/utils/http/Rest.js`

- **Base URL:** `window.fluentCartRestVars.rest.url`
- **Namespace:** `fluent-cart/v2/`
- **Auth:** X-WP-Nonce header
- **Method Override:** POST with `X-HTTP-Method-Override` for PUT/PATCH/DELETE
- **Nonce refresh:** Listens for `fcart_renew_rest_nonce` event

## Composables / Table Utilities

**Pattern:** Composable functions for table data management

```javascript
// resources/admin/utils/table-new/OrderTable.js
const orderTable = useOrderTable({ instance: getCurrentInstance() });

// Provides: fetch(), isLoading(), showBulkDeleteAction(), etc.
```

```javascript
// resources/admin/utils/table-new/CustomerTable.js
const customerTable = CustomerTable();

// Provides: fetch(), isLoading(), pagination, sorting
```

## Public Storefront Entry Points

**79 JavaScript files** in `resources/public/`:

### Checkout (19 files)
| Entry | Purpose |
|-------|---------|
| `checkout/FluentCartCheckout.js` | Main checkout handler |
| `checkout/ModalCheckoutHandler.js` | Modal checkout flow |
| `checkout/CouponService.js` | Coupon UI |
| `checkout/ShippingService.js` | Shipping selection |
| `checkout/TaxService.js` | Tax display |
| `checkout/AddressService.js` | Address fields |
| `checkout/validateCheckout.js` | Form validation |
| `checkout/style/checkout.config.js` | CSS entry |

### Product Display
| Entry | Purpose |
|-------|---------|
| `product-page/ShopApp.js` | Shop page |
| `fluent_product.js` | Single product page |
| `product-card/` | Product card component |
| `search-bar-app/` | Product search bar |
| `pricing-table/` | Pricing table display |

### Cart
| Entry | Purpose |
|-------|---------|
| `cart/Cart.js` | Cart logic |
| `cart-drawer/` | Cart drawer sidebar |
| `globals/Cart/FluentCartCart.js` | Global cart manager |

### Customer Profile
| Entry | Purpose |
|-------|---------|
| `customer-profile/Start.js` | Profile dashboard |
| `customer-profile/PublicRest.js` | Frontend REST client |
| `customer-profile/SubscriptionHelper.js` | Subscription management |

### Buttons
| Entry | Purpose |
|-------|---------|
| `buttons/add-to-cart/script.js` | Add to Cart button |
| `buttons/direct-checkout/` | Direct checkout button |
| `buttons/product-details/script.js` | Product details button |

### Other
| Entry | Purpose |
|-------|---------|
| `payment-methods/` | Gateway-specific scripts |
| `payments/payment-loader.js` | Payment loader |
| `globals/FluentCartApp.js` | Global app |
| `globals/utils/UTMManager.js` | UTM tracking |

## Gutenberg Blocks

**PHP Registration:** `app/Hooks/Handlers/BlockEditors/`

| Block | Class |
|-------|-------|
| Add to Cart Button | `AddToCartButtonBlockEditor` |
| Buy Now Button | `BuyNowButtonBlockEditor` |
| Product Card | `ProductCardBlockEditor` |
| Product Image | `ProductImageBlockEditor` |
| Product Gallery | `ProductGalleryBlockEditor` |
| Product Title | `ProductTitleBlockEditor` |
| Product Excerpt | `ExcerptBlockEditor` |
| Stock Display | `StockBlock` |
| Buy Section | `BuySectionBlockEditor` |
| Product Carousel | `ProductCarouselBlockEditor` |
| Related Products | `RelatedProductBlockEditor` |
| Media Carousel | `MediaCarouselBlockEditor` |
| Customer Profile | `CustomerProfileBlockEditor` |

**Frontend registration:** `resources/public/gutenberg/gutenberg.js`

**Build:** Separate build config for Gutenberg blocks (React 18, @wordpress/scripts).

## Shortcodes

| Shortcode | Purpose |
|-----------|---------|
| `fluent_cart_show_coupon` | Coupon display |
| `fluent_cart_pricing_table` | Pricing table |
| `fluent_cart_product_card` | Product card |
| `fluent_cart_search_bar` | Product search bar |
| `fluent_cart_single_product` | Single product page |
| `fluent_cart_store_logo` | Store logo |
| `fluent_cart_product_title` | Product title |
| `fluent_cart_product_image` | Product image |
| `fluent_cart_checkout_shipping_methods` | Shipping selector |

## Vite Configuration

**File:** `vite.config.mjs`

- **Entry points:** 163+ input files
- **Output:** `assets/` directory
- **Dev port:** 8880 (from `config/vite.json`)
- **HMR:** Hot module replacement for Vue and React

**CSS entry points** (`.config.js` files):
- `checkout/style/checkout.config.js`
- `checkout/style/modal-checkout.config.js`
- `product-page/style/shop-app.config.js`
- `product-card/style/product-card.config.js`
- `pricing-table/pricing-table.config.js`
- `customer-profile/style/customer-profile.config.js`
- `buttons/*/style/style.config.js`

## Asset Loading (Vite.php)

**File:** `app/Vite.php`

- **Dev mode:** Loads from Vite dev server (localhost:8880) with HMR
- **Prod mode:** Loads from `assets/` using manifest (`config/vite_config.php`)
- **Mode control:** `config/vite.json` (auto-set by npm scripts)

Assets are loaded **conditionally** based on active features to minimize page weight.

## State Management

FluentCart does **not** use Pinia or Vuex. State management approaches:
- **Component-local state** via refs and reactive
- **Composables** for shared table/list state (e.g., `useOrderTable()`)
- **Storage utility** for localStorage persistence
- **REST API** as source of truth (no client-side cache layer)

## Common Tasks

### Adding a new admin route
1. Add route to `resources/admin/routes.js`
2. Create Vue component in appropriate `Modules/` subdirectory
3. Add permission meta if needed (middleware checks `UserCan`)

### Adding a new public entry point
1. Create JS file in `resources/public/`
2. Add to `vite.config.mjs` input array
3. Register in PHP via `wp_enqueue_script()` in appropriate handler
4. Load conditionally via `Vite.php`

### Adding a new Gutenberg block
See `.claude/commands/gutenberg-blocks/scaffold.md` for the scaffold command.

1. Create PHP block editor class in `app/Hooks/Handlers/BlockEditors/`
2. Create React component in block editor resources
3. Register in `gutenberg.js`
4. Build with `npm run build`
