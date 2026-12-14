---
name: coding-rules-vue-components
description: Active when editing .vue files, resources/admin/**/*.vue, Vue 3 components, ref/reactive/computed/watch/watchEffect, props, emits, v-model, Element Plus components, composables, or any frontend admin SPA code
---

# Vue Component Rules

## ALWAYS
Sync to props with `computed()` or `:model-value` + `@update:model-value` — NEVER copy props into a local `ref()` on mount
Two components must not own the same field at the same time — gate with `v-if` so only one is mounted
Every new component file is imported AND used in its parent page — verify with grep
`watch(modelValue, ...)`: the empty/falsy branch must reset to defaults — otherwise switching items shows stale data
Pass store config (e.g. weight unit, currency) into child components — don't fall back to hardcoded defaults
`setTimeout`/`setInterval`: store the return value, clear in `onBeforeUnmount`
Keyboard shortcuts (`mod+s`, etc.) — `unbind` on route leave / `onBeforeUnmount`
`watchEffect` callback that calls `stop()` — capture the stop fn outside the callback first
`window.fluent_cart_*_data` access: optional-chain or default `?? {}` before destructure
`.find().property` on dynamic data: use `?.property` — unknown values shouldn't crash the table
Frontend enum dropdowns (units, types) must offer the same options the backend accepts

## NEVER
Emit completion/done events (`whenXDone`, `@saved`, `@created`, `@deleted`) in `finally` — `finally` runs on both success AND failure; emit only in `.then`/the success branch. `finally` is for cleanup only (reset `loading`, clear timers).
Mutate props or parent-owned reactive objects before an API call — build a local snapshot for the payload and write it back to the prop only inside `.then()` after server confirmation. Pre-save mutation leaks unsaved state to the parent row if the request fails.
`innerHTML` / `v-html` with user-supplied or translatable strings — use `textContent` or template interpolation
Local internal state initialized only in `setup()` — emits stale value on blur
Edits commit ONLY on blur — `Enter`/keyboard save will capture pre-blur state
NaN guards that swallow cleared values — `''` and `null` must propagate
Reformat values on every keystroke — format on blur only
Number parser that accepts both `.` and `,` — locks pasted values into the wrong format
Edit `_FilterItem.vue` (or any shared component) without checking every consumer table
Filter component keeps `page` from previous query when navigating
`if=` instead of `v-if=` — div renders unconditionally
Drop concurrent saves — queue with `pendingSave` so latest state always reaches the server
Capture rollback snapshot AFTER mutating — capture BEFORE the mutation
Allow add/edit/delete actions while a save is in flight — disable mutating UI when `saving === true`
Use a shared mutable variable for rollback across rapid actions — pass per-request immutable snapshot
Optimistically select a newly-created item before the API confirms — wait for `.then`, rollback on `.catch`

## PATTERNS

✓ Sync via computed proxy:
```vue
<script setup>
const props = defineProps({ modelValue: Object });
const emit = defineEmits(['update:modelValue']);
const local = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});
</script>
```

✗ Detached local state:
```vue
<script setup>
const props = defineProps({ modelValue: Object });
const local = ref({ ...props.modelValue }); // loses sync when parent updates
</script>
```

✓ Watch with reset branch:
```js
watch(() => props.item, (newItem) => {
  if (newItem) {
    formData.value = { ...newItem };
  } else {
    formData.value = { name: '', description: '' }; // reset
  }
}, { immediate: true });
```

✓ Save guard with queue:
```js
let pending = null;
async function save(payload) {
  if (saving.value) { pending = payload; return; }
  saving.value = true;
  try {
    await api.save(payload);
  } finally {
    saving.value = false;
    if (pending) { const next = pending; pending = null; save(next); }
  }
}
```

✓ Cleanup timer:
```js
const id = setInterval(tick, 1000);
onBeforeUnmount(() => clearInterval(id));
```

