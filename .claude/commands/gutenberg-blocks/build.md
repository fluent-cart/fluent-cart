# Build FluentCart Assets: $ARGUMENTS

You are running the FluentCart build pipeline and validating the output. Follow each step carefully.

## Step 0: Confirm with User

**IMPORTANT:** Before running any build command, ask the user:
- "Do you have `npm run dev` running? Should I proceed with the build?"
- If user has dev server running, they may need to stop it first

## Step 1: Determine Build Type

Check `$ARGUMENTS` for flags:

| Flag | Command | Description |
|---|---|---|
| (empty) | `npm run build` | Production build only |
| `--zip` | `npm run build:zip` | Build + create distribution ZIP |

## Step 2: Run Build

Execute the build from the project root `/Volumes/Projects/wp/wp-content/plugins/fluent-cart/`:

```bash
npm run build
# OR
npm run build:zip
```

Capture the full output. The build should complete within 2 minutes.

## Step 3: Validate Standard Build

Run these checks:

| # | Check | How to Verify |
|---|---|---|
| 1 | Build exit code is 0 | Check command return code |
| 2 | `assets/` directory has fresh files | Check modification timestamps |
| 3 | `config/vite_config.php` exists and is fresh | Check file exists and timestamp |
| 4 | No build errors in output | Scan for "error", "ERROR", "failed" |
| 5 | Block editor JSX files compiled | Check for block-related entries in `config/vite_config.php` |

### Verify key block assets exist:

```bash
# Check that vite manifest has block entries
grep -c "BlockEditor" config/vite_config.php
```

## Step 4: Validate ZIP Build (only with --zip)

If `--zip` flag was used, additionally check:

| # | Check | How to Verify |
|---|---|---|
| 1 | ZIP file exists at `builds/fluent-cart.zip` (or similar) | Check file exists |
| 2 | ZIP contains required dirs | `unzip -l` and check for `app/`, `assets/`, `boot/`, `config/` |
| 3 | ZIP excludes dev files | Verify NO `.git`, `node_modules`, `.claude`, `refs/`, `resources/` |
| 4 | ZIP contains main plugin file | Check for `fluent-cart.php` at root |

## Step 5: Report

```
## Build Report

### Command
`npm run build` (or `npm run build:zip`)

### Status: PASS / FAIL

### Checklist
| # | Check | Status |
|---|---|---|
| 1 | Build exit code 0 | PASS/FAIL |
| 2 | Assets directory fresh | PASS/FAIL |
| 3 | Vite config generated | PASS/FAIL |
| 4 | No build errors | PASS/FAIL |
| 5 | Block assets compiled | PASS/FAIL |

### Build Output (excerpt)
<first and last 20 lines of build output>

### Errors (if any)
<list errors here>

### Warnings (if any)
<list non-critical warnings>
```

## Important Reminders

- **NEVER run `npm run dev` or `npm run build` without asking the user first**
- The build process will switch Vite from DEVELOPMENT_MODE to PRODUCTION_MODE
- After building, the dev server (if running) will need to be restarted
- Build artifacts go to `assets/` — these should be committed for releases