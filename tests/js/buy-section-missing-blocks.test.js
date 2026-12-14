import {describe, expect, it} from 'vitest';
import {buySectionWarnings, variantsUnknown} from '@/BlockEditor/BuySection/buySectionWarnings.js';

const block = (name, innerBlocks = []) => ({name, innerBlocks});
const PICKER = block('fluent-cart/variations');
const BUY_NOW = block('fluent-cart/buy-now-button');
const ADD_TO_CART = block('fluent-cart/add-to-cart-button');

const product = (variation_type, variants, extra = {}) => ({
    ID: 1,
    detail: {variation_type},
    variants: variants.map(([id, payment_type, item_status = 'active']) => ({id, payment_type, item_status})),
    ...extra,
});

const SIMPLE = product('simple', [[1, 'onetime']]);
const VARIABLE = product('simple_variations', [[1, 'onetime'], [2, 'onetime']]);
const SIMPLE_SUB = product('simple', [[1, 'subscription']]);

describe('Buy Section missing-block warnings', () => {
    it('warns nothing for an empty section: it shows the default layout', () => {
        expect(buySectionWarnings([], VARIABLE)).toEqual([]);
    });

    it('warns nothing for a variable product with a picker and Add to Cart', () => {
        expect(buySectionWarnings([PICKER, ADD_TO_CART], VARIABLE)).toEqual([]);
    });

    it('finds blocks at any depth', () => {
        expect(buySectionWarnings([block('core/group', [PICKER, block('core/buttons', [ADD_TO_CART])])], VARIABLE)).toEqual([]);
    });

    it('ignores the blocks of a nested Buy Section: it renders nothing', () => {
        expect(buySectionWarnings([block('fluent-cart/buy-section', [PICKER, ADD_TO_CART])], VARIABLE)).toEqual(['button', 'picker']);
    });

    it('treats a loaded product without variants (a carousel slide) as unknown', () => {
        expect(variantsUnknown({ID: 1, detail: {variation_type: 'simple_variations'}})).toBe(true);
        expect(variantsUnknown(VARIABLE)).toBe(false);
        // Still loading: no product yet.
        expect(variantsUnknown({})).toBe(false);
        expect(variantsUnknown(null)).toBe(false);
    });

    it('warns when there is no buy button', () => {
        expect(buySectionWarnings([PICKER], VARIABLE)).toEqual(['button']);
        expect(buySectionWarnings([block('core/paragraph')], null)).toEqual(['button']);
    });

    it('warns about the picker only when the shopper has a choice', () => {
        expect(buySectionWarnings([ADD_TO_CART], VARIABLE)).toEqual(['picker']);
        expect(buySectionWarnings([ADD_TO_CART], SIMPLE)).toEqual([]);
        // A simple product never shows a picker, whatever rows it has.
        expect(buySectionWarnings([ADD_TO_CART], product('simple', [[1, 'onetime'], [2, 'onetime']]))).toEqual([]);
        expect(buySectionWarnings([ADD_TO_CART], product('simple_variations', [[1, 'onetime']]))).toEqual([]);
        // Advanced products offer only active variants.
        expect(buySectionWarnings([ADD_TO_CART], product('advanced_variations', [[1, 'onetime'], [2, 'onetime', 'inactive']]))).toEqual([]);
        expect(buySectionWarnings([ADD_TO_CART], product('advanced_variations', [[1, 'onetime'], [2, 'onetime']]))).toEqual(['picker']);
    });

    it('skips product checks while the product is unknown', () => {
        expect(buySectionWarnings([ADD_TO_CART], {})).toEqual([]);
        expect(buySectionWarnings([ADD_TO_CART], {missing: true})).toEqual([]);
    });

    it('requires Buy Now for a subscription product', () => {
        expect(buySectionWarnings([ADD_TO_CART], SIMPLE_SUB)).toEqual(['buy_now']);
        expect(buySectionWarnings([], SIMPLE_SUB)).toEqual([]);
        expect(buySectionWarnings([BUY_NOW], SIMPLE_SUB)).toEqual([]);
        // No button at all: the one to add is Buy Now.
        expect(buySectionWarnings([block('core/paragraph')], SIMPLE_SUB)).toEqual(['buy_now']);
    });

    it('requires Buy Now when the picker can reach a subscription', () => {
        const mixed = product('simple_variations', [[1, 'onetime'], [2, 'subscription']], {starting_variation_id: 1});
        expect(buySectionWarnings([PICKER, ADD_TO_CART], mixed)).toEqual(['buy_now']);
        // No picker: the section sells only its one-time starting variant, so Add to Cart shows.
        expect(buySectionWarnings([ADD_TO_CART], mixed)).toEqual(['picker']);
        expect(buySectionWarnings([ADD_TO_CART], {...mixed, starting_variation_id: 2})).toEqual(['picker', 'buy_now']);
    });

    describe('when the product is unknown (default source, no parent picks one)', () => {
        // The editor preview product must not matter: any product may load.
        const warn = (blocks) => buySectionWarnings(blocks, SIMPLE, true);

        it('warns about the picker and Buy Now with only Add to Cart', () => {
            expect(warn([ADD_TO_CART])).toEqual(['picker', 'buy_now']);
        });

        it('warns about Buy Now only when the picker is there', () => {
            expect(warn([PICKER, ADD_TO_CART])).toEqual(['buy_now']);
        });

        it('warns about the picker only when Buy Now is there', () => {
            expect(warn([BUY_NOW])).toEqual(['picker']);
        });

        it('says "add a button" once when there is no button', () => {
            expect(warn([PICKER])).toEqual(['button']);
            expect(warn([block('core/paragraph')])).toEqual(['button', 'picker']);
        });

        it('warns nothing for a full set or an empty section', () => {
            expect(warn([PICKER, BUY_NOW, ADD_TO_CART])).toEqual([]);
            expect(warn([])).toEqual([]);
            expect(buySectionWarnings([PICKER, BUY_NOW], {}, true)).toEqual([]);
        });
    });
});
