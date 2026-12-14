# Admin Design System

Read this when building or modifying admin UI components, pages, or styles.

## Reference Files

- **Tokens & patterns:** `dev/admin-design/DESIGN_SYSTEM.md` — read this for color tokens, typography, spacing, component classes
- **Visual reference:** `dev/admin-design/design-system.html` — serve locally to see rendered examples
- **Tailwind config:** `resources/styles/tailwind/admin-tailwind.config.mjs`
- **Token sources:** `resources/styles/tailwind/extends/` (color.js, spacing.js, fontSize.js, borderRadius.js)
- **SCSS files:** `resources/styles/tailwind/` (52 component SCSS files + `element-plus/` overrides)
- **Vue components:** `resources/admin/Bits/Components/` (shared UI components)

Before writing any admin UI code, read `dev/admin-design/DESIGN_SYSTEM.md` to understand the available tokens and patterns.

## Screenshot as Design Inspiration

When the user provides a screenshot (from another app, tool, or website) as a reference for what they want to build:

1. **Extract only layout and structure** — the arrangement of elements, component hierarchy, and UX patterns
2. **Never copy the source's visual style** — ignore its colors, fonts, border-radius, shadows, spacing values
3. **Map everything to FluentCart tokens** — use our color scales, our spacing grid, our typography, our border-radius values from `dev/admin-design/DESIGN_SYSTEM.md`
4. **Use existing FluentCart components** — if the screenshot shows a card, use `Card.Container`; a table, use `el-table`; a badge, use `Badge.vue`; a modal, use `el-dialog` with our overrides
5. **Include dark mode** — the source screenshot won't have dark mode, but the implementation must

In short: treat screenshots as a wireframe for structure, not a style guide.

## Rules

1. **Use existing tokens only** — no arbitrary hex colors, spacing values, or font sizes. Check `extends/color.js` and the design system doc.
2. **Use existing components** — check `Bits/Components/` before building new UI. Card, Badge, Alert, SaveBar, FluidTab, IconButton, Pagination, PageHeading all exist.
3. **Dark mode required** — every color, background, and border must have a `dark:` variant.
4. **`fct-` prefix** for custom CSS classes. `is-` prefix for state classes.
5. **No `!important`** — the `#fct_admin_app_wrapper` important selector handles specificity.
6. **`@apply` only in global SCSS** (`resources/styles/tailwind/*.scss`). **Never use `@apply` in Vue `<style scoped>` blocks** — it cannot resolve Tailwind classes. Use Tailwind utility classes directly in templates instead.
7. **`<style scoped>`** on Vue components — for plain CSS/nesting only, not `@apply`.
8. **`translate()`** wraps all user-facing strings.
9. **Element Plus** for form controls (inputs, selects, checkboxes, tables, dialogs).
10. **Composition API** (`<script setup>`) only.

## New SCSS File Workflow

1. Create `resources/styles/tailwind/{component}.scss`
2. Add `@import '{component}.scss';` to `resources/styles/tailwind/style.css`
3. Use `@apply` with design tokens, include `dark:` variants

## After Building a New Component

If the work introduces a **new reusable UI pattern** (new component, new variant, new layout pattern), update the design system:

1. **`dev/admin-design/DESIGN_SYSTEM.md`** — add the component name, props, SCSS class, token values used, and a Vue code snippet
2. **`dev/admin-design/design-system.html`** — add a visual example in the appropriate section

Skip this for one-off page-specific layouts that won't be reused. Only document patterns that other pages/components should follow.

## Checklist

- [ ] Colors from token scales, not arbitrary values
- [ ] Spacing on 4px grid
- [ ] Dark mode variants included
- [ ] Custom classes prefixed `fct-`
- [ ] Existing shared components reused where possible
- [ ] `translate()` on all UI strings
- [ ] Matches patterns in `dev/admin-design/DESIGN_SYSTEM.md`
- [ ] New reusable patterns added to design system docs