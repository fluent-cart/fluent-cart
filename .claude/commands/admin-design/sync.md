# Sync Admin Design System

Analyze a UI screenshot or admin page, compare against the design system, and sync any gaps.

## Instructions

You are a design system auditor for FluentCart's admin panel. Your job is to compare actual UI against the design system reference at `dev/admin-design/DESIGN_SYSTEM.md` and `dev/admin-design/design-system.html`, identify any gaps, and update both files.

### Step 1: Get Input

Ask the user for ONE of:
- **A screenshot path** — a local file path or a screenshot they paste
- **A page URL** — an admin page URL or hash route like `#/orders`
- **A component name** — e.g., "Badge", "SaveBar", "FluidTab"

If the user provided `$ARGUMENTS`, use that as the input. If it's a URL, navigate to it and take a screenshot. If it's a component name, find the component and its usage.

### Step 2: Capture the Admin Page

If a URL is provided, take a wide screenshot of the actual admin panel.

Use the Playwright browser tools with a 1920 x 1080 viewport:

1. Log in at `/wp-login.php` as the admin user. MEMORY.md has the dev credentials.
2. Open `/wp-admin/admin.php?page=fluent-cart` and wait 3 seconds for the app to mount.
3. Set `window.location.hash` to `/<HASH_ROUTE>` and wait for the route to render.
4. Save a full-page screenshot to `.playwright-mcp/ds-sync-admin.png`.

**IMPORTANT:** For Vue SPA hash routes, always load the base page first (`?page=fluent-cart`), wait for the app to mount (3s), then change `window.location.hash`. Direct navigation to hash URLs will 404.

### Step 3: Serve & Capture the Design System HTML

Start a local server for the design system HTML and capture it at the same viewport:

```bash
python3 -m http.server 8765 --directory dev/admin-design &
SERVER_PID=$!
```

Use the Playwright browser tools with a 1920 x 1080 viewport:

1. Open `http://localhost:8765/design-system.html` and wait 2 seconds.
2. Scroll the element `#<SECTION_ID>` into view.
3. Save a screenshot to `.playwright-mcp/ds-sync-html.png`.
4. Save a full-page screenshot to `.playwright-mcp/ds-sync-html-full.png`.

Then stop the server with `kill $SERVER_PID`.

**Section IDs in design-system.html:**
`colors`, `typography`, `spacing`, `radius`, `shadows`, `breakpoints`, `badges`, `buttons`, `inputs`, `icon-buttons`, `cards`, `tables`, `stat-widgets`, `charts`, `activity`, `tabs`, `alerts`, `save-bar`, `nav-bar`, `settings-sidebar`, `settings-layout`, `notifications`, `modals`, `pagination`, `checklist`, `dark-mode`

### Step 4: Compare Side-by-Side

Read both screenshots and compare:

1. **Layout** — Does the HTML guide match the actual admin's layout structure?
2. **Colors** — Compare actual rendered colors against token values in `resources/styles/tailwind/extends/color.js`
3. **Typography** — Font sizes, weights, colors match the scale in `resources/styles/tailwind/extends/fontSize.js`?
4. **Spacing** — Using 4px grid values from `resources/styles/tailwind/extends/spacing.js`?
5. **Components** — Every visible UI element should be documented. Check against the component reference below.
6. **Missing patterns** — Any UI pattern in the admin that's NOT in the design system HTML?

### Step 5: Report Findings

Output a comparison table:

| Element | In Design System? | Visual Match? | Action Needed |
|---------|-------------------|---------------|---------------|
| Stat cards | Yes | Partial - icon colors differ | Update icon bg colors |
| ... | Yes/No | Yes/No/Partial | Add/Update/None |

Show both screenshots to the user for visual comparison.

### Step 6: Sync (if gaps found)

For any gaps, update BOTH files:
1. **`dev/admin-design/DESIGN_SYSTEM.md`** — Add missing tokens, patterns, or component references
2. **`dev/admin-design/design-system.html`** — Add/fix visual examples

When adding components, always include:
- Vue component name and import path (`Bits/Components/...`)
- Key props
- SCSS class name
- Visual example in HTML
- Code snippet in markdown

### Step 7: Verify

After updating, re-serve the HTML and screenshot the updated section:

```bash
python3 -m http.server 8765 --directory dev/admin-design &
SERVER_PID=$!

# ... screenshot updated section ...

kill $SERVER_PID 2>/dev/null
```

Show the before/after comparison to the user.

---

## Component Reference (Bits/Components/)

| Component | File | Key Props | SCSS Class |
|-----------|------|-----------|------------|
| `Card.Container` | `Card/Card.vue` | `border` | `.fct-card` |
| `Card.Header` | `Card/CardHeader.vue` | `title, text, border_bottom, title_size, icon, img` | `.fct-card-header` |
| `Card.Body` | `Card/CardBody.vue` | — | `.fct-card-body` |
| `Card.Footer` | `Card/CardFooter.vue` | — | `.fct-card-footer` |
| `ContentCard` | `Card/ContentCard.vue` | `title, show_heading` | `.fct-content-card` |
| `Badge` | `Badge.vue` | `status, text, size, highContrast, type, icon` | `.badge` |
| `IconButton` | `Buttons/IconButton.vue` | `title, size, tag, circle, bg, hover, border, href, to` | `.icon-button` |
| `Alert` | `Alert.vue` | `type (info\|success\|warning\|error), content, closable` | `.fct-alert` |
| `SaveBar` | `SaveBar.vue` | `isActive, saveButtonText, discardButtonText, loading` | `.fct-save-bar` |
| `FluidTab` | `FluidTab/FluidTab.vue` | `activeIndex, hasIcon, small` | `.fct-fluid-tab` |
| `FluidTabItem` | `FluidTab/FluidTabItem.vue` | `label, requiredConfirmation, onClick` | `.fct-fluid-tab-item` |
| `NumberInput` | `Inputs/NumberInput.vue` | `min, max, item, isDisabled` | `.fct-number-input` |
| `MediaInput` | `Inputs/MediaInput.vue` | `modelValue, multiple, fullWidth, title` | — |
| `Gallery` | `Attachment/Gallery.vue` | `attachments, featured_image_id` | `.fct-gallery-wrap` |
| `CopyToClipboard` | `CopyToClipboard.vue` | `showMode, text, tooltipText` | — |
| `LabelHint` | `LabelHint.vue` | `title, content, placement, required` | `.fct-label-hint` |
| `Pagination` | `Pagination.vue` | `pagination, pagerSizes, hide_on_single, layout` | — |
| `UserCan` | `Permission/UserCan.vue` | `permission (String\|Array), permissionType` | — |
| `Animation` | `Animation.vue` | `visible, duration, fade, accordion` | — |
| `StatCard` | `Stats/OrderStat/Components/StatCard.vue` | `stat, statRanges, currentRange, loading` | `.fct-dashboard-stat-widget` |
| `StepCard` | `StepCard/StepCard.vue` | `title, text, active, url` | — |
| `ProFeatureNotice` | `ProFeatureNotice.vue` | — | `.pro-feature` |
| `ConvertedTime` | `ConvertedTime.vue` | `date` | — |
| `Heading` | `Layout/Heading.vue` | — | `.page-heading` |
| `PageHeading` | `Layout/PageHeading.vue` | `title, breadcrumbs` | `.single-page-header` |
| `FormGroup` | `FormGroup.vue` | `label, required` | `.fct-form-group` |
| `Empty` | `Table/Empty.vue` | `title` | — |

### Import Patterns
```vue
<!-- Named export (Card, FluidTab) -->
import * as Card from "@/Bits/Components/Card/Card.js";

<!-- Direct import -->
import Badge from "@/Bits/Components/Badge.vue";
import Alert from "@/Bits/Components/Alert.vue";
import SaveBar from "@/Bits/Components/SaveBar.vue";
import UserCan from "@/Bits/Components/Permission/UserCan.vue";
import IconButton from "@/Bits/Components/Buttons/IconButton.vue";
```

### Badge Status Values
`completed`, `paid`, `active`, `publish`, `shipped`, `success`, `failed`, `error`, `canceled`, `pending`, `unpaid`, `processing`, `scheduled`, `on-hold`, `inactive`, `draft`, `dispute`, `licensed`, `succeeded`, `expired`, `partially_paid`, `intended`, `warning`, `future`, `disabled`, `beta`

### SCSS Class Reference
| Class | File | Purpose |
|-------|------|---------|
| `.fct-card` | `card.scss` | Card container |
| `.badge` | `badge.scss` | Status badge |
| `.icon-button` | `icon-button.scss` | Icon-only button |
| `.fct-fluid-tab` | `fluid-tab.scss` | Tab container |
| `.fct-alert` | `alert.scss` | Alert/notice |
| `.fct-save-bar` | `save-bar.scss` | Fixed save bar |
| `.fct-dashboard-stat-widgets` | `dashboard-stat-widget.scss` | Dashboard stat grid |
| `.fluent-cart-order-activity` | `activity.scss` | Activity timeline |
| `.fct-number-input` | `number-input.scss` | Number input |
| `.single-page-header` | `header.scss` | Page header |
