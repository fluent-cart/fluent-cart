---
name: coding-rules-css-styling
description: Active when editing .scss, .css, .vue <style> blocks, Tailwind classes, color tokens, !important, dark mode, hover/focus states, contrast-sensitive UI
---

# CSS / Styling Rules

## ALWAYS
Write CSS in `resources/styles/tailwind/*.scss` — never in Vue `<style>` blocks (scoped or otherwise)
Before writing any CSS, open the matching SCSS file (domain name: `tax.scss`, `product.scss`, `shared-variant-modal.scss`, etc.) and add there
Use `@apply` for Tailwind utilities; plain CSS only for values Tailwind cannot express (flex ratios like `flex: 2 1 120px`, CSS custom properties, complex selectors)
Color contrast meets WCAG AA — text must be ≥ 4.5:1 against its background (large text ≥ 3:1)
Avatar/initials with white text MUST sit on backgrounds dark enough for AA contrast
Specificity high enough that themes don't override plugin styles — scope to `#fct_admin_app_wrapper` for admin
Dark mode: every color-bearing rule has its `dark:` variant or uses CSS variables that flip
Use design tokens from `dev/admin-design/DESIGN_SYSTEM.md`, not arbitrary hex
Tailwind preflight is disabled — use scoped reset where actually needed

## NEVER
Write a `<style>` or `<style scoped>` block in any Vue file — move it to the SCSS file instead
Apply `!important` to a base rule WITHOUT also applying it to every state variant — state will never win
Hard-code colors like `#9ca3af` (2.54:1 on white) — fails WCAG AA
Position-based selectors (`> div:nth-child(2)`) — break on DOM reorder
Use Tailwind preflight reset rules outside `#fct_admin_app_wrapper`

## PATTERNS

✓ Token-driven color:
```scss
.fct-toolbar {
  background-color: var(--fct-color-surface);
  color: var(--fct-color-text);
  &:hover { background-color: var(--fct-color-surface-hover); }
}
```

✓ Dark-mode pair:
```vue
<button class="bg-white text-slate-900 dark:bg-slate-900 dark:text-slate-100">
```

✗ Base !important without state coverage:
```scss
.fct-btn { background: blue !important; }
.fct-btn:hover { background: darkblue; } /* never wins */
```


## Collapsible panels (storefront / checkout): `.fct-collapse`

Use this for every panel that opens and closes. Never toggle the `hidden` attribute, inline `display`, or animate `max-height`. CSS lives once in `resources/public/checkout/style/checkout.scss`.

```html
<a href="#" aria-expanded="false" aria-controls="x">Toggle</a>
<div id="x" class="fct-collapse [is-open]">
  <div class="fct-collapse__inner">…content…</div>
</div>
```

- Contract: `.fct-collapse` is a grid going `0fr → 1fr` with opacity and `visibility`; `.is-open` opens it; `> .fct-collapse__inner` has `overflow:hidden; min-height:0`. Reduced motion turns the transition off.
- State is only the `is-open` class plus `aria-expanded` on the toggle. JS toggles those two, nothing else. Render the initial state on the server.
- `visibility:hidden` keeps closed content out of tab order and the accessibility tree; do not add `hidden` (it kills the animation, and themes force `[hidden]{display:none!important}`).
- Padding, margin and border go on `__inner`'s children, never on `.fct-collapse` or `__inner`, or the closed panel keeps that height. A closed `.fct-collapse` zeroes its own block margins, because theme layouts (WordPress block flow: 24px) add them.
- Move focus into the panel only after opening. To remove a panel after closing, wait for `transitionend`, or remove at once when the computed `transition-duration` is `0s`.
- Keep existing ids and `data-*` hooks on the outer element; JS and third parties query them.
