// Picks each variant (simple buttons, then each swatch of every advanced group) and prints the gallery state after each pick.
const {chromium} = require('playwright-core');
const fs = require('fs');
const exe = fs.readdirSync(process.env.HOME + '/Library/Caches/ms-playwright').filter(d => d.startsWith('chromium-')).sort().pop();

const galleryState = () => ({
  strips: [...document.querySelectorAll('.fct-gallery-thumb-controls')].map(s => ({
    mode: s.dataset.thumbnailMode || 'all',
    shown: [...s.querySelectorAll('[data-fluent-cart-thumb-control-button]:not(.is-hidden)')].map(x => x.dataset.variationIds || x.dataset.variationId).join(' '),
    active: s.querySelector('.active[data-fluent-cart-thumb-control-button]')?.dataset.variationId ?? 'none',
  })),
  main: [...document.querySelectorAll('img[data-fluent-cart-single-product-page-product-thumbnail]')].map(i => (i.getAttribute('src') || '').split('/').pop()).join(' '),
});

(async () => {
  const b = await chromium.launch({executablePath: process.env.HOME + '/Library/Caches/ms-playwright/' + exe + '/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing', args: ['--ignore-certificate-errors']});
  const ctx = await b.newContext({ignoreHTTPSErrors: true});
  await ctx.addCookies(JSON.parse(fs.readFileSync(process.env.FC_COOKIES || '/tmp/fc-cookies.json')));
  const p = await ctx.newPage();
  const errs = []; p.on('pageerror', e => errs.push(e.message));
  let failed = 0;
  for (const url of process.argv.slice(2)) {
    await p.goto(url, {waitUntil: 'networkidle'});
    await p.waitForTimeout(1500);
    console.log('==', url);
    console.log('  start', JSON.stringify(await p.evaluate(galleryState)));
    const picks = p.locator('[data-fluent-cart-product-variant]:visible, button.fct-swatch-item[data-term-id]:visible');
    const count = await picks.count();
    if (!count) console.log('  no visible variant buttons (simple product, or a dropdown picker)');
    for (let i = 0; i < count; i++) {
      const pick = picks.nth(i);
      const label = await pick.evaluate(el => el.dataset.cartId ? 'variant ' + el.dataset.cartId : 'term ' + el.dataset.termTitle);
      const before = JSON.stringify(await p.evaluate(galleryState));
      try { await pick.click({timeout: 3000}); } catch (e) { failed++; console.log('  FAILED click', label, e.message.split('\n')[0]); continue; }
      await p.waitForTimeout(600);
      const after = JSON.stringify(await p.evaluate(galleryState));
      console.log('  ' + label + (after === before ? ' (no gallery change)' : ''), after);
    }
  }
  console.log('errors:', errs.slice(0, 3), 'failed clicks:', failed);
  await b.close();
  process.exit(errs.length || failed ? 1 : 0);
})();
