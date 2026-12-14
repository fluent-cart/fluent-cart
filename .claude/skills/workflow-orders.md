# Workflow: Orders

Read this when working on orders, transactions, refunds, or order statuses.

## Key Files

- `app/Models/Order.php` (~25KB) — Order model with relationships and status methods
- `app/Models/OrderTransaction.php` — Transaction model
- `app/Http/Controllers/OrderController.php` (~42KB) — 22 public methods
- `app/Helpers/CheckoutProcessor.php` (~49KB) — Order creation from checkout
- `app/Helpers/AdminOrderProcessor.php` — Admin order creation
- `app/Helpers/Status.php` — All status constants
- `app/Services/OrderService.php` (~23KB) — Order utilities
- `app/Services/Payments/Refund.php` — Refund processing
- `app/Events/Order/` — 10 order event classes
- `app/Listeners/Order/` — Order listener classes
- `app/Modules/StockManagement/StockManagement.php` (~40KB) — Stock tracking

## Order Statuses

From `app/Helpers/Status.php`:

### Order Status
| Constant | Value | Notes |
|----------|-------|-------|
| `ORDER_PROCESSING` | `processing` | Order being processed |
| `ORDER_COMPLETED` | `completed` | Order fulfilled |
| `ORDER_ON_HOLD` | `on-hold` | Manual hold |
| `ORDER_CANCELED` | `canceled` | Canceled by user/admin |
| `ORDER_FAILED` | `failed` | Order creation failed |

**Success statuses:** `completed`, `processing`
**Failed statuses:** `failed`, `canceled`

### Payment Status
| Constant | Value |
|----------|-------|
| `PAYMENT_PENDING` | `pending` |
| `PAYMENT_PAID` | `paid` |
| `PAYMENT_PARTIALLY_PAID` | `partially_paid` |
| `PAYMENT_FAILED` | `failed` |
| `PAYMENT_REFUNDED` | `refunded` |
| `PAYMENT_PARTIALLY_REFUNDED` | `partially_refunded` |
| `PAYMENT_AUTHORIZED` | `authorized` |

**Success statuses:** `paid`, `partially_paid`, `partially_refunded`

### Shipping Status
| Constant | Value |
|----------|-------|
| `SHIPPING_UNSHIPPED` | `unshipped` |
| `SHIPPING_SHIPPED` | `shipped` |
| `SHIPPING_DELIVERED` | `delivered` |
| `SHIPPING_UNSHIPPABLE` | `unshippable` |

### Order Type
| Constant | Value | Notes |
|----------|-------|-------|
| `ORDER_TYPE_PAYMENT` | `payment` | One-time purchase |
| `ORDER_TYPE_SUBSCRIPTION` | `subscription` | Subscription order |
| `ORDER_TYPE_RENEWAL` | `renewal` | Subscription renewal child |

## Order Creation Flow

### Standard Checkout (CheckoutProcessor)

```
Cart → CheckoutProcessor::createDraftOrder()
  1. Validate customer_id
  2. Create Order (status=on-hold, payment_status=pending)
  3. Create OrderItems from formatted items
     - Separates: onetime, subscription, signup_fee, bundle, adjustment
     - Handles bundle child products
  4. Create Subscription if subscription items exist
  5. Create OrderTransaction (type=charge, status=pending)
  6. Insert applied coupons
  7. Link to Cart if cart_hash provided
  → Returns Order model
```

### Admin Order Creation (AdminOrderProcessor)

Same flow as CheckoutProcessor with:
- Requires explicit `customer_id`
- Allows manual_discount per item
- Used via `OrderController::store()`

### After Order Creation
```
OrderCreated event dispatched → Listeners:
  - OrderCreated listener: recounts customer stats
  - Activity listener: logs activity
  - WordPress hook: fluent_cart/order_created
```

## Order Model Relationships

```php
$order->customer()          → BelongsTo Customer
$order->order_items()       → HasMany OrderItem
$order->transactions()      → HasMany OrderTransaction
$order->subscriptions()     → HasMany Subscription
$order->billing_address()   → HasOne OrderAddress (type=billing)
$order->shipping_address()  → HasOne OrderAddress (type=shipping)
$order->orderMeta()         → HasMany OrderMeta
$order->appliedCoupons()    → HasMany AppliedCoupon
$order->usedCoupons()       → HasManyThrough Coupon
$order->labels()            → MorphMany LabelRelationship
$order->parentOrder()       → BelongsTo Order
$order->children()          → HasMany Order
$order->renewals()          → HasMany Order (type=renewal)
```

## Order Key Methods

```php
// Status management
$order->updateStatus($key, $newStatus)       // Updates any status field
$order->updatePaymentStatus($newStatus)      // Updates payment_status + refunded_at

// Metadata
$order->getMeta($metaKey, $default)
$order->updateMeta($metaKey, $value)
$order->deleteMeta($metaKey)

// Financial
$order->getTotalPaidAmount()                 // Sum of succeeded transactions
$order->getTotalRefundAmount()               // Sum of refund transactions
$order->recountTotalPaidAndRefund()           // Recalculate and set payment_status
$order->canBeRefunded()                      // Check if refundable

// Receipt
$order->generateReceiptNumber()              // Auto-generate receipt + invoice_no
$order->getReceiptUrl()                      // Download URL

// Type checks
$order->isSubscription()
$order->currentSubscription()
$order->canBeDeleted()                       // Status must be canceled/on-hold

// Query scopes
Order::searchBy($search)                     // Searches ID, status, amount, method, invoice, product, customer
Order::ofPaymentStatus($status)
Order::ofOrderStatus($status)
Order::ofShippingStatus($status)
Order::applyCustomFilters($filters)
```

## Transaction Model

**Table:** `fct_order_transactions`

**Transaction types:** `charge`, `refund`, `dispute`
**Statuses:** `succeeded`, `authorized`, `pending`, `failed`, `refunded`, `dispute_lost`

```php
$transaction->updateStatus($newStatus, $otherData)
$transaction->getMaxRefundableAmount()
$transaction->getPaymentMethodText()         // "Visa **** 4242"
$transaction->getReceiptPageUrl()
$transaction->acceptDispute($args)
```

## Refund Flow

**File:** `app/Services/Payments/Refund.php`

```
OrderController::refundOrder()
  → Refund::processRefund($transaction, $amount, $args)
    1. Validate refund amount <= max refundable
    2. Create refund transaction (type=refund, status=refunded)
    3. Update parent transaction meta (refunded_total)
    4. Check manual refund via filter (fluent_cart/order_refund_manually)
    5. Call payment gateway refund if available
    6. Dispatch OrderRefund event
    → Returns { refund_transaction, vendor_refund_id, manual_refund }
```

**OrderRefund event fires:**
- `fluent_cart/order_refunded` (always)
- `fluent_cart/order_fully_refunded` (full refund)
- `fluent_cart/order_partially_refunded` (partial refund)

**Refund listener:** Calls `order->syncOrderAfterRefund()` and `order->updateRefundedItems()`.

## Order Events & Hooks

### Events (app/Events/Order/)
| Event | Hook | Key Side Effects |
|-------|------|------------------|
| OrderCreated | `fluent_cart/order_created` | Customer stats recount |
| OrderPaid | `fluent_cart/order_paid` | Receipt number, WP user creation, async handler |
| OrderRefund | `fluent_cart/order_refunded` | Sync amounts, update items |
| OrderStatusUpdated | (manual) | Status-specific hooks |
| OrderUpdated | `fluent_cart/order_updated` | Customer stats recount |
| OrderDeleted | `fluent_cart/order_deleted` | Customer stats recount |
| OrderPaymentFailed | `fluent_cart/order_payment_failed` | Log failure |
| OrderBulkAction | `fluent_cart/order_bulk_action` | — |

### Dynamic Status Hooks (fired by OrderStatusUpdated)
- `fluent_cart/payment_status_changed_to_{status}` + `fluent_cart/payment_status_changed`
- `fluent_cart/shipping_status_changed_to_{status}` + `fluent_cart/shipping_status_changed`
- `fluent_cart/order_status_changed_to_{status}` + `fluent_cart/order_status_changed`

## Order Deletion Rules

An order can only be deleted if:
- Status is `canceled` or `on-hold`
- If payment was made, total must be 0 (free)
- Validated via `$order->canBeDeleted()`

Deletion cascades: order + items + transactions + subscriptions + addresses + metas + coupons.

## Stock Management Integration

Stock tracked via `OrderMeta` key `stock_movement` (JSON: `{item_id: {committed, on_hold}}`):

| Event | Stock Action |
|-------|-------------|
| Order created | available → on_hold |
| Order paid | on_hold → committed |
| Shipping delivered | on_hold → committed |
| Order canceled | on_hold → available |
| Order refunded | committed → available |

## Receipt & Invoice Numbers

- Auto-generated in Order boot if `payment_status='paid'`
- Format: `{prefix}{receipt_number}` (default: `INV-1`, `INV-2`, ...)
- Sequential, unique
- Configurable via `fluent_cart/invoice_prefix` filter and `fluent_cart/min_receipt_number` filter

## Currency Handling

All amounts stored as **BIGINT (cents)**:
- `Helper::toCent($decimal)` — convert display amount to storage
- `Helper::toDecimal($cents)` — convert storage to display
- `$order->total_amount`, `$order->subtotal`, etc. are all in cents
