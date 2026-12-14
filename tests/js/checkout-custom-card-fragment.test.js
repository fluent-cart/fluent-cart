import {afterEach, describe, expect, it, vi} from 'vitest';
import CheckoutHelper from '../../resources/public/checkout/CheckoutHelper.js';
import {saveResponseSequence} from '../../resources/public/checkout/shippingDestination.js';

// A conditional custom card is re-sent on every cart change; replacing it while the shopper types loses the text and focus.
const card = (visible, html) => ({dataset: {fctVisible: visible}, innerHTML: html, querySelector: () => null, querySelectorAll: () => [], closest: () => null});

// A control with real attributes; replaceWith swaps it in the list it sits in.
const control = (list, name, type, extra = {}) => {
    const attrs = {name, type};
    const item = {
        name, type, value: '', ...extra,
        get attributes() { return Object.entries(attrs).map(([key, value]) => ({name: key, value})); },
        hasAttribute: (key) => key in attrs,
        setAttribute: (key, value) => { attrs[key] = String(value); },
        removeAttribute: (key) => { delete attrs[key]; },
        replaceWith: (other) => { list[list.indexOf(item)] = other; },
        dispatchEvent: vi.fn(),
    };
    list.push(item);
    return item;
};

describe('conditional custom card fragments', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('keeps the card when its shown fields did not change, and replaces it when they did', () => {
        const element = card('box*,note', '<input value="typing">');
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});

        CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content: '<input value="">', type: 'replace', visible: 'box*,note'}]);
        expect(element.innerHTML).toBe('<input value="typing">');

        CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content: '', type: 'replace', visible: ''}]);
        expect(element.innerHTML).toBe('');
        expect(element.dataset.fctVisible).toBe('');
    });

    it('replaces fragments without a key as before', () => {
        const element = card(undefined, 'old');
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});

        CheckoutHelper.handleFragments([{selector: '.fct_summary', content: 'new', type: 'replace'}]);
        expect(element.innerHTML).toBe('new');
    });

    it('keeps the answers typed into a swapped card, so a pending autosave posts them', () => {
        // The new markup comes prefilled from the cart, which lags the typing by the autosave debounce.
        const option = (value, selected) => ({value, selected, defaultSelected: selected});
        const old = [
            {name: 'custom_fields[msg]', type: 'text', value: 'typed just now'},
            {name: 'custom_fields[wrap]', type: 'checkbox', value: 'Yes', checked: false},
            {name: 'custom_fields[size]', tagName: 'SELECT', selectedOptions: [option('L', true)]},
        ];
        const fresh = [
            {name: 'custom_fields[msg]', type: 'text', value: 'from cart'},
            {name: 'custom_fields[wrap]', type: 'checkbox', value: 'Yes', checked: true},
            {name: 'custom_fields[size]', tagName: 'SELECT', options: [option('M', true), option('L', false)]},
            {name: 'custom_fields[src]', type: 'hidden', value: 'ad'},
            {name: 'custom_fields[new]', type: 'text', value: 'server value'},
        ];
        let controls = old;
        const element = {
            dataset: {fctVisible: 'msg'},
            set innerHTML(html) { controls = fresh; },
            querySelector: () => null,
            querySelectorAll: () => controls,
            closest: () => null,
        };
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});

        CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content: '<new>', type: 'replace', visible: 'msg,new'}]);

        expect(fresh[0].value).toBe('typed just now');
        expect(fresh[1].checked).toBe(false);
        expect(fresh[2].options.map((item) => [item.value, item.selected, item.defaultSelected])).toEqual([['M', false, false], ['L', true, true]]);
        expect(fresh[3].value).toBe('ad');
        expect(fresh[4].value).toBe('server value');
    });
    it('puts focus and the caret back on the control the shopper was in, and keeps a half-typed number', () => {
        const focused = {name: 'custom_fields[msg]', type: 'text', value: 'hello', selectionStart: 2, selectionEnd: 4};
        const halfTyped = {name: 'custom_fields[qty]', type: 'number', value: '', validity: {badInput: true}, attributes: [], removeAttribute: vi.fn(), setAttribute: vi.fn()};
        const old = [focused, halfTyped];
        const msg = {name: 'custom_fields[msg]', type: 'text', value: 'he', focus: vi.fn(), setSelectionRange: vi.fn()};
        const fresh = [msg, {name: 'custom_fields[qty]', type: 'number', value: '4', attributes: [], hasAttribute: () => false, replaceWith: vi.fn()}];
        let controls = old;
        const element = {
            dataset: {fctVisible: 'msg'},
            set innerHTML(html) { controls = fresh; },
            contains: (node) => controls.includes(node),
            querySelector: () => null,
            querySelectorAll: () => controls,
            closest: () => null,
        };
        vi.stubGlobal('document', {querySelector: () => element, activeElement: focused});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});

        CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content: '<new>', type: 'replace', visible: 'msg,qty'}]);

        expect(msg.value).toBe('hello');
        expect(msg.focus).toHaveBeenCalledWith({preventScroll: true});
        expect(msg.setSelectionRange).toHaveBeenCalledWith(2, 4);
        // "1e" reads as "" in a number input: the cart's value is not written over it, and the control itself moves in.
        expect(fresh[1].value).toBe('4');
        expect(fresh[1].replaceWith).toHaveBeenCalledWith(halfTyped);
    });

    it('moves a half-typed number or date into the new card, with the new attributes, so its text survives', () => {
        let controls;
        // A control with real attributes; replaceWith swaps it in the card's list.
        const node = (name, type, attributes, extra = {}) => {
            const attrs = {name, type, ...attributes};
            const control = {
                name, type, value: '', ...extra,
                get attributes() { return Object.entries(attrs).map(([key, value]) => ({name: key, value})); },
                hasAttribute: (key) => key in attrs,
                setAttribute: (key, value) => { attrs[key] = String(value); },
                removeAttribute: (key) => { delete attrs[key]; },
                replaceWith: (other) => { controls[controls.indexOf(control)] = other; },
            };
            return control;
        };
        const qty = node('custom_fields[qty]', 'number', {disabled: ''}, {validity: {badInput: true}});
        const day = node('custom_fields[day]', 'date', {}, {validity: {badInput: true}});
        const msg = node('custom_fields[msg]', 'text', {}, {value: 'typed', validity: {badInput: false}});
        const fresh = [
            node('custom_fields[qty]', 'number', {required: '', 'aria-required': 'true'}),
            node('custom_fields[day]', 'date', {min: '2026-01-01'}),
            node('custom_fields[msg]', 'text', {}),
        ];
        const fresh0 = fresh[0];
        controls = [qty, day, msg];
        const element = {
            dataset: {fctVisible: 'qty'},
            set innerHTML(html) { controls = fresh; },
            querySelector: () => null,
            querySelectorAll: () => controls,
            closest: () => null,
        };
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});

        CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content: '<new>', type: 'replace', visible: 'qty*,day,msg'}]);

        expect(controls[0]).toBe(qty);
        expect(controls[1]).toBe(day);
        expect(controls[2]).not.toBe(msg);
        expect(controls[2].value).toBe('typed');
        // The new markup's attributes win: now required, no longer disabled.
        expect(Object.fromEntries(qty.attributes.map((item) => [item.name, item.value]))).toEqual(Object.fromEntries(fresh0.attributes.map((item) => [item.name, item.value])));
        expect(day.hasAttribute('min')).toBe(true);
    });

    it('a summary refresh that answers first does not make a save in flight stale', async () => {
        const save = saveResponseSequence.next();
        vi.stubGlobal('window', {dispatchEvent: vi.fn(), location: {search: ''}, fluentcart_checkout_vars: {ajaxurl: 'https://shop.test/ajax'}, fluentCartRestVars: {rest: {nonce: 'n'}}});
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({json: () => Promise.resolve({fragments: [{selector: '.fct_summary', content: 'new'}]})})));
        const handle = vi.spyOn(CheckoutHelper, 'handleFragments').mockImplementation(() => {});

        CheckoutHelper.handleSummaryViewUpdated();
        await vi.waitFor(() => expect(handle).toHaveBeenCalled());

        expect(saveResponseSequence.shouldApply(save, {fragments: []})).toBe(true);
        handle.mockRestore();
    });
});

describe('a card refresh waits for IME input to finish', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('holds the swap while the shopper composes inside the card, then applies the latest one', () => {
        const listeners = {};
        const focused = {name: 'custom_fields[msg]', type: 'text', value: 'にほ'};
        const element = {
            dataset: {fctVisible: 'msg'},
            innerHTML: 'old',
            contains: (node) => node === focused,
            querySelector: () => null,
            querySelectorAll: () => [],
            closest: () => null,
        };
        vi.stubGlobal('document', {
            querySelector: () => element,
            activeElement: focused,
            addEventListener: (name, handler) => (listeners[name] = listeners[name] || []).push(handler),
        });
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});
        const fire = (name, target) => (listeners[name] || []).forEach((handler) => handler({target}));
        const fragment = (content, visible) => ({selector: '[data-fct-custom-card="gift"]', content, type: 'replace', visible});

        CheckoutHelper.watchComposition();
        fire('compositionstart', focused);
        CheckoutHelper.handleFragments([fragment('first', 'msg,a')]);
        CheckoutHelper.handleFragments([fragment('second', 'msg,b')]);
        expect(element.innerHTML).toBe('old');

        fire('compositionend', focused);
        expect(element.innerHTML).toBe('second');
        expect(element.dataset.fctVisible).toBe('msg,b');
    });
});

describe('an unfinished answer a cart refresh hid comes back with its field', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('keeps the typed text in the page and puts it back (and saves it) when the field shows again', () => {
        const typed = {name: 'custom_fields[note]', type: 'text', value: 'typed, not saved'};
        const back = {name: 'custom_fields[note]', type: 'text', value: 'from cart', dispatchEvent: vi.fn()};
        const versions = {old: [typed], gone: [], back: [back]};
        let controls = versions.old;
        const element = {
            dataset: {fctVisible: 'note'},
            set innerHTML(html) { controls = versions[html]; },
            querySelector: () => null,
            querySelectorAll: () => controls,
            closest: () => null,
        };
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});
        const swap = (content, visible) => CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content, type: 'replace', visible}]);

        swap('gone', '');
        swap('back', 'note');

        expect(back.value).toBe('typed, not saved');
        expect(back.dispatchEvent).toHaveBeenCalledWith(expect.objectContaining({type: 'change'}));
    });

    it('keeps a half-typed number node while the card hides its field, and puts the node back when it returns', () => {
        const versions = {old: [], gone: [], back: []};
        const halfTyped = control(versions.old, 'custom_fields[qty]', 'number', {validity: {badInput: true}});
        control(versions.back, 'custom_fields[qty]', 'number', {validity: {badInput: false}});
        let controls = versions.old;
        const element = {
            dataset: {fctVisible: 'qty'},
            set innerHTML(html) { controls = versions[html]; },
            querySelector: () => null,
            querySelectorAll: () => controls,
            closest: () => null,
        };
        vi.stubGlobal('document', {querySelector: () => element});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});
        const swap = (content, visible) => CheckoutHelper.handleFragments([{selector: '[data-fct-custom-card="gift"]', content, type: 'replace', visible}]);

        swap('gone', '');
        swap('back', 'qty');

        expect(versions.back[0]).toBe(halfTyped);
    });
});

describe('a field slot outside custom cards', () => {
    afterEach(() => vi.unstubAllGlobals());

    // The slot is the field wrapper itself (or its empty placeholder): a swap replaces the element, so a joined input group keeps its borders.
    function page(versions, first) {
        let current = null;
        const error = {id: 'po_error', dataset: {fctCustomFieldError: 'custom_fields[po]'}, remove: vi.fn()};
        const form = {querySelector: (selector) => (selector.includes('custom_fields[po]') ? error : null), querySelectorAll: () => []};
        const make = (version) => ({
            dataset: {fctCfSlot: 'po', fctCfKey: versions[version].key},
            querySelector: () => null,
            querySelectorAll: () => versions[version].controls,
            closest: () => form,
            set outerHTML(html) { current = make(html); },
        });
        current = make(first);
        vi.stubGlobal('CSS', {escape: (value) => value});
        vi.stubGlobal('document', {querySelector: () => current});
        vi.stubGlobal('window', {dispatchEvent: vi.fn()});
        return {now: () => current, error};
    }
    const swap = (content, visible) => CheckoutHelper.handleFragments([{selector: '[data-fct-cf-slot="po"]', content, type: 'outer', visible}]);

    it('keeps the field while its key matches and swaps the whole element when it changes, keeping the typing', () => {
        const typed = {name: 'custom_fields[po]', type: 'text', value: 'typed'};
        const fresh = {name: 'custom_fields[po]', type: 'text', value: 'from cart'};
        const {now, error} = page({old: {key: 'a', controls: [typed]}, fresh: {key: 'b', controls: [fresh]}}, 'old');
        const first = now();

        swap('fresh', 'a');
        expect(now()).toBe(first);

        swap('fresh', 'b');
        expect(now()).not.toBe(first);
        expect(now().dataset.fctCfKey).toBe('b');
        expect(fresh.value).toBe('typed');
        expect(error.remove).toHaveBeenCalled();
    });

    it('keeps an unfinished answer while the field is a placeholder and puts it back when it returns', () => {
        const typed = {name: 'custom_fields[po]', type: 'text', value: 'typed, not saved'};
        const back = {name: 'custom_fields[po]', type: 'text', value: 'from cart', dispatchEvent: vi.fn()};
        page({old: {key: 'a', controls: [typed]}, gone: {key: '', controls: []}, back: {key: 'a', controls: [back]}}, 'old');

        swap('gone', '');
        swap('back', 'a');

        expect(back.value).toBe('typed, not saved');
        expect(back.dispatchEvent).toHaveBeenCalledWith(expect.objectContaining({type: 'change'}));
    });

    it('keeps a half-typed number node while the slot is a placeholder, and puts the node back when it returns', () => {
        const versions = {old: {key: 'a', controls: []}, gone: {key: '', controls: []}, back: {key: 'a', controls: []}};
        const halfTyped = control(versions.old.controls, 'custom_fields[po]', 'number', {validity: {badInput: true}});
        control(versions.back.controls, 'custom_fields[po]', 'number', {validity: {badInput: false}});
        page(versions, 'old');

        swap('gone', '');
        swap('back', 'a');

        expect(versions.back.controls[0]).toBe(halfTyped);
    });
});
