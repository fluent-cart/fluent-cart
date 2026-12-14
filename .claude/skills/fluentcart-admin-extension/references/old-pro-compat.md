# Out-of-step versions

Two cases:
- **Old core, new plugin.** The plugin registers nothing and shows a "needs FluentCart x.y"
  notice (see [addon-guide.md](addon-guide.md#old-core)). This applies to every plugin.
- **Old plugin, new core** (below). This applies only when screens were moved out of core
  (workflow B). The old plugin still loads core's removed bundle. The examples use Pro; for an
  add-on target, replace "Pro" with the add-on.

# Old target plugin on new core

Sites update core and Pro separately. When core is updated first, the old Pro still loads core's
removed bundle. Each moved module needs all four parts below. Keep them for **two releases**,
then delete them together.

## 1. Fallback routes

- Core registers a `fluent_cart_routes` filter at priority 999. It fills the module's routes only
  when Pro registered none. Licensing example: `resources/admin/Modules/Licensing/legacyLicensingRoutes.js`.
- The fallback routes use the same `meta.permission` as the real ones (the read endpoints' slug).
- They render a screen like `LicensingUnavailable.vue`. Update and upsell cases use the
  `ProFeatureNotice` banner rather than an `el-alert`, so it matches the rest of FluentCart's
  upgrade prompts and carries the action button; the "module turned off" hint may stay an info
  alert:

  | Case | Screen |
  |---|---|
  | Pro older than the module's minimum, site admin | Pro banner with `button-text="Update FluentCart Pro"` and `button-url` set to `plugins.php?s=fluent-cart&plugin_status=all&fluent-cart-pro-check-update=<ts>` |
  | Old Pro, anyone else | Same banner, "Ask a site administrator to update FluentCart Pro", `:show-button="false"` |
  | No Pro | The normal Pro upsell banner |
  | Current Pro, module turned off | How to turn it on (admins), or "ask a site administrator" (others) |

- Set the minimum to the first Pro release that ships the module, and confirm the number at
  release time. Modules shipping in the same Pro release share that version.
- **Second module:** generalise `LicensingUnavailable.vue` into a `ModuleUnavailable` with
  `feature`, `placement` and minimum-version props, and keep one map of module → minimum Pro
  version instead of a constant per module. Add a `feature_lock_<module>` placement.

## 2. Embedded cards

- Core screens that embed the module's seam component keep the card when the record has module
  data but the component is missing. Render the same notice inside it:

  ```vue
  <Card v-if="order.licenses && canViewLicenses">
    <ExtensionComponent v-if="hasLicenseTable" name="license_table" …/>
    <LicensingUnavailable v-else/>
  </Card>
  ```

- Never hide the card silently. Admins would conclude the records don't exist; this was a
  blocking review finding.

## 3. Drop the old bundle request

- Add the module's old script handle to `ModuleImportMap::dropLegacyBundles()`. It dequeues the
  handle on `fluent_cart/loading_app` at `PHP_INT_MAX`, so the browser never requests the missing
  file.

## 4. Pro side

- Pro enqueues the new bundle only when `FLUENTCART_MODULE_API` is defined. On an older core it
  keeps calling `Vite::enqueueScript('<old handle>', '<module>/<entry>.js')`, because that core
  still ships the old bundle.

## Testing it

- **Unit:** core vitest covers each banner case, mocking `AppConfig` and `Permission`. Pro
  integration covers the enqueue gate and the old-core fallback.
- **Browser:** force Pro's enqueue down its old-core branch for a moment (change
  `FLUENTCART_MODULE_API < 1` to `< 99`, then revert and confirm `git diff` is empty). A Pro
  checkout on a branch from before the move also acts as an old Pro.
- **Missing assets:** if the fallback shows on an up-to-date Pro, check that
  `assets/modules/<module>.js` exists, then run `npm run build:modules`, before suspecting the code.
