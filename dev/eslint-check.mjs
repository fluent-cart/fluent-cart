/**
 * ESLint baseline checker — mirrors how phpstan-baseline.neon works.
 *
 * Runs ESLint against resources/admin and resources/public, then compares the
 * results to dev/eslint-baseline.json. Only NEW violations (not present in the
 * baseline, or exceeding the baseline count for an existing file+rule) cause a
 * non-zero exit.
 *
 * Regenerate the baseline after intentional cleanups:
 *   node dev/eslint-check.mjs --update-baseline
 *
 * Rule: never regenerate just to silence a push failure — fix the code first.
 */

import { execSync }                    from 'child_process';
import { readFileSync, writeFileSync, unlinkSync, existsSync } from 'fs';
import { resolve, relative }           from 'path';
import { fileURLToPath }               from 'url';

const __dirname     = fileURLToPath(new URL('.', import.meta.url));
const ROOT          = resolve(__dirname, '..');
const BASELINE_PATH = resolve(__dirname, 'eslint-baseline.json');
const TMP_OUTPUT    = resolve(__dirname, '.eslint-output.json');

const UPDATE = process.argv.includes('--update-baseline');

// ── Resolve lint paths (--paths p1 p2 ... or default to both) ─────────────────
const pathsIdx = process.argv.indexOf('--paths');
const LINT_PATHS = pathsIdx !== -1
    ? process.argv.slice(pathsIdx + 1).filter(a => !a.startsWith('--'))
    : ['resources/admin', 'resources/public'];

// ── Run ESLint, write JSON to a tmp file ──────────────────────────────────────

try {
    execSync(
        `npx eslint ${LINT_PATHS.join(' ')} --ext .vue,.js ` +
        `--format json --output-file dev/.eslint-output.json`,
        { cwd: ROOT, stdio: 'inherit' }
    );
} catch {
    // ESLint exits non-zero when it finds violations; the output file is still
    // written, so we continue and parse it below.
}

if (!existsSync(TMP_OUTPUT)) {
    console.error('[eslint-check] ESLint did not produce output — check configuration.');
    process.exit(1);
}

const results = JSON.parse(readFileSync(TMP_OUTPUT, 'utf8'));
unlinkSync(TMP_OUTPUT);

// ── Build current violation map ───────────────────────────────────────────────

const current = {};
for (const file of results) {
    if (!file.messages.length) continue;
    const rel = relative(ROOT, file.filePath).replace(/\\/g, '/');
    const rules = {};
    for (const msg of file.messages) {
        if (!msg.ruleId) continue;
        rules[msg.ruleId] = (rules[msg.ruleId] || 0) + 1;
    }
    if (Object.keys(rules).length) current[rel] = rules;
}

// ── Update baseline mode ───────────────────────────────────────────────────────

if (UPDATE) {
    const sorted = Object.fromEntries(
        Object.entries(current).sort(([a], [b]) => a.localeCompare(b))
    );
    writeFileSync(BASELINE_PATH, JSON.stringify(sorted, null, 2) + '\n');
    const total = Object.values(sorted)
        .reduce((s, r) => s + Object.values(r).reduce((a, b) => a + b, 0), 0);
    console.log(`[eslint-check] Baseline updated — ${Object.keys(sorted).length} files, ${total} violations.`);
    process.exit(0);
}

// ── Compare to baseline ────────────────────────────────────────────────────────

let baseline = {};
try {
    baseline = JSON.parse(readFileSync(BASELINE_PATH, 'utf8'));
} catch {
    // No baseline yet — treat everything as new.
}

const newViolations = [];

for (const [file, rules] of Object.entries(current)) {
    const base = baseline[file] || {};
    for (const [rule, count] of Object.entries(rules)) {
        const allowed = base[rule] || 0;
        if (count > allowed) {
            newViolations.push({ file, rule, count, allowed, extra: count - allowed });
        }
    }
}

// ── Report ─────────────────────────────────────────────────────────────────────

if (newViolations.length === 0) {
    const total = Object.values(current)
        .reduce((s, r) => s + Object.values(r).reduce((a, b) => a + b, 0), 0);
    console.log(`[eslint-check] OK — ${total} baselined violations, 0 new.`);
    process.exit(0);
}

const byFile = {};
for (const v of newViolations) {
    (byFile[v.file] = byFile[v.file] || []).push(v);
}

console.error('\n[eslint-check] New ESLint violations (not in baseline):\n');
for (const [file, items] of Object.entries(byFile)) {
    console.error(`  ${file}`);
    for (const { rule, extra } of items) {
        console.error(`    ${rule}  (+${extra})`);
    }
}
console.error(`\n${newViolations.length} new violation type(s) across ${Object.keys(byFile).length} file(s).`);
console.error('\nFix the violations, then re-push.');
console.error('To update the baseline after an intentional cleanup:');
console.error('  node dev/eslint-check.mjs --update-baseline\n');
process.exit(1);
