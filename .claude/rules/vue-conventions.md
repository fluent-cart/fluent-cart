# Vue / Admin Asset Conventions

## "Show the tab regardless, branch inside" — trace every gate layer, not just the JS one

An admin extension tab (Product Gallery `fluent_cart_product_gallery_tabs`, etc.) can be
hidden at three separate layers. Removing the gate at one layer does nothing if another
still short-circuits:

1. **PHP enqueue** — `app/Modules/FluentPlayer/FluentPlayerAdminAssets.php::enqueue()`
   returned early on `!FluentPlayerBridge::isActive()`, so the entry script never loaded.
2. **JS registration** — `registerFluentPlayerGalleryTab()` bailed on `!config?.active`.
3. **Component body** — the `v-if` inside the tab.

When the UX intent is "tab always visible, content depends on plugin state": gates 1 and 2
must be unconditional; only layer 3 branches on `config.active` / `config.installed`.
Before claiming a tab-visibility fix works, `wp eval 'do_action("fluent_cart/loading_app");
echo wp_script_is(HANDLE, "enqueued");'` with `--skip-plugins=<slug>` to prove the script
enqueues in the inactive state.

Incident: fixed layer 2, reported done; user still saw no tab because layer 1 was untouched.

## `BackgroundInstaller` — plugin identity is the basename, not the file name

`array_keys(get_plugins())` is a numeric list of basenames (`fluent-player/fluent-player.php`).
Check membership with `in_array($slug . '/' . $file, $list, true)`, never
`isset($list[$file])` — that was always false, so "installed but inactive → activate only"
never ran and every addon fell into the fresh-install path.
