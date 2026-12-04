import {afterEach, describe, expect, it, vi} from 'vitest';

/**
 * Packages (One, Two, Three, Four) x Services (10, 20, 50 Sites) where only some combinations
 * are active: One and Two go with 10 and 20 Sites, Three only with 50 Sites, Four with none.
 * The first group offers every active term; each later group offers only the terms that sell with
 * the picks before it. Terms that do not sell leave the page, they are not crossed out.
 */

const PACKAGES = 39;
const SERVICES = 40;
const ONE = 191, TWO = 192, THREE = 193, FOUR = 197;
const SITES_10 = 194, SITES_20 = 195, SITES_50 = 196;

const VARIATION_MAP = {
    [`${ONE}_${SITES_10}`]: 1001, [`${ONE}_${SITES_20}`]: 1002,
    [`${TWO}_${SITES_10}`]: 1003, [`${TWO}_${SITES_20}`]: 1004,
    [`${THREE}_${SITES_50}`]: 1005,
};
const DEFAULT_SETUP = {
    groups: {[PACKAGES]: [ONE, TWO, THREE, FOUR], [SERVICES]: [SITES_10, SITES_20, SITES_50]},
    map: VARIATION_MAP,
};

// Three groups: first (71, 72), second (81, 82, 83), third (91, 92). Insertion order is the serial order.
const FIRST_GROUP = 51, SECOND_GROUP = 52, THIRD_GROUP = 53;
const THREE_GROUP_SETUP = {
    groups: {[FIRST_GROUP]: [71, 72], [SECOND_GROUP]: [81, 82, 83], [THIRD_GROUP]: [91, 92]},
    map: {'71_81_91': 2001, '71_82_92': 2002, '72_83_91': 2003},
};

// A small DOM: enough of Element for the selector's queries, clicks, class toggles and moves.
class FakeElement {
    constructor(attributes = {}, classes = [], children = [], tagName = 'div') {
        this.tagName = tagName.toUpperCase();
        this.attributes = new Map(Object.entries(attributes).map(([name, value]) => [name, String(value)]));
        this.classes = new Set(classes);
        this.children = [];
        this.parentElement = null;
        this.listeners = {};
        this.textContent = '';
        this.childNodes = [];
        children.forEach((child) => this.append(child));
        const self = this;
        this.classList = {
            add: (name) => self.classes.add(name),
            remove: (name) => self.classes.delete(name),
            contains: (name) => self.classes.has(name),
            toggle: (name, on) => ((on === undefined ? !self.classes.has(name) : on) ? self.classes.add(name) : self.classes.delete(name)),
        };
    }

    append(child) {
        if (child.parentElement) child.remove();
        child.parentElement = this;
        this.children.push(child);
    }

    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    removeAttribute(name) { this.attributes.delete(name); }
    hasAttribute(name) { return this.attributes.has(name); }
    toggleAttribute(name, on) { on ? this.attributes.set(name, '') : this.attributes.delete(name); }
    appendChild(node) { this.append(node); return node; }
    remove() {
        if (!this.parentElement) return;
        this.parentElement.children = this.parentElement.children.filter((child) => child !== this);
        this.parentElement = null;
    }
    insertBefore(node, reference) {
        if (node.parentElement && node.parentElement !== this) node.remove();
        node.parentElement = this;
        const rest = this.children.filter((child) => child !== node);
        rest.splice(reference ? rest.indexOf(reference) : rest.length, 0, node);
        this.children = rest;
    }
    focus() { globalThis.document.activeElement = this; }
    addEventListener(type, listener, options) {
        (this.listeners[type] = this.listeners[type] || []).push(listener);
        if (options && options.signal) {
            options.signal.addEventListener('abort', () => {
                this.listeners[type] = this.listeners[type].filter((registered) => registered !== listener);
            });
        }
    }
    dispatch(type, extra = {}) {
        const event = {target: this, preventDefault() {}, stopPropagation() {}, ...extra};
        (this.listeners[type] || []).forEach((listener) => listener(event));
    }
    click() { this.dispatch('click'); }
    // A copy like one made through innerHTML: same markup, fresh nodes, no listeners.
    copy() {
        const copied = new FakeElement(Object.fromEntries(this.attributes), [...this.classes], this.children.map((child) => child.copy()), this.tagName);
        if (this.content) copied.content = this.content.copy();
        return copied;
    }

    matchesCompound(compound) {
        const tokens = compound.match(/\.[\w-]+|\[[^\]]+\]|:not\(\.[\w-]+\)/g) || [];
        return tokens.every((token) => {
            if (token.startsWith(':not(')) return !this.classes.has(token.slice(6, -1));
            if (token.startsWith('.')) return this.classes.has(token.slice(1));
            const [, name, value] = token.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
            return value === undefined ? this.attributes.has(name) : this.attributes.get(name) === value;
        });
    }

    matches(selector) {
        const parts = selector.trim().split(/\s+/);
        if (!this.matchesCompound(parts[parts.length - 1])) return false;
        let ancestor = this.parentElement;
        for (let index = parts.length - 2; index >= 0; index--) {
            while (ancestor && !ancestor.matchesCompound(parts[index])) ancestor = ancestor.parentElement;
            if (!ancestor) return false;
            ancestor = ancestor.parentElement;
        }
        return true;
    }

    descendants() { return this.children.flatMap((child) => [child, ...child.descendants()]); }
    querySelectorAll(selector) { return this.descendants().filter((element) => element.matches(selector)); }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    closest(selector) {
        for (let element = this; element; element = element.parentElement) {
            if (element.matches(selector)) return element;
        }
        return null;
    }
}

// An image group renders its own aria-live title next to the label.
const liveTitle = () => new FakeElement({'aria-live': 'polite'}, ['fct-selected-term-title']);

const swatchGroup = (groupId, termIds, hasLiveTitle) => new FakeElement({'data-group-id': groupId}, ['fct-attribute-selector'], [
    ...(hasLiveTitle ? [liveTitle()] : []),
    new FakeElement({}, ['fct-swatch-options'],
        termIds.map((termId) => new FakeElement({'data-group-id': groupId, 'data-term-id': termId, 'data-term-title': `Term ${termId}`}, ['fct-swatch-item']))),
]);

const dropdownGroup = (groupId, termIds, hasLiveTitle) => new FakeElement({'data-group-id': groupId, 'data-attribute-group': groupId}, ['fct-attribute-selector'], [
    ...(hasLiveTitle ? [liveTitle()] : []),
    new FakeElement({'data-fct-custom-select': ''}, [], [
        new FakeElement({'data-fct-select-trigger': ''}, [], [new FakeElement({'data-fct-select-value': ''})]),
        ...termIds.map((termId) => new FakeElement({'data-fct-select-option': '', 'data-value': termId, 'data-term-title': `Term ${termId}`})),
    ]),
]);

const mount = async (style, setup = DEFAULT_SETUP) => {
    const group = style === 'swatch' ? swatchGroup : dropdownGroup;
    const variantData = Object.fromEntries(Object.values(setup.map).map((id, index) => [id, {stock: (setup.soldOut || []).includes(id) ? 'out-of-stock' : 'in-stock', serial_index: index + 1}]));
    let container = new FakeElement({
        'data-product-id': 61198,
        'data-variation-map': JSON.stringify(setup.map),
        'data-variant-data': JSON.stringify(variantData),
        'data-attribute-config': JSON.stringify(setup.groups),
    }, [], Object.entries(setup.groups).map(([groupId, termIds]) => group(Number(groupId), termIds, (setup.liveTitleGroups || []).includes(Number(groupId)))));

    // The product pricing section around the selector, with its Add to Cart button.
    const addToCartButton = new FakeElement({'data-fluent-cart-add-to-cart-button': ''});
    if (setup.inPricingSection) {
        new FakeElement({'data-fluent-cart-product-pricing-section': ''}, [], [addToCartButton, container]);
    }

    const selectVariation = vi.fn();
    globalThis.window = {location: {href: 'http://wordpress.test/item/qa/'}, fluentCartSingleProduct: {selectVariation}, dispatchEvent() {}};
    globalThis.getComputedStyle = () => ({direction: 'ltr'});
    globalThis.document = {addEventListener() {}, createElement: (tag) => {
        const element = new FakeElement({}, [], [], tag);
        if (tag === 'template') element.content = new FakeElement();
        return element;
    }, activeElement: null};

    const {default: AdvancedVariationSelector} = await import('../../resources/public/single-product/AdvancedVariationSelector.js');
    let selectorInstance = new AdvancedVariationSelector();
    selectorInstance.init(container);

    const termSelector = (groupId, termId) => (style === 'swatch'
        ? `.fct-swatch-item[data-group-id="${groupId}"][data-term-id="${termId}"]`
        : `[data-attribute-group="${groupId}"] [data-fct-select-option][data-value="${termId}"]`);
    const termElement = (groupId, termId) => container.querySelector(termSelector(groupId, termId));

    return {
        pick: (groupId, termId) => termElement(groupId, termId).click(),
        isSelected: (groupId, termId) => termElement(groupId, termId).classList.contains('selected'),
        // The terms a group offers right now, in page order.
        offered: (groupId) => (style === 'swatch'
            ? container.querySelectorAll(`.fct-swatch-item[data-group-id="${groupId}"]`).map((element) => Number(element.getAttribute('data-term-id')))
            : container.querySelectorAll(`[data-attribute-group="${groupId}"] [data-fct-select-option]`).map((element) => Number(element.getAttribute('data-value')))),
        crossedOrDisabledCount: () => container.querySelectorAll('[data-unavailable]').length + container.querySelectorAll('.disabled').length,
        announcement: () => container.querySelector('[role="status"]')?.textContent,
        key: (groupId, termId, key) => termElement(groupId, termId).dispatch('keydown', {key}),
        hasFocus: (groupId, termId) => globalThis.document.activeElement === termElement(groupId, termId),
        resolvedVariant: () => selectVariation.mock.calls.at(-1)?.[0],
        // Elementor rewrites popup HTML through innerHTML, then FluentCartSingleProduct.reinit runs init on the copy.
        // reinit when the host kept the nodes: the earlier selector is still there.
        reinitSameNodes: () => {
            selectorInstance = new AdvancedVariationSelector();
            selectorInstance.init(container);
        },
        addToCartDisabled: () => addToCartButton.hasAttribute('disabled'),
        // What SingleProduct.js #setup does after the selector ran: the store default, in stock.
        overwriteAsInStock: () => addToCartButton.removeAttribute('disabled'),
        refreshVariantDisplay: () => selectorInstance.refreshVariantDisplay(),
        // The host keeps the wrapper but replaces everything inside it, then runs init again.
        reinitWithNewDescendants: () => {
            const fresh = container.copy();
            container.children = [];
            [...fresh.children].forEach((child) => container.append(child));
            new AdvancedVariationSelector().init(container);
        },
        variationCalls: () => selectVariation.mock.calls.length,
        selectedIn: (groupId) => (style === 'swatch'
            ? container.querySelectorAll(`.fct-swatch-item[data-group-id="${groupId}"]`)
            : container.querySelectorAll(`[data-attribute-group="${groupId}"] [data-fct-select-option]`))
            .filter((element) => element.classList.contains('selected'))
            .map((element) => Number(element.getAttribute('data-term-id') || element.getAttribute('data-value'))),
        reinitOnCopy: () => {
            container = container.copy();
            new AdvancedVariationSelector().init(container);
        },
    };
};

afterEach(() => {
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.getComputedStyle;
});

describe('Advanced variation selector keyboard (swatch)', () => {
    it('arrowing onto Three moves Services to 50 Sites', async () => {
        const selector = await mount('swatch');

        selector.key(PACKAGES, ONE, 'ArrowRight');
        expect(selector.isSelected(PACKAGES, TWO)).toBe(true);

        selector.key(PACKAGES, TWO, 'ArrowRight');
        expect(selector.hasFocus(PACKAGES, THREE)).toBe(true);
        expect(selector.isSelected(PACKAGES, THREE)).toBe(true);
        expect(selector.isSelected(SERVICES, SITES_50)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1005);
    });
});

describe('Advanced variation selector with three groups (swatch)', () => {
    it('moves the groups after the one that changed to the first combination that sells', async () => {
        const selector = await mount('swatch', THREE_GROUP_SETUP);

        expect(selector.resolvedVariant()).toBe(2001);
        expect(selector.offered(FIRST_GROUP)).toEqual([71, 72]);
        expect(selector.offered(SECOND_GROUP)).toEqual([81, 82]);
        expect(selector.offered(THIRD_GROUP)).toEqual([91]);

        selector.pick(FIRST_GROUP, 72);
        expect(selector.resolvedVariant()).toBe(2003);
        expect(selector.offered(SECOND_GROUP)).toEqual([83]);

        selector.pick(FIRST_GROUP, 71);
        expect(selector.resolvedVariant()).toBe(2001);
        expect(selector.offered(SECOND_GROUP)).toEqual([81, 82]);

        selector.pick(SECOND_GROUP, 82);
        expect(selector.resolvedVariant()).toBe(2002);
        expect(selector.isSelected(THIRD_GROUP, 92)).toBe(true);
        expect(selector.announcement()).toBe('Term 71 · Term 82 · Term 92');
    });
});

describe.each(['swatch', 'dropdown'])('Advanced variation selector (%s)', (style) => {
    it('starts on the lowest-ordered combination', async () => {
        const selector = await mount(style);

        expect(selector.resolvedVariant()).toBe(1001);
        expect(selector.isSelected(PACKAGES, ONE)).toBe(true);
        expect(selector.isSelected(SERVICES, SITES_10)).toBe(true);
    });

    it('offers every active package, and none that has no combination', async () => {
        const selector = await mount(style);

        expect(selector.offered(PACKAGES)).toEqual([ONE, TWO, THREE]);
    });

    it('offers only the services that sell with the selected package', async () => {
        const selector = await mount(style);

        expect(selector.offered(SERVICES)).toEqual([SITES_10, SITES_20]);
    });

    it('crosses nothing out and disables nothing', async () => {
        const selector = await mount(style);

        expect(selector.crossedOrDisabledCount()).toBe(0);
    });

    it('picking Three leaves only 50 Sites, selected', async () => {
        const selector = await mount(style);

        selector.pick(PACKAGES, THREE);

        expect(selector.offered(SERVICES)).toEqual([SITES_50]);
        expect(selector.isSelected(PACKAGES, THREE)).toBe(true);
        expect(selector.isSelected(SERVICES, SITES_50)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1005);
        expect(selector.announcement()).toBe('Term 193 · Term 196');
    });

    it('going back to One brings 10 and 20 Sites back in their place and selects the first', async () => {
        const selector = await mount(style);

        selector.pick(PACKAGES, THREE);
        selector.pick(PACKAGES, ONE);

        expect(selector.offered(SERVICES)).toEqual([SITES_10, SITES_20]);
        expect(selector.isSelected(SERVICES, SITES_10)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1001);
    });

    it('keeps the service pick when it still sells with the new package, and announces nothing', async () => {
        const selector = await mount(style);

        selector.pick(SERVICES, SITES_20);
        selector.pick(PACKAGES, TWO);

        expect(selector.isSelected(SERVICES, SITES_20)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1004);
        expect(selector.announcement()).toBe('');
    });

    it('still offers a sold-out combination and lets it be picked', async () => {
        const selector = await mount(style, {...DEFAULT_SETUP, soldOut: [1002]});

        expect(selector.offered(SERVICES)).toEqual([SITES_10, SITES_20]);
        selector.pick(SERVICES, SITES_20);

        expect(selector.isSelected(SERVICES, SITES_20)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1002);
    });

    it('keeps every term after init runs again on a copy of the markup', async () => {
        const selector = await mount(style);

        selector.reinitOnCopy();
        expect(selector.offered(PACKAGES)).toEqual([ONE, TWO, THREE]);
        expect(selector.offered(SERVICES)).toEqual([SITES_10, SITES_20]);

        selector.pick(PACKAGES, THREE);
        expect(selector.offered(SERVICES)).toEqual([SITES_50]);
        expect(selector.isSelected(SERVICES, SITES_50)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1005);
    });

    it('keeps every term when init runs on the same nodes, then on a copy', async () => {
        const selector = await mount(style);

        selector.reinitSameNodes();
        selector.pick(PACKAGES, THREE);
        selector.reinitOnCopy();
        selector.pick(PACKAGES, ONE);

        expect(selector.offered(SERVICES)).toEqual([SITES_10, SITES_20]);
        expect(selector.resolvedVariant()).toBe(1001);
    });

    it('runs one selector, and its picks match the price, after init runs again on the same nodes', async () => {
        const selector = await mount(style);

        selector.pick(SERVICES, SITES_20);
        selector.reinitSameNodes();
        const callsBefore = selector.variationCalls();
        selector.pick(PACKAGES, TWO);

        expect(selector.variationCalls() - callsBefore).toBe(1);
        expect(selector.selectedIn(PACKAGES)).toEqual([TWO]);
        const servicesOfVariant = {1003: SITES_10, 1004: SITES_20};
        expect(selector.selectedIn(SERVICES)).toEqual([servicesOfVariant[selector.resolvedVariant()]]);
    });

    it('still responds when the host replaced everything inside the wrapper and ran init again', async () => {
        const selector = await mount(style);

        selector.reinitWithNewDescendants();
        selector.pick(PACKAGES, THREE);

        expect(selector.isSelected(PACKAGES, THREE)).toBe(true);
        expect(selector.isSelected(SERVICES, SITES_50)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1005);
    });

    it('reapplies the chosen variant stock after product setup overwrote it', async () => {
        const selector = await mount(style, {...DEFAULT_SETUP, soldOut: [1001], inPricingSection: true});

        expect(selector.addToCartDisabled()).toBe(true);
        selector.overwriteAsInStock();
        selector.refreshVariantDisplay();

        expect(selector.addToCartDisabled()).toBe(true);
    });

    it('does not announce a move that the moved group already announces through its own live title', async () => {
        const selector = await mount(style, {...DEFAULT_SETUP, liveTitleGroups: [SERVICES]});

        selector.pick(PACKAGES, THREE);

        expect(selector.isSelected(SERVICES, SITES_50)).toBe(true);
        expect(selector.announcement()).toBe('');
    });

    it('leaves a group as rendered when no combination offers any of its terms', async () => {
        const STORAGE = 41;
        const selector = await mount(style, {...DEFAULT_SETUP, groups: {...DEFAULT_SETUP.groups, [STORAGE]: [301, 302]}});

        expect(selector.offered(STORAGE)).toEqual([301, 302]);
    });

    it('picking a service never changes the package', async () => {
        const selector = await mount(style);

        selector.pick(SERVICES, SITES_20);

        expect(selector.isSelected(PACKAGES, ONE)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1002);
    });
});
