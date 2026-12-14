import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';
import { build } from 'vite';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
let browser, page, css, classicCss;

before(async () => {
    const result = await build({
        configFile: false, root, publicDir: false, logLevel: 'error',
        build: {
            write: false,
            rollupOptions: { input: {
                shop: join(root, 'resources/admin/BlockEditor/ShopApp/style/shop-app-block-editor.css'),
                global: join(root, 'resources/admin/BlockEditor/Components/style/fct-global-block-editor.scss'),
            } },
        },
    });
    css = result.output.filter(asset => asset.fileName.endsWith('.css')).map(asset => asset.source).join('\n');
    const wpRoot = process.env.WP_PLUGIN_TEST_ROOT || resolve(root, '../../..');
    classicCss = await readFile(join(wpRoot, 'wp-includes/css/dist/edit-post/classic.css'), 'utf8');
    browser = await chromium.launch({ channel: process.env.FCT_BROWSER_CHANNEL || 'chrome', headless: true });
    page = await browser.newPage();
    await page.route('**/*', route => route.abort());
});

after(async () => {
    await browser?.close();
});

function loop(filters, hidden = false, blockClass = true) {
    return `<div id="loop" class="${blockClass ? 'wp-block' : ''} wp-block-fluent-cart-shopapp-product-loop fct-shop-app-preview-wrap ${filters ? '' : 'not-enable-filter'} ${hidden ? 'hide' : ''}">
        <div class="shop-app-preview-products grid grid-columns-3">
            ${['Desk', 'Chair', 'Lamp'].map(name => `<article class="fct-product-block-editor-product-card">${name}</article>`).join('')}
        </div></div>`;
}

async function render({ align = '', filters = true, theme = 'classic', width = 900, hidden = false, direction = 'ltr', nested = false, scope = true } = {}) {
    await page.setViewportSize({ width, height: 700 });
    // Classic themes wrap aligned blocks; block themes put alignment on the block itself.
    const wrapped = theme === 'classic' && align;
    const content = wrapped ? `<div id="aligned" class="wp-block" data-align="${align}">${loop(filters, hidden, false)}</div>` : loop(filters, hidden);
    await page.setContent(`<html dir="${direction}"><style>
        ${theme === 'classic' ? classicCss : ''}
        .editor-styles-wrapper .fixture-sentinel,
        .editor-styles-wrapper .fixture-nested { margin-left: 24px; margin-right: 18px; }
        ${css}
        body { margin: 0; }
        .editor-styles-wrapper { padding: 20px; }
        #grid { width: 100%; }
        article { min-height: 80px; }
        </style><body><div class="editor-styles-wrapper">
        <div class="${scope ? 'fluent-cart-product-block-editor' : ''}"><div class="shop-app-preview"><div class="block-editor-inner-blocks"><div id="grid" class="block-editor-block-list__layout">
        ${filters ? '<aside id="filter" class="wp-block wp-block-fluent-cart-shopapp-product-filter">Filters</aside>' : ''}
        ${nested ? `<div id="group">${content}</div>` : content}
        </div></div></div>
        <div id="sentinel" class="wp-block fixture-sentinel">Unrelated Shop block</div></div>
        </div></body></html>`);
    if (!wrapped && align) await page.locator('#loop').evaluate((element, value) => element.classList.add(`align${value}`), align);
    if (nested) await page.locator('#loop').evaluate(element => element.classList.add('fixture-nested'));
}

async function geometry() {
    return page.evaluate(() => {
        const box = selector => {
            const element = document.querySelector(selector);
            if (!element) return null;
            const rect = element.getBoundingClientRect(), style = getComputedStyle(element);
            return { x: rect.x, y: rect.y, right: rect.right, width: rect.width, display: style.display, marginTop: style.marginTop, marginBottom: style.marginBottom };
        };
        const gridStyle = getComputedStyle(document.querySelector('#grid'));
        return { grid: box('#grid'), filter: box('#filter'), loop: box('#loop'), item: box('#aligned') || box('#loop'),
            tracks: gridStyle.gridTemplateColumns.split(' ').map(parseFloat), gap: parseFloat(gridStyle.columnGap),
            cards: [...document.querySelectorAll('article')].map(element => element.getBoundingClientRect().width) };
    });
}

for (const theme of ['classic', 'block']) {
    for (const align of ['', 'wide', 'full']) {
        for (const filters of [true, false]) {
            for (const width of [390, 900, 1600]) {
                test(`${theme}: ${align || 'default'}, filters=${filters}, viewport=${width}`, async () => {
                    await render({ theme, align, filters, width });
                    const measured = await geometry();
                    const span = filters ? 4 : 5;
                    const slot = width < 768 ? measured.grid.width : measured.tracks.slice(filters ? 1 : 0, 5).reduce((sum, value) => sum + value, 0) + measured.gap * (span - 1);
                    const cap = theme === 'classic' ? (align === 'full' ? Infinity : align === 'wide' ? 1100 : 840) : Infinity;
                    assert.ok(Math.abs(measured.item.width - Math.min(slot, cap)) < 2, JSON.stringify(measured));
                    assert.ok(measured.loop.width > 100, 'Product Loop must not shrink to its text width');
                    assert.ok(measured.cards.every(value => value > 20), 'Cards must have usable width');
                    if (filters) {
                        const separateRows = measured.item.y > measured.filter.y + 1;
                        assert.ok(separateRows || measured.item.x >= measured.filter.right - 1, 'Filter and products must not overlap');
                    }
                    if (theme === 'classic') {
                        assert.equal(measured.item.marginTop, '28px');
                        assert.equal(measured.item.marginBottom, '28px');
                    }
                });
            }
        }
    }
}

test('wide keeps the theme cap and centers inside its grid allocation', async () => {
    await render({ align: 'wide', width: 1900, filters: false });
    const { grid, item } = await geometry();
    assert.equal(item.width, 1100);
    assert.ok(Math.abs(item.x - grid.x - (grid.width - item.width) / 2) < 1);
});

for (const align of ['wide', 'full']) {
    test(`${align}: loading/no-results leaves no visible empty grid item`, async () => {
        await render({ align, hidden: true });
        assert.equal((await geometry()).item.display, 'none');
        await render({ align });
        assert.notEqual((await geometry()).item.display, 'none');
    });
    test(`${align}: RTL preserves usable loop width`, async () => {
        await render({ align, direction: 'rtl' });
        const { item, filter } = await geometry();
        assert.ok(item.width > 500);
        assert.ok(item.right <= filter.x + 1);
    });
}

test('unrelated blocks, carousel wrappers and nested loops retain their styles', async () => {
    await render({ align: 'wide', nested: true });
    assert.equal(await page.locator('#aligned').evaluate(element => getComputedStyle(element).gridColumnStart), 'auto');
    assert.deepEqual(await page.locator('#loop').evaluate(element => [getComputedStyle(element).marginLeft, getComputedStyle(element).marginRight]), ['24px', '18px']);
    assert.equal(await page.locator('#sentinel').evaluate(element => getComputedStyle(element).marginLeft), '24px');
    assert.equal(await page.locator('#sentinel').evaluate(element => getComputedStyle(element).marginRight), '18px');
    await render({ align: 'wide' });
    await page.locator('#loop').evaluate(element => element.classList.replace('wp-block-fluent-cart-shopapp-product-loop', 'wp-block-fluent-cart-product-carousel'));
    assert.equal(await page.locator('#aligned').evaluate(element => getComputedStyle(element).gridColumnStart), 'auto');
});

test('the same alignment wrapper outside Shop has no FluentCart layout override', async () => {
    await render({ align: 'full', scope: false });
    assert.equal(await page.locator('#aligned').evaluate(element => getComputedStyle(element).gridColumnStart), 'auto');
});
