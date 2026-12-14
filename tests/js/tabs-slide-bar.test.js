import {beforeEach, describe, expect, it, vi} from 'vitest';

// Stand-ins for a Tabs block's elements, with layout boxes where the browser would put them. Only what the
// tabs script reads: :scope > child selectors, classes, attributes, listeners and boxes.
class Element {
    constructor(className, rect = {left: 0, width: 0}, children = []) {
        this.classes = new Set(className.split(' '));
        this.attributes = {};
        this.listeners = {};
        this.rect = rect;
        this.scrollLeft = 0;
        this.id = '';
        this.children = children;
        children.forEach((child) => { child.parentElement = this; });
        // Notes whether the bar's first place was set before the row showed it, so it does not slide in.
        let width;
        this.style = {};
        Object.defineProperty(this.style, 'width', {
            get: () => width,
            set: (value) => { width = value; this.shownWhenPlaced = this.shownWhenPlaced ?? this.parentElement.classes.has('fct-tabs__nav--slide'); },
        });
        this.classList = {
            add: (name) => this.classes.add(name),
            toggle: (name, on) => (on ? this.classes.add(name) : this.classes.delete(name)),
            contains: (name) => this.classes.has(name),
        };
    }

    querySelectorAll(selector) {
        return selector.replace(':scope > ', '').split(' > ').reduce((found, part) => found
            .flatMap((el) => el.children).filter((el) => el.classes.has(part.slice(1))), [this]);
    }

    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
    addEventListener(type, listener) { this.listeners[type] = listener; }
    closest() { return null; }
    contains(el) { return el === this; }
    getBoundingClientRect() { return {left: this.rect.left, right: this.rect.left + this.rect.width, width: this.rect.width}; }
    // As in a browser: from the start of the row's content, so the row's scroll does not change it.
    get offsetLeft() { return this.rect.left - this.parentElement.rect.left + this.parentElement.scrollLeft; }
    get offsetWidth() { return this.rect.width; }
    click() { this.listeners.click({target: this}); }
}

const tab = () => new Element('fct-tab', undefined, [new Element('fct-tab__header'), new Element('fct-tab__content')]);
let block;
let resized;

// A wide block as the server prints it: titles 90px and 130px wide, 16px apart, then the bar, in a row
// that starts 140px from the left.
const start = async (withBar = true) => {
    const titles = [new Element('fct-tabs__nav-item', {left: 140, width: 90}), new Element('fct-tabs__nav-item', {left: 246, width: 130})];
    const rowChildren = withBar ? [...titles, new Element('fct-tabs__nav-bar')] : titles;
    block = new Element('fct-tabs', undefined, [new Element('fct-tabs__nav', {left: 140, width: 900}, rowChildren), tab(), tab()]);
    resized = [];
    globalThis.document = {readyState: 'complete', querySelectorAll: () => [block], getElementById: () => null, addEventListener: () => {}};
    globalThis.window = {
        location: {hash: ''},
        addEventListener: () => {},
        ResizeObserver: class {
            constructor(callback) { this.callback = callback; }
            observe(el) { resized.push([el, this.callback]); }
        },
    };
    vi.resetModules();
    await import('../../resources/public/tabs/tabs.js');
};
beforeEach(() => start());

const row = () => block.children[0];
const titles = () => row().children.filter((el) => el.classes.has('fct-tabs__nav-item'));
const bar = () => row().children.find((el) => el.classes.has('fct-tabs__nav-bar'));
const place = () => ({x: bar().style.transform, width: bar().style.width});

describe('The open title underline slides to the title opened', () => {
    it('starts under the open title, placed before the row shows it so it does not slide in', () => {
        expect(row().classes.has('fct-tabs__nav--slide')).toBe(true);
        expect(place()).toEqual({x: 'translateX(0px)', width: '90px'});
        expect(bar().shownWhenPlaced).toBe(false);
        // Not a title: the titles still match the tabs one to one, so the row stays.
        expect(block.children[0]).toBe(row());
        expect(titles()[1].attributes.role).toBe('button');
    });

    it('leaves a row without a bar as it is: each title keeps its own underline', async () => {
        await start(false);

        expect(row().classes.has('fct-tabs__nav--slide')).toBe(false);
        expect(resized).toEqual([]);
        titles()[1].click();
        expect(titles()[1].classes.has('is-active')).toBe(true);
    });

    it('moves under a clicked title', () => {
        titles()[1].click();

        expect(titles()[1].classes.has('is-active')).toBe(true);
        expect(place()).toEqual({x: 'translateX(106px)', width: '130px'});
        expect(bar().classes.has('is-still')).toBe(false);
    });

    it('stays under its title when the row is scrolled sideways', () => {
        row().scrollLeft = 50;
        titles()[1].rect.left = 196;
        titles()[1].click();

        expect(place().x).toBe('translateX(106px)');
    });

    it('follows a title that changes size (a late web font), and the row', () => {
        expect(resized.map(([el]) => el)).toEqual([row(), ...titles()]);

        titles()[0].rect.width = 96;
        resized[1][1]();

        expect(place().width).toBe('96px');
    });

    it('jumps into place, without sliding, when a hidden row shows again', () => {
        // The accordion width (or a closed outer tab) hides the row.
        row().rect.width = 0;
        resized[0][1]();
        row().rect.width = 900;
        resized[0][1]();

        expect(bar().classes.has('is-still')).toBe(true);
        expect(place().x).toBe('translateX(0px)');

        titles()[1].click();
        expect(bar().classes.has('is-still')).toBe(false);
    });
});

describe('A control inside a title', () => {
    // A search field in the second title: its own click and keys stay its own.
    const field = () => {
        const control = new Element('wp-block-search__input');
        control.closest = () => control;
        titles()[1].contains = (el) => el === titles()[1] || el === control;
        return control;
    };

    it('opens the tab on a click, and the field keeps the click', () => {
        const control = field();
        let prevented = false;
        titles()[1].listeners.click({target: control, preventDefault: () => { prevented = true; }});

        expect(titles()[1].classes.has('is-active')).toBe(true);
        expect(prevented).toBe(false);
    });

    it('leaves its keys to the field: a space typed in it does not open the tab', () => {
        const control = field();
        let prevented = false;
        titles()[1].listeners.keydown({key: ' ', target: control, preventDefault: () => { prevented = true; }});

        expect(titles()[1].classes.has('is-active')).toBe(false);
        expect(prevented).toBe(false);
    });
});
