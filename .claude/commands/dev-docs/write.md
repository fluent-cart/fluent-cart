# Write Developer Documentation: $ARGUMENTS

You are writing developer documentation for FluentCart in the VitePress documentation site at `fluent-cart-dev-docs/`.

## Step 1: Parse Arguments

`$ARGUMENTS` specifies what to document. It can be:

- A **doc type** + **topic**: e.g., `rest-api orders`, `hooks subscriptions`, `database shipping-zone`
- A **module name**: e.g., `tax`, `licensing` (infer doc type from context)
- A **directive**: e.g., `--audit` (audit existing docs for completeness)

If the arguments are ambiguous, ask the user to clarify what they want documented.

## Step 2: Identify Doc Type

FluentCart developer docs have four categories. Determine which one `$ARGUMENTS` targets:

| Doc Type | Directory | Description |
|----------|-----------|-------------|
| **REST API** | `docs/restapi/` | Endpoint reference (route, params, response, curl examples) |
| **Action Hooks** | `docs/hooks/actions/` | WordPress action hooks with parameters and usage |
| **Filter Hooks** | `docs/hooks/filters/` | WordPress filter hooks with parameters and return values |
| **Database Models** | `docs/database/models/` | Eloquent model reference (attributes, scopes, relationships, methods) |

## Step 3: Read Source Code

**Always read the actual source code before writing docs.** Never guess or hallucinate parameters, responses, or behavior.

### For REST API docs:

1. **Route file** — Find the endpoint registration:
   - `app/Http/Routes/api.php` (226 admin routes)
   - `app/Http/Routes/frontend_routes.php` (40 frontend routes)
   - `app/Http/Routes/reports.php` (45 report routes)
   - `app/Http/Routes/advance_filter_routes.php` (2 filter routes)
   - `app/Modules/Subscriptions/Http/subscriptions-api.php` (8 subscription routes)
   - `app/Modules/Shipping/Http/shipping-api.php` (15 shipping routes)
   - `fluent-cart-pro/app/Http/Routes/api.php` (10 Pro admin routes)
   - `fluent-cart-pro/app/Modules/Licensing/Http/licensing-api.php` (16 licensing routes)
   - `fluent-cart-pro/app/Modules/Promotional/Http/order-bump-api.php` (5 order bump routes)

2. **Controller** — Read the controller method to understand:
   - Request validation (inline or via Request class)
   - Query parameters accepted
   - Response structure (what's returned)
   - Error conditions and messages

3. **Request class** (if any) — In `app/Http/Requests/`, check `rules()` and `sanitize()` for validation details.

4. **Policy** — In `app/Http/Policies/`, check the `->meta(['permissions' => '...'])` from the route and the policy's `verifyRequest()` or `hasRoutePermissions()` method.

5. **Resource class** (if used) — In `api/Resource/`, check the static methods for business logic details.

### For Hook docs:

1. **Grep for the hook name** in the codebase:
   ```
   Grep: do_action('fluent_cart/hook_name'
   Grep: apply_filters('fluent_cart/hook_name'
   ```

2. **Read the source file** where the hook fires to understand:
   - When it runs (context/trigger)
   - Parameters passed (types and structure)
   - For filters: what the return value controls

3. **Check for related hooks** that fire in the same flow.

### For Database Model docs:

1. **Read the model class** in `app/Models/` — check `$table`, `$fillable`, `$casts`, `$appends`, relationships, scopes, accessors/mutators.
2. **Read the migration** in `database/Migrations/` for the full schema.

## Step 4: Read Existing Docs for Format Reference

Before writing, read 1-2 existing docs of the same type to match the exact conventions:

```
Read: fluent-cart-dev-docs/docs/restapi/orders.md (lines 1-100)
Read: fluent-cart-dev-docs/docs/hooks/actions/orders.md (lines 1-90)
Read: fluent-cart-dev-docs/docs/database/models/order.md (lines 1-60)
```

## Step 5: Write Documentation

### REST API Format

```markdown
---
title: {Module} API
description: FluentCart REST API endpoints for {description}.
---

# {Module} API

{One-line description of what this module manages.}

**Base URL:** `https://your-site.com/wp-json/fluent-cart/v2/{prefix}`

**Policy:** `{PolicyName}`

> All monetary values are in **cents** (e.g., `$10.00` = `1000`).

---

## {Endpoint Title}

<badge type="tip">GET</badge> `/fluent-cart/v2/{path}`

{Description of what this endpoint does.}

- **Permission:** `{resource/action}`

### Parameters

| Parameter | Type | Location | Required | Description |
|-----------|------|----------|----------|-------------|
| `id` | integer | path | Yes | The resource ID |
| `page` | integer | query | No | Page number (default: 1) |

### Response

​```json
{
  "data": { }
}
​```

### Example

​```bash
curl -X GET "https://example.com/wp-json/fluent-cart/v2/{path}" \
  -u "username:app_password"
​```

---
```

**Badge types by HTTP method:**
- `GET` → `<badge type="tip">GET</badge>`
- `POST` → `<badge type="warning">POST</badge>`
- `PUT` → `<badge type="info">PUT</badge>`
- `DELETE` → `<badge type="danger">DELETE</badge>`

### Action Hook Format

```markdown
### <code> hook_name </code>
<details>
<summary><code>fluent_cart/hook_name</code> — Short description</summary>

**When it runs:**
{Context for when this hook fires.}

**Parameters:**

- `$data` (array): Description
    ​```php
    $data = [
        'order' => $order, // \FluentCart\App\Models\Order
    ];
    ​```

**Source:** `{relative/file/path.php}` (line {N})

**Usage:**
​```php
add_action('fluent_cart/hook_name', function ($data) {
    // Example usage
}, 10, 1);
​```
</details>
```

### Filter Hook Format

Same as action hooks but with a **Returns** section:

```markdown
**Returns:** `{type}` — Description of what the filtered value controls.
```

And usage shows `add_filter` with a return statement.

### Database Model Format

```markdown
---
title: {Name} Model
description: FluentCart {Name} model documentation with attributes, scopes, relationships, and methods.
---

# {Name} Model

| DB Table Name | {wp_db_prefix}_fct_{table} |
| ------------- | -------------------------- |
| Schema        | [Check Schema](/database/schema#fct-{table}-table) |
| Source File   | fluent-cart/app/Models/{Name}.php |
| Name Space    | FluentCart\App\Models |
| Class         | FluentCart\App\Models\{Name} |

## Attributes

| Attribute | Data Type | Comment |
| --------- | --------- | ------- |
| id        | Integer   | Primary Key |
...
```

## Step 6: Handle Special Cases

### Vue Template Syntax (`{{ }}`)

If the documentation contains `{{ }}` (e.g., email shortcodes like `{{order.invoice_no}}`), VitePress will try to parse them as Vue template expressions. **Wrap the entire page content** in `<div v-pre>` ... `</div>` after the frontmatter:

```markdown
---
title: Email Notifications API
---

<div v-pre>

# Email Notifications API

... content with {{shortcodes}} ...

</div>
```

### Pro Features

For endpoints or hooks that require FluentCart Pro, add an info block:

```markdown
::: info Pro Feature
This endpoint requires FluentCart Pro.
:::
```

Pro source files are in:
- `fluent-cart-pro/app/` (controllers, models, modules)
- `fluent-cart-pro/app/Http/Routes/api.php`
- `fluent-cart-pro/app/Modules/Licensing/`
- `fluent-cart-pro/app/Modules/Promotional/`

### Model Permalink Links

When referencing models in hook or REST API docs, link to their database model page:

```markdown
[`Order`](/database/models/order) model
[`Customer`](/database/models/customer) model
[`Subscription`](/database/models/subscription) model
```

### Monetary Values

Always note that amounts are in cents:
```markdown
> All monetary values are in **cents** (e.g., `$10.00` = `1000`).
```

## Step 7: Update Sidebar (if creating a new file)

If you created a new documentation file, update the VitePress sidebar in `.vitepress/config.mts`.

The sidebar is organized by doc type prefix:
- `'/restapi/'` — REST API sidebar
- `'/hooks/'` — Hooks sidebar (with `actions` and `filters` sub-groups)
- `'/database/'` — Database sidebar

Add the new entry in the appropriate section, matching the existing pattern.

## Step 8: Verify Build

After writing docs, verify the VitePress build succeeds:

```bash
cd fluent-cart-dev-docs && npx vitepress build 2>&1 | tail -10
```

If the build fails:
- Check for unescaped `{{ }}` syntax (wrap with `<div v-pre>`)
- Check for malformed markdown tables
- Check for broken internal links

## Parallelization

When documenting a large module with many endpoints/hooks:
- Use multiple agents (up to 3 per batch) to work on different sub-modules in parallel
- Each agent should read its own source files independently
- Combine results and do a final review pass

## Conventions Checklist

- [ ] YAML frontmatter with `title` and `description`
- [ ] One `#` heading matching the page title
- [ ] `---` horizontal rules between major sections
- [ ] Parameter tables with Type, Location, Required, Description columns (REST API)
- [ ] JSON response examples derived from actual controller code (never fabricated)
- [ ] curl examples with `-u "username:app_password"` authentication
- [ ] Error response examples for common failure cases
- [ ] `<badge>` tags for HTTP methods (REST API)
- [ ] `<details>` / `<summary>` for collapsible hook documentation
- [ ] Source file references with line numbers for hooks
- [ ] Model permalink links where models are referenced
- [ ] Pro badges for Pro-only features
- [ ] No emojis unless the user requests them
- [ ] `v-pre` wrapper if content contains `{{ }}`
