// Headless login and reports-page check for one runtime side.
//   node browser.mjs login BASE_URL CREDENTIALS_JSON SIDE STORAGE_OUT
//   node browser.mjs check BASE_URL STORAGE SCREENSHOT_OUT pro|free-only|free
// Playwright comes from playwright-core in the folder named by FC_PLAYWRIGHT_FROM
// (the target Free export). Passwords are never printed.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

const from = process.env.FC_PLAYWRIGHT_FROM;
let chromium;
try {
  ({ chromium } = createRequire(path.join(from, 'package.json'))('playwright-core'));
} catch (error) {
  console.error(`Missing prerequisite: playwright-core is not installed in ${from}.`);
  process.exit(1);
}

async function launch() {
  try {
    return await chromium.launch({ headless: true });
  } catch (error) {
    console.error(`Missing prerequisite: Playwright's Chromium for this playwright-core version is not installed. ${error.message.split('\n')[0]}`);
    process.exit(1);
  }
}

const [command, baseUrl, ...rest] = process.argv.slice(2);
const base = (baseUrl || '').replace(/\/+$/, '');
const browser = await launch();
try {
  if (command === 'login') {
    const [credentialsPath, side, outPath] = rest;
    const { username, password } = JSON.parse(fs.readFileSync(credentialsPath, 'utf8')).admins[side];
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${base}/wp-login.php`, { waitUntil: 'domcontentloaded' });
    await page.fill('#user_login', username);
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin/, { timeout: 120000 }), page.click('#wp-submit')]);
    if (!(await context.cookies(base)).some((cookie) => cookie.name.startsWith('wordpress_logged_in_'))) {
      throw new Error('Login failed: no wordpress_logged_in cookie.');
    }
    await context.storageState({ path: outPath });
    fs.chmodSync(outPath, 0o600);
    console.log(JSON.stringify({ side, base, storage: outPath }));
  } else if (command === 'check') {
    const [storage, shot, mode] = rest;
    const context = await browser.newContext({ storageState: storage, viewport: { width: 1440, height: 1000 } });
    if (mode === 'free-only') {
      await context.addCookies([{ name: 'fc_audit_free_only', value: '1', domain: new URL(base).hostname, path: '/' }]);
    }
    const page = await context.newPage();
    const proAssets = new Set();
    const reportCalls = [];
    const isReportCall = (url) => url.pathname.includes('/fluent-cart/v2/reports/') || url.searchParams.get('rest_route')?.includes('/fluent-cart/v2/reports/');
    page.on('request', (request) => { if (request.url().includes('/plugins/fluent-cart-pro/')) proAssets.add(request.url().split('?')[0]); });
    page.on('response', (response) => {
      const url = new URL(response.url());
      if (isReportCall(url)) {
        reportCalls.push({ path: url.pathname + url.search, status: response.status() });
      }
    });
    // Registered before navigation so a reports response that lands before the wrapper renders is not missed.
    const firstReportCall = page.waitForResponse((r) => isReportCall(new URL(r.url())), { timeout: 120000 });
    firstReportCall.catch(() => {});
    const response = await page.goto(`${base}/wp-admin/admin.php?page=fluent-cart#/reports/overview`, { waitUntil: 'domcontentloaded', timeout: 120000 });
    const problems = [];
    const landed = page.url();
    if (landed.includes('wp-login.php')) problems.push('redirected to wp-login.php');
    try {
      await page.waitForSelector('#fct_admin_app_wrapper', { timeout: 60000 });
      await firstReportCall;
      await page.waitForTimeout(5000);
    } catch (error) {
      problems.push(error.message.split('\n')[0]);
    }
    await page.screenshot({ path: shot, fullPage: true });
    const freeOnlyHeader = response?.headers()['x-fc-audit-free-only'] || null;
    if (response?.status() !== 200) problems.push(`admin page status ${response?.status()}`);
    if (!reportCalls.length) problems.push('no reports REST call was made');
    if (reportCalls.some((call) => call.status >= 400)) problems.push('a reports REST call failed');
    if (mode === 'pro' && !proAssets.size) problems.push('no Pro asset loaded');
    if (mode === 'free-only' && (proAssets.size || freeOnlyHeader !== '1')) problems.push('Pro still loaded or Free-only header missing');
    console.log(JSON.stringify({
      ok: !problems.length, mode, url: landed, status: response?.status(), free_only_header: freeOnlyHeader,
      pro_assets: proAssets.size, report_calls: reportCalls, screenshot: shot, problems,
    }));
  } else {
    throw new Error(`Unknown command ${command}. Use login or check.`);
  }
} finally {
  await browser.close();
}
