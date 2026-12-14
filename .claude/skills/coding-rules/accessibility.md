---
name: coding-rules-accessibility
description: Active when building interactive UI — dialogs, modals, dropdowns, toggles, filter chips, vote buttons, star ratings, icon-only buttons, sidebars, expandable panels
---

# Accessibility Rules

## ALWAYS
Dialogs: `role="dialog"`, `aria-modal="true"`, `aria-label` (or `aria-labelledby`), focus trap, ESC closes, focus restored on close
Modal/dialog must (a) store `document.activeElement` as the trigger on open, (b) move focus into the dialog (close button or first interactive), (c) trap Tab so it cycles within the dialog, (d) call `triggerElement.focus()` on close. If a sibling modal in the same feature already has full focus management — every other modal in the feature must match (don't ship two modals with different a11y posture)
Icon-only buttons: `aria-label` describing the action
Filter chips, vote buttons, toggles: `aria-pressed="true|false"` reflecting current state
Dynamic error/success: `role="alert"` (or `role="status"` for polite)
Every interactive element has visible `:focus-visible` outline
Touch device coverage: `@media (hover: none)` fallbacks for hover-only interactions
`aria-expanded` reflects actual open state — must toggle, never hardcoded
Sidebar/dropdown collapse buttons: `aria-label` + `aria-expanded`

## NEVER
Rating-breakdown filter that's mouse-only — keyboard arrows must navigate it
Star rating selector with only mouse handlers — keyboard `←/→` and Enter must work
Coverage selector that traps keyboard users
Continent toggle / checkbox without an accessible label
Saved-view "buttons" rendered as `<span>` — must be `<button>` (with proper semantics)
Review submission feedback that is invisible to assistive tech (no `role="alert"`)
Permission options as hidden radios with no label association
Avatar initials rendered when display setting says "off" — privacy leak

## ARIA-CONTROLS MUST POINT TO AN EXISTING ELEMENT
`aria-controls="id"` is only valid when the referenced element is actually in the DOM. When a toggle and its controlled section have different render conditions (e.g., the toggle appears when any of three options is enabled, but the section only renders when two specific ones are), compute whether the target will render BEFORE emitting `aria-controls`:

```php
// BAD — toggle guard and section guard use different conditions; aria-controls may point to nothing
$extraAtts = ['aria-controls' => 'my-section-id', 'aria-expanded' => $isOpen ? 'true' : 'false'];

// GOOD — only emit aria-controls when the target section will actually render
$sectionWillRender = $featureA || $featureB; // must match the section's own render condition exactly
$extraAtts = ['aria-expanded' => $isOpen ? 'true' : 'false'];
if ($sectionWillRender) {
    $extraAtts['aria-controls'] = 'my-section-id';
}
```

In JS: same rule applies — `setAttribute('aria-controls', id)` / `removeAttribute('aria-controls')` must mirror the element's visibility.

## PATTERNS

✓ Modal scaffold:
```vue
<div role="dialog" aria-modal="true" :aria-labelledby="titleId" @keydown.esc="close">
  <h2 :id="titleId">{{ translate('Edit Order') }}</h2>
  <button aria-label="Close" @click="close">×</button>
  <!-- focus trap inside; restore on close -->
</div>
```

✓ Toggle with state:
```vue
<button
  :aria-pressed="isActive"
  @click="toggle"
  class="focus-visible:outline-2"
>
  <Icon /> <span class="sr-only">Filter by paid</span>
</button>
```

✓ Star rating keyboard support:
```vue
<div role="radiogroup" :aria-label="translate('Rating')">
  <button
    v-for="n in 5" :key="n"
    role="radio"
    :aria-checked="rating === n"
    :tabindex="rating === n ? 0 : -1"
    @click="rating = n"
    @keydown.left="rating = Math.max(1, rating - 1)"
    @keydown.right="rating = Math.min(5, rating + 1)"
  />
</div>
```

