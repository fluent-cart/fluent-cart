# Skills Reference

Deep knowledge files for FluentCart. Auto-loaded by `.claude/settings.json` when relevant.

## Architecture & Patterns

| Skill | When to use |
|-------|-------------|
| `architecture.md` | Understanding plugin structure, models, routes, modules, payment gateways |
| `coding-patterns.md` | Writing new controllers, policies, models, services, events |

## Workflow Guides

| Skill | When to use |
|-------|-------------|
| `workflow-orders.md` | Working on orders, transactions, refunds, order statuses |
| `workflow-products.md` | Working on products, variations, attributes, stock management |
| `workflow-subscriptions.md` | Working on subscriptions, renewals, billing intervals |
| `workflow-checkout.md` | Working on cart, checkout, coupons, tax, shipping |
| `workflow-frontend.md` | Working on admin SPA, public storefront, Gutenberg blocks, Vite |

## Testing

| Skill | When to use |
|-------|-------------|
| `testing/SKILL.md` | ALL PHP testing — unit, integration, and functional (REST). The skill routes each test to the right suite; conventions, spec style, triage, factories, review gate all live here |

## Specialized Skills

| Skill | When to use |
|-------|-------------|
| `pr-description/SKILL.md` | Generating PR descriptions |
| `verify-reporting-module/SKILL.md` | Verify report calculations, REST requests, SQL, and UI behavior against the declared release or explicit commits. Invoke `/verify-reporting-module` in Claude or `$verify-reporting-module` in Codex. |
| `audit-spec/SKILL.md` | Read an audit report, split findings module-wise, write a `.md` of Radar-ready issue drafts, then create them in Radar on request |
| `pov/SKILL.md` | Read-only vetting of a pasted finding before an issue fix — verify claims, re-rate severity, describe the minimal fix. Invoke `/pov <finding>` (Claude) or `$pov` (Codex) |
| `implement-fluent-cart-payment/SKILL.md` | The one payment gateway skill (core, pro, addon): Build, Audit and Security scan modes. Start here |
| `implement-fluent-cart-payment/TEMPLATES.md` | Registration, promo, auth header, error shape, webhook signature and event templates |
| `implement-fluent-cart-payment/IDEMPOTENCY.md` | Duplicate-charge prevention for every remote charge, intent, subscription or session creation |
| `implement-fluent-cart-payment/SECURITY-SCAN.md` | Critical/high security scan of a gateway (any plugin); report format |
| `implement-fluent-cart-payment/REFERENCE.md` | Code reference for payment gateway implementations — patterns, examples, subscription approaches |
| `implement-fluent-cart-payment/HARDENING.md` | Rules learned from gateway incidents — money, idempotency, webhooks, refunds, subscriptions, mode. Wins over REFERENCE.md |
| `implement-fluent-cart-payment/AUDIT.md` | Auditing a gateway or fixing a review finding — per-finding workflow, PR conventions, audit checklist |
| `fluentcart-code-comments/SKILL.md` | Keeping comments short in core, Pro and every addon — what to cut, keep and shorten while writing code, plus a comment-only cleanup workflow with scripts to survey comment volume, report before/after numbers and check that no code changed |
| `fluentcart-builder-parity/SKILL.md` | Porting a finished Gutenberg block (or block family) to the Elementor, Divi or Bricks addon — same content/design controls and Pro gating in that builder's own structure, parent/child blocks mapped to sidebar settings where needed, then verified in the editor and front end |

## Commands (User-Invocable)

| Command | When to use |
|---------|-------------|
| `/implement-fluent-cart-payment` | Pointer to `implement-fluent-cart-payment/SKILL.md`; picks Build, Audit or Security scan from its arguments |
| `/testing:setup` | Verify/bootstrap the wp-browser environment on a fresh machine |
| `/testing:write-cases <domain>` | Write a human-readable spec covering all suites (unit/integration/functional) |
| `/testing:implement <domain> [unit\|integration\|functional\|factories]` | Implement tests from spec — routed per suite automatically |
| `/testing:run [args]` | Run suites and report results |
| `/dev-docs:write <topic>` | Writing developer docs (REST API, hooks, database models) for `fluent-cart-dev-docs/` |
| `/dev-docs:audit <scope>` | Auditing documentation completeness against source code |
