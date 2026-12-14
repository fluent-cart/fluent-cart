// The server HTML (JavaScript off): per by-variants strip, the shown and hidden thumbs' variation ids.
const {chromium} = require('playwright-core');
const fs = require('fs');
const exe = fs.readdirSync(process.env.HOME + '/Library/Caches/ms-playwright').filter(d => d.startsWith('chromium-')).sort().pop();
(async () => {
  const b = await chromium.launch({executablePath: process.env.HOME + '/Library/Caches/ms-playwright/' + exe + '/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing', args: ['--ignore-certificate-errors']});
  const ctx = await b.newContext({ignoreHTTPSErrors: true, javaScriptEnabled: false});
  await ctx.addCookies(JSON.parse(fs.readFileSync(process.env.FC_COOKIES || '/tmp/fc-cookies.json')));
  const p = await ctx.newPage();
  for (const url of process.argv.slice(2)) {
    await p.goto(url);
    const r = await p.evaluate(() => [...document.querySelectorAll('.fct-gallery-thumb-controls[data-thumbnail-mode="by-variants"]')].map(s => ({
      sel: s.dataset.selectedVariationId,
      shown: [...s.querySelectorAll('[data-fluent-cart-thumb-control-button]:not(.is-hidden)')].map(x => x.dataset.variationIds || x.dataset.variationId).join(' '),
      hidden: [...s.querySelectorAll('[data-fluent-cart-thumb-control-button].is-hidden')].map(x => x.dataset.variationIds || x.dataset.variationId).join(' '),
    })));
    console.log(url.split('?')[1], JSON.stringify(r));
  }
  await b.close();
})();
