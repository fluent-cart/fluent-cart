# Vue Admin SPA Structure

## File Organization

```
resources/admin/
  bootstrap/app.js       — createApp, plugins, router, global mixin
  routes.js              — all routes (hash-based, extendable via WP hooks)
  Modules/{Domain}/      — feature pages, forms, parts/
  Bits/                  — shared generic UI components
  utils/                 — Rest, Notify, translate, AppConfig, Arr, Permission
```

## Authoring Rules

- Always `<script setup>` — never Options API for new components
- `defineProps({})` with explicit types and defaults for every prop
- `defineEmits(['eventName'])` — simple string array, no verbose typing
- `ref()` for mutable state, `computed()` for derived — never `reactive()`
- No Vuex, no Pinia — local `ref()` for UI state; Model singletons for business-object state

## Utilities to Use

- **HTTP** — `import Rest from "@/utils/http/Rest"` — never raw `fetch` or axios
- **i18n** — `import translate from "@/utils/translator/Translator"` — never the global `$t` mixin method. A sentence of 80+ characters goes in `reservedWords.json` under a short key: `translate('Area_Short_Words')`
- **Notifications** — `Notify.success()`, `Notify.error()`, `Notify.validationErrors()` from `@/utils/Notify`
- **Permissions** — `<UserCan permission="...">` wrapper component, not a directive
- **Promise style** — `.then/.catch/.finally` chains — not `async/await`
- **Validation errors** — check `errors.status_code === '422'` → `Notify.validationErrors(errors)`, else `Notify.error(errors.data?.message)`

## State & Async Patterns

- Rollback on error: save previous `ref` value before optimistic update, restore in `.catch()`
- Toggle loading: `saving.value = true` before request, `saving.value = false` in `.finally()`

## Component Communication

- Props down, emits up
- `provide/inject` only for deep trees (tabs, wizard steps, nested layouts)
- Never mutate props directly; never use a global event bus

## Reusability

- Before writing new UI: check `Bits/` for existing shared components
- Domain-specific extractions → `Modules/{Domain}/parts/ComponentName.vue`
- Truly generic components → `Bits/ComponentName.vue`
- Presentational components: props in, emits out — no direct API calls inside

## SCSS & CSS

- **No `<style>` blocks in Vue files** — not scoped, not global, not module. Zero exceptions.
- All CSS goes in `resources/styles/tailwind/*.scss`. Pick the file whose name matches the domain (e.g. `tax.scss`, `product.scss`, `shared-variant-modal.scss`). If no file matches, add to the closest domain file or create a new one.
- CSS class names: `fct-` prefix + BEM (`.fct-product-table__actions--sticky`)
- Use `@apply` for Tailwind utilities. Use plain CSS only for values Tailwind cannot express (flex ratios, CSS custom properties, complex selectors).
- Tailwind utilities for layout, spacing, flex, grid, text sizing belong in the template or in `@apply` — not in `style=""` attributes.
- No inline `style=""` except dynamic computed values (e.g. `:style="{ width: computedWidth }"`); no `!important`

## Naming

| Thing | Convention |
|---|---|
| File | PascalCase `.vue` |
| Component in template | PascalCase (`<UserCan>`, `<SaveBar>`) |
| CSS class | `fct-` + BEM |
| Props / Emits | camelCase |
| Composable / Model factory | `use` prefix (`useProductTable()`) |
