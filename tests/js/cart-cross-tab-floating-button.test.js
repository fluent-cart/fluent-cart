import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

import FluentCartCart from '../../resources/public/globals/Cart/FluentCartCart.js';

/**
 * An empty cart prints the drawer with the floating cart button hidden. A
 * cross-tab update keeps that drawer, so when another tab adds a product the
 * button must be shown again here, or it stays hidden until a reload.
 */

const channels = [];

function fakeElement(classes = []) {
    const set = new Set(classes);
    return {
        style: {},
        dataset: {},
        textContent: '',
        classList: {
            add: (c) => set.add(c),
            remove: (c) => set.delete(c),
            contains: (c) => set.has(c),
        },
    };
}

beforeEach(() => {
    channels.length = 0;
    vi.stubGlobal('BroadcastChannel', class {
        constructor() {
            channels.push(this);
        }

        postMessage() {}
    });
    vi.stubGlobal('localStorage', {getItem: () => 'tab-token', setItem: () => {}});
    vi.stubGlobal('requestAnimationFrame', () => {});
    vi.stubGlobal('window', {
        fluentCartRestVars: {
            ajaxurl: 'https://example.test/wp-admin/admin-ajax.php',
            rest: {nonce: 'test-nonce'},
        },
        fluentcart_drawer_vars: {},
        location: {origin: 'https://example.test', search: ''},
        dispatchEvent: vi.fn(),
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('cross-tab cart update', () => {

    it('shows the hidden floating cart button when another tab adds a product', () => {
        const floatingButton = fakeElement(['fct-cart-drawer-open-btn', 'is-hidden']);
        const drawerContainer = fakeElement();

        vi.stubGlobal('document', {
            addEventListener: () => {},
            body: {style: {}, insertAdjacentHTML: () => {}},
            querySelector: (selector) => (selector === '[data-fluent-cart-cart-drawer-container]' ? drawerContainer : null),
            querySelectorAll: (selector) => (selector === '[data-fluent-cart-cart-expand-button]' ? [floatingButton] : []),
        });

        new FluentCartCart().init();

        channels[0].onmessage({
            data: {
                _token: 'tab-token',
                type: 'cart_updated',
                cart_data: [{object_id: 1, quantity: 1, subtotal: 1000}],
                fragments: [],
            },
        });

        expect(floatingButton.classList.contains('is-hidden')).toBe(false);
    });
});
