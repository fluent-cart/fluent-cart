# Dev Tools

## ./wpf CLI

CLI toolkit for development. Run `./wpf` from the plugin root to see available commands.

```bash
chmod 700 ./wpf
./wpf init          # Install dev dependencies
./wpf               # List commands
```

---

## Codex Launchers

Shared Codex helper scripts live in `dev/bin/`.

```bash
dev/bin/codex --version
dev/bin/codex-with-gh-auth --version
```

`dev/bin/codex` prefers a GitHub-authenticated launch when `gh` is available, but falls back to plain `codex` if GitHub auth is unavailable. `dev/bin/codex-with-gh-auth` is the strict variant and requires a valid `gh` session in the current shell.

---

## Tests

Tests live in `tests/`, not in `dev/`. `tests/README.md` lists each module, the command that runs it, its one-time setup, and where a new test goes.

---

## Quality Gate (pre-push hook)

Every push runs PHPStan and PHPCS locally before the refs are sent to GitHub. If either check fails the push is rejected. This is a **local** gate — it runs on your machine, not in CI.

### One-time setup (per clone)

```bash
cp dev/hooks/pre-push .git/hooks/pre-push && chmod +x .git/hooks/pre-push
```

That's it. The hook is now active for every `git push` in this clone.

### What runs

| Check | Tool | Config | What it catches |
|-------|------|--------|-----------------|
| Static analysis | PHPStan 1.x, level 2 | `dev/phpstan.neon` | Type errors, undefined methods, wrong return types |
| PHP compatibility | PHPCS + PHPCompatibility | `dev/phpcs.xml` | Code that breaks on PHP 7.4–8.4 |

Both tools are invoked via `composer phpstan` / `composer phpcs` from the `dev/` directory, so the exact commands stay in `dev/composer.json` and the hook never hard-codes paths.

### Baseline

PHPStan runs against a **baseline** (`dev/phpstan-baseline.neon`). The baseline captures every error that existed when the gate was first set up (2,442 of them across the legacy codebase). Those errors are ignored by the gate — only **new errors you introduce** will fail the push.

Over time, as files are cleaned up, entries are removed from the baseline manually. Never add new errors to the baseline to make a push green — fix the code instead.

### Running checks manually

```bash
# From dev/ directory
cd dev

composer phpstan   # static analysis — shows errors + [OK] / [ERROR]
composer phpcs     # PHP compat — shows violations or silent pass
```

When the IDE modal clips the hook output and you can't see why it failed:

```bash
cat .phpstan-last-run.log   # full PHPStan output from the last hook run
```

### What the hook does, step by step

1. Prepends `/opt/homebrew/bin:/usr/local/bin` to `PATH` so IDE-launched git finds the same `php`/`composer` as your terminal.
2. Checks `dev/vendor/` exists — exits with an install reminder if not.
3. Runs `composer phpstan` from `dev/`, captures output to `.phpstan-last-run.log`, and prints it.
4. Exits 1 (blocks push) if PHPStan exit code ≠ 0.
5. Runs `composer phpcs` from `dev/`.
6. Exits 1 (blocks push) if PHPCS exit code ≠ 0.
7. Chains into your global pre-push hook if `core.globalHooksPath` is set.

### Emergency bypass

If you need to push despite a known failure (e.g., mid-refactor WIP branch), document why and use:

```bash
git push --no-verify
```

Never use `--no-verify` to silently skip a check you haven't read. The intent is: read the errors, decide they're acceptable for this push, and write a note in the PR.

### Files involved

```
dev/
├── hooks/
│   └── pre-push              # Committed hook script — source of truth
├── phpstan.neon              # PHPStan config (level, excludes, baseline include)
├── phpstan-baseline.neon     # Generated baseline — 2,442 pre-existing errors
├── phpcs.xml                 # PHPCS config (PHP 7.4–8.4 compat)
├── composer.json             # Defines `phpstan` and `phpcs` composer scripts
└── wp-admin/includes/        # Empty PHP stubs so top-level require_once ABSPATH
    ├── upgrade.php           # calls in vendor code don't crash PHPStan
    ├── plugin-install.php
    └── ...

.git/hooks/pre-push           # Installed copy (not committed, local only)
.phpstan-last-run.log         # Written on every hook run — inspect after failures
```

### Troubleshooting

| Problem | Fix |
|---------|-----|
| Hook doesn't run | Check `ls -la .git/hooks/pre-push` — must be executable. Re-run the install command. |
| `composer: command not found` in hook | PATH issue — Homebrew prepend is in the hook, but if you installed composer globally elsewhere add its path to the `export PATH` line in `dev/hooks/pre-push`. |
| Push fails but `composer phpstan` passes in terminal | File was in an unsaved/intermediate state when the IDE pushed. Check `.phpstan-last-run.log` for the exact error. |
| New legitimate error you can't fix right now | Fix it. If truly blocked, use `--no-verify` and note it in the PR. Don't add it to the baseline. |
| Baseline is out of date after a big cleanup | Re-generate: `cd dev && composer phpstan -- --generate-baseline=phpstan-baseline.neon` |
