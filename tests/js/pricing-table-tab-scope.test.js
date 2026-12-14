import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

// Two pricing tables on one page, both with a "monthly" and a "yearly" tab.
let focused = null;
let direction = 'ltr';
const el = (attributes = {}, classes = [], children = []) => {
    const node = {
        attributes, classes: new Set(classes), children, style: {}, handlers: {}, parentElement: null,
        classList: {
            add: (name) => node.classes.add(name),
            remove: (name) => node.classes.delete(name),
            contains: (name) => node.classes.has(name),
        },
        getAttribute: (name) => (name in attributes ? attributes[name] : null),
        setAttribute: (name, value) => { attributes[name] = value; },
        addEventListener(type, handler) { node.handlers[type] = handler; },
        click() { node.handlers.click?.call(node); },
        focus() { focused = node; },
        key(key) {
            const event = {key, defaultPrevented: false, preventDefault() { event.defaultPrevented = true; }};
            node.handlers.keydown?.call(node, event);
            return event;
        },
        getBoundingClientRect: () => ({left: 0, width: 10, height: 10}),
        all() { return node.children.flatMap((child) => [child, ...child.all()]); },
        querySelectorAll(selector) {
            const name = selector.slice(1, -1).split('=')[0];
            return node.all().filter((child) => name in child.attributes);
        },
        querySelector(selector) { return node.querySelectorAll(selector)[0] ?? null; },
    };
    children.forEach((child) => { child.parentElement = node; });
    return node;
};

function table(idSuffix) {
    const tab = (key, active) => el({'data-tab': key, 'aria-selected': String(active), tabindex: active ? '0' : '-1'}, active ? ['active'] : []);
    const pane = (key, active) => el({'data-tab-content': key, id: key + idSuffix}, active ? ['active'] : []);
    return el({'data-fluent-cart-pricing-table': ''}, [], [
        el({}, [], [el({'data-tab-active-bar': ''}), tab('monthly', true), tab('yearly', false), tab('lifetime', false)]),
        el({}, [], [pane('monthly', true), pane('yearly', false), pane('lifetime', false)]),
    ]);
}

describe('pricing table tabs', () => {
    let Tab;
    let page;

    beforeEach(async () => {
        vi.stubGlobal('requestAnimationFrame', () => {});
        vi.stubGlobal('performance', {now: () => 0});
        vi.stubGlobal('getComputedStyle', () => ({opacity: '1', direction}));
        focused = null;
        direction = 'ltr';
        vi.stubGlobal('document', {
            querySelectorAll: (selector) => page.querySelectorAll(selector),
            querySelector: (selector) => page.querySelector(selector),
            getElementById: (id) => page.all().find((node) => node.attributes.id === id) ?? null,
        });
        ({default: Tab} = await import('../../resources/public/pricing-table/tab/Tab.js'));
    });

    afterEach(() => vi.unstubAllGlobals());

    it('a tab switches only its own table', () => {
        const [first, second] = [table(''), table('-2')];
        page = el({}, [], [first, second]);
        new Tab(second).init();

        second.querySelector('[data-tab]').parentElement.children[2].click();

        const state = (one) => one.querySelectorAll('[data-tab-content]').map((pane) => pane.classList.contains('active'));
        expect(state(second)).toEqual([false, true, false]);
        expect(state(first)).toEqual([true, false, false]);
        const selected = (one) => one.querySelectorAll('[data-tab]').map((tab) => tab.getAttribute('aria-selected'));
        expect(selected(second)).toEqual(['false', 'true', 'false']);
        expect(selected(first)).toEqual(['true', 'false', 'false']);
        expect(first.querySelector('[data-tab-active-bar]').style.width).toBeUndefined();
        expect(second.querySelector('[data-tab-active-bar]').style.width).toBe('10px');
    });

    it('arrows, Home and End move focus and selection with a roving tabindex', () => {
        const one = table('');
        page = el({}, [], [one]);
        new Tab(one).init();
        const tabs = one.querySelectorAll('[data-tab]');
        const active = () => tabs.map((tab) => [tab.classList.contains('active'), tab.getAttribute('aria-selected'), tab.getAttribute('tabindex')]);
        const only = (index) => tabs.map((tab, at) => at === index ? [true, 'true', '0'] : [false, 'false', '-1']);

        expect(tabs[0].key('ArrowRight').defaultPrevented).toBe(true);
        expect(focused).toBe(tabs[1]);
        expect(active()).toEqual(only(1));

        tabs[1].key('End');
        expect([focused, active()]).toEqual([tabs[2], only(2)]);
        tabs[2].key('ArrowRight');
        expect([focused, active()]).toEqual([tabs[0], only(0)]);
        tabs[0].key('ArrowLeft');
        expect([focused, active()]).toEqual([tabs[2], only(2)]);
        tabs[2].key('Home');
        expect([focused, active()]).toEqual([tabs[0], only(0)]);

        direction = 'rtl';
        tabs[0].key('ArrowLeft');
        expect([focused, active()]).toEqual([tabs[1], only(1)]);

        expect(tabs[1].key('a').defaultPrevented).toBe(false);
        expect(active()).toEqual(only(1));
    });
});
