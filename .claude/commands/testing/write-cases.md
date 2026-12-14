# Write Test Cases: $ARGUMENTS

Write a human-readable spec for a domain campaign, covering ALL suites — the
skill routes each behavior to Unit, Integration, or Functional.

**Prerequisites (BLOCKING):** read `.claude/skills/testing/SKILL.md` in full
(routing rule, spec style, buckets). For domains with routes also read
`.claude/skills/testing/references/case-template-orders.md`; for the
permissions domain, `references/permissions-matrix.md`.

## Step 1: Parse arguments

`$ARGUMENTS` = domain: `orders`, `products`, `customers`, `coupons`,
`subscriptions`, `checkout`, `cart`, `tax`, `shipping`, `stock`, `payments`,
`email`, `permissions`, `events`, `webhooks`, `reports`, `settings`,
`integrations`, `activity`, `database` — or empty (ask; suggest the priority
list from SKILL.md "Priorities").

## Step 2: Read the source — never guess

Read every surface the domain has; each surface feeds different suite sections:

- **Pure-logic candidates (→ Unit):** calculators, converters, parsers inside
  the domain's services/modules. Note methods that run without WP.
- **Models/services/events (→ Integration):** `app/Models/`, `app/Services/`
  or `app/Modules/{X}/`, `app/Events/`, matching listeners in `app/Listeners/`,
  and `.claude/skills/workflow-{domain}.md` if present.
- **HTTP surface (→ Functional):** `app/Http/Routes/api.php` (domain group +
  `meta(['permissions'])`), `frontend_routes.php`, module route files (e.g.
  `app/Modules/Shipping/Http/shipping-api.php`), controllers, policies,
  `api/Resource/{Domain}Resource.php`. Webhooks: handlers under
  `app/Modules/PaymentMethods/{gateway}/`.
- **Configuration matrix:** grep `app/Http/Requests/{Domain}Request.php` for
  `in:` enums, sanitize keys, `Arr::get($value, '...')` condition fields; list
  closure rules by hand. Every row → ≥1 sentence or `<!-- skipped: reason -->`.

## Step 3: Draft — route, then write sentences

Group behaviors into sections; tag each heading with its routed suite per the
SKILL.md routing rule. One plain-English sentence per checkbox, sequential
numbering across the file. Functional sections walk the SKILL.md coverage
buckets; functional sentences use human-role subjects and outcome verbs.

```markdown
# Coupons

## Discount math (Unit)
- [ ] 1. A percentage discount never exceeds the order subtotal.

## Applying a coupon to an order (Integration)
- [ ] 2. Applying an expired coupon is rejected.

## Managing coupons from the admin (Functional)
- [ ] 3. Admin can create a coupon with valid input.
- [ ] 4. A worker without the "manage coupons" permission cannot create a coupon.
```

No routes, status codes, column names, method signatures, or role slugs in any
sentence — they live in the test body. Write sentences that survive the
method-name round-trip (SKILL.md "Method ↔ sentence round-trip").

## Step 4: Write the file

`tests/codeception/Cases/{domain}.md`. If a legacy spec exists under
`Cases/Integration/` or `Cases/Functional/`, leave it untouched (archive) and
note in the new file's header which legacy specs it supersedes. If
`tests/codeception/Cases/{domain}.md` itself exists, append under
`## New scenarios (added YYYY-MM-DD)` continuing the numbering.

## Step 5: Self-audit, then report

Audit: every sentence plain-English; every heading suite-tagged; numbering
sequential; HTTP buckets covered or justified; extraction rows covered or
justified. Fix before reporting.

Report: location, cases per suite (Unit {n} / Integration {n} / Functional
{n}), Cest/Test files this spec will produce, factories required (cross-check
`tests/codeception/Support/Factory/`). Next: `/testing:implement {domain}`.
