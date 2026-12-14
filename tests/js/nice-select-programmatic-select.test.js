import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

/**
 * setSelected() is how checkout code preselects a country or state. It must
 * not open the list or focus its search box: focus scrolls the page to the
 * select, so a checkout below the fold jumped into view on load.
 */

// No DOM library is installed. This tree only bubbles a click from an option up to its dropdown.
class FakeNode {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.parent = null;
        this.children = [];
        this.classes = new Set();
        this.attrs = {};
        this.style = {};
        this.listeners = {};
        this.focus = vi.fn();
        this.classList = {
            add: (...names) => names.forEach(name => this.classes.add(name)),
            remove: (...names) => names.forEach(name => this.classes.delete(name)),
            contains: name => this.classes.has(name),
        };
    }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    addEventListener(type, listener) {
        (this.listeners[type] = this.listeners[type] || []).push(listener);
    }

    removeEventListener() {}

    dispatchEvent() {}

    setAttribute(name, value) { this.attrs[name] = value; }

    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }

    contains(node) {
        return node === this || this.children.some(child => child.contains(node));
    }

    matches(selector) {
        const [tag, ...classes] = selector.split('.');
        return (!tag || this.tagName === tag.toUpperCase()) && classes.every(name => this.classes.has(name));
    }

    querySelectorAll(selector) {
        const parts = selector.split(/\s+/);
        const found = [];
        const walk = (node, rest) => node.children.forEach(child => {
            if (child.matches(rest[0])) {
                rest.length === 1 ? found.push(child) : walk(child, rest.slice(1));
            }
            walk(child, rest);
        });
        walk(this, parts);
        return found;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }

    click() {
        const event = {type: 'click', target: this, preventDefault() {}};
        for (let node = this; node; node = node.parent) {
            (node.listeners.click || []).forEach(listener => listener(event));
        }
    }
}

class FakeSelect extends FakeNode {
    constructor() {
        super('select');
        this.value = '';
        this.options = [];
    }

    insertAdjacentHTML() {
        const dropdown = new FakeNode();
        dropdown.appendChild(new FakeNode('span')).classes.add('current');
        const inner = dropdown.appendChild(new FakeNode());
        inner.appendChild(new FakeNode('input')).classes.add('fct-nice-select-search');
        inner.appendChild(new FakeNode('ul')).classes.add('list');
        this.nextElementSibling = dropdown;
    }
}

let NiceSelect;

beforeEach(async () => {
    globalThis.Element = FakeNode;
    globalThis.UIEvent = Event;
    globalThis.window = {addEventListener: vi.fn()};
    globalThis.document = {createElement: tag => new FakeNode(tag)};
    ({default: NiceSelect} = await import('../../resources/public/components/select/NiceSelect.js'));
});

afterEach(() => {
    delete globalThis.Element;
    delete globalThis.UIEvent;
    delete globalThis.window;
    delete globalThis.document;
});

function mountSelect() {
    const select = new FakeSelect();
    const onChange = vi.fn();
    const niceSelect = new NiceSelect(select, {
        data: [{value: 'BD', text: 'Bangladesh'}, {value: 'US', text: 'United States'}],
        onChange,
    });
    const search = niceSelect.dropdown.querySelector('.fct-nice-select-search');
    return {select, niceSelect, onChange, search, dropdown: niceSelect.dropdown};
}

describe('NiceSelect setSelected', () => {
    it('selects the option without opening the list or focusing its search box', () => {
        const {select, niceSelect, onChange, search, dropdown} = mountSelect();

        niceSelect.setSelected('BD');

        expect(select.value).toBe('BD');
        expect(onChange).toHaveBeenCalledWith('BD', select);
        expect(search.focus, 'focus scrolls the page to the select').not.toHaveBeenCalled();
        expect(dropdown.focus).not.toHaveBeenCalled();
        expect(dropdown.classList.contains('open')).toBe(false);
    });

    it('still closes the list and refocuses the select when a shopper picks an option', () => {
        const {select, onChange, search, dropdown} = mountSelect();

        dropdown.click();
        expect(dropdown.classList.contains('open')).toBe(true);
        expect(search.focus).toHaveBeenCalled();

        dropdown.querySelector('li.option').parent.children[1].click();

        expect(select.value).toBe('US');
        expect(onChange).toHaveBeenCalledWith('US', select);
        expect(dropdown.classList.contains('open')).toBe(false);
        expect(dropdown.focus).toHaveBeenCalled();
    });
});

describe('NiceSelect default labels', () => {
    const mountWithDefaults = (options = {}) => new NiceSelect(new FakeSelect(), {
        data: [{value: 'BD', text: 'Bangladesh'}],
        ...options,
    });

    it('translates the placeholder and search text through the page translator', () => {
        globalThis.window.fluentcart = {
            $t: (text) => ({'Select an option': 'Selecteer een optie', Search: 'Zoeken'})[text] ?? text,
        };

        const niceSelect = mountWithDefaults();

        expect(niceSelect.placeholder).toBe('Selecteer een optie');
        expect(niceSelect.searchtext).toBe('Zoeken');
    });

    it('keeps English when no translator is loaded', () => {
        const niceSelect = mountWithDefaults();

        expect(niceSelect.placeholder).toBe('Select an option');
        expect(niceSelect.searchtext).toBe('Search');
    });

    it('keeps a placeholder the caller turned off', () => {
        globalThis.window.fluentcart = {$t: (text) => text};

        expect(mountWithDefaults({placeholder: false}).placeholder).toBe(false);
    });
});
