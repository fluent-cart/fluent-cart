# Coding Patterns

Read this when writing new code for FluentCart.

## Controller Pattern

**Location:** `app/Http/Controllers/`
**Canonical example:** `CustomerController.php` (clean CRUD)
**Complex example:** `OrderController.php` (~42KB, order lifecycle)

Controllers extend `Controller` base class. Key methods:

```php
// Request data access
$request->get('param_name');
$request->get('param', 'default_value');
$data = $request->getSafe($request->sanitize());  // With sanitization callbacks

// Validation (via Request classes)
// OrderRequest, CustomerRequest, ProductCreateRequest define rules() and sanitize()

// Responses
return $this->sendSuccess(['data' => $result, 'message' => __('Success', 'fluent-cart')]);
return $this->sendError(['message' => __('Error', 'fluent-cart')], 400);

// Entity not found (returns 404 with navigation hint)
return $this->entityNotFoundError(
    __('Customer not found', 'fluent-cart'),
    __('Back to Customer List', 'fluent-cart'),
    '/customers'
);

// Fire hooks for extensibility
$data = apply_filters('fluent_cart/customer/view', $customer, $request->all());
do_action('fluent_cart/order_created', $order->toArray());

// Dispatch events
(new OrderCreated($order, null, $order->customer))->dispatch();
```

**Controller → Resource API delegation pattern:**
```php
// Controllers delegate to Resource API for business logic
public function store(CustomerRequest $request)
{
    $data = $request->getSafe($request->sanitize());
    $isCreated = CustomerResource::create($data);

    if (is_wp_error($isCreated)) {
        return $isCreated;
    }
    return $this->response->sendSuccess($isCreated);
}
```

## Resource API Pattern

**Location:** `api/Resource/`
**Base class:** `BaseResourceApi` (abstract, static methods)

The Resource API is the business logic layer between controllers and models:

```php
class CustomerResource extends BaseResourceApi
{
    public static function getQuery(): Builder
    {
        return Customer::query();
    }

    public static function get(array $params = [])
    {
        $sortBy = Arr::get($params, 'sort_by', 'id');
        return static::getQuery()
            ->when($search, fn($q) => $q->searchBy($search))
            ->applyCustomFilters(Arr::get($params, 'filters', []))
            ->orderBy(sanitize_sql_orderby($sortBy), sanitize_sql_orderby($sortType))
            ->paginate(Arr::get($params, 'per_page', 15));
    }

    public static function create($data, $params = []) { /* ... */ }
    public static function update($data, $id, $params = []) { /* ... */ }
    public static function delete($id, $params = []) { /* ... */ }
}
```

**Key features:**
- Static methods — no instantiation needed
- Returns `WP_Error` on failure, data arrays on success
- Handles query building with filters and search
- Error helper: `makeErrorResponse($errors)` returns `WP_Error`
- Success helper: `makeSuccessResponse($data, $message)`

## Policy Pattern

**Location:** `app/Http/Policies/`
**Base class:** `Policy` extends framework's `BasePolicy`

FluentCart uses **route meta permissions** — permissions are declared on routes, not hardcoded in policies:

```php
// Route definition with permissions
$router->prefix('products')->withPolicy('ProductPolicy')->group(function ($router) {
    $router->get('/', [ProductController::class, 'index'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/', [ProductController::class, 'create'])->meta([
        'permissions' => 'products/create'
    ]);
});

// Multiple permissions with "any" type
$router->get('widgets', [WidgetsController::class, '__invoke'])
    ->withPolicy('OrderPolicy')
    ->meta([
        'permissions'      => ['customers/view', 'orders/view'],
        'permissions_type' => 'any'  // User needs ANY of these
    ]);
```

**Policy implementation:**
```php
class OrderPolicy extends Policy
{
    // Default: check route meta permissions
    public function verifyRequest(Request $request)
    {
        return $this->hasRoutePermissions();
    }
}

class IntegrationPolicy extends Policy
{
    public function verifyRequest(Request $request)
    {
        return $this->hasRoutePermissions();
    }

    // Method-level overrides (matched by controller method name)
    public function index(Request $request)
    {
        return $this->userCan('integrations/view');
    }

    public function store(Request $request)
    {
        return $this->userCan('integrations/manage');
    }
}
```

**Key methods:**
- `hasRoutePermissions()` — Reads permissions from route meta, checks against user
- `userCan($permission)` — Check specific permission
- `userCanAny($permissions[])` — Check any permission
- `resolveRoutePermission()` — Extract permissions array from route meta

## Model Pattern

**Location:** `app/Models/`
**Base class:** `Model` extends framework's `BaseModel`

### Timestamps
Models use **GMT timestamps** via `DateTime::gmtNow()`:
```php
public function freshTimestamp()
{
    return DateTime::gmtNow();
}
```

### CanSearch Trait
Provides flexible query building with operators:

```php
// Searchable fields defined per model
protected $searchable = ['first_name', 'last_name', 'email'];

// Operators available:
// =, !=, >, <, >=, <=
// between, not_between
// like_all (LIKE %value%), llike (LIKE %value), rlike (LIKE value%)
// in, not_in
// is_null, is_not_null

// Group search for relationships
Order::groupSearch([
    'Order' => ['status' => ['operator' => '=', 'value' => 'completed']],
    'customer' => ['email' => ['operator' => 'like_all', 'value' => 'gmail']]
])->get();
```

### Product Model (CPT exception)
Product uses WordPress posts table — NOT a custom table:
```php
class Product extends Model
{
    protected $table = 'posts';  // WordPress posts table
    protected $primaryKey = 'ID';
    // Global scope filters by post_type = 'fluent-products'
    // No timestamps (uses WordPress timestamps)
}
```

### Boot Methods
```php
static::creating(function ($model) {
    $model->uuid = md5($model->email . '_' . wp_generate_uuid4());
});
```

### JSON Field Accessors
```php
public function setPurchaseValueAttribute($value)
{
    $this->attributes['purchase_value'] = is_array($value) ? json_encode($value) : $value;
}

public function getPurchaseValueAttribute($value)
{
    return !empty($value) ? json_decode($value, true) : null;
}
```

## Event/Listener Pattern

**Events:** `app/Events/` | **Listeners:** `app/Listeners/`

### Event Class
```php
class OrderCreated extends EventDispatcher
{
    public string $hook = 'fluent_cart/order_created';

    protected array $listeners = [
        Listeners\Order\OrderCreated::class,
    ];

    public Order $order;
    public ?Customer $customer;

    public function __construct($order, $prevOrder = null, $customer = null)
    {
        $this->order = $order;
        $this->customer = $customer;
    }

    public function toArray(): array
    {
        return ['order' => $this->order, 'customer' => $this->customer];
    }

    public function getActivityEventModel()
    {
        return $this->order;
    }
}
```

### Listener Class
```php
class OrderCreated
{
    public static function handle(\FluentCart\App\Events\Order\OrderCreated $event)
    {
        if ($event->order->customer_id) {
            $customer = Customer::find($event->order->customer_id);
            $customer?->recountStat();
        }
    }
}
```

### Dispatch Pattern
```php
(new OrderCreated($order, null, $order->customer))->dispatch();
```

**EventDispatcher auto-behavior:**
1. Calls all registered `$listeners`
2. Auto-includes `Activity` listener for logging
3. Fires WordPress hook (`$this->hook`) with `$this->toArray()`
4. Calls `beforeDispatch()` and `afterDispatch()` hooks

## Service Pattern

**Location:** `app/Services/`

Services are mostly **static utility classes** for domain-specific operations:

```php
class OrderService
{
    public static function groupSanitizedData($order_data = []): array { /* ... */ }
    public static function validateProducts($products, $prevOrder) { /* ... */ }
    public static function getNextReceiptNumber(): int { /* ... */ }
    public static function getInvoicePrefix(): string { /* ... */ }
    public static function makeLineItemsFromOrderItems($items) { /* ... */ }
}
```

**DateTime Service** (timezone-aware):
```php
DateTime::gmtNow()                    // UTC timestamp
DateTime::anyTimeToGmt($datetime)     // Convert any timezone to UTC
DateTime::gmtToTimezone($datetime)    // UTC to site timezone
```

## Request Validation Pattern

**Location:** `app/Http/Requests/`

```php
class CustomerRequest extends FormRequest
{
    public function rules()
    {
        return [
            'email' => ['required', 'email', 'maxLength:255',
                'exist' => function ($attr, $value) use ($customerId) {
                    $customer = Customer::where('email', sanitize_email($value))
                        ->when($customerId, fn($q) => $q->where('id', '!=', $customerId))
                        ->first();
                    return $customer ? __('Email already exists.', 'fluent-cart') : null;
                }
            ],
            'city' => 'nullable|sanitizeText',
        ];
    }

    public function sanitize()
    {
        return [
            'email'      => fn($v) => sanitize_email($v ?? ''),
            'first_name' => 'sanitize_text_field',
            'user_id'    => 'intval',
            'user_url'   => fn($v) => sanitize_url($v ?? ''),
        ];
    }
}
```

## Vue Component Pattern

FluentCart uses **Vue 3 Composition API** with `<script setup>`:

```vue
<script setup>
import {ref, onMounted, computed} from "vue";
import translate from "@/utils/translator/Translator";
import UserCan from "@/Bits/Components/Permission/UserCan.vue";

const isMobileView = ref(false);

onMounted(() => {
    isMobileView.value = window.innerWidth < 768;
});
</script>

<template>
    <UserCan permission="customers/view">
        <el-button type="primary" @click="handleAction">
            {{ translate("Add Customer") }}
        </el-button>
    </UserCan>
</template>
```

**Key patterns:**
- `<UserCan permission="...">` for permission gating
- `translate()` function for i18n (NOT `$t()`)
- Element Plus components (`el-button`, `el-dropdown`, `el-table`)
- Composables for shared logic (e.g., `useOrderTable()`, `CustomerTable()`)
- `Storage` utility for localStorage persistence

## Security Checklist

- [ ] **Sanitize input:** `sanitize_text_field()`, `sanitize_email()`, `intval()`, `sanitize_url()`, `sanitize_sql_orderby()`
- [ ] **Use Request classes:** Define `rules()` and `sanitize()` for validation
- [ ] **Policy on all routes:** Every route group has `withPolicy()` with permission meta
- [ ] **Permission meta on routes:** `.meta(['permissions' => 'scope/action'])`
- [ ] **Amounts in cents:** Use `Helper::toCent()` / `Helper::toDecimal()` for price conversions
- [ ] **GMT timestamps:** Use `DateTime::gmtNow()` for all timestamp generation
- [ ] **WP_Error for failures:** Return `WP_Error` from Resource API, controllers check with `is_wp_error()`
- [ ] **Dispatch events:** Fire domain events for side effects, not direct mutations
