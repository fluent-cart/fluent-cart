# Build Commands

Use these when the task explicitly requires building, packaging, or extracting translations. **Do not run `npm run dev` or `npm run build` without asking first** — the user usually has the dev server already running.

`npm run dev` — Vite dev server with HMR (port 8880). User typically has this running.
`npm run build` — Production build of all assets.
`npm run build:zip` — Build + create distribution zip.
`npm run translate:all` — Extract translation strings (frontend + admin + blocks + customer).
`npm run pack` / `npm run zip` — Re-zip without rebuilding.
`composer install` — PHP dependencies (includes WPFluent Framework).

PHP target: 7.4+. Node target: ≥20.
