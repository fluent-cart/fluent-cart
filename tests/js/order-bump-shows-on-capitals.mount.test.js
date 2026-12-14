import {describe, expect, it, vi} from 'vitest';
import {nextTick} from 'vue';

/**
 * The order bump "shows on" chip takes its checkout spot from a translated sentence (card 24025).
 * Lowercasing a translated label broke German nouns, so the translator's capitals must reach the screen.
 */

const german = vi.hoisted(() => ({
    'Checkout · above order summary': 'Checkout · Über der Bestellübersicht',
}));

vi.mock('@/utils/translator/Translator', () => ({
    default: (text, ...args) => (german[text] ?? args.reduce((out, arg) => out.replace('%s', arg), text)),
}));

import OrderBumpShowsOnCell from '@/Modules/OrderBump/parts/OrderBumpShowsOnCell.vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

describe('order bump checkout spot', () => {
    it('shows the capitals the translator gives the spot', async () => {
        const root = new FakeNode('div');
        const app = renderer.createApp(OrderBumpShowsOnCell, {bump: {config: {position: 'above_summary', show_in_cart: 'no'}}});
        app.mount(root);
        await nextTick();

        expect(root.textContent).toBe('Checkout · Über der Bestellübersicht');
        app.unmount();
    });
});
