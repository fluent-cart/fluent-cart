---
name: fluentcart-addon-updater
description: Add FluentCart's self-hosted plugin updater to a FluentCart add-on plugin, AND list the add-on in the FluentCart addons installer. Use whenever the user wants to wire up automatic updates / "Check Update" / license-gated updates for an add-on (free or pro) served from the fluentcart.com Addon Assets store, or to make an add-on installable from the FluentCart → Addons screen. Asks up front whether the plugin requires FluentCart Pro (license-gated) or is free (no license). Ships the canonical Updater.php stub, the initUpdater() bootstrap, and the Pro installer-entry stub.
user-invocable: true
argument-hint: [plugin-folder-slug]
allowed-tools: Bash, Read, Glob, Grep, Edit, Write, AskUserQuestion
---

# FluentCart Plugin Updater

Two things, done together for every add-on:
1. **Wire the self-hosted updater** — version checks + packages from the
   FluentCart store (`fluentcart.com`) via the **Addon Assets** flow (Steps 1–6).
2. **List the add-on in the installer** — register it in the Pro `plugin_addons`
   filter so it appears (and installs) on the FluentCart → Addons screen (Step 6).

This is the same setup shipped in `fluent-cart-customer-rights` (free) and
`fluent-cart-page-history` (pro).

There is **one** `Updater` class. It handles both cases; the only difference is
the `is_free` config flag and the plugin's own dependency check:

| | Free add-on | Pro add-on |
|---|---|---|
| `is_free` config | `true` | omitted (defaults `false`) |
| License read from FluentCart Pro | never | yes (auto-detected from `__fluent-cart-pro_sl_info`) |
| "Activate License" admin notice | never shown | shown when license invalid |
| Store asset `verify_license` | `false` | `true` |
| Dependency required | FluentCart (free) | FluentCart **Pro** |

Reference implementations (read these if anything below is ambiguous):
- Free: `../../../../fluent-cart-customer-rights/` (`includes/PluginManager/Updater.php`, `initUpdater()` in the main file)
- Pro:  `../../../../fluent-cart-page-history/` (same layout, no `is_free`)

## Instructions — follow in order

### Step 1: Locate the target plugin

- If the user passed a folder slug as an argument, target
  `wp-content/plugins/<slug>/`.
- Otherwise ask which plugin, or infer from the file the user has open / the
  current working directory. Confirm the plugin folder before writing anything.

Read the plugin's **main file** (the one with the `Plugin Name:` header) and note:
- Namespace root of the plugin's classes (e.g. `FluentCartCustomerRights`,
  `FluentCartPageHistory`). Grep for `namespace ` in `app/` if unsure. For
  bootstrap/DI plugins (e.g. divi-blocks) check `boot/app.php` / `composer.json`.
- The `*_PLUGIN_PATH`, `*_PLUGIN_FILE_PATH` (or `__FILE__`), and `*_VERSION`
  constants already defined in the header.
- Where the plugin boots — a `onPluginsLoaded()` static method, or a
  `plugins_loaded` closure, or a `boot/app.php` bootstrap.

If the plugin **already** has `includes/PluginManager/Updater.php`, stop and ask
whether to overwrite/upgrade it (e.g. to add `is_free` support) rather than
duplicating.

### Step 2: Ask free vs. pro (REQUIRED)

Always confirm before writing code. Use `AskUserQuestion`:

> **Does this plugin require FluentCart Pro (license-gated updates), or is it free?**
> - **Free** — updates served without a license; no "Activate License" notice.
> - **Pro** — reads the FluentCart Pro license, shows an activation notice when invalid.

Skip the question only if the plugin's header already makes it unambiguous
(`Requires Plugins: fluent-cart-pro` or a `FLUENTCART_PRO_PLUGIN_VERSION`
dependency check ⇒ pro; `Requires Plugins: fluent-cart` ⇒ free) **and** you state
your inference to the user before proceeding.

### Step 3: Gather the config values

Determine each of these (ask the user for anything you cannot derive):

| Placeholder | Value | How to find it |
|---|---|---|
| `{{NAMESPACE_ROOT}}` | Plugin class namespace root | grep `namespace ` in `app/` |
| `{{TEXT_DOMAIN}}` | Text domain | `Text Domain:` header |
| `{{PLUGIN_SLUG}}` | Plugin folder slug | the directory name (also the `s=` search + check-update query arg) |
| `{{ADDON_SLUG}}` | Addon Assets slug on the store | **must match the slug configured in the store's Addon Assets settings** — usually equals the folder slug; confirm with the user |
| `{{PATH_CONST}}` | Plugin path constant | header `define(...)` |
| `{{FILE_CONST}}` | Plugin file-path constant or `__FILE__` | header `define(...)` |
| `{{VERSION_CONST}}` | Version constant | header `define(...)` |
| `{{PLUGIN_TITLE}}` | Human display name | `Plugin Name:` header |
| `{{PARENT_PRODUCT_ID}}` | FluentCart parent product ID on the store | **always `21480`** — the parent product every current FluentCart add-on (free *and* pro) attaches to. For **pro** add-ons this is also the product the license is validated against. Use `21480` as the default; only override if the user explicitly gives a different ID. |

### Step 4: Write the Updater class

Copy `stubs/Updater.php.stub` to `<plugin>/includes/PluginManager/Updater.php`
and replace every `{{...}}`:
- `{{NAMESPACE_ROOT}}` → namespace root (the stub appends `\PluginManager`)
- `{{TEXT_DOMAIN}}` → text domain (appears in several `__()` / `esc_html__()` calls)
- `{{PLUGIN_SLUG}}` → folder slug (the `-check-update` query arg + `s=` redirect)

**PSR-4 / autoloaded plugins** (e.g. divi-blocks, which autoloads
`FluentCartDiviBlocks\App\` → `app/`): do NOT add an `includes/` dir or a manual
`require_once`. Place the class at its autoloaded path (e.g.
`app/Services/PluginManager/Updater.php`) and set `{{NAMESPACE_ROOT}}` so the
resulting namespace matches that path (e.g. `FluentCartDiviBlocks\App\Services`,
yielding `...\App\Services\PluginManager`). Then skip the `require_once` line in
Step 5 — the autoloader resolves the class.

Also create silence stubs so the directories don't leak a listing:
- `<plugin>/includes/index.php`
- `<plugin>/includes/PluginManager/index.php`

Each contains exactly:
```php
<?php
// Silence is golden.
```

### Step 5: Wire up `initUpdater()`

Insert the method from `stubs/init-updater.php.stub` into the plugin's main
class and replace the placeholders. For `{{IS_FREE_CONFIG}}`:
- **Free** → `                'is_free'           => true,\n`
- **Pro**  → empty string (remove the line entirely)

Then **call `initUpdater()` unconditionally, before any dependency bail-out**, in
the plugin's boot path. Both references call it as the first line of
`onPluginsLoaded()`:

```php
public static function onPluginsLoaded()
{
    (new static())->initUpdater();   // <-- runs even if the parent plugin is inactive

    if (!static::checkDependencies()) {   // pro: FLUENTCART_PRO_PLUGIN_VERSION; free: FLUENTCART_PLUGIN_PATH
        return;
    }

    (new static())->boot();
}
```

For a bootstrap/DI plugin with no such class, register the updater on
`plugins_loaded` (priority ~9, before the main boot) in `boot/app.php` or the
main file — still unconditionally.

> **Why unconditional:** if `initUpdater()` sat behind the dependency check, a
> user whose license/parent plugin lapsed would silently stop receiving updates
> **and** never see the "Activate License" notice telling them why.

### Step 6: List the add-on in the Pro installer (REQUIRED)

Wiring the updater only lets an **already-installed** plugin update itself. To let
users **install** the add-on from **FluentCart → Addons**, register it in the Pro
`plugin_addons` filter.

Edit `wp-content/plugins/fluent-cart-pro/app/Hooks/filters.php` and add an entry
inside the existing `add_filter('fluent_cart/module_settings/plugin_addons', ...)`
callback (place it next to the sibling entries — `fluent-cart-page-history`,
`fluent-cart-customer-rights`, etc.). Use `stubs/pro-addon-entry.php.stub` and
replace:

| Placeholder | Value |
|---|---|
| `{{PLUGIN_SLUG}}` | add-on slug (array key + `plugin_slug`), e.g. `fluent-cart-divi-modules` |
| `{{PLUGIN_TITLE}}` | display name |
| `{{PLUGIN_DESCRIPTION}}` | one-line description |
| `{{LOGO_PATH}}` | core asset path for `Vite::getAssetUrl(...)`, e.g. `images/divi/black.svg` (add a `dark_logo` line too if a dark variant exists) |
| `{{PLUGIN_FILE_BASENAME}}` | `<folder>/<main-file>.php`, e.g. `fluent-cart-divi-modules/fluent-cart-divi-modules.php` |
| `{{SOURCE_LINK}}` | **Free** → `https://addons-cdn.fluentcart.com/{{PLUGIN_SLUG}}.zip` · **Pro** → `https://fluentcart.com/?fluent-cart=get_license_version` |
| `{{LICENSE_ENABLED}}` | **Free** → `false` · **Pro** → `true` (must match the updater's free/pro mode) |

`parent_product_id` is baked into the stub as `21480` (same value as the updater).

**Important — visibility:** this filter runs **only when FluentCart Pro is
active**. A **free** add-on that must also be installable by non-Pro users needs
an equivalent entry in the **core** registry too — `wp-content/plugins/fluent-cart/app/Http/Controllers/ModuleSettingsController.php`
(the `$addons` array). For Pro users the two entries dedupe by `plugin_slug`
(the Pro filter runs at priority 20 and wins), so keep them consistent. If the
user only wants Pro-screen availability, the core entry can be skipped.

Verify: `php -l fluent-cart-pro/app/Hooks/filters.php`.

### Step 7: Verify

- `php -l` the new `Updater.php` and the edited main file — no parse errors.
- Confirm no `{{...}}` placeholders remain: `grep -rn "{{" <plugin>/includes <plugin>/<main>.php`.
- Confirm the namespace in `Updater.php` matches the `new \...\PluginManager\Updater(` call.
- Confirm `addon_slug` and `parent_product_id` are the real store values (these
  are the two most common misconfigurations — a wrong `addon_slug` makes the
  store return the parent product's data and the updater rejects it).
- Remind the user that live update delivery also requires the matching **Addon
  Asset** entry (slug + uploaded zip, `verify_license` off for free / on for pro)
  on the fluentcart.com store — the plugin side is only half of it.

## PHP 7.4 constraints

The stub is already 7.4-safe (`??`, no `?->`, no `match`, no enums). Keep it that
way if you hand-edit.
