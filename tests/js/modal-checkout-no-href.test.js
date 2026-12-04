import {beforeEach, describe, expect, it, vi} from 'vitest';

/**
 * An out-of-stock Buy Now button keeps the modal marker but is rendered with
 * no href. The click handler read null and opened the modal on /null.
 */

let click;

function clickButton(href) {
    const event = {
        preventDefault: vi.fn(),
        currentTarget: {getAttribute: (name) => (name === 'href' ? href : null)},
    };
    click(event);
    return event;
}

beforeEach(() => {
    globalThis.window = {location: {origin: 'https://shop.test'}, dispatchEvent: vi.fn(), addEventListener: vi.fn()};
    globalThis.CustomEvent = class {};
    globalThis.MutationObserver = class {
        observe() {}
    };
    globalThis.document = {
        body: {},
        addEventListener: vi.fn(),
        querySelectorAll: () => [],
        querySelector: (selector) => (selector.includes('iframe') ? {addEventListener: vi.fn()} : {style: {}, classList: {add: vi.fn()}}),
    };
    // The handler binds clicks per button; capture the listener through a fake button.
    const button = {addEventListener: (type, fn) => { click = fn; }};
    document.querySelectorAll = () => [button];
});

describe('ModalCheckoutHandler click', () => {
    it('does not open the modal for a button without an href', async () => {
        const {default: Handler} = await import('../../resources/public/checkout/ModalCheckoutHandler.js');
        const open = vi.spyOn(Handler.prototype, 'openModal');
        new Handler();
        const event = clickButton(null);
        expect(event.preventDefault, 'the click is still swallowed').toHaveBeenCalled();
        expect(open, 'no modal opens on /null').not.toHaveBeenCalled();
    });

    it('opens the modal on the button href', async () => {
        const {default: Handler} = await import('../../resources/public/checkout/ModalCheckoutHandler.js');
        const open = vi.spyOn(Handler.prototype, 'openModal').mockImplementation(() => {});
        new Handler();
        clickButton('/?fluent-cart=instant_checkout&item_id=5&quantity=1');
        expect(open.mock.calls[0][0], 'the modal url keeps the item and adds modal_checkout').toBe('https://shop.test/?fluent-cart=modal_checkout&item_id=5&quantity=1');
    });
});
