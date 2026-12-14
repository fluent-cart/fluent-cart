import {describe, expect, it} from 'vitest';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../resources/public/checkout/ModalCheckoutHandler.js', import.meta.url), 'utf8')
    .replace(/^export default class/m, 'class');

// The iframe URL the modal opens when the shopper clicks a button with this href on a page with this query.
function openedUrl(href, search) {
    let click = null;
    const button = {getAttribute: () => href, addEventListener: (type, handler) => { click = handler; }};
    const document = {
        querySelector: () => null,
        querySelectorAll: selector => (selector === '[data-fct-instant-checkout-button]' ? [button] : []),
        addEventListener: () => {},
        body: {},
    };
    const sandbox = {
        document,
        window: {location: {origin: 'https://shop.test', search}},
        URL,
        URLSearchParams,
        MutationObserver: class { observe() {} },
    };
    vm.createContext(sandbox);
    vm.runInContext(source + '\nthis.handler = ModalCheckoutHandler.init();', sandbox);
    let opened = null;
    sandbox.handler.openModal = url => { opened = url; };
    click({preventDefault: () => {}, currentTarget: button});

    return new URL(opened);
}

describe('modal checkout', () => {
    it('forwards the page query so {{get.x}} fields read it, the link keys winning', () => {
        const url = openedUrl('https://shop.test/?item_id=5&quantity=1', '?ref=alpha&item_id=9&c[]=A&c[]=B');

        expect(url.searchParams.get('fluent-cart')).toBe('modal_checkout');
        expect(url.searchParams.get('ref')).toBe('alpha');
        expect(url.searchParams.getAll('item_id')).toEqual(['5']);
        expect(url.searchParams.getAll('c[]')).toEqual(['A', 'B']);
    });
});
