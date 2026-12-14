const {chromium} = require('playwright-core');
const fs = require('fs');
const exe = process.env.HOME + '/Library/Caches/ms-playwright/chromium-1217/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing';
const out = process.env.HOME + '/Desktop/FluentCart Product Pages';
// Usage: node screenshot.js 98873:1-Velmora 98915:7-Lamp
const pages = process.argv.slice(2).map(arg => { const [id, name] = arg.split(':'); return [Number(id), name || String(id)]; });
const cookies = JSON.parse(fs.readFileSync(process.env.FC_COOKIES || '/tmp/fc-cookies.json')).map(c => ({...c, domain: 'wp.test', path: '/', secure: true, httpOnly: true}));
(async () => {
  fs.mkdirSync(out, {recursive: true});
  const browser = await chromium.launch({executablePath: exe, args: ['--ignore-certificate-errors']});
  for (const [vw, suffix, scale, mobile] of [[1440, 'desktop', 2, false]]) {
    const ctx = await browser.newContext({viewport: {width: vw, height: 900}, deviceScaleFactor: scale, isMobile: mobile, hasTouch: mobile, ignoreHTTPSErrors: true});
    await ctx.addCookies(cookies);
    for (const [id, name] of pages) {
      const page = await ctx.newPage();
      await page.goto(`https://wp.test/?page_id=${id}&preview=true`, {waitUntil: 'networkidle', timeout: 60000});
      // Screenshot only: hide the logged-in admin bar.
      await page.addStyleTag({content: '#wpadminbar,.fct-cart-drawer-open-btn{display:none!important} html{margin-top:0!important}'});
      await page.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 600) { window.scrollTo(0, y); await new Promise(r => setTimeout(r, 120)); } window.scrollTo(0, 0); });
      await page.waitForTimeout(800);
      // The product section: climb from the buy section to the largest ancestor that still fits one shot.
      const limit = mobile ? 2600 : 1250;
      const handle = await page.evaluateHandle((limit) => {
          const buy = document.querySelector('[data-fluent-cart-product-pricing-section]');
          const gallery = document.querySelector('[data-fluent-cart-product-gallery-wrapper]');
          let el = buy;
          if (gallery) {
              // Smallest section holding both the gallery and the buy box.
              while (!el.contains(gallery)) el = el.parentElement;
          } else {
              while (el.parentElement && el.parentElement.getBoundingClientRect().height <= limit) el = el.parentElement;
          }
          // Widen to the surrounding background band when it only adds padding.
          const base = el.getBoundingClientRect().height;
          while (el.parentElement && el.parentElement !== document.body
              && !el.parentElement.classList.contains('entry-content')
              && el.parentElement.getBoundingClientRect().height <= base + 260) {
              el = el.parentElement;
          }
          return el;
      }, limit);
      const file = `${out}/${name}-${suffix}.png`;
      await handle.asElement().screenshot({path: file});
      console.log(file, await page.title());
      await page.close();
    }
    await ctx.close();
  }
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
