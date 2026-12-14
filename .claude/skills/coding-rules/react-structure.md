# React (Gutenberg Block Editor) Structure

## File Organization

```
resources/admin/BlockEditor/
  ReactSupport.js              — global React setup
  BlockEditorTranslator.js     — blocktranslate() i18n function
  Icons.jsx                    — all SVG icons (always import from here)
  Components/                  — shared components (check before writing new UI)
  {BlockName}/
    {BlockName}BlockEditor.jsx — registerBlockType entry point
    Components/
      InspectorSettings.jsx    — inspector panel (always a separate file)
```

## Authoring Rules

- Functional components only — `ErrorBoundary` is the sole class component exception; do not add more
- Wrap any async/data-driven JSX in `<ErrorBoundary>`
- `registerBlockType` with `apiVersion: 3` and `save: () => null` always (server-side rendering)
- All WordPress deps from `wp.*` globals — never `import @wordpress/*` inside block JSX files
- Global block data: `window.fluent_cart_{block_name}_data`; REST vars: `window['fluentCartRestVars'].rest`
- i18n: `blocktranslate('string')` from `@/BlockEditor/BlockEditorTranslator`
- Icons: always import from `@/BlockEditor/Icons` — never inline SVG

## Inspector Controls

Structure must follow: `InspectorControls > .fct-inspector-control-wrap > .fct-inspector-control-group > .fct-inspector-control-body > EditorPanel > EditorPanelRow > WP component`

Always split inspector settings into a separate `Components/InspectorSettings.jsx` file.

## Shared Components — Check Before Writing New UI

| Component | Use for |
|---|---|
| `ErrorBoundary` | Wrap async/data-driven JSX |
| `EditorPanel` | Inspector section container |
| `EditorPanelRow` | Row inside an inspector panel |
| `ServerSidePreview` | Iframe preview (server-rendered block output) |
| `CustomSelect` | Multi/single-select with search |
| `SearchableSelect` | Single-select with search + debounce |
| `ColorPickerField` | Color picker with clear button |
| `Input` | Text input with optional search icon |
| `Empty` | Empty state display |
| `BlockEditorControl` | Panel wrapper with `initialOpen` |

## Hooks

- Detect parent context: `useSelect` + `getBlockParents` + `getBlockName` from `blockEditorStore`
- Clean up event listeners: return removal function from `useEffect`
- Debounce expensive updates with `useCallback` + `setTimeout` ref pattern
- Memoize heavy computed values with `useMemo`

## Naming

- Block editor file: `{Name}BlockEditor.jsx`
- Shared component: PascalCase `.jsx`
- CSS classes: `fct-` prefix (`.fct-inspector-control-wrap`)
- Block attributes: snake_case keys matching PHP (`product_id`, `query_type`)
