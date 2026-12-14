import {describe, expect, it} from 'vitest';
import {isRestrictedPlacement} from '@/BlockEditor/Buttons/Components/restrictedPlacement.js';

describe('Buy Now / Add To Cart placement', () => {
    it('removes the button from product containers', () => {
        expect(isRestrictedPlacement(['fluent-cart/product-info'])).toBe(true);
        expect(isRestrictedPlacement(['core/group', 'fluent-cart/product-carousel'])).toBe(true);
    });

    it('keeps it inside a Buy Section, even one inside Product Info', () => {
        expect(isRestrictedPlacement(['fluent-cart/product-info', 'core/column', 'fluent-cart/buy-section'])).toBe(false);
        expect(isRestrictedPlacement(['fluent-cart/buy-section', 'core/group'])).toBe(false);
    });

    it('keeps it anywhere else', () => {
        expect(isRestrictedPlacement([])).toBe(false);
        expect(isRestrictedPlacement(['core/columns', 'core/column'])).toBe(false);
    });
});
