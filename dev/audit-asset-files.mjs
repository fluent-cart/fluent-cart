#!/usr/bin/env node
/**
 * Check that a built assets/ folder can load: every file a chunk or the Vite
 * manifest asks for exists under that exact name.
 *
 * Usage:
 *   node dev/audit-asset-files.mjs                     # assets/ of this checkout
 *   node dev/audit-asset-files.mjs --dir <assets> [--shipped <file>] [--import-map <php>] [--record]
 *
 * Fails when:
 *   - a chunk imports a relative .js file that does not exist with exact case
 *   - a chunk imports a bare specifier the @fluent-cart/* import map does not provide
 *   - a manifest entry points at a missing file, css or asset
 *   - two files differ only by case
 *   - a file differs only by case from a name an earlier release shipped (--shipped)
 *
 * Names are compared against readdir output, because a file-exists check passes
 * on macOS for the wrong case and the release then 404s on Linux hosts.
 * --record appends this build's names to the --shipped list after a clean run.
 */

import { existsSync, readFileSync, readdirSync, writeFileSync } from 'fs';
import { join, posix, relative, resolve } from 'path';
import { fileURLToPath } from 'url';

const ROOT = resolve(fileURLToPath(new URL('.', import.meta.url)), '..');

const argv = process.argv.slice(2);
const args = { record: argv.includes('--record') };
for (const flag of ['--dir', '--shipped', '--import-map']) {
    const i = argv.indexOf(flag);
    if (i !== -1) args[flag.slice(2)] = resolve(argv[i + 1]);
}
if (!argv.length) {
    args.shipped = join(ROOT, 'dev', 'shipped-assets.txt');
    args['import-map'] = join(ROOT, 'app', 'Hooks', 'Handlers', 'ModuleImportMap.php');
}
const dir = args.dir || join(ROOT, 'assets');

/** Every file under root as a posix path, with on-disk case. */
function listFiles(root, prefix = '') {
    const out = [];
    for (const entry of readdirSync(join(root, prefix), { withFileTypes: true })) {
        const rel = prefix ? `${prefix}/${entry.name}` : entry.name;
        if (entry.isDirectory()) out.push(...listFiles(root, rel));
        else if (entry.name !== '.DS_Store') out.push(rel);
    }
    return out;
}

const manifestPath = join(dir, 'manifest.json');
if (!existsSync(manifestPath)) {
    console.error(`[asset-audit] ${manifestPath} not found. Run vite build first.`);
    process.exit(1);
}

const files = listFiles(dir);
const fileSet = new Set(files);
const byLower = new Map();
const problems = [];

for (const file of files) {
    const key = file.toLowerCase();
    if (byLower.has(key)) {
        problems.push(`${byLower.get(key)} and ${file} differ only by case. One is lost on case-insensitive filesystems.`);
    } else {
        byLower.set(key, file);
    }
}

const missing = (target, why) => {
    if (fileSet.has(target)) return;
    const near = byLower.get(target.toLowerCase());
    problems.push(near
        ? `${why} needs ${target}, but the file is ${near} (case differs). Hosts that match case return 404.`
        : `${why} needs ${target}, which does not exist.`);
};

const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
const chunks = new Set();
for (const [key, entry] of Object.entries(manifest)) {
    if (entry.file) {
        missing(entry.file, `Manifest entry ${key}`);
        if (entry.file.endsWith('.js')) chunks.add(entry.file);
    }
    for (const asset of [...(entry.css || []), ...(entry.assets || [])]) missing(asset, `Manifest entry ${key}`);
}

const allowedBare = new Set();
if (args['import-map'] && existsSync(args['import-map'])) {
    for (const m of readFileSync(args['import-map'], 'utf8').matchAll(/'(@fluent-cart\/[^']+)'\s*=>/g)) allowedBare.add(m[1]);
}

// Static `from"x"` / `import"x"` and dynamic `import("x")`. Only manifest chunks are
// scanned: vendored libraries under public/lib are not ES modules.
const IMPORT_RE = /(?:\bfrom|\bimport)\s*\(?\s*(["'`])([^"'`\s]+?)\1/g;
let imports = 0;
for (const chunk of chunks) {
    if (!fileSet.has(chunk)) continue;
    for (const match of readFileSync(join(dir, chunk), 'utf8').matchAll(IMPORT_RE)) {
        const spec = match[2];
        if (spec.includes('${') || /^(https?:|data:|blob:|\/)/.test(spec)) continue;
        if (!spec.startsWith('.')) {
            if (!/^[@a-z]/i.test(spec)) continue;
            imports++;
            if (!allowedBare.has(spec)) problems.push(`${chunk} imports "${spec}", which no import map provides.`);
            continue;
        }
        const bare = spec.replace(/[?#].*$/, '');
        if (!/\.m?js$/.test(bare)) continue;
        imports++;
        const target = posix.normalize(posix.join(posix.dirname(chunk), bare));
        if (target.startsWith('../')) problems.push(`${chunk} imports ${spec}, which is outside assets/.`);
        else missing(target, `${chunk} (import ${spec})`);
    }
}

let shipped = null;
if (args.shipped && existsSync(args.shipped)) {
    shipped = readFileSync(args.shipped, 'utf8').split('\n').map(l => l.trim()).filter(l => l && !l.startsWith('#'));
    const exact = new Set(shipped);
    const shippedLower = new Map(shipped.map(name => [name.toLowerCase(), name]));
    for (const file of files) {
        const old = shippedLower.get(file.toLowerCase());
        if (old && !exact.has(file)) {
            problems.push(`${file} differs only by case from ${old}, which an earlier release shipped. Rename its source so the chunk gets a new name.`);
        }
    }
}

const where = relative(process.cwd(), dir).startsWith('..') ? dir : (relative(process.cwd(), dir) || '.');
console.log(`[asset-audit] ${where}: ${files.length} files, ${chunks.size} chunks, ${imports} imports`
    + (shipped ? `, ${shipped.length} shipped names` : ', no shipped-names list'));

if (problems.length) {
    for (const problem of problems) console.error(`[asset-audit] ✗ ${problem}`);
    console.error(`\n[asset-audit] FAILED: ${problems.length} problem(s). A missing chunk loads as an HTML 404 and the screen stays blank.`);
    process.exit(1);
}

if (args.record && args.shipped) {
    const known = new Set(shipped || []);
    const added = files.filter(f => !known.has(f));
    if (added.length) {
        const header = shipped ? readFileSync(args.shipped, 'utf8').split('\n').filter(l => l.startsWith('#')) : [];
        const names = [...known, ...added].sort((a, b) => a.toLowerCase().localeCompare(b.toLowerCase()) || a.localeCompare(b));
        writeFileSync(args.shipped, [...header, ...names].join('\n') + '\n');
    }
    console.log(`[asset-audit] recorded ${added.length} new name(s) in ${relative(process.cwd(), args.shipped)}`);
}

console.log('[asset-audit] OK');
