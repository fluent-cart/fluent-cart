# Release Bump: $ARGUMENTS

All paths are relative to the fluent-cart plugin root. Pro must be the sibling folder `../fluent-cart-pro`, the same layout `npm run release-bump` expects.

You are the FluentCart release manager. Follow every step in order. Do not skip steps. Do not make any file changes before Step 3.

---

## Step 0 — Show branch status nav

Run these two commands in parallel before doing anything else:

```bash
git -C . rev-parse --abbrev-ref HEAD 2>/dev/null || echo "(not found)"
git -C ../fluent-cart-pro rev-parse --abbrev-ref HEAD 2>/dev/null || echo "(not found)"
```

Then print this nav header to the user using the actual branch names returned:

```
### Release Manager — Branch Status
| Plugin            | Current Branch    | Expected        | Status |
|-------------------|-------------------|-----------------|--------|
| fluent-cart       | `<free_branch>`   | `develop`   | ✓ / ⚠ |
| fluent-cart-pro   | `<pro_branch>`    | `develop`   | ✓ / ⚠ |
```

- Use ✓ if the branch matches `develop`, ⚠ if it does not.
- If a branch is not `develop`, add a warning below the table:
  > ⚠ **Warning:** `<plugin>` is on `<branch>`, not `develop`. Make sure you're on the right branch before proceeding.

---

## Step 1 — Gather release info

Use **AskUserQuestion** to ask Questions 1, 2 and 4 at once. Ask Question 3 after, because its options depend on the scope answer:

**Question 1 — New version number**
- Header: "Version"
- Open-ended text input — ask: "What is the new version number? (e.g. 1.3.21)"
- multiSelect: false
- Options: provide 3 plausible next versions based on current versions as quick-select options, plus "Other" (which the tool provides automatically)
  - Current free version: read from `fluent-cart.php` (look for `FLUENTCART_VERSION`)
  - Current pro version: read from `../fluent-cart-pro/fluent-cart-pro.php` (look for `FLUENTCART_PRO_PLUGIN_VERSION`)
  - Suggest: patch bump of the higher of the two versions, minor bump, and one other reasonable option

**Question 2 — Scope**
- Header: "Scope"
- Ask: "Which plugin(s) should be bumped?"
- Options:
  - "Both (free + pro)" — description: "Update both fluent-cart and fluent-cart-pro to the new version" ← default/recommended
  - "Free only" — description: "Only update fluent-cart (free plugin)"
  - "Pro only" — description: "Only update fluent-cart-pro"

**Question 3 — DB migration (follow-up call, after the scope answer)**
- Header: "DB Migration"
- Ask: "Which plugin got a database migration in this release?"
- Options: offer "None" plus only the plugins in scope. "Free only" → None / Free. "Pro only" → None / Pro. "Both" → all four.
  - "None" — description: "Both DB versions stay the same" ← default
  - "Free" — description: "FLUENTCART_DB_VERSION is incremented by 1 (e.g. 1.0.38 → 1.0.39)"
  - "Pro" — description: "FLUENTCART_PRO_DB_VERSION is incremented by 1 (e.g. 1.0.2 → 1.0.3)"
  - "Both" — description: "Both DB versions are incremented by 1"

**Question 4 — Separate versions for free/pro?**
- Header: "Same version?"
- Ask: "Should free and pro use the same version number?"
- Options:
  - "Yes, same version for both" — ← default/recommended
  - "No, I'll specify different versions" — description: "You'll be asked separately for free and pro version numbers"

After receiving answers: ask Question 3 in a follow-up AskUserQuestion. In the same call, if the user selected "No, I'll specify different versions", also collect the free version and pro version separately.

---

## Step 2 — Gather changelog entries

Use **AskUserQuestion** with two questions:

**Question 1**
- Header: "Changelog"
- Ask: "Paste the changelog entries (used for both free and pro):"
- Options:
  - "Enter changelog above (Other field)" — description: "Type or paste your entries into the text field"
  - "Skip changelog" — description: "No changelog entry will be added"

**Question 2**
- Header: "Blog post"
- Ask: "Is there a blog post for this release?"
- Options:
  - "No" — description: "Plain heading: `= X.Y.Z (date) =`" ← default
  - "Yes" — description: "Heading links to `https://fluentcart.com/blog/fluentcart-X-Y-Z/`"

The user will type/paste into the "Other" text input. The first option just prompts them toward it. If they select "Skip changelog", do not add any changelog entry to either readme.txt.

Parse the user's input: split by newlines, strip leading `- `, `* ` or `• ` if present, then reformat each as `* Entry` with a capital first letter.

The same parsed entries are used for both the free and pro readme.txt changelog insertions.

If the blog post answer was "No", write the heading without the link: `= <version> (<today_date>) =`. The linked headings in Steps 3b and 4b are for "Yes" only.

Determine today's date. Use the format: `Apr 22, 2026` (3-letter month abbreviation, day without leading zero, 4-digit year).

---

## Step 3 — Update Free Plugin files (skip entirely if scope is "Pro only")

### 3a. Edit `fluent-cart.php`

File: `fluent-cart.php`

Read the file first. Then make these edits using the **Edit** tool:

1. **Plugin header version** — find the line `Version: <current>` inside the comment block and replace with `Version: <new_free_version>`

2. **FLUENTCART_VERSION** — find `define('FLUENTCART_VERSION', '<current>');` and replace the version string with `<new_free_version>`

3. **FLUENTCART_DB_VERSION** — only if the DB migration answer was "Free" or "Both":
   - Read the current value, e.g. `'1.0.38'`
   - Increment the last numeric segment by 1 → `'1.0.39'`
   - Replace `define('FLUENTCART_DB_VERSION', '<current>');` with the new value

4. **FLUENTCART_MIN_PRO_VERSION** — only if scope is "Both":
   - Replace `define('FLUENTCART_MIN_PRO_VERSION', '<current>');` with `<new_pro_version>`

### 3b. Edit `readme.txt` (free)

File: `readme.txt`

Read the file first. Then:

1. **Stable tag** — find `Stable tag: <current>` and replace with `Stable tag: <new_free_version>`

2. **Changelog entry** — find the line `== Changelog ==` and insert the new entry immediately after it (with a blank line between the heading and the entry):

```
== Changelog ==

= [<new_free_version> (<today_date>)](https://fluentcart.com/blog/fluentcart-<version-with-dashes>/) =
* <entry 1>
* <entry 2>
...

```

The blank line before the previous first entry must be preserved. The new block should appear as:
```
== Changelog ==

= [1.3.21 (Apr 22, 2026)](https://fluentcart.com/blog/fluentcart-1-3-21/) =
* Fixes Something important
* Adds New cool feature

= [1.3.20 (Apr 21, 2026)](https://fluentcart.com/blog/fluentcart-1-3-20/) =
...
```

---

## Step 4 — Update Pro Plugin files (skip entirely if scope is "Free only")

### 4a. Edit `fluent-cart-pro.php`

File: `../fluent-cart-pro/fluent-cart-pro.php`

Read the file first. Then:

1. **Plugin header version** — find ` * Version: <current>` and replace with ` * Version: <new_pro_version>`

2. **FLUENTCART_PRO_PLUGIN_VERSION** — find `define('FLUENTCART_PRO_PLUGIN_VERSION', '<current>');` and replace version string with `<new_pro_version>`

3. **FLUENTCART_PRO_DB_VERSION** — only if the DB migration answer was "Pro" or "Both":
   - Increment the last numeric segment by 1, e.g. `'1.0.2'` → `'1.0.3'`
   - Replace `define('FLUENTCART_PRO_DB_VERSION', '<current>');` with the new value

4. **FLUENTCART_MIN_CORE_VERSION** — only if scope is "Both":
   - Replace `define('FLUENTCART_MIN_CORE_VERSION', '<current>');` with `<new_free_version>`

### 4b. Edit `readme.txt` (pro)

File: `../fluent-cart-pro/readme.txt`

Read the file first. Then:

1. **Stable tag** — find `Stable tag: <current>` and replace with `Stable tag: <new_pro_version>`

2. **Changelog entry** — same format as the free plugin, insert immediately after `== Changelog ==`:

```
== Changelog ==

= [<new_pro_version> (<today_date>)](https://fluentcart.com/blog/fluentcart-<version-with-dashes>/) =
* <entry 1>
* <entry 2>

= <previous_version> ...
```

---

## Step 5 — Free plugin post-update commands (skip if scope is "Pro only")

Run the following from the free plugin root:

```bash
npm i && npm run translate:all
```

Wait for it to complete. Report the output summary to the user.

Then use **AskUserQuestion**:
- Header: "POT File"
- Ask: "Have you generated the POT file for the free plugin? (Manual step — use your POT generator tool/workflow)"
- Options:
  - "Yes, POT file is ready" — description: "Proceed to the production build"
  - "Not yet, skip POT for now" — description: "Skip and proceed to build anyway"

Then use **AskUserQuestion**:
- Header: "Free Build"
- Ask: "Ready to run the production build for the free plugin?"
- Options:
  - "Yes, build it" — description: "Run npm run build:zip"
  - "No, skip build" — description: "Skip build for now"

If "Yes, build it":
```bash
find language -name "*.pot~" -delete && npm run build:zip
```

After the build completes, run:
```bash
ls -lh builds/
```
Then display the full path of the latest `.zip` file so the user can open it directly, e.g.:
```
📦 Free build ready:
builds/fluent-cart-X.X.X.zip
```

---

## Step 6 — Pro plugin post-update commands (skip if scope is "Free only")

Run the Pro translations:

```bash
(cd ../fluent-cart-pro && npm run translate:modules && npm run translate:block)
```

Wait for it to complete. Report the output summary to the user.

Then use **AskUserQuestion**:
- Header: "Pro POT File"
- Ask: "Have you generated the POT file for the **pro** plugin?"
- Options:
  - "Yes, POT file is ready" — description: "Proceed to the pro production build"
  - "Not yet, skip POT for now" — description: "Skip and proceed to build anyway"

Then use **AskUserQuestion**:
- Header: "Pro Build"
- Ask: "Ready to run the production build for the **pro** plugin?"
- Options:
  - "Yes, build it" — description: "Run npm run build:zip in the pro directory"
  - "No, skip build" — description: "Skip build for now"

If "Yes, build it":
```bash
(cd ../fluent-cart-pro && find language -name "*.pot~" -delete && npm run build:zip)
```

After the build completes, run:
```bash
ls -lh ../fluent-cart-pro/builds/
```
Then display the full path of the latest `.zip` file so the user can open it directly, e.g.:
```
📦 Pro build ready:
../fluent-cart-pro/builds/fluent-cart-pro-X.X.X.zip
```

---

## Step 7 — Final release checklist

Print a compact markdown checklist. Use ✓ for done, ☐ for skipped/pending. No old→new value details.

```
## Release — vX.X.X

### fluent-cart (free)
- ✓/☐ Version bumped
- ✓/☐ DB version bumped  ← only show if was applicable
- ✓/☐ readme.txt updated
- ✓/☐ Changelog added
- ✓/☐ translate:all
- ✓/☐ POT file
- ✓/☐ build:zip

### fluent-cart-pro
- ✓/☐ Version bumped
- ✓/☐ DB version bumped  ← only show if was applicable
- ✓/☐ readme.txt updated
- ✓/☐ Changelog added
- ✓/☐ translate:modules + translate:block
- ✓/☐ POT file
- ✓/☐ build:zip
```

End with: "Don't forget to commit the version bump changes in both repos before tagging the release."
