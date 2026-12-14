# PHP App Structure

## Layer Hierarchy

```
Route → Request → Controller → Resource → Service/Module → Model
```

- **Controller** — thin dispatch only: accept validated input, call Resource/Service, return response. No DB, no logic.
- **Resource** (`api/Resource/`) — all-static CRUD abstraction. Extends `BaseResourceApi`. Returns `array` or `WP_Error`.
- **Service** — business logic. Two patterns: static utility (no instance state) or instance coordinator (constructor + protected properties).
- **Module** (`app/Modules/`) — instance class. `register()` wires WP hooks. Caches settings in properties. Delegates heavy logic to a dedicated calculator/helper class inside the module directory.
- **Model** — data access only: `$fillable`, `$appends`, scopes (`scopeXxx`), accessors (`getXxxAttribute`), mutators (`setXxxAttribute`), relations, `boot()`.
- **Request** — lifecycle: `beforeValidation()` → `rules()` → `sanitize()` → `afterValidation()`. Custom validators = public methods returning `?string` (null = valid).
- **Helper** (`app/Helpers/`) — all static methods + class constants. No instance state. `protected static` for internal helpers.
- **Trait** (`app/Models/Concerns/`) — adds scope methods or shared instance behaviour to models.

## Rules

- Class-based always — no standalone functions, no procedural files
- One class per file, filename = class name
- Explicit visibility on every method and property
- Return type hints on all new methods (`: void`, `: bool`, `: array`, `: string`, `: int`)
- `Arr::get($data, 'nested.key', $default)` for all array access on user/API data — never raw `$data['key']`
- No `$wpdb` raw queries when an ORM model covers it
- New features → own directory under `app/Modules/`, not root service layer
- Calculator/helper classes live inside their module directory
- Check `app/Helpers/` and existing traits before duplicating logic
- DI: register singletons + aliases in `boot/bindings.php`; resolve via `App::make()` / `App::getInstance()`

## Error Handling

- Return `WP_Error` for expected failures — never throw exceptions
- `try/catch` only for third-party integrations (SOAP, external HTTP)
- Always check `is_wp_error()` before using a return value in the controller layer
- Controller pattern: `if (is_wp_error($result)) { return $this->response->sendError(...); } return $this->response->sendSuccess($result);`

## Naming

| Thing | Convention | Example |
|---|---|---|
| Namespace | `FluentCart\App\...` | `FluentCart\App\Services\Cache` |
| Class | PascalCase | `ProductResource` |
| Method / Property | camelCase | `getTotalTax()` / `$taxSettings` |
| DB column | snake_case | `purchase_value` |
| DB table | `fct_` prefix | `fct_customers` |
| Constant | UPPER_SNAKE | `IN_STOCK` |
| Hook | `fluent_cart/` or `fluentcart_` prefix | `fluent_cart/order/created` |
