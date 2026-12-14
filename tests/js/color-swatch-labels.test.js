import {describe, expect, it, vi} from 'vitest';

/**
 * A swatch's tooltip and screen-reader label show the color name (card 24025). The name is
 * translated there. The title a term saves stays the English name.
 */

vi.mock('@/utils/translator/Translator', () => ({default: text => `DE ${text}`}));

import {COLOR_SWATCHES, getColorLabel} from '@/utils/colorPresets';

describe('color swatch labels', () => {
    it('translates the name a swatch shows', () => {
        expect(getColorLabel('#1A2332')).toBe('DE Dark Navy');
    });

    it('translates the name of every swatch', () => {
        for (const hex of COLOR_SWATCHES) {
            expect(getColorLabel(hex).startsWith('DE ')).toBe(true);
        }
    });
});
