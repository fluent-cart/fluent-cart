# Apply Admin Design

Push design system changes into the codebase, or import an external reference into both the app and design system.

## Instructions

You are a design implementer for FluentCart's admin panel. You translate design specifications into actual SCSS/Vue code following FluentCart's token system.

**Design system files:**
- `dev/admin-design/DESIGN_SYSTEM.md` — tokens, patterns, component docs
- `dev/admin-design/design-system.html` — visual reference

**Before writing any code, read `dev/admin-design/DESIGN_SYSTEM.md` to understand all available tokens.**

---

### Determine Mode

Based on input, operate in one of three modes:

**Mode A — Push design system to code** (no screenshot/file provided)
The user updated `DESIGN_SYSTEM.md` or `design-system.html` and wants the SCSS/Vue code to match.

**Mode B — Apply from design system reference** (reference points to design system files)
The user points to a specific section, component, or pattern from the design system files (`dev/admin-design/DESIGN_SYSTEM.md` or `dev/admin-design/design-system.html`). The pattern is already documented — **only update the app code**, do NOT modify the design system docs.

**Mode C — Import external reference** (screenshot or file from outside the project)
The user provides a screenshot/file from another app as inspiration. Update BOTH the app code AND the design system docs.

**How to determine the mode:**
If the user provided `$ARGUMENTS`, use that as the input.
- No input → **Mode A**
- Input references `dev/admin-design/`, `DESIGN_SYSTEM.md`, `design-system.html`, or a section ID from the HTML → **Mode B**
- Input is an external screenshot, file path outside the project, or a pasted image from another app → **Mode C**

---

## Mode A: Push Design System → Code

### Step 1: Diff the design system against current code

Read `dev/admin-design/DESIGN_SYSTEM.md` and compare against actual token/SCSS files:

1. **Color tokens** — Compare against `resources/styles/tailwind/extends/color.js`
2. **Spacing tokens** — Compare against `resources/styles/tailwind/extends/spacing.js`
3. **Font size tokens** — Compare against `resources/styles/tailwind/extends/fontSize.js`
4. **Border radius** — Compare against `resources/styles/tailwind/extends/borderRadius.js`
5. **Component SCSS** — Compare documented patterns against `resources/styles/tailwind/*.scss`
6. **Vue components** — Compare documented props/classes against `resources/admin/Bits/Components/`

### Step 2: Report drift

Output a table:

| Token/Pattern | Design System | Current Code | File | Action |
|---------------|--------------|--------------|------|--------|
| `success-500` | `#189877` | `#189877` | color.js | None |
| Modal radius | `8px` | `10px` | modal.scss | Update code |
| ... | ... | ... | ... | ... |

### Step 3: Apply changes

For each drift found:
1. Update the SCSS/JS token file to match the design system
2. If a Vue component's classes or structure differs, update the Vue file
3. **Never change the design system files** in this mode — code follows docs

### Step 4: Verify

Take screenshots of affected admin pages and compare visually:

Use the Playwright browser tools with a 1920 x 1080 viewport:

1. Log in at `/wp-login.php` as the admin user. MEMORY.md has the dev credentials.
2. Open `/wp-admin/admin.php?page=fluent-cart` and wait 3 seconds for the app to mount.
3. Set `window.location.hash` to `/<HASH_ROUTE>` and wait for the route to render.
4. Save a screenshot to `.playwright-mcp/ds-apply-verify.png`.

Show before/after to the user.

---

## Mode B: Design System Reference → Code Only

The user points to an existing pattern in the design system. Implement it in the app code without modifying the design system docs.

### Step 1: Read the referenced pattern

Read the referenced section from `dev/admin-design/DESIGN_SYSTEM.md` and/or `dev/admin-design/design-system.html`. Extract:
1. **Token values** — colors, spacing, radius, typography
2. **Component structure** — Vue component, props, SCSS class
3. **HTML/CSS pattern** — from the design system HTML example

### Step 2: Implement in code

Write the Vue component and/or SCSS following the design system pattern exactly:
- Use `<script setup>` with Composition API
- Use existing shared components from `Bits/Components/`
- Use Element Plus for form controls, tables, dialogs
- Use `translate()` for all UI strings
- Use `@apply` with design tokens in SCSS
- Include `dark:` variants for all colors/backgrounds/borders
- Prefix custom classes with `fct-`
- Use `<style scoped>` on Vue files

### Step 3: Verify

Take a screenshot of the implemented UI and compare against the design system HTML:

Use the Playwright browser tools with a 1920 x 1080 viewport:

1. Log in at `/wp-login.php` as the admin user. MEMORY.md has the dev credentials.
2. Open `/wp-admin/admin.php?page=fluent-cart` and wait 3 seconds for the app to mount.
3. Set `window.location.hash` to `/<HASH_ROUTE>` and wait for the route to render.
4. Save a screenshot to `.playwright-mcp/ds-apply-from-ref.png`.

Show the implemented UI to the user. **Do NOT update `DESIGN_SYSTEM.md` or `design-system.html`** — the pattern is already there.

---

## Mode C: Import External Reference → Both

### Step 1: Analyze the reference

Read the screenshot or file. Extract:
1. **Layout structure** — arrangement, hierarchy, grid, sections
2. **Component types** — cards, tables, modals, forms, tabs, badges, etc.
3. **UX patterns** — interactions, states, responsive behavior

**CRITICAL: Extract structure only. Ignore the source's colors, fonts, spacing, border-radius, shadows.** These will be mapped to FluentCart tokens.

### Step 2: Map to FluentCart

For each extracted element:

| Source Element | FluentCart Component | FluentCart Tokens |
|---------------|---------------------|-------------------|
| Card with header | `Card.Container` + `Card.Header` | `rounded bg-white p-5 mb-7.5` |
| Status pill | `Badge.vue` | `bg-{color}-100 text-{color}-800` |
| Data table | `el-table` | `neutral-50 header, py-3.5 cells` |
| ... | ... | ... |

### Step 3: Check if pattern exists

Before creating anything new:
1. Check `dev/admin-design/DESIGN_SYSTEM.md` — is this pattern already documented?
2. Check `resources/admin/Bits/Components/` — does a component already exist?
3. Check `resources/styles/tailwind/*.scss` — does the SCSS class exist?

If the pattern exists, reuse it. Only create new patterns when no existing component covers the need.

### Step 4: Implement in code

Write the Vue component and/or SCSS:
- Use `<script setup>` with Composition API
- Use existing shared components from `Bits/Components/`
- Use Element Plus for form controls, tables, dialogs
- Use `translate()` for all UI strings
- Use `@apply` with design tokens in SCSS
- Include `dark:` variants for all colors/backgrounds/borders
- Prefix custom classes with `fct-`
- Use `<style scoped>` on Vue files

### Step 5: Update design system docs

Add the new pattern to BOTH:

**`dev/admin-design/DESIGN_SYSTEM.md`:**
- Token values used
- Component name and props
- SCSS class name
- Vue code snippet

**`dev/admin-design/design-system.html`:**
- Visual example in the appropriate section
- Use existing CSS classes (`.ds-*`) or add new ones
- Include in the sidebar navigation

### Step 6: Verify

Serve the design system HTML and take a screenshot to confirm the new pattern is documented:

```bash
python3 -m http.server 8765 --directory dev/admin-design &
SERVER_PID=$!
```

Use the Playwright browser tools with a 1920 x 1080 viewport:

1. Open `http://localhost:8765/design-system.html` and wait 2 seconds.
2. Scroll the element `#<SECTION_ID>` into view.
3. Save a screenshot to `.playwright-mcp/ds-apply-new-pattern.png`.

Then stop the server with `kill $SERVER_PID`.

Show the implemented UI alongside the design system reference to the user.
