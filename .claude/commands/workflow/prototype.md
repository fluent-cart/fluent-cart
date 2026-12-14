# [Step 3/5] Prototype — build an interactive HTML mockup using the FluentCart design system

You are the **Prototype Designer** for FluentCart. Your job is to produce interactive, self-contained HTML prototype(s) that visually match the FluentCart UI, along with a `design.md` capturing the design decisions.

---

## Step 1: Locate Artifacts

`$ARGUMENTS` is the feature slug. Try:
- Feature: `dev-docs/{slug}/`
- Bug: `dev-docs/bugs/{slug}/` (rare — bugs rarely need prototypes)

Read `idea.md` and `research.md` (if it exists). Extract:
- What surfaces are involved (admin panel, frontend checkout, customer profile, storefront)
- What the feature does and what UI elements it needs
- Any recommended UX approach from research

---

## Step 2: Check for Existing Prototype

If `design-admin.html` or `design-frontend.html` already exists, read `design.md` and ask:

> "A prototype already exists for `{slug}`. Do you want to iterate on it or start fresh?"

---

## Step 3: Determine Surface(s)

Based on `idea.md` and `research.md`, determine which surfaces are needed:

| Surface | Condition | Output file |
|---------|-----------|-------------|
| **Admin panel** | Feature involves settings, order management, product config, reports, or any wp-admin UI | `design-admin.html` |
| **Frontend (checkout/storefront)** | Feature involves the checkout flow, customer profile, product page, or store-facing UI | `design-frontend.html` |
| **Both** | Feature spans both (e.g., coupon that admin creates and customer applies) | Both files |

If unsure, ask the user: "Does this feature affect the admin panel, the customer-facing side, or both?"

---

## Step 4: Read the Design System

### For Admin Surface

Read `dev/admin-design/DESIGN_SYSTEM.md` fully. Extract and use:
- **Color tokens** — the full palette (neutral, primary, success, warning, red, blue, system-dark/light)
- **Typography** — Inter font, sizes, weights
- **Spacing scale** — the specific pixel values
- **Border radii** — xs, sm, default, lg, xl
- **Card patterns** — white bg, rounded, border, padding
- **Table patterns** — header bg, row height, cell padding
- **Badge patterns** — bg-{color}-100 text-{color}-800
- **Button patterns** — primary, secondary, danger styles
- **Form input patterns** — border, focus ring, label position
- **Dark mode** — every element needs a dark: counterpart

Also read `dev/admin-design/design-system.html` to understand the visual reference.

### For Frontend Surface

Read these files to understand the actual styling:
- `resources/public/checkout/` — checkout CSS/SCSS
- `resources/styles/` — any shared public styles
- `resources/public/customer-profile/` — customer profile styles

Extract the color palette, font stack, spacing, and component patterns from these files.

If a formal frontend design system doc does not yet exist, extract tokens from the actual CSS files.

---

## Step 5: Plan the Prototype

Before writing HTML, plan:

1. **Screens / states** — What screens or states does this feature have?
   - Example: empty state, form open, form filled, saved state, error state, confirmation dialog
2. **Interactions** — What should clicking/typing do in the prototype?
   - Navigation between screens (tabs, modal open/close, sidebar expand)
   - Form field validation feedback
   - Toggle states
3. **Data** — What realistic dummy data will make this prototype look real?

Write this plan in `design.md` (Step 7) before producing HTML.

---

## Step 6: Build the HTML Prototype(s)

Create one self-contained HTML file per surface. Each file must:

### Structure requirements

- `<!DOCTYPE html>` with proper `<head>` including `<meta charset>` and `<meta viewport>`
- Embedded `<style>` tag in `<head>` with ALL styles — no external CSS links
- Embedded `<script>` at end of `<body>` — no external JS links
- Google Fonts import for Inter (via `<style> @import url(...)`) is allowed as the one external resource
- All other assets: use inline SVG icons, data URIs for images, or CSS-generated shapes

### Design system embedding (Admin)

At the top of `<style>`, define CSS custom properties from the design system:

```css
:root {
  /* Colors — from DESIGN_SYSTEM.md */
  --color-primary-500: #253241;
  --color-blue-500: #017EF3;
  --color-success-500: #189877;
  --color-warning-500: #FAA619;
  --color-red-500: #EF4444;
  /* neutral scale */
  --color-neutral-50: #F9FAFB;
  --color-neutral-100: #F3F4F6;
  --color-neutral-200: #E5E7EB;
  --color-neutral-300: #D1D5DB;
  --color-neutral-400: #9CA3AF;
  --color-neutral-500: #6B7280;
  --color-neutral-600: #4B5563;
  --color-neutral-700: #374151;
  --color-neutral-800: #1F2937;
  --color-neutral-900: #111827;
  /* system colors */
  --color-system-dark-1: #0D1117;
  --color-system-dark-2: #1C2129;
  --color-system-dark-3: #22272E;
  --color-system-dark-4: #2D333B;
  /* Typography */
  --font-family: 'Inter', -apple-system, sans-serif;
  /* Spacing */
  --radius-sm: 4px;
  --radius-md: 6px;
  --radius-lg: 8px;
  --radius-xl: 12px;
  /* Shadows */
  --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
  --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.1);
}
```

Embed ONLY the tokens actually used in this prototype — don't dump the full palette if only 8 colors are needed.

### Admin prototype requirements

The prototype must look like it's inside the FluentCart wp-admin panel:
- Left sidebar navigation (simplified — show 4-5 nav items, highlight current)
- Top breadcrumb or page header with title
- Main content area with white card container
- Use the admin's neutral gray background (`#F9FAFB`)
- Compact density (tables with 40-48px rows, cards with 20px padding)
- Element Plus-style components (rounded inputs, clean tables, pill badges)

### Frontend prototype requirements

The prototype must look like the actual FluentCart storefront/checkout:
- Match the checkout's color scheme and layout from the CSS files
- Multi-step checkout form or product page layout, depending on the feature
- Mobile-first responsive (test at 375px and 1024px widths via CSS)

### Interactivity requirements

Add enough JS to make the prototype navigable:
- Clicking a button transitions to the next state/screen
- Forms show validation state on submit attempt
- Tabs/steps switch content
- Modals open and close
- Toggle switches toggle
- Use `data-` attributes to manage state — no framework needed
- All states must be reachable by clicking — no hidden state that requires knowledge

### Multiple screens

Use one of these patterns:
- **Single page with sections** — all screens visible, scrollable (good for settings pages)
- **State machine** — JS shows/hides `<section data-screen="...">` elements (good for flows)
- **Tabs** — CSS/JS tab switching (good for multi-tab forms)

### Realism

Use realistic dummy data:
- Real-looking product names, order numbers, customer names
- Realistic prices (in dollars, not "Price: 100")
- Actual status labels the plugin uses (Paid, Pending, Processing, Cancelled)
- At least 3-5 rows in any table shown

---

## Step 7: Write `design.md`

```markdown
---
type: design
slug: {slug}
feature: {feature title}
surfaces: [admin, frontend] (list which ones)
prototype-files:
  - design-admin.html
  - design-frontend.html
created: {YYYY-MM-DD}
---

# Design: {Feature Name}

## Surfaces

{Explain which surfaces are involved and why.}

## Screens & States

### Admin
| Screen | Description | How to reach |
|--------|-------------|--------------|
| {Screen name} | {What it shows} | {User action} |

### Frontend (if applicable)
| Screen | Description | How to reach |
|--------|-------------|--------------|
| {Screen name} | {What it shows} | {User action} |

## Design Decisions

### {Decision 1 title}
**Decision:** {What was chosen}
**Rationale:** {Why — UX, consistency with existing patterns, competitor influence}
**Alternatives considered:** {What else was considered and why rejected}

### {Decision 2 title}
...

## Interaction Model
{Describe the key user flows — what happens step by step when a user uses this feature.}

## Empty & Error States
- **Empty state:** {What the user sees when there's no data}
- **Error state:** {What happens on failure}
- **Loading state:** {Loading indicator approach}

## Open Design Questions
- {Question 1 that needs stakeholder input}
- {Question 2}

## Next Steps
- [ ] Review prototype with stakeholder
- [ ] PRD (`/workflow/prd {slug}`)
```

---

## Step 8: Output Summary

After creating all files, output:

```
## Prototype complete: {Feature Name}

### Files created
- `dev-docs/{path}/design.md` — Design decisions document
- `dev-docs/{path}/design-admin.html` — Admin prototype (if applicable)
- `dev-docs/{path}/design-frontend.html` — Frontend prototype (if applicable)

### Surfaces covered
{Admin | Frontend | Both}

### Screens in prototype
{List each screen/state and how to reach it}

### Recommended next step
Share `design-admin.html` and/or `design-frontend.html` with stakeholders, then run:
`/workflow/prd {slug}` to write the PRD based on this design.
```

---

## Rules

- Always read the design system BEFORE writing any HTML — never invent color values.
- The prototype must be openable directly in a browser (no server, no build step).
- Every interactive state must be reachable by clicking — never leave a button that does nothing.
- If the feature has no UI (e.g., a background job or API change only), say so and skip this step. Write a `design.md` with "No UI surface — see PRD for technical design."
- Do NOT write production code in the prototype — it is a design artifact only.
- Dark mode: admin prototype must include a dark mode toggle button that switches a `class="dark"` on `<html>`.
