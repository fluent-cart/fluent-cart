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
        this.style = {};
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

    // data-cart-id <-> dataset.cartId, read-only like the reads SingleProduct.js makes.
    get dataset() {
        const attribute = (key) => 'data-' + key.replace(/[A-Z]/g, (letter) => '-' + letter.toLowerCase());
        return new Proxy({}, {get: (target, key) => (this.attributes.has(attribute(key)) ? this.attributes.get(attribute(key)) : undefined)});
    }
    get className() { return [...this.classes].join(' '); }
    set className(value) { this.classes = new Set(value.split(/\s+/).filter(Boolean)); }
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
        const tokens = compound.match(/:not\([^)]+\)|\.[\w-]+|#[\w-]+|\[[^\]]+\]/g) || [];
        return tokens.every((token) => {
            if (token.startsWith(':not(')) return !this.matchesCompound(token.slice(5, -1));
            if (token.startsWith('#')) return this.attributes.get('id') === token.slice(1);
            if (token.startsWith('.')) return this.classes.has(token.slice(1));
            const [, name, value] = token.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
            return value === undefined ? this.attributes.has(name) : this.attributes.get(name) === value;
        });
    }

    matches(selector) {
        if (selector.includes(',')) return selector.split(',').some((part) => this.matches(part));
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
    const variantData = Object.fromEntries(Object.values(setup.map).map((id, index) => [id, {stock: (setup.soldOut || []).includes(id) ? 'out-of-stock' : 'in-stock', serial_index: index + 1, sku: 'SKU-' + id}]));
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
    // The picker's parent is its product scope; pageContent sits on the page outside it.
    const page = new FakeElement({}, [], [new FakeElement({}, [], [container.closest('[data-fluent-cart-product-pricing-section]') || container]), ...(setup.pageContent || [])]);
    // scopeContent sits in the picker's scope, ahead of the picker.
    const scope = (container.closest('[data-fluent-cart-product-pricing-section]') || container).parentElement;
    (setup.scopeContent || []).forEach((element) => scope.insertBefore(element, scope.children[0]));

    const selectVariation = vi.fn();
    globalThis.window = {location: {href: 'http://wordpress.test/item/qa/'}, fluentCartSingleProduct: {selectVariation}, dispatchEvent() {}};
    globalThis.getComputedStyle = () => ({direction: 'ltr'});
    globalThis.document = {addEventListener() {}, createElement: (tag) => {
        const element = new FakeElement({}, [], [], tag);
        if (tag === 'template') element.content = new FakeElement();
        return element;
    }, activeElement: null, querySelectorAll: (selector) => page.querySelectorAll(selector)};

    const {default: AdvancedVariationSelector} = await import('../../resources/public/single-product/AdvancedVariationSelector.js');
    let selectorInstance = new AdvancedVariationSelector();
    selectorInstance.init(container, setup.owner);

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
    delete globalThis.requestAnimationFrame;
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

    it('tells its own product which variant is picked, not the last product set up on the page', async () => {
        const owner = {selectVariation: vi.fn()};
        const selector = await mount(style, {...DEFAULT_SETUP, owner});

        selector.pick(PACKAGES, TWO);

        expect(owner.selectVariation).toHaveBeenLastCalledWith(1003);
        expect(selector.variationCalls()).toBe(0);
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

    it('an unresolved selection hides its own variant content outside the picker scope, not another product', async () => {
        const variantRoot = (productId) => new FakeElement({'data-product-id': productId, 'data-variation-id': 1001}, ['fluent-cart-product-variation-content']);
        const ownOutside = variantRoot(61198);
        const otherProduct = variantRoot(70000);

        await mount(style, {groups: DEFAULT_SETUP.groups, map: {'': 1001}, inPricingSection: true, pageContent: [ownOutside, otherProduct]});

        expect(ownOutside.classList.contains('is-hidden')).toBe(true);
        expect(otherProduct.classList.contains('is-hidden')).toBe(false);
    });

    it('a picked variant updates its own stock badge, not another product\'s badge in the same scope', async () => {
        const stockRoot = (productId) => new FakeElement({'data-product-id': productId}, ['fct-product-stock', 'in-stock'], [
            new FakeElement({'data-fluent-cart-product-stock': ''}, ['fct-stock-badge', 'fct_status_badge_in-stock']),
        ]);
        const otherProduct = stockRoot(70000);
        const own = stockRoot(61198);
        const selector = await mount(style, {...DEFAULT_SETUP, soldOut: [1003], scopeContent: [own, otherProduct]});

        selector.pick(PACKAGES, TWO);

        expect(own.classList.contains('out-of-stock')).toBe(true);
        expect(otherProduct.classList.contains('in-stock')).toBe(true);
        expect(otherProduct.classList.contains('out-of-stock')).toBe(false);
    });

    it('a picked variant rewrites its own single SKU, also outside the scope, not another product\'s', async () => {
        const skuRoot = (productId) => new FakeElement({'data-product-id': productId}, ['fct-product-sku'], [
            new FakeElement({'data-fluent-cart-product-sku': ''}),
        ]);
        const [own, ownOutside, otherProduct] = [skuRoot(61198), skuRoot(61198), skuRoot(70000)];
        const selector = await mount(style, {...DEFAULT_SETUP, scopeContent: [own, otherProduct], pageContent: [ownOutside]});

        selector.pick(PACKAGES, TWO);

        expect([own, ownOutside, otherProduct].map((root) => root.children[0].textContent)).toEqual(['SKU-1003', 'SKU-1003', '']);
    });

    it('picking a service never changes the package', async () => {
        const selector = await mount(style);

        selector.pick(SERVICES, SITES_20);

        expect(selector.isSelected(PACKAGES, ONE)).toBe(true);
        expect(selector.resolvedVariant()).toBe(1002);
    });
});

describe('variation content of the same product rendered twice', () => {
    const PRODUCT = 61198;
    const OTHER = 61199;
    // One Variation Price: a row per variant.
    const price = (productId) => new FakeElement({}, [], [1001, 1002].map((variationId) =>
        new FakeElement({'data-product-id': productId, 'data-variation-id': variationId}, ['fluent-cart-product-variation-content'])));
    const section = (productId) => new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': productId});
    const shown = (block) => block.children.filter((row) => !row.classList.contains('is-hidden')).map((row) => Number(row.getAttribute('data-variation-id')));
    const load = async (page) => {
        globalThis.document = {querySelectorAll: (selector) => page.querySelectorAll(selector)};
        return (await import('../../resources/public/single-product/productVariationContent.js')).default;
    };
    // What SingleProduct.selectVariation() does with the list.
    const select = (productVariationContent, scope, productId, variationId) => productVariationContent(scope, productId)
        .forEach((row) => row.classList.toggle('is-hidden', row.getAttribute('data-variation-id') !== String(variationId)));

    it('every Variation Price of the product follows the last click in any Buy Section; another product stays', async () => {
        const [firstSection, firstPrice, secondSection, secondPrice, otherPrice] = [section(PRODUCT), price(PRODUCT), section(PRODUCT), price(PRODUCT), price(OTHER)];
        const page = new FakeElement({}, [], [
            new FakeElement({}, [], [firstPrice, firstSection]),
            new FakeElement({}, [], [secondPrice, secondSection]),
            new FakeElement({}, [], [otherPrice, section(OTHER)]),
        ]);
        const productVariationContent = await load(page);

        select(productVariationContent, firstSection.parentElement, PRODUCT, 1002);
        select(productVariationContent, secondSection.parentElement, PRODUCT, 1001);

        expect([shown(firstPrice), shown(secondPrice), shown(otherPrice)]).toEqual([[1001], [1001], [1001, 1002]]);
    });

    it('a quick view of the same product moves the page content too; another product stays', async () => {
        const [pageSection, pagePrice, modalSection, modalPrice, otherPrice] = [section(PRODUCT), price(PRODUCT), section(PRODUCT), price(PRODUCT), price(OTHER)];
        const page = new FakeElement({}, [], [
            new FakeElement({}, [], [pagePrice, pageSection]),
            new FakeElement({}, [], [otherPrice, section(OTHER)]),
            new FakeElement({'data-fluent-cart-shop-app-single-product-modal': ''}, [], [modalPrice, modalSection]),
        ]);
        const productVariationContent = await load(page);

        select(productVariationContent, pageSection.parentElement, PRODUCT, 1001);
        select(productVariationContent, modalSection.parentElement, PRODUCT, 1002);

        expect([shown(pagePrice), shown(modalPrice), shown(otherPrice)]).toEqual([[1002], [1002], [1001, 1002]]);
    });

    it('a badge printed hidden until its stylesheet loads shows when its variant is picked', async () => {
        const {showVariationContent} = await import('../../resources/public/single-product/productVariationContent.js');
        const badges = [1001, 1002].map((variationId) => new FakeElement({'data-variation-id': variationId, hidden: ''}, ['is-hidden']));

        badges.forEach((badge) => showVariationContent(badge, 1002));

        expect(badges.map((badge) => [badge.hasAttribute('hidden'), badge.classList.contains('is-hidden')])).toEqual([[true, true], [false, false]]);
    });
});

describe('variant pickers of the same product stay in sync', () => {
    const PRODUCT = 61198;
    const OTHER = 61199;
    const CHANGED = 'fluentCartSingleProductVariationChanged';
    const addToCart = () => new FakeElement({'data-fluent-cart-add-to-cart-button': ''});
    const simpleSection = (productId) => new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': productId}, [], [
        ...[1001, 1002].map((variationId, index) => new FakeElement({'data-fluent-cart-product-variant': '', 'data-cart-id': variationId}, index ? [] : ['selected'])),
        addToCart(),
    ]);
    const advancedSection = (productId, availableStock = {}) => {
        const variantData = Object.fromEntries(Object.values(VARIATION_MAP).map((id, index) => [id, {stock: 'in-stock', serial_index: index + 1, sku: 'SKU-' + id, available_stock: availableStock[id] ?? 'unlimited'}]));
        return new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': productId}, [], [
            new FakeElement({
                'data-product-id': productId,
                'data-selector-style': 'swatch',
                'data-variation-map': JSON.stringify(VARIATION_MAP),
                'data-variant-data': JSON.stringify(variantData),
                'data-attribute-config': JSON.stringify(DEFAULT_SETUP.groups),
            }, ['fct-advanced-variation-wrap'], Object.entries(DEFAULT_SETUP.groups).map(([groupId, termIds]) => swatchGroup(Number(groupId), termIds))),
            addToCart(),
        ]);
    };
    // What ProductRenderer::renderTab() prints: a one-time tab (1001) and a subscription tab (1002).
    // idSuffix: a later copy on the page, whose pane ids the server suffixes; the pane names its tab in data-tab-content.
    const tabbedSection = (productId, idSuffix = '') => {
        const variant = (variationId, paymentType, selected) => new FakeElement({'data-fluent-cart-product-variant': '', 'data-cart-id': variationId, 'data-payment-type': paymentType, role: 'radio'}, selected ? ['selected'] : []);
        const tab = (type, active) => new FakeElement({'data-tab': type, role: 'tab', tabindex: active ? '0' : '-1', 'aria-selected': String(active), 'aria-controls': type + idSuffix}, active ? ['active'] : []);
        const pane = (type, active, button) => new FakeElement({'data-tab-content': idSuffix ? type : '', id: type + idSuffix, role: 'tabpanel'}, active ? ['active'] : [], [new FakeElement({role: 'radiogroup'}, [], [button])]);
        return new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': productId}, [], [
            new FakeElement({'data-fluent-cart-product-tab': ''}, [], [
                new FakeElement({role: 'tablist'}, [], [tab('onetime', true), tab('subscription', false)]),
                new FakeElement({'data-tab-contents': ''}, [], [pane('onetime', true, variant(1001, 'onetime', true)), pane('subscription', false, variant(1002, 'subscription', false))]),
            ]),
            addToCart(),
        ]);
    };
    const tabState = (section, type) => {
        const tab = section.querySelector(`[data-tab="${type}"]`);
        const pane = section.querySelector(`[data-tab-content][id="${type}"]`);
        return [tab.classList.contains('active'), tab.getAttribute('aria-selected'), tab.getAttribute('tabindex'), pane.classList.contains('active'), pane.style.display !== 'none'];
    };
    const selectedButton = (section) => Number(section.querySelector('.selected[data-fluent-cart-product-variant]').getAttribute('data-cart-id'));
    const purchaseVariant = (section) => Number(section.querySelector('[data-fluent-cart-add-to-cart-button]').getAttribute('data-cart-id'));
    const clickVariant = (section, variationId) => section.querySelector(`[data-fluent-cart-product-variant][data-cart-id="${variationId}"]`).click();
    const pickTerm = (section, groupId, termId) => section.querySelector(`.fct-swatch-item[data-group-id="${groupId}"][data-term-id="${termId}"]`).click();
    const selectedTerms = (section) => section.querySelectorAll('.fct-swatch-item.selected').map((swatch) => Number(swatch.getAttribute('data-term-id')));

    // Runs SingleProduct.js on the page; every section sits in its own wrapper, its product scope.
    const boot = async (page, href = 'http://wordpress.test/item/qa/') => {
        vi.resetModules();
        const bus = new EventTarget();
        let ready = null;
        const events = [];
        bus.addEventListener(CHANGED, (event) => events.push(event.detail));
        globalThis.window = {
            location: {href},
            fluentcart_single_product_vars: {in_stock_status: 'in-stock', out_of_stock_status: 'out-of-stock', cart_button_text: 'Add To Cart', out_of_stock_button_text: 'Not Available', trans: {}},
            addEventListener: bus.addEventListener.bind(bus),
            dispatchEvent: bus.dispatchEvent.bind(bus),
        };
        globalThis.getComputedStyle = () => ({direction: 'ltr'});
        globalThis.document = {
            addEventListener: (type, listener) => { if (type === 'DOMContentLoaded') ready = listener; },
            createElement: (tag) => {
                const element = new FakeElement({}, [], [], tag);
                if (tag === 'template') element.content = new FakeElement();
                return element;
            },
            activeElement: null,
            querySelector: (selector) => page.querySelector(selector),
            querySelectorAll: (selector) => page.querySelectorAll(selector),
        };
        const {default: AdvancedVariationSelector} = await import('../../resources/public/single-product/AdvancedVariationSelector.js');
        globalThis.window.FluentCartVariationControllers = {advanced: AdvancedVariationSelector};
        await import('../../resources/public/single-product/SingleProduct.js');
        ready();
        return {SingleProduct: globalThis.window.FluentCartSingleProduct, events};
    };
    const wrapped = (...sections) => new FakeElement({}, [], sections.map((section) => new FakeElement({}, [], [section])));

    // The server starts on the first variant in stock, which need not be the first button; Add To Cart takes the started one.
    describe.each([
        ['subscription', 'onetime'], ['onetime', 'subscription'], ['subscription', 'subscription'], ['onetime', 'onetime'],
    ])('Add To Cart on load, first %s, second %s', (firstType, secondType) => {
        const types = {1001: firstType, 1002: secondType};
        const section = (start, buttons) => {
            const built = new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': PRODUCT}, [], [
                ...[1001, 1002].map((variationId) => new FakeElement({
                    'data-fluent-cart-product-variant': '', 'data-cart-id': variationId, 'data-payment-type': types[variationId],
                    // The first is sold out, so with no default the server starts on the second.
                    'data-stock-management': 'yes', 'data-item-stock': variationId === 1001 ? 'out-of-stock' : 'in-stock',
                }, variationId === start ? ['selected'] : [])),
                ...Array.from({length: buttons}, addToCart),
            ]);
            return built;
        };
        const cartIds = (built) => built.querySelectorAll('[data-fluent-cart-add-to-cart-button]').map((button) => button.getAttribute('data-cart-id'));
        const expected = (variationId) => (types[variationId] === 'subscription' ? '' : String(variationId));

        it.each([
            [1002, null, 1], [1002, null, 2], [1001, null, 1], [1001, null, 2],
            [1001, 1002, 1], [1001, 1002, 2], [1002, 1001, 1], [1002, 1001, 2],
        ])('starts on %s, ?selected=%s, %s button(s)', async (start, selected, buttons) => {
            const built = section(start, buttons);
            await boot(wrapped(built), 'http://wordpress.test/item/qa/' + (selected ? '?selected=' + selected : ''));
            const shown = selected || start;

            expect(selectedButton(built)).toBe(shown);
            expect(cartIds(built)).toEqual(Array(buttons).fill(expected(shown)));
        });

        it.each([1, 2])('advanced selector starting on the second, %s button(s)', async (buttons) => {
            const built = advancedSection(PRODUCT);
            const wrap = built.querySelector('.fct-advanced-variation-wrap');
            const data = JSON.parse(wrap.getAttribute('data-variant-data'));
            data[1001] = {...data[1001], payment_type: types[1001], stock: 'out-of-stock'};
            data[1002] = {...data[1002], payment_type: types[1002]};
            wrap.setAttribute('data-variant-data', JSON.stringify(data));
            wrap.setAttribute('data-default-variation-id', '1002');
            for (let i = 1; i < buttons; i++) built.append(addToCart());
            await boot(wrapped(built));

            expect(cartIds(built)).toEqual(Array(buttons).fill('1002'));
        });
    });

    it('a click in one Buy Section selects the same variant in the other, once; another product stays', async () => {
        const [first, second, other] = [simpleSection(PRODUCT), simpleSection(PRODUCT), simpleSection(OTHER)];
        const {events} = await boot(wrapped(first, second, other));

        clickVariant(second, 1002);

        expect([selectedButton(first), purchaseVariant(first)]).toEqual([1002, 1002]);
        expect([selectedButton(other), purchaseVariant(other)]).toEqual([1001, 1001]);
        expect(events.map((detail) => [detail.variationId, detail.synced])).toEqual([['1002', false], ['1002', true]]);
    });

    it('a pick in another tab of one Buy Section switches the tab in the other, then selects the same variant', async () => {
        globalThis.requestAnimationFrame = () => {};
        const [first, second] = [tabbedSection(PRODUCT), tabbedSection(PRODUCT)];
        const {events} = await boot(wrapped(first, second));

        clickVariant(second, 1002);

        expect(tabState(first, 'subscription')).toEqual([true, 'true', '0', true, true]);
        expect(tabState(first, 'onetime')).toEqual([false, 'false', '-1', false, false]);
        expect([selectedButton(first), purchaseVariant(first)]).toEqual([1002, 1002]);
        expect(events.map((detail) => [detail.variationId, detail.synced])).toEqual([['1002', false], ['1002', true]]);
    });

    it('a tabbed section with suffixed pane ids switches its panes', async () => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT, '-2');
        await boot(wrapped(section));

        section.querySelector('[data-tab="subscription"]').click();

        const pane = (type) => section.querySelector(`[data-tab-content="${type}"]`);
        expect([pane('subscription').classList.contains('active'), pane('subscription').style.display]).toEqual([true, 'block']);
        expect([pane('onetime').classList.contains('active'), pane('onetime').style.display]).toEqual([false, 'none']);
        expect(selectedButton(section)).toBe(1002);
    });

    // SingleProductModal inits its section with index 0, the page's first section's index.
    it('a quick view section and the page section get their own cart-updated action', async () => {
        const pageSection = simpleSection(PRODUCT);
        const page = wrapped(pageSection);
        const {SingleProduct} = await boot(page);
        const modalSection = simpleSection(OTHER);
        page.append(modalSection);
        new SingleProduct().init(modalSection, 0);

        const action = (section) => section.querySelector('[data-fluent-cart-add-to-cart-button]').getAttribute('data-action-name');
        expect(action(modalSection)).not.toBe(action(pageSection));
    });

    it('advanced pickers of the same product take the same terms, also terms the follower had put away', async () => {
        const [first, second] = [advancedSection(PRODUCT), advancedSection(PRODUCT)];
        await boot(wrapped(first, second));

        pickTerm(second, PACKAGES, TWO);
        expect([selectedTerms(first), purchaseVariant(first)]).toEqual([[TWO, SITES_10], 1003]);

        pickTerm(second, PACKAGES, THREE);
        expect([selectedTerms(first), purchaseVariant(first)]).toEqual([[THREE, SITES_50], 1005]);
    });

    it('an advanced pick caps the Quantity at that variant\'s stock and starts it again at 1', async () => {
        const section = advancedSection(PRODUCT, {1001: 2});
        const quantity = new FakeElement({'data-fluent-cart-single-product-page-product-quantity-input': ''});
        quantity.value = '1';
        quantity.dispatchEvent = (event) => quantity.dispatch(event.type);
        const increase = new FakeElement({'data-fluent-cart-product-qty-increase-button': ''});
        [quantity, increase].forEach((element) => section.append(element));
        await boot(wrapped(section));
        const increaseThreeTimes = () => [1, 2, 3].forEach(() => increase.click());

        increaseThreeTimes();
        expect(quantity.value).toBe(2);

        pickTerm(section, PACKAGES, TWO);
        expect(quantity.value).toBe(1);
        increaseThreeTimes();
        expect(quantity.value).toBe(4);

        pickTerm(section, PACKAGES, ONE);
        increaseThreeTimes();
        expect(quantity.value).toBe(2);
    });

    it('a SKU pinned to one variant keeps it on load and follows the first pick, on both picker types', async () => {
        const pinnedSku = (productId) => {
            const value = new FakeElement({'data-fluent-cart-product-sku': ''});
            value.textContent = 'PINNED';
            return new FakeElement({'data-product-id': productId}, ['fct-product-sku'], [value]);
        };
        const simple = simpleSection(OTHER);
        simple.querySelectorAll('[data-fluent-cart-product-variant]').forEach((button) => button.setAttribute('data-sku', 'SKU-' + button.getAttribute('data-cart-id')));
        const advanced = advancedSection(PRODUCT);
        const [simpleSku, advancedSku] = [pinnedSku(OTHER), pinnedSku(PRODUCT)];
        const skuText = (root) => root.children[0].textContent;
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [simpleSku, simple]), new FakeElement({}, [], [advancedSku, advanced])]));

        expect([skuText(simpleSku), skuText(advancedSku)]).toEqual(['PINNED', 'PINNED']);

        clickVariant(simple, 1002);
        pickTerm(advanced, PACKAGES, TWO);
        expect([skuText(simpleSku), skuText(advancedSku)]).toEqual(['SKU-1002', 'SKU-1003']);
    });

    // What the Variations block prints: the picker alone, no quantity or purchase buttons.
    const pickerOnly = (productId) => {
        const section = simpleSection(productId);
        section.querySelector('[data-fluent-cart-add-to-cart-button]').remove();
        section.classes.add('fct-product-variations-block');
        return section;
    };
    const variantContent = (productId) => new FakeElement({}, [], [1001, 1002].map((variationId) =>
        new FakeElement({'data-product-id': productId, 'data-variation-id': variationId}, ['fluent-cart-product-variation-content'])));
    const shownVariants = (block) => block.children.filter((row) => !row.classList.contains('is-hidden')).map((row) => Number(row.getAttribute('data-variation-id')));

    it('a Variations block on its own drives the product content and the Buy Section; another product stays', async () => {
        const [picker, buySection, price, other, otherPrice] = [pickerOnly(PRODUCT), simpleSection(PRODUCT), variantContent(PRODUCT), simpleSection(OTHER), variantContent(OTHER)];
        const {events} = await boot(new FakeElement({}, [], [new FakeElement({}, [], [picker]), price, new FakeElement({}, [], [buySection]), new FakeElement({}, [], [other]), otherPrice]));

        clickVariant(picker, 1002);

        expect([selectedButton(picker), shownVariants(price)]).toEqual([1002, [1002]]);
        expect([selectedButton(buySection), purchaseVariant(buySection)]).toEqual([1002, 1002]);
        expect([selectedButton(other), purchaseVariant(other), shownVariants(otherPrice)]).toEqual([1001, 1001, [1001, 1002]]);
        expect(events.map((detail) => [detail.variationId, detail.synced])).toEqual([['1002', false], ['1002', true]]);

        clickVariant(buySection, 1001);
        expect([selectedButton(picker), shownVariants(price)]).toEqual([1001, [1001]]);
    });

    it('a Variations block of a product out of stock keeps its Stock block out of stock on load and after a pick', async () => {
        const picker = pickerOnly(PRODUCT);
        // What ProductRenderer prints when the product itself is out of stock.
        picker.querySelectorAll('[data-fluent-cart-product-variant]').forEach((button) => {
            button.setAttribute('data-stock-management', 'yes');
            button.setAttribute('data-item-stock', 'out-of-stock');
        });
        const stock = new FakeElement({'data-product-id': PRODUCT}, ['fct-product-stock', 'in-stock'], [
            new FakeElement({'data-fluent-cart-product-stock': ''}, ['fct-stock-badge']),
        ]);
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [picker, stock])]));
        expect(stock.classList.contains('out-of-stock')).toBe(true);

        clickVariant(picker, 1002);
        expect([stock.classList.contains('out-of-stock'), stock.classList.contains('in-stock')]).toEqual([true, false]);
    });

    // What the Sale Badge block prints for a product with variants: a badge per variant on sale, the starting one shown.
    const saleBadges = (productId, onSale, start = 1001) => new FakeElement({}, [], onSale.map((variationId) =>
        new FakeElement({'data-product-id': productId, 'data-variation-id': variationId}, ['fct-sale-badge', 'fluent-cart-product-variation-content', ...(variationId === start ? [] : ['is-hidden'])])));

    describe('Sale Badge follows the variant on show', () => {
        it.each([
            ['both', [1001, 1002], [1002], [1001]],
            ['first only', [1001], [], [1001]],
            ['second only', [1002], [1002], []],
        ])('on sale on %s: a pick shows the picked variant\'s badge, or none', async (name, onSale, afterPick, afterBack) => {
            const [section, badges] = [simpleSection(PRODUCT), saleBadges(PRODUCT, onSale)];
            await boot(new FakeElement({}, [], [new FakeElement({}, [], [badges, section])]));

            clickVariant(section, 1002);
            expect(shownVariants(badges)).toEqual(afterPick);
            clickVariant(section, 1001);
            expect(shownVariants(badges)).toEqual(afterBack);
        });

        it('a ?selected= link shows the linked variant\'s badge on load', async () => {
            const section = simpleSection(PRODUCT);
            const badges = saleBadges(PRODUCT, [1001, 1002]);
            await boot(wrapped(section, badges), 'http://wordpress.test/item/qa/?selected=1002');

            expect(shownVariants(badges)).toEqual([1002]);
        });

        it('the advanced selector moves the badge too', async () => {
            const [section, badges] = [advancedSection(PRODUCT), saleBadges(PRODUCT, [1001, 1003])];
            await boot(new FakeElement({}, [], [new FakeElement({}, [], [badges, section])]));

            pickTerm(section, PACKAGES, TWO);
            expect(shownVariants(badges)).toEqual([1003]);
        });

        it('a pick in the subscription tab shows that variant\'s badge', async () => {
            globalThis.requestAnimationFrame = () => {};
            const [section, badges] = [tabbedSection(PRODUCT), saleBadges(PRODUCT, [1001, 1002])];
            await boot(new FakeElement({}, [], [new FakeElement({}, [], [badges, section])]));

            clickVariant(section, 1002);
            expect(shownVariants(badges)).toEqual([1002]);
        });

        it('the same product twice moves both badges; another product\'s badge stays', async () => {
            const [first, second, other] = [simpleSection(PRODUCT), simpleSection(PRODUCT), simpleSection(OTHER)];
            const [firstBadges, secondBadges, otherBadges] = [saleBadges(PRODUCT, [1001, 1002]), saleBadges(PRODUCT, [1001, 1002]), saleBadges(OTHER, [1001, 1002])];
            await boot(new FakeElement({}, [], [
                new FakeElement({}, [], [firstBadges, first]),
                new FakeElement({}, [], [secondBadges, second]),
                new FakeElement({}, [], [otherBadges, other]),
            ]));

            clickVariant(second, 1002);
            expect([shownVariants(firstBadges), shownVariants(secondBadges), shownVariants(otherBadges)]).toEqual([[1002], [1002], [1001]]);
        });
    });

    it('an advanced Variations block on its own moves the Buy Section of its product and its Quantity cap', async () => {
        const picker = advancedSection(PRODUCT);
        picker.querySelector('[data-fluent-cart-add-to-cart-button]').remove();
        const buySection = advancedSection(PRODUCT, {1005: 3});
        const quantity = new FakeElement({'data-fluent-cart-single-product-page-product-quantity-input': ''});
        quantity.value = '1';
        quantity.dispatchEvent = (event) => quantity.dispatch(event.type);
        const increase = new FakeElement({'data-fluent-cart-product-qty-increase-button': ''});
        [quantity, increase].forEach((element) => buySection.append(element));
        await boot(wrapped(picker, buySection));
        [1, 2, 3, 4, 5].forEach(() => increase.click());

        pickTerm(picker, PACKAGES, THREE);

        expect([selectedTerms(buySection), purchaseVariant(buySection), quantity.value]).toEqual([[THREE, SITES_50], 1005, 1]);
        [1, 2, 3, 4, 5].forEach(() => increase.click());
        expect(quantity.value).toBe(3);
    });

    // The text span ProductRenderer prints inside Add To Cart.
    const cartText = (section, text) => {
        const span = new FakeElement({}, ['text']);
        span.textContent = text;
        section.querySelector('[data-fluent-cart-add-to-cart-button]').append(span);
        return span;
    };

    it('Add To Cart keeps its own text after a pick and after "Not Available", on both picker types', async () => {
        const [simple, advanced] = [simpleSection(PRODUCT), advancedSection(OTHER)];
        const soldOut = simple.querySelector('[data-cart-id="1002"]');
        soldOut.setAttribute('data-stock-management', 'yes');
        soldOut.setAttribute('data-item-stock', 'out-of-stock');
        const [simpleText, advancedText] = [cartText(simple, 'Grab it'), cartText(advanced, 'Take it')];
        await boot(wrapped(simple, advanced));
        expect([simpleText.textContent, advancedText.textContent]).toEqual(['Grab it', 'Take it']);

        clickVariant(simple, 1002);
        expect(simpleText.textContent).toBe('Not Available');
        clickVariant(simple, 1001);
        pickTerm(advanced, PACKAGES, TWO);
        expect([simpleText.textContent, advancedText.textContent]).toEqual(['Grab it', 'Take it']);
    });

    it('Add To Cart printed as "Not Available" falls back to the store text', async () => {
        const section = simpleSection(PRODUCT);
        section.querySelector('[data-fluent-cart-add-to-cart-button]').classList.add('out-of-stock');
        const text = cartText(section, 'Not Available');
        await boot(wrapped(section));

        clickVariant(section, 1002);
        expect(text.textContent).toBe('Add To Cart');
    });

    // What the Quantity block prints: a container with its own stepper and input.
    const quantityBlock = () => {
        const input = new FakeElement({'data-fluent-cart-single-product-page-product-quantity-input': ''});
        input.value = '1';
        input.dispatchEvent = (event) => input.dispatch(event.type);
        return new FakeElement({'data-fluent-cart-product-quantity-container': ''}, [], [
            new FakeElement({'data-fluent-cart-product-qty-decrease-button': ''}),
            input,
            new FakeElement({'data-fluent-cart-product-qty-increase-button': ''}),
        ]);
    };
    const step = (block, which) => block.querySelector(`[data-fluent-cart-product-qty-${which}-button]`).click();
    const quantities = (...blocks) => blocks.map((block) => Number(block.querySelector('[data-fluent-cart-single-product-page-product-quantity-input]').value));

    it('every Quantity block of a Buy Section sets the purchase quantity and mirrors the others; another product stays', async () => {
        const [section, other] = [simpleSection(PRODUCT), simpleSection(OTHER)];
        const buyNow = new FakeElement({'data-fluent-cart-direct-checkout-button': '', 'data-url': '/?item_id=', 'data-quantity': '1'});
        section.append(buyNow);
        const [first, second, otherQuantity] = [quantityBlock(), quantityBlock(), quantityBlock()];
        [first, second].forEach((block) => section.append(block));
        other.append(otherQuantity);
        await boot(wrapped(section, other));
        const addToCart = section.querySelector('[data-fluent-cart-add-to-cart-button]');

        step(second, 'increase');
        step(second, 'increase');
        expect(quantities(first, second)).toEqual([3, 3]);
        expect([buyNow.getAttribute('data-quantity'), buyNow.getAttribute('href'), addToCart.getAttribute('data-quantity')]).toEqual(['3', '/?item_id=1001&quantity=3', '3']);

        const firstInput = first.querySelector('[data-fluent-cart-single-product-page-product-quantity-input]');
        firstInput.value = '20000';
        firstInput.dispatch('input');
        expect(quantities(first, second)).toEqual([10000, 10000]);

        step(first, 'decrease');
        expect(quantities(first, second, otherQuantity)).toEqual([9999, 9999, 1]);

        clickVariant(section, 1002);
        expect([...quantities(first, second), addToCart.getAttribute('data-quantity')]).toEqual([1, 1, '1']);
    });

    // A Buy Section holding two Variation Selector blocks: the section's first child is a second picker.
    const withSecondPicker = (section, picker) => {
        section.insertBefore(picker, section.children[0]);
        return section;
    };
    const selectedButtons = (section) => section.querySelectorAll('[data-fluent-cart-product-variant]')
        .filter((button) => button.getAttribute('aria-checked') === 'true' && button.classList.contains('selected'))
        .map((button) => Number(button.getAttribute('data-cart-id')));

    it('two simple Variation Selectors in one Buy Section both show a pick made in either; another product stays', async () => {
        const radios = () => new FakeElement({role: 'radiogroup'}, [], [1001, 1002].map((variationId, index) =>
            new FakeElement({'data-fluent-cart-product-variant': '', 'data-cart-id': variationId, role: 'radio'}, index ? [] : ['selected'])));
        const [section, other] = [withSecondPicker(simpleSection(PRODUCT), radios()), simpleSection(OTHER)];
        const {events} = await boot(wrapped(section, other));
        events.length = 0;

        // The section's own buttons are the second picker.
        section.children[2].click();
        expect([selectedButtons(section), purchaseVariant(section)]).toEqual([[1002, 1002], 1002]);
        expect(section.querySelectorAll('[data-fluent-cart-product-variant][data-cart-id="1002"]').map((button) => button.getAttribute('tabindex'))).toEqual(['0', '0']);
        expect([selectedButton(other), purchaseVariant(other)]).toEqual([1001, 1001]);
        expect(events.map((detail) => [detail.productId, detail.variationId, detail.synced])).toEqual([[String(PRODUCT), '1002', false]]);

        clickVariant(section.children[0], 1001);
        expect(selectedButtons(section)).toEqual([1001, 1001]);
    });

    it('two tabbed Variation Selectors in one Buy Section switch tabs together, each with its own bar and arrow keys', async () => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        withSecondPicker(section, tabbedSection(PRODUCT).children[0]);
        const widgets = section.querySelectorAll('[data-fluent-cart-product-tab]');
        // Each tab list gets an active bar; a tab sits at 10px per position in its list.
        widgets.forEach((widget) => {
            const tablist = widget.querySelector('[role="tablist"]');
            tablist.insertBefore(new FakeElement({'data-tab-active-bar': ''}), tablist.children[0]);
            tablist.getBoundingClientRect = () => ({left: 0, width: 100});
            tablist.children.forEach((tab, position) => { tab.getBoundingClientRect = () => ({left: position * 10, width: 10}); });
        });
        // Two Quantity blocks: a tab switch treats both alike, never one shown and one hidden.
        const quantityBlocks = [quantityBlock(), quantityBlock()];
        quantityBlocks.forEach((block) => section.append(block));
        const quantityHidden = () => quantityBlocks.map((block) => block.classList.contains('is-hidden'));
        const widgetState = (widget, type) => tabState(widget, type);
        const bar = (widget) => widget.querySelector('[data-tab-active-bar]').style.left;
        await boot(wrapped(section));

        widgets[1].querySelector('[data-tab="subscription"]').click();
        widgets.forEach((widget) => {
            expect(widgetState(widget, 'subscription')).toEqual([true, 'true', '0', true, true]);
            expect(widgetState(widget, 'onetime')).toEqual([false, 'false', '-1', false, false]);
        });
        expect([bar(widgets[0]), bar(widgets[1])]).toEqual(['20px', '20px']);
        expect(new Set(quantityHidden()).size).toBe(1);
        expect([selectedButtons(section), purchaseVariant(section)]).toEqual([[1002, 1002], 1002]);

        widgets[0].querySelector('[data-tab="onetime"]').click();
        widgets.forEach((widget) => expect(widgetState(widget, 'onetime')).toEqual([true, 'true', '0', true, true]));
        expect([bar(widgets[0]), bar(widgets[1])]).toEqual(['10px', '10px']);
        expect(selectedButtons(section)).toEqual([1001, 1001]);

        // Arrow keys stay inside the tab list they started in.
        widgets[0].querySelector('[data-tab="onetime"]').dispatch('keydown', {key: 'ArrowLeft'});
        expect(globalThis.document.activeElement).toBe(widgets[0].querySelector('[data-tab="subscription"]'));
        widgets.forEach((widget) => expect(widgetState(widget, 'subscription')[0]).toBe(true));
    });

    // Quantity shows for a one-time variant only: a subscription is always one.
    const withQuantities = (section, count, hidden = false) => {
        const blocks = Array.from({length: count}, () => quantityBlock());
        blocks.forEach((block) => {
            if (hidden) block.classes.add('is-hidden');
            section.append(block);
        });
        return () => blocks.map((block) => block.classList.contains('is-hidden'));
    };

    it.each([1, 2])('%i Quantity block(s) follow a tab switch both ways, by click and by keyboard', async (count) => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        const hidden = withQuantities(section, count);
        await boot(wrapped(section));
        const tab = (type) => section.querySelector(`[data-tab="${type}"]`);

        tab('subscription').click();
        expect(hidden()).toEqual(Array(count).fill(true));
        tab('onetime').click();
        expect(hidden()).toEqual(Array(count).fill(false));
        tab('onetime').dispatch('keydown', {key: 'ArrowRight'});
        expect(hidden()).toEqual(Array(count).fill(true));
        tab('onetime').dispatch('keydown', {key: 'Enter'});
        expect(hidden()).toEqual(Array(count).fill(false));
    });

    it('a page that starts on the subscription tab shows Quantity on the one-time tab', async () => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        // What the server prints when the default variant is a subscription.
        section.querySelector('.selected[data-fluent-cart-product-variant]').classes.delete('selected');
        section.querySelector('[data-cart-id="1002"]').classes.add('selected');
        const hidden = withQuantities(section, 1, true);
        await boot(wrapped(section));

        expect(hidden()).toEqual([true]);
        section.querySelector('[data-tab="onetime"]').click();
        expect(hidden()).toEqual([false]);
    });

    it('a direct pick between a one-time and a subscription variant, with no tabs, shows and hides Quantity', async () => {
        const section = simpleSection(PRODUCT);
        section.querySelector('[data-cart-id="1001"]').setAttribute('data-payment-type', 'onetime');
        section.querySelector('[data-cart-id="1002"]').setAttribute('data-payment-type', 'subscription');
        const hidden = withQuantities(section, 2);
        await boot(wrapped(section));

        clickVariant(section, 1002);
        expect(hidden()).toEqual([true, true]);
        clickVariant(section, 1001);
        expect(hidden()).toEqual([false, false]);
    });

    it('an advanced pick of a subscription variant hides Quantity, a one-time pick shows it', async () => {
        const section = advancedSection(PRODUCT);
        const wrap = section.querySelector('.fct-advanced-variation-wrap');
        const variantData = JSON.parse(wrap.getAttribute('data-variant-data'));
        Object.keys(variantData).forEach((id) => { variantData[id].payment_type = id === '1003' ? 'subscription' : 'onetime'; });
        wrap.setAttribute('data-variant-data', JSON.stringify(variantData));
        const hidden = withQuantities(section, 1);
        await boot(wrapped(section));

        expect(hidden()).toEqual([false]);
        pickTerm(section, PACKAGES, TWO);
        expect(hidden()).toEqual([true]);
        pickTerm(section, PACKAGES, ONE);
        expect(hidden()).toEqual([false]);
    });

    it('?selected= a subscription variant hides the Quantity the one-time default printed', async () => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        const hidden = withQuantities(section, 1);
        await boot(wrapped(section), 'http://wordpress.test/item/qa/?selected=1002');

        expect([selectedButton(section), hidden()]).toEqual([1002, [true]]);
    });

    // The server starts on `start`; ?selected= (when it names a variant of this product) wins, in every picker of the section.
    it.each([
        ['onetime', 'subscription', 1, null, 'onetime'],
        ['onetime', 'subscription', 1, 1002, 'subscription'],
        ['onetime', 'subscription', 2, 1002, 'subscription'],
        ['subscription', 'onetime', 1, 1001, 'onetime'],
        ['subscription', 'onetime', 2, 1001, 'onetime'],
        ['onetime', 'subscription', 1, 99999, 'onetime'],
        // Only a plain number, as the advanced selector and the server's gallery read it.
        ['onetime', 'subscription', 1, '1002"]', 'onetime'],
        ['subscription', 'onetime', 1, '1001abc', 'subscription'],
        ['onetime', 'subscription', 1, 'x"]', 'onetime'],
        ['subscription', 'onetime', 1, 'abc', 'subscription'],
    ])('starts on the %s tab, ?selected= of the %s tab, %i picker(s), ?selected=%s: shows the %s tab', async (start, other, pickers, selected, shownTab) => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        if (pickers === 2) withSecondPicker(section, tabbedSection(PRODUCT).children[0]);
        if (start === 'subscription') {
            // What the server prints when its starting variant is the subscription one.
            section.querySelectorAll('[data-fluent-cart-product-variant]').forEach((button) => button.classList.toggle('selected', button.getAttribute('data-cart-id') === '1002'));
            section.querySelectorAll('[data-tab], [data-tab-content]').forEach((element) => {
                const type = element.getAttribute('data-tab') || element.getAttribute('id');
                element.classList.toggle('active', type === 'subscription');
            });
        }
        const shownId = shownTab === 'subscription' ? 1002 : 1001;
        await boot(wrapped(section), 'http://wordpress.test/item/qa/' + (selected ? '?selected=' + encodeURIComponent(selected) : ''));

        section.querySelectorAll('[data-fluent-cart-product-tab]').forEach((widget) => {
            expect(widget.querySelector(`[data-tab="${shownTab}"]`).classList.contains('active')).toBe(true);
            expect(widget.querySelector(`[data-tab="${shownTab === 'onetime' ? 'subscription' : 'onetime'}"]`).classList.contains('active')).toBe(false);
            expect(widget.querySelector(`[data-tab-content][id="${shownTab}"]`).classList.contains('active')).toBe(true);
        });
        expect(section.querySelectorAll('.selected[data-fluent-cart-product-variant]').map((button) => Number(button.getAttribute('data-cart-id'))))
            .toEqual(Array(pickers).fill(shownId));
        expect(purchaseVariant(section)).toBe(shownTab === 'subscription' ? 0 : 1001);
    });

    // A subscription start leaves every other variant's price box hidden, the first one too.
    it.each([null, 1001])('a page starting on a subscription variant shows only that variant\'s price, ?selected=%s', async (selected) => {
        globalThis.requestAnimationFrame = () => {};
        const section = tabbedSection(PRODUCT);
        section.querySelectorAll('[data-fluent-cart-product-variant]').forEach((button) => button.classList.toggle('selected', button.getAttribute('data-cart-id') === '1002'));
        // ProductRenderer prints one price box per variant; the start's shows.
        [1001, 1002].forEach((variationId) => section.append(new FakeElement({
            'data-fluent-cart-product-payment-type': '', 'data-product-id': PRODUCT, 'data-variation-id': variationId,
        }, ['fluent-cart-product-variation-content', ...(variationId === 1002 ? [] : ['is-hidden'])])));
        await boot(wrapped(section), 'http://wordpress.test/item/qa/' + (selected ? '?selected=' + selected : ''));

        const shown = section.querySelectorAll('[data-fluent-cart-product-payment-type]')
            .filter((box) => !box.classList.contains('is-hidden'))
            .map((box) => Number(box.getAttribute('data-variation-id')));
        expect(shown).toEqual([selected || 1002]);
    });

    it('two advanced Variation Selectors in one Buy Section follow each other and another section; another product stays', async () => {
        const advancedPicker = () => advancedSection(PRODUCT).children[0];
        const [section, follower, other] = [withSecondPicker(advancedSection(PRODUCT), advancedPicker()), advancedSection(PRODUCT), advancedSection(OTHER)];
        const pickers = section.querySelectorAll('.fct-advanced-variation-wrap');
        const {events} = await boot(wrapped(section, follower, other));
        events.length = 0;

        pickTerm(pickers[1], PACKAGES, TWO);
        expect([selectedTerms(pickers[0]), selectedTerms(pickers[1]), purchaseVariant(section)]).toEqual([[TWO, SITES_10], [TWO, SITES_10], 1003]);
        expect([selectedTerms(follower), purchaseVariant(follower)]).toEqual([[TWO, SITES_10], 1003]);
        expect([selectedTerms(other), purchaseVariant(other)]).toEqual([[ONE, SITES_10], 1001]);
        expect(events.filter((detail) => !detail.synced).map((detail) => detail.variationId)).toEqual([1003]);

        pickTerm(pickers[0], PACKAGES, THREE);
        expect([selectedTerms(pickers[1]), purchaseVariant(section)]).toEqual([[THREE, SITES_50], 1005]);

        pickTerm(follower, PACKAGES, ONE);
        expect([selectedTerms(pickers[0]), selectedTerms(pickers[1]), purchaseVariant(section)]).toEqual([[ONE, SITES_10], [ONE, SITES_10], 1001]);
    });

    // The default Buy Section's per-variant rows, as renderItemPrice() prints them: price, subscription info, bundle list.
    const withDefaultRows = (section, productId) => {
        const rows = (className) => new FakeElement({}, [], [1001, 1002].map((variationId) =>
            new FakeElement({'data-product-id': productId, 'data-variation-id': variationId}, ['fluent-cart-product-variation-content', className, ...(variationId === 1001 ? [] : ['is-hidden'])])));
        const blocks = [rows('fct-product-item-price'), rows('fct-product-payment-type'), rows('fct-bundle-products')];
        blocks.forEach((block) => section.append(block));
        return blocks;
    };

    it('a pick in one product leaves the price and bundle list of another product\'s Buy Section in the same parent', async () => {
        const [picked, bundle] = [simpleSection(PRODUCT), simpleSection(OTHER)];
        const rows = withDefaultRows(bundle, OTHER);
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [picked, bundle])]));

        clickVariant(picked, 1002);

        expect(rows.map(shownVariants)).toEqual([[1001], [1001], [1001]]);
    });

    it('an advanced pick in a Product Info leaves another product\'s bundle list in it', async () => {
        const [picked, bundle] = [advancedSection(PRODUCT), simpleSection(OTHER)];
        const rows = withDefaultRows(bundle, OTHER);
        await boot(new FakeElement({}, [], [new FakeElement({}, ['product-info-block-wrapper'], [picked, bundle])]));

        pickTerm(picked, PACKAGES, TWO);

        expect(rows.map(shownVariants)).toEqual([[1001], [1001], [1001]]);
    });

    it('opening a quick view leaves the page picker; a pick in the quick view moves it', async () => {
        const pageSection = advancedSection(PRODUCT);
        const page = wrapped(pageSection);
        const {SingleProduct} = await boot(page);
        pickTerm(pageSection, SERVICES, SITES_20);

        const modal = new FakeElement({'data-fluent-cart-shop-app-single-product-modal': ''}, [], [new FakeElement({}, [], [advancedSection(PRODUCT)])]);
        page.append(modal);
        SingleProduct.init(modal);
        expect(purchaseVariant(pageSection)).toBe(1002);

        pickTerm(modal, PACKAGES, TWO);
        expect([selectedTerms(pageSection), purchaseVariant(pageSection)]).toEqual([[TWO, SITES_10], 1003]);
    });

    // What the server prints for a block with its own variant: a Stock badge and a Package row per variant.
    const pinnedStock = (productId, variationId, status) => new FakeElement({'data-product-id': productId}, ['fct-product-stock', status], [
        new FakeElement({'data-fct-pinned-variant': variationId}, ['fct-product-stock'], [
            new FakeElement({'data-fluent-cart-product-stock': ''}, ['fct-stock-badge', 'fct_status_badge_' + status]),
        ]),
    ]);
    const pinnedPackage = (productId, variationIds, shownId) => new FakeElement({}, [], variationIds.map((variationId) =>
        new FakeElement({'data-product-id': productId, 'data-variation-id': variationId, 'data-fct-pinned-variant': shownId}, ['fluent-cart-product-variation-content', ...(variationId === shownId ? [] : ['is-hidden'])])));
    const stockState = (stock) => (stock.querySelector('[data-fluent-cart-product-stock]').classList.contains('fct_status_badge_out-of-stock') ? 'out-of-stock' : 'in-stock');

    it('on load a simple Buy Section starts on its selected variant everywhere and leaves blocks with their own variant', async () => {
        // No default: the first variant is sold out, so the server selected the second.
        const button = (variationId, stock, selected, availableStock) => new FakeElement({
            'data-fluent-cart-product-variant': '', 'data-cart-id': variationId, 'data-stock-management': 'yes',
            'data-item-stock': stock, 'data-available-stock': availableStock,
        }, selected ? ['selected'] : []);
        const buyNow = new FakeElement({'data-fluent-cart-direct-checkout-button': '', 'data-url': '/?item_id=', 'data-quantity': '1'});
        const quantity = quantityBlock();
        const section = new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': PRODUCT}, [], [
            button(1001, 'out-of-stock', false, 0), button(1002, 'in-stock', true, 2), addToCart(), buyNow, quantity,
        ]);
        const stock = pinnedStock(PRODUCT, 1001, 'out-of-stock');
        const pkg = pinnedPackage(PRODUCT, [1001, 1002], 1001);
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section]), stock, pkg]));

        expect([purchaseVariant(section), buyNow.getAttribute('href')]).toEqual([1002, '/?item_id=1002&quantity=1']);
        [1, 2, 3].forEach(() => step(quantity, 'increase'));
        expect(quantities(quantity)).toEqual([2]);
        expect([stockState(stock), shownVariants(pkg)]).toEqual(['out-of-stock', [1001]]);

        clickVariant(section, 1002);
        expect([stockState(stock), shownVariants(pkg)]).toEqual(['in-stock', [1002]]);
    });

    it('on load an advanced Buy Section starts on the variant the server names and leaves blocks with their own variant', async () => {
        const section = advancedSection(PRODUCT);
        section.querySelector('.fct-advanced-variation-wrap').setAttribute('data-default-variation-id', '1003');
        const stock = pinnedStock(PRODUCT, 1001, 'out-of-stock');
        const pkg = pinnedPackage(PRODUCT, [1001, 1004], 1001);
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section]), stock, pkg]));

        expect([selectedTerms(section), purchaseVariant(section)]).toEqual([[TWO, SITES_10], 1003]);
        expect([stockState(stock), shownVariants(pkg)]).toEqual(['out-of-stock', [1001]]);

        pickTerm(section, SERVICES, SITES_20);
        expect([stockState(stock), shownVariants(pkg)]).toEqual(['in-stock', [1004]]);
    });

    // A Stock block as the server prints it for the starting variant, here with a filter's custom label.
    const labelledStock = (productId, status, label) => {
        const badge = new FakeElement({'data-fluent-cart-product-stock': ''}, ['fct-stock-badge', 'fct_status_badge_' + status]);
        badge.textContent = label;
        // SingleProduct.js writes the badge through innerHTML.
        Object.defineProperty(badge, 'innerHTML', {set(value) { badge.textContent = value; }, get() { return badge.textContent; }});
        return new FakeElement({'data-product-id': productId}, ['fct-product-stock', status], [new FakeElement({}, [], [badge])]);
    };
    const badgeOf = (stock) => {
        const badge = stock.querySelector('[data-fluent-cart-product-stock]');
        return [badge.classList.contains('fct_status_badge_out-of-stock') ? 'out-of-stock' : 'in-stock', badge.textContent];
    };
    const stockedSection = () => {
        const button = (variationId, stock, selected) => new FakeElement({
            'data-fluent-cart-product-variant': '', 'data-cart-id': variationId, 'data-stock-management': 'yes', 'data-item-stock': stock,
        }, selected ? ['selected'] : []);
        return new FakeElement({'data-fluent-cart-product-pricing-section': '', 'data-product-id': PRODUCT}, [], [
            button(1001, 'out-of-stock', false), button(1002, 'in-stock', true), addToCart(),
        ]);
    };
    const soldOutAdvanced = (soldOutId) => {
        const section = advancedSection(PRODUCT);
        const wrap = section.querySelector('.fct-advanced-variation-wrap');
        const data = JSON.parse(wrap.getAttribute('data-variant-data'));
        data[soldOutId].stock = 'out-of-stock';
        wrap.setAttribute('data-variant-data', JSON.stringify(data));
        wrap.setAttribute('data-default-variation-id', '1003');
        return section;
    };
    const addToCartDisabled = (section) => section.querySelector('[data-fluent-cart-add-to-cart-button]').hasAttribute('disabled');

    it('on load a simple page keeps the server\'s stock label; a pick writes the picked variant\'s', async () => {
        const section = stockedSection();
        const stock = labelledStock(PRODUCT, 'in-stock', 'Low Stock');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]));

        expect(badgeOf(stock)).toEqual(['in-stock', 'Low Stock']);
        expect(addToCartDisabled(section)).toBe(false);

        clickVariant(section, 1001);
        expect(badgeOf(stock)).toEqual(['out-of-stock', 'Out Of Stock']);
        expect(addToCartDisabled(section)).toBe(true);
    });

    it('on load a simple page corrects a server badge that names another status', async () => {
        const section = stockedSection();
        const stock = labelledStock(PRODUCT, 'out-of-stock', 'Out of Stock');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]));

        expect(badgeOf(stock)).toEqual(['in-stock', 'In Stock']);
    });

    it('a simple page opened with ?selected= describes the selected variant, not the starting one', async () => {
        const section = stockedSection();
        const stock = labelledStock(PRODUCT, 'in-stock', 'Low Stock');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]), 'http://wordpress.test/item/qa/?selected=1001');

        expect([purchaseVariant(section), badgeOf(stock), addToCartDisabled(section)]).toEqual([1001, ['out-of-stock', 'Out Of Stock'], true]);
    });

    it('on load an advanced page keeps the server\'s stock label; a pick writes the picked variant\'s', async () => {
        const section = soldOutAdvanced(1004);
        const stock = labelledStock(PRODUCT, 'in-stock', 'Low Stock');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]));

        expect([purchaseVariant(section), badgeOf(stock)]).toEqual([1003, ['in-stock', 'Low Stock']]);

        pickTerm(section, SERVICES, SITES_20);
        expect([purchaseVariant(section), badgeOf(stock), addToCartDisabled(section)]).toEqual([1004, ['out-of-stock', 'Out Of Stock'], true]);
    });

    it('on load an advanced page that starts on a sold-out default keeps it sold out', async () => {
        const section = soldOutAdvanced(1003);
        const stock = labelledStock(PRODUCT, 'out-of-stock', 'Gone');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]));

        expect([purchaseVariant(section), badgeOf(stock), addToCartDisabled(section)]).toEqual([1003, ['out-of-stock', 'Gone'], true]);
    });

    it('an advanced page opened with ?selected= describes the selected variant, not the starting one', async () => {
        const section = soldOutAdvanced(1004);
        const stock = labelledStock(PRODUCT, 'in-stock', 'Low Stock');
        await boot(new FakeElement({}, [], [new FakeElement({}, [], [section, stock])]), 'http://wordpress.test/item/qa/?selected=1004');

        expect([purchaseVariant(section), badgeOf(stock), addToCartDisabled(section)]).toEqual([1004, ['out-of-stock', 'Out Of Stock'], true]);
    });

    // Only a plain number names a variant; anything else leaves the page on its start.
    it.each(['1004abc', '1004.5', '+1004'])('an advanced page opened with ?selected=%s stays on the starting variant', async (selected) => {
        const section = soldOutAdvanced(1004);
        await boot(wrapped(section), 'http://wordpress.test/item/qa/?selected=' + encodeURIComponent(selected));

        expect(purchaseVariant(section)).toBe(1003);
    });
});

describe('productElements', () => {
    afterEach(() => {
        delete globalThis.document;
    });

    it('finds its own product\'s SKU and stock in a shared scope, untagged ones as before, and its tagged ones outside the scope', async () => {
        const root = (productId, attribute, classes) => new FakeElement(productId ? {'data-product-id': productId} : {}, classes, [new FakeElement({[attribute]: ''})]);
        const skuB = root(2669, 'data-fluent-cart-product-sku', ['fct-product-sku']);
        const stockB = root(2669, 'data-fluent-cart-product-stock', ['fct-product-stock']);
        const skuA = root(93149, 'data-fluent-cart-product-sku', ['fct-product-sku']);
        const stockA = root(93149, 'data-fluent-cart-product-stock', ['fct-product-stock']);
        const untaggedStock = root(null, 'data-fluent-cart-product-stock', ['fct-product-stock']);
        const skuAOutside = root(93149, 'data-fluent-cart-product-sku', ['fct-product-sku']);
        const scope = new FakeElement({}, [], [skuB, stockB, skuA, stockA, untaggedStock]);
        const page = new FakeElement({}, [], [scope, skuAOutside]);
        globalThis.document = {querySelectorAll: (selector) => page.querySelectorAll(selector)};
        const {productElements} = await import('../../resources/public/single-product/productVariationContent.js');
        const roots = (elements) => elements.map((element) => element.parentElement);

        expect(roots(productElements(scope, 93149, '[data-fluent-cart-product-sku]'))).toEqual([skuA, skuAOutside]);
        expect(roots(productElements(scope, 93149, '[data-fluent-cart-product-stock]'))).toEqual([stockA, untaggedStock]);
        expect(roots(productElements(scope, 2669, '[data-fluent-cart-product-stock]'))).toEqual([stockB, untaggedStock]);
    });
});
