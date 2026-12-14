# Runtime setup

`scripts/runtime.py` builds the two isolated runtimes, one for the target and one for the baseline, from fresh source exports and one snapshot of the developer's WordPress database. Run it from the skill directory. Every subcommand prints JSON.

## Prerequisites

Docker with Compose, git, python3, node with pnpm, WP-CLI, and a headless browser: the runner's own browser tool, or Playwright with its Chromium already installed. The script checks the commands it calls and exits with a message naming what is missing. It installs nothing on the host.

## Order

1. `python3 scripts/runtime.py init [options]` starts the clock, pins both repositories, resolves the dev site and the baseline, and creates the run folder.
   - Exit 0 prints the run folder and the setup command.
   - Exit 2 prints `questions`, each with the option that answers it. Ask the user, then rerun `init` with the answers. The same run folder is reused.
   - Options: `--free`, `--pro`, `--free-alone`, `--site`, `--out`, `--to-ref`, `--pro-to-ref`, `--from-ref`, `--pro-from-ref`.
   - Automatic resolution uses the target readme's Stable tag. Confirm that candidate with the publisher before setup. If the last published version differs, pass its exact ref explicitly and record the publisher evidence. Explicit refs select source builds, so verify the published package separately before claiming released-artifact equivalence.
   - Pass `--pro-from-ref` with the independently resolved Pro release ref. Without it, the helper tries Free's release tag in Pro. The Pro runtime is always a source build. A matching version string alone does not establish equivalence with the published package.
2. `python3 scripts/runtime.py setup --run RUN` runs the stages below and ends with status `frozen`. A failed stage prints its error and log path. Rerunning `setup` resumes from the first unfinished stage.
3. During the review, use `sql`, `wp`, and `rollback` against either side, and `phase NAME start|end` around each review phase.
4. `python3 scripts/runtime.py timing --run RUN` prints the `timing` object for the report input, including `remove_with`, the removal command. The renderer fills `finished_at` with the render moment when it is absent. The renderer prints `wall_seconds` for the hand-off message; the report page shows no timing.
5. `python3 scripts/runtime.py down --run RUN` removes this run's containers, volumes, and networks, and lists anything left behind under `remaining`.

## Setup stages

| Stage | Result |
| --- | --- |
| snapshot | `wp db export --single-transaction --quick` of the dev site into `runtime/snapshot/source.sql` (mode 0600, inside the owner-only `runtime/`). Records size, sha256, server version, SQL mode, time zones, table prefix, dump header, WordPress version, and the PHP version of the host's WP-CLI. It only reads the dev database. |
| target-build | Exports the pinned Free and Pro commits to `runtime/target/` and builds each with its lockfile's package manager. |
| baseline-build | Release baseline: downloads Free from wordpress.org, verifies every file against the published checksums, and builds Pro from the resolved Pro ref. Commit baseline: exports and builds both. Output goes to `runtime/baseline/`. |
| database | Starts one database server with the snapshot's family and version, drops and recreates `fc_target` and `fc_baseline`, clones the dump into them, and creates the read-only user if it is missing. |
| wordpress | Starts one WordPress per side from the official `wordpress:<version>-php<minor>-apache` image that matches the snapshot's WordPress and PHP versions, with its gateway, waits for `wp-login.php`, and runs `wp core update-db` when the stored version is older than the code. |
| admins | Creates the audit admin on each clone with a generated password. |
| browser-check | Logs in headlessly, saves a storage state, and loads the Overview report with Pro active and Free-only. Screenshots go to `runtime/browser/`. |
| freeze | Records per-side facts, asset manifests, and image digests in `runtime/environment.json`. |

The builds and the snapshot run in parallel. Each stage logs to `runtime/logs/<stage>.log` and records its start and end as a `setup: <stage>` phase.

## Measure investigation time

Use `phase --run RUN OWNER:ACTIVITY start|end` around source review, controls and fixtures, target execution, baseline comparison, browser work, challenge, and report production. Use `OWNER:wait-REASON` or `OWNER:rework-REASON` for delays and repeated work. Keep a short cause beside the timing in the coverage record.

Report elapsed wall time from the first setup activity through final rendering. Report owner effort separately because phases can overlap. If work began before `init`, record that preparation time separately. Never infer a precise bottleneck split from file modification times.

Reuse the frozen runtime, authenticated browser state, existing dependency caches, and reusable report template throughout the run. Batch read-only requests. Keep write fixtures isolated. Optimize repeated discovery and evidence formatting before reducing the independent controls or baseline comparisons.

## Run folder

- `runtime/environment.json`: URLs, compose project, source identities, snapshot digest, clone names, runtime facts, asset manifests, image digests, browser checks, and the list of writes made to the clones. Cite it as the runtime identity in every capture.
- `runtime/credentials.json` (mode 0600): database and admin passwords. Pass the path to tools that need it. Never print its contents.
- `runtime/browser/<side>.json` (mode 0600): saved login state for a browser context.
- `runtime/run.json`: stage status and timing.

## Isolation

- Source comes from the pinned commits through `git read-tree` and `git checkout-index` into a temporary index. Uncommitted files are recorded and left out. `git archive` is not used, because Free's `export-ignore` drops `resources/` and `package.json`.
- Pro's build reads Free's sources as a sibling folder, so every Pro build sits beside a Free export at the paired commit.
- A wordpress.org package establishes the released Free artifact. The Pro tag establishes source identity only.
- Each run has its own compose project, ports from the operating system, and an internal network. Only the gateways publish ports, and only on 127.0.0.1.
- A must-use plugin blocks mail, outbound HTTP, and async Action Scheduler runners. Cron and automatic updates are off.

## Free-only mode

The `audit-free-only` must-use plugin removes Pro from `option_active_plugins` when a request carries cookie `fc_audit_free_only=1` or a process carries `FC_AUDIT_FREE_ONLY=1`. The stored option is never written. Responses in that mode carry header `X-FC-Audit-Free-Only: 1`. Use `--free-only` with `wp` and `rollback`, and set the cookie on a browser context.

## Data access

- `sql --run RUN --side target|baseline` runs SQL from stdin or `-e` as the read-only user.
- `wp --run RUN --side SIDE ARGS` runs WP-CLI on a clone.
- `rollback --run RUN --side SIDE FILE.php` runs a PHP file as the audit admin inside a transaction that is rolled back at shutdown. Use it to seed edge conditions and call `rest_do_request`. DDL such as `CREATE TABLE` or `ALTER TABLE` commits implicitly and survives the rollback, so seed with DML only.

## Freeze

After `setup` reports `frozen`, rebuilding assets, reactivating plugins, or reimporting data invalidates every capture taken before it. To change the runtime, run `down` and start a new run.

## Known failures

- `all predefined address pools have been fully subnetted`: Docker cannot create the run's networks. Free address space in the Docker host, then rerun `setup`.
- `ERR_PNPM_IGNORED_BUILDS`: pnpm runs dependency build scripts only when a `pnpm-workspace.yaml` lists them in `allowBuilds`. Neither repository commits one, so `setup` copies each checkout's local copy into its export and records the copy's sha256 as a build input. When a checkout has none either, ask the user for one.
- `Cannot find package 'postcss'` in the Pro build: the helper carries a workaround for revisions that import an undeclared dependency. `setup` adds `publicHoistPattern: [postcss]` to each export's `pnpm-workspace.yaml` and records it under `build_inputs`. Record the workaround as a setup limitation. A reporting finding requires a separately reproduced defect on the pinned target within the requested scope.
- `manifest unknown` in `logs/wordpress.log`: Docker Hub has no official image for the snapshot's WordPress and PHP versions. Ask the user which versions to run.
