# Audit Developer Documentation: $ARGUMENTS

You are auditing FluentCart developer documentation for completeness and accuracy.

## Step 1: Determine Audit Scope

`$ARGUMENTS` specifies what to audit:

- `rest-api` — Audit all REST API docs against route files
- `hooks` — Audit all hook docs against codebase `do_action` / `apply_filters` calls
- `database` — Audit all database model docs against model classes
- `all` — Audit everything
- A specific module name (e.g., `orders`, `licensing`) — Audit that module only

## Step 2: Gather Source of Truth

### For REST API audit:

Count all registered routes from the route files:

```bash
# Count routes in each file
grep -c "->get\|->post\|->put\|->delete\|->patch" app/Http/Routes/api.php
grep -c "->get\|->post\|->put\|->delete\|->patch" app/Http/Routes/frontend_routes.php
grep -c "->get\|->post\|->put\|->delete\|->patch" app/Http/Routes/reports.php
```

Then compare against the documented endpoints in `fluent-cart-dev-docs/docs/restapi/*.md`.

### For Hooks audit:

Search for all hooks in the codebase:

```bash
# Action hooks
grep -rn "do_action('fluent_cart/" app/ --include="*.php" | grep -v vendor
grep -rn "do_action('fluent_cart/" fluent-cart-pro/app/ --include="*.php" 2>/dev/null

# Filter hooks
grep -rn "apply_filters('fluent_cart/" app/ --include="*.php" | grep -v vendor
grep -rn "apply_filters('fluent_cart/" fluent-cart-pro/app/ --include="*.php" 2>/dev/null
```

Then compare against the documented hooks in `fluent-cart-dev-docs/docs/hooks/`.

### For Database Model audit:

List all model classes:

```bash
ls app/Models/*.php
ls fluent-cart-pro/app/Models/*.php 2>/dev/null
```

Compare against `fluent-cart-dev-docs/docs/database/models/*.md`.

## Step 3: Generate Audit Report

Create a report with:

1. **Coverage Summary** — Total items in source vs documented, percentage
2. **Missing Items** — List of undocumented endpoints/hooks/models
3. **Potentially Stale Items** — Documented items that may not exist in source anymore
4. **Quality Issues** — Missing parameters, empty response examples, broken links

### Report Format

```markdown
# Documentation Audit Report

## Summary

| Category | Source | Documented | Coverage |
|----------|--------|------------|----------|
| REST API Endpoints | 367 | 367 | 100% |
| Action Hooks | 180 | 180 | 100% |
| Filter Hooks | 288 | 288 | 100% |
| Database Models | 44 | 44 | 100% |

## Missing Documentation

### REST API
- [ ] `GET /fluent-cart/v2/missing-endpoint` (source: api.php:123)

### Hooks
- [ ] `fluent_cart/missing_hook` (source: SomeFile.php:45)

## Quality Issues

- `orders.md`: Response example for "Delete Order" is empty
- `subscriptions.md`: Missing error response for "Cancel Subscription"
```

## Step 4: Fix Issues (if requested)

If the user asks to fix issues found in the audit:

1. Read the source code for each missing/incomplete item
2. Follow the conventions from the `dev-docs/write.md` skill
3. Update the documentation files
4. Verify the build passes

## Step 5: Present Results

Output the audit report directly to the user. If writing fixes, also report what was changed.
