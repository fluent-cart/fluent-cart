# Coding Rules — Core

Loaded when code is about to be produced. The specialized rule files under `.claude/skills/coding-rules/` do NOT auto-load — they are bare `.md` files, not `SKILL.md` skills, and `skills` is not a `settings.json` key, so nothing routes them. Read the ones your domain needs by path, using the map at the bottom of this file.

## When These Rules Apply

**Before writing** — When the next action will produce code in a domain, load the relevant file(s) FIRST, then write. About to edit a migration ⇒ read `migrations.md` before the first Edit/Write, not after. About to add a feature or fix a bug ⇒ read `intent.md` before any code lands.

**During writing** — `enforce-coding-rules.js` blocks mechanical slips at keystroke time (debug output, PHP 8 syntax, new TODOs, `--no-verify`, removed deprecation bridges, over-arg hooks, hook re-wiring, i18n placeholder/concat violations). Each block explains the fix. Don't pre-emptively enumerate these — write normally and let the hook catch a slip.

**Right after writing, before claiming done** — Run the `intent.md` verify reflex: was the user-visible outcome actually observed? Open the DB, refresh the page, re-trigger the bug. "Code looks right" is not "outcome observed."

**Skip these rules for:** read-only questions ("what does this do?"), exploratory discussion before any code, pure planning. Rules are for the moment of *producing* code. If no code is being produced, they are noise.

**NOT a pre-PR pass.** Loading the rules at PR time is too late — the bugs are already in the diff. Load before, enforce during, verify after — never queued up for the end.

Codebase invariants (cents, GMT, PHP 7.4, service-first, hook prefix, text domain) live in `CLAUDE.md` and are always in context — not repeated here.

## Universal "Always Do" List

Apply on EVERY change, regardless of domain:

**Serve the purpose** — code that compiles is not the same as code that does what the user asked. Restate the goal before writing; verify the user-visible outcome after. See `intent.md`.
**Match verb to operation** — edit/update ⇒ UPDATE existing row; create/add ⇒ INSERT; delete ⇒ DELETE; toggle ⇒ persist the flip. An "edit" button calling `create()` is the bug, not a stylistic choice.
**Trace removed lines** — `git diff | grep "^-"` for accidentally deleted `apply_filters`, `do_action`, public methods, hooks
**Reachability** — every new file is imported / required / registered somewhere; every new route has a handler in this PR
**Same-PR wiring** — don't ship a model param, route, or DOM hook whose consumer lives in a future PR
**API shape additive** — never remove or rename response keys
**Hook contract** — never reorder or remove hooks; arg counts must match `do_action`/`apply_filters` ↔ `add_action`/`add_filter`
**Hook re-wiring requires an interview** — Before moving `add_action`/`add_filter` to a different hook name, STOP. Present the options from `backward-compat.md → STOP AND INTERVIEW` and get a decision before writing any code. The enforcement hook will block the Edit — that is intentional. Do not attempt to work around it.
**Translation maps** — after adding or changing a JS string (admin Vue, checkout JS, block editor), run `npm run translate:all`. It writes the PHP maps in `app/Services/Translations/*-translation.php`; never hand-edit them.
**Long admin sentences** — an admin `translate()` string of 80+ characters goes in `reservedWords.json` as `"Area_Short_Words": "sentence"`, and the code calls `translate('Area_Short_Words')`. Keep keys short: the screen area (`Coupon`, `Tax`, `SubRpt`) plus 2-3 words, about 20 characters. The map writes `'Key' => __('sentence')`, so translators still see the sentence. The hook and `translate:lint` block a long literal.
**JS/PHP attribute contract** — Before writing a PHP form input renderer, read the JS file that consumes it. Every `data-*` attribute the JS queries (e.g. `input[data-b2b-required="yes"]`, `input[data-field]`) must be emitted by the PHP. The enforcement hook cannot catch this — verify manually before claiming done.

If a task spans multiple domains, read all relevant rule files BEFORE writing code — never after.

## Skill Map — Which File To Read When

All paths are relative to `.claude/skills/coding-rules/`. Nothing here loads
automatically — `Read` the file whose domain you are about to touch.

| Domain | File |
|---|---|
| PHP app structure, layer hierarchy (Controller/Resource/Service/Module/Model), class types, naming, DI | `php-structure.md` |
| Vue admin structure, `<script setup>`, `Rest`/`Notify`/`translate` utilities, component placement, reusability | `vue-structure.md` |
| React BlockEditor structure, `registerBlockType`, functional components, `wp.*` globals, shared components | `react-structure.md` |
| Migrations, schema, DDL, `addColumn`, `addIndex`, `dbDelta` | `migrations.md` |
| Eloquent models, `$fillable`, `$casts`, accessors, relations | `models.md` |
| Controllers, `applyScopes`, `sendSuccess/sendError`, FormRequest | `controllers.md` |
| Route registration, route meta permissions, `meta(['permissions'])` | `routes.md` |
| FormRequest `rules()`/`sanitize()`, file uploads, user input | `requests.md` |
| Raw SQL, `$wpdb`, ORM `where`/`with`/`paginate`, indexes | `database-queries.md` |
| `app/Services/**`, `api/Resource/**`, calculators, business logic | `services.md` |
| `.vue` files, refs, watchers, props, composables, Element Plus | `vue-components.md` |
| `fetch`/`axios`/`$ajax` from JS to backend | `frontend-fetch.md` |
| Gutenberg blocks (PHP + JSX) | `gutenberg-blocks.md` |
| SCSS, Tailwind, `!important`, color contrast | `css-styling.md` |
| ARIA, keyboard nav, focus-visible, dialog roles | `accessibility.md` |
| Name fields, addresses, billing/shipping, customer profile | `name-address.md` |
| `wp_handle_upload`, media library, MIME, finfo | `file-uploads.md` |
| Removing/renaming/refactoring across files (cross-cutting) | `backward-compat.md` |
| Wiring frontend ↔ route ↔ controller ↔ service ↔ DB | `traceability.md` |
| Adding a feature, fixing a bug, refactoring user-visible behavior | `intent.md` |
| `apply_filters`, `do_action`, `add_filter`, `add_action`, hook naming | `hooks-filters.md` |
| Payment gateways (free/pro/third-party), charge/intent/subscription/session creation on a remote gateway, duplicate-charge prevention | `../implement-fluent-cart-payment/SKILL.md` (Build mode, then `IDEMPOTENCY.md`) |
