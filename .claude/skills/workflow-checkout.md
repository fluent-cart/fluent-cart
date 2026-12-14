# Workflow: Checkout

Read this when working on cart, checkout, coupons, tax, or shipping.

## Key Files

### Cart
- `app/Models/Cart.php` — Cart model (PK=cart_hash, soft deletes)
- `app/Http/Controllers/CartController.php` — Cart API
- `app/Helpers/CartHelper.php` — Cart utilities
- `app/Helpers/CartCheckoutHelper.php` — Cart-checkout bridge

### Checkout
- `app/Helpers/CheckoutProcessor.php` (~49KB) — Core checkout processing
- `app/Helpers/AdminOrderProcessor.php` — Admin order creation
- `app/Http/Controllers/CheckoutController.php` — Checkout API
- `app/Services/CheckoutService.php` — Checkout business logic
- `app/Http/Controllers/FrontendControllers/` — Customer-facing controllers

### Coupons
- `app/Models/Coupon.php` — Coupon model
- `app/Models/AppliedCoupon.php` — Coupon-order linkage
- `app/Modules/Coupon/CouponHandler.php` — Hook registration
- `app/Services/Coupon/DiscountService.php` — Validation and application
- `app/Http/Controllers/CouponsController.php` — Admin CRUD

### Tax
- `app/Modules/Tax/TaxCalculator.php` — Tax calculation engine
- `app/Models/TaxRate.php`, `TaxClass.php`, `OrderTaxRate.php` — Tax models
- `app/Http/Controllers/TaxController.php`, `TaxRateController.php`, `TaxClassController.php`, `TaxEUController.php`

### Shipping
- `app/Models/ShippingZone.php`, `ShippingMethod.php`, `ShippingClass.php`
- `app/Modules/Shipping/` — Shipping module

## Cart Model

**Table:** `fct_carts`
**Primary Key:** `cart_hash` (MD5 hash, non-incrementing)
**Soft Deletes:** Yes (`deleted_at` column)

### Key Fields
| Field | Type | Notes |
|-------|------|-------|
| `cart_hash` | VARCHAR | PK, MD5 hash |
| `cart_data` | JSON | Cart items with bundle children |
| `checkout_data` | JSON | Checkout form data |
| `coupons` | JSON | Applied coupons array |
| `utm_data` | JSON | UTM tracking parameters |
| `stage` | VARCHAR | Cart stage (e.g., 'completed') |
| `cart_group` | VARCHAR | Grouping identifier |
| `customer_id` | BIGINT | FK to customers (hidden) |
| `user_id` | BIGINT | WordPress user ID (hidden) |
| `order_id` | BIGINT | Linked order (hidden) |

### Cart Methods
```php
$cart->addItem($item)              // Add item with validation
$cart->removeItem($itemKey)        // Remove item
$cart->addByVariation($variation)  // Add from product variation
$cart->addByCustom($data)          // Add custom item

// Coupons
$cart->applyCoupon($code)
$cart->removeCoupon($code)
$cart->reValidateCoupons()

// Calculations
$cart->getShippingTotal()
$cart->getEstimatedTotal()
$cart->getEstimatedRecurringTotal()
$cart->getDiscountLines()          // Per-coupon breakdown

// Checks
$cart->requireShipping()           // Has physical items?
$cart->hasSubscription()           // Has subscription items?
$cart->isLocked()                  // Prevents modification when order locked
```

## Checkout Types

### 1. Standard Checkout (Page-based)
- Rendered via `CheckoutPageHandler` shortcode
- Full-page checkout form on configurable checkout page
- Files: `resources/public/checkout/FluentCartCheckout.js`

### 2. Modal Checkout
- Inline modal on product/cart pages
- Class: `ModalCheckoutHandler`, `ModalCheckoutRenderer`
- Files: `resources/public/checkout/ModalCheckoutHandler.js`

### 3. Direct Checkout
- Instant checkout from product page (skips cart)
- Files: `resources/public/buttons/direct-checkout/`

### 4. Web Routes Checkout
- Server-rendered via `app/Http/Routes/WebRoutes.php`
- Handles modal checkout rendering endpoints

## CheckoutProcessor Flow

**File:** `app/Helpers/CheckoutProcessor.php` (~49KB)

```
new CheckoutProcessor($cartItems, $args)
  → prepareData()
    1. prepareOrderItems()     — Format cart items into order items
       - Splits by payment_type: onetime, subscription, signup_fee, bundle, adjustment
       - Calculates line_total = subtotal - discount_total
    2. prepareOrderData()      — Calculate order totals
    3. prepareSubscriptionData() — Extract subscription details

  → createDraftOrder($prevOrder = null)
    1. Validate customer_id
    2. Create Order (status=on-hold, payment_status=pending)
    3. Create OrderItems
       - Handles signup fees separately
       - Handles bundle child products
    4. Create Subscription if subscription items exist
    5. Create OrderTransaction (type=charge, status=pending)
    6. Insert applied coupons
    7. Link to Cart via cart_hash
    → Returns Order model
```

## Payment Processing Flow

```
Checkout form submit
  → CheckoutController::placeOrder()
    → RateLimiter::isSpamming() check
    → CheckoutApi::placeOrder($data, true)
      → CheckoutProcessor::createDraftOrder()
      → GatewayManager routes to payment gateway
        → Gateway processes payment (Stripe/PayPal/etc.)
          → Success: OrderPaid event dispatched
          → Failure: OrderPaymentFailed event
```

## Coupon System

### Coupon Model
**Table:** `fct_coupons`

| Field | Type | Notes |
|-------|------|-------|
| `code` | VARCHAR | Unique coupon code |
| `type` | VARCHAR | percentage, fixed |
| `amount` | BIGINT | Discount amount (cents) |
| `conditions` | JSON | Usage conditions (searchable) |
| `status` | VARCHAR | active, inactive |
| `stackable` | BOOLEAN | Can combine with other coupons |
| `priority` | INT | Application order |
| `use_count` | INT | Usage tracking |
| `start_date` / `end_date` | DATETIME | Valid period |
| `show_on_checkout` | BOOLEAN | Display in checkout |

### Discount Application
```
DiscountService::applyCouponCodes($cart, $codes)
  1. Validate each coupon (active, within dates, conditions met)
  2. Apply in priority order
  3. Calculate per-item and per-coupon discounts
  4. Handle stackable vs non-stackable rules
  → Returns formatted discount data
```

### Coupon Hooks
- `fluent_cart/payments/apply_coupon` — Apply coupons to order total
- `fluent_cart/payments/store_applied_coupon_data` — Store applied coupon metadata
- Shortcode: `fluent_cart_show_coupon`

## Tax System

### Tax Calculation
**File:** `app/Modules/Tax/TaxCalculator.php`

```
TaxCalculator($lineItems, $config)
  $config = [country, state, city, postcode]

  Tax behavior:
  - 1 = Exclusive (added on top of price)
  - 2 = Inclusive (included in price)

  Process:
  1. Map product IDs to applicable tax rates
  2. Calculate tax per line item
  3. Handle subscription signup fee vs recurring tax separately
  4. Format tax lines for checkout display
```

### Tax Models
- `TaxRate` (`fct_tax_rates`) — Rates by country/state/region
- `TaxClass` (`fct_tax_classes`) — Product tax categories
- `OrderTaxRate` (`fct_order_tax_rate`) — Order-specific applied rates

### EU VAT
Separate controller (`TaxEUController`) and configuration for EU VAT compliance.

## Shipping System

### Models
- `ShippingZone` (`fct_shipping_zones`) — Geographic zones
- `ShippingMethod` (`fct_shipping_methods`) — Methods per zone (flat rate, free, etc.)
- `ShippingClass` (`fct_shipping_classes`) — Product classifications

### Calculation
```php
CartHelper::calculateShippingMethodCharge($shippingMethod)
// Applied during checkout summary via CheckoutService
// Only for physical items: $cart->requireShipping()
```

### Shipping Frontend
**Module:** `app/Modules/Shipping/`
- `ShippingFrontendController` — Frontend shipping method selection
- `ShippingZoneFilter`, `ShippingClassFilter` — Admin filtering

## Frontend Checkout Architecture

**Files:** `resources/public/checkout/` (19 files)

| File | Purpose |
|------|---------|
| `FluentCartCheckout.js` | Main checkout handler |
| `FluentCartCheckoutHandler.js` | Checkout orchestration |
| `CheckoutHelper.js` | Utility functions |
| `CheckoutUIService.js` | UI state management |
| `CouponService.js` | Coupon application UI |
| `ShippingService.js` | Shipping method selection |
| `TaxService.js` | Tax calculation display |
| `AddressService.js` | Address field management |
| `LocalizationService.js` | Localization helpers |
| `ModalCheckoutHandler.js` | Modal checkout flow |
| `TurnstileHandler.js` | Captcha integration |
| `validateCheckout.js` | Form validation |
| `login.js` / `registration.js` | Auth during checkout |

## Common Tasks

### Adding a custom checkout field
1. Add field definition in `CheckoutFieldsController`
2. Add to checkout form template
3. Handle in `CheckoutProcessor::prepareOrderData()`
4. Store in `OrderMeta` if needed

### Adding a new payment gateway
See `app/Modules/PaymentMethods/` — extend `AbstractPaymentGateway`, implement `PaymentGatewayInterface`, register in `GatewayManager`.

For subscription support in gateways, see `.claude/skills/implement-fluent-cart-payment/REFERENCE.md`.

### Debugging checkout failures
```php
// Check rate limiting
RateLimiter::isSpamming()

// Validate cart
$cart = Cart::where('cart_hash', $hash)->first();
$cart->reValidateCoupons();

// Check payment gateway response
// Look at OrderTransaction for the order
OrderTransaction::where('order_id', $orderId)->get();
```
