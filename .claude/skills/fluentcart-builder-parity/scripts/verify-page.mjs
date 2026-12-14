#!/usr/bin/env node
/**
 * Load a page as a logged-in admin, run computed-style / presence checks
 * scoped to an element, and screenshot it.
 *
 *   node verify-page.mjs spec.json
 *
 * spec.json:
 * {
 *   "url": "http://wordpress.test/some-page/",
 *   "cookies": "cookies.json",              // output of wp-auth-cookie.sh
 *   "viewport": { "width": 1400, "height": 1000 },   // optional
 *   "frame": "bricks=run",                  // optional: run checks inside the first iframe whose URL contains this
 *   "waitFor": ".fluentcart-product-rating", // optional selector to wait for
 *   "scope": ".fluentcart-product-rating",  // root for every check below
 *   "screenshot": "out/rating.png",         // optional: screenshot of the scope element
 *   "checks": [
 *     { "selector": ".fct-product-card-stars", "property": "column-gap", "expect": "40px" },
 *     { "selector": ".fct-star-half-fill", "property": "color", "expect": "rgb(217, 59, 59)" },
 *     { "selector": ".fct-star-half", "count": 0 },
 *     { "classesInHtml": ["fct-review-cta-btn"] }
 *   ]
 * }
 *
 * Exit code 0 when every check passes and no page/console errors occur.
 * Requires at least one assertion with an expected value; this script does
 * not edit controls or prove login, editor usability, or feature parity alone.
 * Playwright is resolved from PLAYWRIGHT_DIR or a few known installs; the
 * browser binary from CHROME_PATH or the newest cached Chrome for Testing.
 */
import { readFileSync, existsSync, readdirSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join, resolve } from 'node:path';
import { homedir } from 'node:os';

const specPath = process.argv[2];
if (!specPath) {
  console.error('usage: node verify-page.mjs spec.json');
  process.exit(2);
}
const specDir = dirname(resolve(specPath));
const spec = JSON.parse(readFileSync(specPath, 'utf8'));
const rel = (p) => (p.startsWith('/') ? p : join(specDir, p));
if (!spec.url || !Array.isArray(spec.checks) || !spec.checks.length) {
  throw new Error('A URL and at least one assertion are required.');
}
for (const check of spec.checks) {
  if (!check || typeof check !== 'object' || Array.isArray(check)) {
    throw new Error('Each check must be an assertion object.');
  }
  const has = (key) => Object.hasOwn(check, key);
  const modes = [has('classesInHtml'), has('count'), has('property') || has('expect')];
  if (modes.filter(Boolean).length !== 1) {
    throw new Error('Each check must contain exactly one assertion type: classes, count, or style. Split mixed assertions into separate checks.');
  }
  const selector = typeof check.selector === 'string' && check.selector.trim().length > 0;
  const keys = Object.keys(check);
  const classCheck = modes[0] && keys.length === 1
    && Array.isArray(check.classesInHtml) && check.classesInHtml.length > 0
    && check.classesInHtml.every((name) => typeof name === 'string' && name.length > 0 && !/\s/.test(name));
  const countCheck = modes[1] && keys.length === 2 && selector
    && Number.isInteger(check.count) && check.count >= 0;
  const styleCheck = modes[2] && keys.length === 3 && selector
    && typeof check.property === 'string' && check.property.trim().length > 0
    && typeof check.expect === 'string';
  if (!classCheck && !countCheck && !styleCheck) {
    throw new Error('Invalid assertion: use nonempty class tokens, selector/count, or selector/property/expect, without extra fields.');
  }
}

function loadPlaywright() {
  const candidates = [
    process.env.PLAYWRIGHT_DIR,
    join(process.cwd(), 'node_modules'),
    '/Volumes/projects/gutenberg/node_modules',
    '/Volumes/projects/wordpress-develop/node_modules',
  ].filter(Boolean);
  for (const dir of candidates) {
    if (existsSync(join(dir, 'playwright'))) {
      return createRequire(join(dir, 'noop.js'))('playwright');
    }
  }
  throw new Error('Playwright not found. Set PLAYWRIGHT_DIR to a node_modules that contains it.');
}

function findChrome() {
  if (process.env.CHROME_PATH) return process.env.CHROME_PATH;
  const cache = join(homedir(), 'Library/Caches/ms-playwright');
  if (!existsSync(cache)) return undefined;
  const dirs = readdirSync(cache).filter((d) => /^chromium-\d+$/.test(d)).sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]));
  for (const d of dirs) {
    const mac = join(cache, d, 'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');
    if (existsSync(mac)) return mac;
    const macIntel = join(cache, d, 'chrome-mac/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');
    if (existsSync(macIntel)) return macIntel;
  }
  return undefined;
}

const { chromium } = loadPlaywright();
const browser = await chromium.launch({ executablePath: findChrome() });
try {
const context = await browser.newContext({ viewport: spec.viewport || { width: 1400, height: 1000 } });
if (spec.cookies) {
  await context.addCookies(JSON.parse(readFileSync(rel(spec.cookies), 'utf8')));
}
const page = await context.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(String(e)));
page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });

const response = await page.goto(spec.url, { waitUntil: 'load', timeout: 45000 });
if (response && !response.ok()) throw new Error(`Page returned HTTP ${response.status()}`);

let target = page;
if (spec.frame) {
  for (let i = 0; i < 40 && target === page; i++) {
    const f = page.frames().find((fr) => fr !== page.mainFrame() && fr.url().includes(spec.frame));
    if (f) target = f;
    else await page.waitForTimeout(1000);
  }
  if (target === page) {
    console.log(`FAIL  no iframe with "${spec.frame}" in its URL`);
    throw new Error('Requested frame did not load.');
  }
}
if (spec.waitFor) {
  await target.waitForSelector(spec.waitFor, { timeout: 30000 });
}

const results = await target.evaluate(({ scope, checks }) => {
  const roots = scope ? document.querySelectorAll(scope) : [document];
  if (roots.length !== 1) return [{ ok: false, label: `scope must match exactly one element; found ${roots.length}` }];
  const root = roots[0];
  const allElements = root === document ? [...document.querySelectorAll('*')] : [root, ...root.querySelectorAll('*')];
  return checks.map((c) => {
    if (c.classesInHtml) {
      const missing = c.classesInHtml.filter((cls) => !allElements.some((el) => el.classList.contains(cls)));
      return { ok: missing.length === 0, label: `classes present: ${c.classesInHtml.join(', ')}`, got: missing.length ? `missing ${missing.join(', ')}` : 'all present' };
    }
    const els = [...(root.matches?.(c.selector) ? [root] : []), ...root.querySelectorAll(c.selector)];
    if (typeof c.count === 'number') {
      return { ok: els.length === c.count, label: `${c.selector} count`, got: els.length, expect: c.count };
    }
    if (!els.length) return { ok: false, label: `${c.selector} ${c.property}`, got: 'element not found', expect: c.expect };
    const got = getComputedStyle(els[0]).getPropertyValue(c.property).trim();
    return { ok: got === c.expect, label: `${c.selector} ${c.property}`, got, expect: c.expect };
  });
}, { scope: spec.scope || null, checks: spec.checks || [] });

if (spec.screenshot) {
  const out = rel(spec.screenshot);
  mkdirSync(dirname(out), { recursive: true });
  const el = spec.scope ? await target.$(spec.scope) : null;
  if (el) await el.screenshot({ path: out });
  else await page.screenshot({ path: out, fullPage: true });
  console.log(`screenshot: ${out}`);
}

let failed = 0;
for (const r of results) {
  if (!r.ok) failed++;
  const detail = r.expect !== undefined ? ` (got ${r.got}, expected ${r.expect})` : r.got !== undefined ? ` (${r.got})` : '';
  console.log(`${r.ok ? 'ok  ' : 'FAIL'}  ${r.label}${detail}`);
}
if (errors.length) console.log(`FAIL  browser errors: ${errors.slice(0, 5).join(' | ')}`);

process.exitCode = failed || errors.length ? 1 : 0;
} finally {
await browser.close();
}
