import {describe, expect, it} from 'vitest';
import * as sass from 'sass';
import {fileURLToPath} from 'node:url';

// The classic card puts its image link straight in the article. Without an area it was auto-placed into
// the title row, so that row grew to the image's height and pushed excerpt, price and button down.
const css = sass.compile(fileURLToPath(new URL('../../resources/public/product-page/style/shop-app.scss', import.meta.url)), {style: 'expanded'}).css.replace(/\s+/g, ' ');

describe('shop list view', () => {
    it('places the classic card\'s own image link in the image column', () => {
        const rule = css.match(/\.mode-list \.fct-products-container \.fct-product-card:not\(:has\(> \.fct-card-layout\)\) > \.fct-product-card-image-wrap,[^{]*\{([^}]*)\}/);
        expect(rule, 'the list-view image rule').not.toBeNull();
        expect(rule[1]).toContain('grid-area: image');
    });
});
