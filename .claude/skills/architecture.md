# Architecture

Read this when understanding FluentCart's overall structure, models, routes, modules, and systems.

## Boot Sequence

```
fluent-cart.php (constants: FLUENTCART_VERSION, FLUENTCART_DB_VERSION, paths)
  → boot/app.php
    → Creates Application (WPFluent Framework)
    → Registers activation hook → ActivationHandler::handle()
      → DBMigrator::migrateUp() (37 migration files)
      → Schedules Action Scheduler tasks (5min, hourly, daily)
    → Registers deactivation hook → DeactivationHandler::handle()
    → Loads Action Scheduler (boot/action_scheduler_loader.php)
    → On plugins_loaded:
      → Fires fluentcart_loaded action
      → ProductDataSetup::boot() (CPT registration)
      → On init: fires fluent_cart/init
```

## Backend Directory Tree

```
app/
├── Api/                    # External PHP API wrappers
├── CPT/                    # Custom Post Type registration (FluentProducts)
├── Events/                 # 25 event classes (domain events)
├── Helpers/                # 19 helper classes (CheckoutProcessor, Status, etc.)
├── Hooks/
│   ├── Handlers/           # 17+ hook handler classes
│   ├── Scheduler/          # Action Scheduler (5min, hourly, daily)
│   ├── actions.php         # WordPress action hooks
│   └── filters.php         # WordPress filter hooks
├── Http/
│   ├── Controllers/        # 55 controllers (admin + frontend + reports)
│   ├── Policies/           # 14 authorization policies
│   ├── Requests/           # Request validation classes
│   └── Routes/             # 3 route files (~1,034 lines total)
├── Listeners/              # 20 listener classes
├── Models/                 # 38 Eloquent-style models
├── Modules/                # 16 feature modules
├── Services/               # Business logic services
├── Views/                  # Email/invoice templates
└── Vite.php                # Asset loading (dev/prod)

api/
├── Resource/               # Business logic layer (CRUD operations)
└── ...                     # Store settings, module settings, utilities

database/
└── Migrations/             # 37 migration files (fct_* tables)
```

## Models (38 total)

All custom tables use `fct_` prefix. Product uses WordPress `posts` table.

### Core Commerce
| Model | Table | Notes |
|-------|-------|-------|
| Product | `posts` | WordPress CPT `fluent-products` — NOT a custom table |
| ProductDetail | `fct_product_details` | Pricing, stock config, variation type |
| ProductVariation | `fct_product_variations` | SKU, price, stock, payment_type |
| ProductDownload | `fct_product_downloads` | Downloadable files per product |
| ProductMeta | `fct_product_meta` | Thumbnails, integration metadata |

### Orders
| Model | Table | Notes |
|-------|-------|-------|
| Order | `fct_orders` | Central order entity |
| OrderItem | `fct_order_items` | Line items per order |
| OrderAddress | `fct_order_addresses` | Billing/shipping addresses |
| OrderMeta | `fct_order_meta` | Key-value metadata |
| OrderOperation | `fct_order_operations` | Order audit log |
| OrderTaxRate | `fct_order_tax_rate` | Applied tax rates |
| OrderTransaction | `fct_order_transactions` | Payment transactions |
| OrderDownloadPermission | `fct_order_download_permissions` | Download access grants |

### Customers
| Model | Table | Notes |
|-------|-------|-------|
| Customer | `fct_customers` | Customer entity with stats |
| CustomerAddresses | `fct_customer_addresses` | Saved addresses |
| CustomerMeta | `fct_customer_meta` | Customer metadata |

### Subscriptions
| Model | Table | Notes |
|-------|-------|-------|
| Subscription | `fct_subscriptions` | Recurring billing entity |
| SubscriptionMeta | `fct_subscription_meta` | Subscription metadata |

### Commerce Support
| Model | Table | Notes |
|-------|-------|-------|
| Cart | `fct_carts` | PK=cart_hash, soft deletes |
| Coupon | `fct_coupons` | Discount codes |
| AppliedCoupon | `fct_applied_coupons` | Coupon-order linkage |
| Activity | `fct_activity` | Polymorphic activity log |
| Label | `fct_label` | Order/product labels |
| LabelRelationship | `fct_label_relationships` | Label assignments |
| Meta | `fct_meta` | Generic options/metadata |

### Attributes
| Model | Table | Notes |
|-------|-------|-------|
| AttributeGroup | `fct_atts_groups` | Attribute definitions (Color, Size) |
| AttributeTerm | `fct_atts_terms` | Attribute values (Red, Blue) |
| AttributeRelation | `fct_atts_relations` | Links terms to products/variations |

### Shipping & Tax
| Model | Table | Notes |
|-------|-------|-------|
| ShippingZone | `fct_shipping_zones` | Geographic shipping zones |
| ShippingMethod | `fct_shipping_methods` | Methods per zone |
| ShippingClass | `fct_shipping_classes` | Product shipping classifications |
| TaxClass | `fct_tax_classes` | Tax categories |
| TaxRate | `fct_tax_rates` | Tax rates by location |

### Other
| Model | Table | Notes |
|-------|-------|-------|
| ScheduledAction | `fct_scheduled_actions` | Action Scheduler integration |
| User | `users` | WordPress user table proxy |

## REST API Routes

**Namespace:** `fluent-cart/v2`

### Route Files

| File | Lines | Purpose |
|------|-------|---------|
| `app/Http/Routes/api.php` | 833 | Admin API routes |
| `app/Http/Routes/frontend_routes.php` | 96 | Public/customer routes |
| `app/Http/Routes/reports.php` | 105 | Reporting routes |

### Admin Route Groups (api.php)

| Prefix | Policy | Key Controllers |
|--------|--------|----------------|
| `dashboard` | AdminPolicy, DashboardPolicy | DashboardController |
| `products` | ProductPolicy | ProductController, ProductVariationController |
| `variants` | ProductPolicy | VariantController |
| `orders` | OrderPolicy | OrderController |
| `customers` | CustomerPolicy | CustomerController |
| `coupons` | CouponPolicy | CouponsController |
| `settings` | StoreSettingsPolicy | SettingsController, PaymentMethodController |
| `taxes` | AdminPolicy | TaxController, TaxRateController, TaxEUController |
| `integration` | IntegrationPolicy | IntegrationController, AddonsController |
| `labels` | LabelPolicy | LabelController |
| `onboarding` | AdminPolicy | OnboardingController |
| `email-notification` | StoreSensitivePolicy | EmailNotificationController |
| `templates` | AdminPolicy | TemplateController |

### Frontend Route Groups (frontend_routes.php)

| Prefix | Policy | Key Controllers |
|--------|--------|----------------|
| `public` | PublicPolicy | ShopController |
| `cart` | PublicPolicy | CartController |
| `checkout` | PublicPolicy | CheckoutController |
| `customers` | CustomerFrontendPolicy | FrontendControllers\CustomerController |
| `customer-profile` | CustomerFrontendPolicy | CustomerProfileController, CustomerOrderController |

### Reports Route Groups (reports.php)

All under `ReportPolicy`. Controllers: ReportingController, OrderReportController, ProductReportController, CustomerReportController, SourceReportController, RefundReportController, SubscriptionReportController, RetentionSnapshotController.

## Controllers (55 total)

- **Main controllers** (`app/Http/Controllers/`): 37 controllers
- **Frontend controllers** (`app/Http/Controllers/FrontendControllers/`): 4 controllers (Customer, CustomerOrder, CustomerProfile, CustomerSubscription)
- **Reports controllers** (`app/Http/Controllers/Reports/`): 11 controllers
- **Module controllers**: Shipping, Subscriptions modules have their own controllers

**Largest:** ProductController (~42KB), OrderController (~42KB), CheckoutController

## Modules (16)

| Module | Path | Purpose |
|--------|------|---------|
| Coupon | `Modules/Coupon/` | Coupon validation, application, shortcode |
| Data | `Modules/Data/` | ProductDataSetup (CPT registration) |
| IntegrationActions | `Modules/IntegrationActions/` | Integration event handlers |
| Integrations | `Modules/Integrations/` | Third-party integration feeds |
| PaymentMethods | `Modules/PaymentMethods/` | Payment gateway system |
| ProductIntegration | `Modules/ProductIntegration/` | Product-specific integrations |
| ReportingModule | `Modules/ReportingModule/` | Analytics and reporting |
| Shipping | `Modules/Shipping/` | Zones, methods, classes, frontend |
| StockManagement | `Modules/StockManagement/` | Inventory tracking (~40KB) |
| StorageDrivers | `Modules/StorageDrivers/` | File storage backends |
| Subscriptions | `Modules/Subscriptions/` | Recurring billing, renewals |
| Tax | `Modules/Tax/` | Tax calculation, EU VAT |
| Templating | `Modules/Templating/` | Email/invoice templates |
| Turnstile | `Modules/Turnstile/` | Cloudflare CAPTCHA |
| WooCommerceMigrator | `Modules/WooCommerceMigrator/` | WooCommerce data import |
| PromoGateways | (in PaymentMethods/) | Demo/test gateways |

## Payment Gateways

Located in `app/Modules/PaymentMethods/`. All extend `AbstractPaymentGateway` implementing `PaymentGatewayInterface`.

| Gateway | Path | Features |
|---------|------|----------|
| Stripe | `StripeGateway/` | One-time, subscriptions, 3D Secure, payment intents |
| PayPal | `PayPalGateway/` | Express checkout, billing agreements, IPN |
| Square | `SquareGateway/` | Square Payments API |
| Airwallex | `AirwallexGateway/` | Global payment processing |
| Paystack | `PaystackGateway/` | African payment processing |
| COD | `Cod/` | Cash on Delivery |
| Razorpay | (Pro) | Indian payment processing |

**Core infrastructure:** `GatewayManager` manages registration and retrieval. `BaseGatewaySettings` provides settings UI base.

## Event/Listener System

**25 event classes** in `app/Events/`, **20 listener classes** in `app/Listeners/`.

All events extend `EventDispatcher` which:
1. Calls registered listeners via `$listeners` array
2. Auto-includes `Activity` listener for logging
3. Fires WordPress hooks (configurable via `$hook` and `$autoFireHook`)

### Order Events
| Event | Hook | Key Listeners |
|-------|------|---------------|
| OrderCreated | `fluent_cart/order_created` | Recount customer stats |
| OrderPaid | `fluent_cart/order_paid` | Recount totals, create WP user, async handler |
| OrderRefund | `fluent_cart/order_refunded` | Sync refund amounts, update items |
| OrderStatusUpdated | (manual hooks) | Status-specific hooks fired in afterDispatch |
| OrderUpdated | `fluent_cart/order_updated` | Recount customer stats |
| OrderCanceled | `fluent_cart/order_status_changed_to_canceled` | — |
| OrderPaymentFailed | `fluent_cart/order_payment_failed` | Log failure |
| OrderDeleted | `fluent_cart/order_deleted` | Recount customer stats |
| OrderBulkAction | `fluent_cart/order_bulk_action` | — |
| RenewalOrderDeleted | `fluent_cart/renewal_order_deleted` | — |

### Subscription Events
| Event | Hook |
|-------|------|
| SubscriptionActivated | `fluent_cart/subscription_activated` |
| SubscriptionCanceled | `fluent_cart/subscription_canceled` |
| SubscriptionRenewed | `fluent_cart/subscription_renewed` |
| SubscriptionValidityExpired | `fluent_cart/subscription_validity_expired` |
| SubscriptionEOT | `fluent_cart/subscription_eot` |

### Other Events
StockChanged, PlanChanged, UserCreated, FirstTimePluginActivation, License\LicenseRenewed

## Permission System

Located in `app/Services/Permission/PermissionManager.php`.

### Roles
| Role | Access |
|------|--------|
| super_admin | All permissions |
| manager | All except `store/sensitive` |
| worker | Product/customer/order view + order status management |
| accountant | Reports + viewing access |

### Permissions (32 total)
- **Store:** `store/settings`, `store/sensitive`
- **Products:** `products/view`, `products/create`, `products/edit`, `products/delete`
- **Customers:** `customers/view`, `customers/manage`, `customers/delete`
- **Orders:** `orders/view`, `orders/create`, `orders/manage_statuses`, `orders/manage`, `orders/can_refund`, `orders/export`, `orders/delete`
- **Subscriptions:** `subscriptions/view`, `subscriptions/manage`, `subscriptions/delete`
- **Licenses:** `licenses/view`, `licenses/manage`, `licenses/delete`
- **Coupons:** `coupons/view`, `coupons/manage`, `coupons/delete`
- **Reports:** `reports/view`, `reports/export`
- **Integrations:** `integrations/view`, `integrations/manage`, `integrations/delete`
- **Labels:** `labels/view`, `labels/manage`, `labels/delete`
- **Dashboard:** `dashboard_stats/view`

### Permission Checking
```php
PermissionManager::hasPermission($permissions, $userId)
PermissionManager::hasAnyPermission($permissions[], $userId)
PermissionManager::userCan($permission)  // Current user
```

Stored in usermeta: `_fluent_cart_admin_role`. WordPress `manage_options` users automatically get all permissions.

## Scheduled Tasks

Uses Action Scheduler with 3 intervals:

| Hook | Interval | Purpose |
|------|----------|---------|
| `fluent_cart/scheduler/five_minutes_tasks` | 5 min | Email queue, stock sync |
| `fluent_cart/scheduler/hourly_tasks` | 1 hour | Subscription renewal checks, validity expiration |
| `fluent_cart/scheduler/daily_tasks` | 24 hours | Retention snapshots, cleanup |

Schedulers in `app/Hooks/Scheduler/AutoSchedules/`: FiveMinuteScheduler, HourlyScheduler, DailyScheduler, JobRunner.
