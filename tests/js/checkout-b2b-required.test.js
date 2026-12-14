import {afterEach, describe, expect, it, vi} from 'vitest';

vi.mock('../../resources/public/checkout/CheckoutHelper', () => ({default: {}}));
vi.mock('@/utils/support/Url', () => ({default: {}}));

import DataWatcher from '../../resources/public/checkout/DataWatcher.js';

const MARK = '[data-b2b-required="yes"]';

// Matches `tag[data-b2b-required="yes"]` or the bare attribute selector, as a browser would.
function control(tagName, type = '', live = false) {
    const attributes = {};
    return {
        tagName,
        type,
        closest: (selector) => (live && selector === '[data-fct-required-when]' ? {} : null),
        required: false,
        attributes,
        setAttribute: (name, value) => { attributes[name] = value; },
        removeAttribute: (name) => { delete attributes[name]; },
    };
}

function businessSection(controls) {
    return {
        style: {},
        querySelectorAll: (selector) => controls.filter((item) => selector.split(',').some((part) => {
            part = part.trim();
            return part === MARK || part === item.tagName.toLowerCase() + MARK;
        })),
    };
}

describe('the B2B toggle sets required on every marked business control', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('covers input, select, textarea and radio', () => {
        const controls = [control('INPUT', 'text'), control('SELECT'), control('TEXTAREA'), control('INPUT', 'radio')];
        const section = businessSection(controls);
        vi.stubGlobal('document', {
            querySelector: (selector) => (selector === '[data-fluent-cart-b2b-section]' ? section : null),
        });

        DataWatcher.prototype.handleB2BToggle.call({}, true);
        expect(controls.map((item) => item.required)).toEqual([true, true, true, true]);
        expect(controls.map((item) => item.attributes['aria-required'])).toEqual(['true', 'true', 'true', undefined]);
        expect(section.style.display).toBe('');

        DataWatcher.prototype.handleB2BToggle.call({}, false);
        expect(controls.map((item) => item.required)).toEqual([false, false, false, false]);
        expect(controls.map((item) => item.attributes['aria-required'])).toEqual([undefined, undefined, undefined, undefined]);
        expect(section.style.display).toBe('none');
    });

    it('leaves a field with a live required rule to that rule', () => {
        const live = control('INPUT', 'text', true);
        vi.stubGlobal('document', {
            querySelector: (selector) => (selector === '[data-fluent-cart-b2b-section]' ? businessSection([live]) : null),
        });

        DataWatcher.prototype.handleB2BToggle.call({}, true);
        expect(live.required).toBe(false);
    });
});
