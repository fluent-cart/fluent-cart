import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const lightbox = vi.hoisted(() => ({albums: []}));
vi.mock('../../resources/public/single-product/lightbox/lightbox', () => ({default: class {
    setAlbum(album) { lightbox.albums.push(album); }
    start() {}
}}));

const WRAPPER = '[data-fluent-cart-product-gallery-wrapper]';
// Fake elements answer closest(WRAPPER) with the gallery that owns them; a nested gallery keeps its own.
const own = (gallery, elements) => elements.forEach((el) => { if (el && !el.owner) el.owner = gallery; });

// Just enough of a container for init(): it answers the selectors the gallery asks for.
function container({image = null, imageRoot = null, strip = null, attributes = {}} = {}) {
    const found = {
        '[data-fluent-cart-single-product-page-product-thumbnail]': image,
        '[data-fluent-cart-single-product-page-product-thumbnail-controls]': strip,
        '.fct-product-gallery-thumb': imageRoot,
    };
    const holder = {
        attributes,
        classList: {contains: () => false},
        getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; },
        closest: () => null,
        querySelector: (selector) => found[selector] ?? null,
        querySelectorAll: (selector) => (found[selector] ? [found[selector]] : []),
    };
    own(holder, Object.values(found));
    return holder;
}

const classList = (initial = []) => {
    const names = new Set(initial);
    return {
        add: (name) => names.add(name),
        remove: (name) => names.delete(name),
        toggle: (name, force) => (force ? names.add(name) : names.delete(name)),
        contains: (name) => names.has(name),
    };
};

// The thumb-button selectors ImageGallery.js uses, enough to filter a fake strip.
const matchesThumb = (btn, selector) => {
    if (!/^(\.active)?\[data-fluent-cart-thumb-control-button\]/.test(selector)) return false;
    if (selector.startsWith('.active') && !btn.classList.contains('active')) return false;
    if (selector.includes(':not(.is-hidden)') && btn.classList.contains('is-hidden')) return false;
    if (selector.includes(':not([data-fct-video-media-id])') && btn.dataset.fctVideoMediaId !== undefined) return false;
    const only = selector.match(/\]\[data-variation-id="([^"]*)"\]/);
    const except = selector.match(/:not\(\[data-variation-id="([^"]*)"\]\)/);
    return (!only || btn.dataset.variationId === only[1]) && (!except || btn.dataset.variationId !== except[1]);
};

const attributeHolder = (attributes = {}) => ({
    attributes,
    getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; },
    setAttribute(name, value) { this.attributes[name] = String(value); },
});

const thumb = (variationId, url) => {
    const btn = {
        ...attributeHolder({tabindex: '-1', 'data-url': url, 'data-variation-id': variationId, 'data-media-id': '0'}),
        dataset: {variationId, mediaId: '0', url},
        classList: classList(),
        handlers: {},
        addEventListener(type, handler) { this.handlers[type] = handler; },
        click() { this.handlers.click?.(); },
        closest(selector) { return selector === WRAPPER ? this.owner : null; },
        querySelector: (selector) => (selector === '[data-fluent-cart-single-product-page-product-thumbnail-controls-thumb]' ? {src: url, alt: url} : null),
    };
    return btn;
};

const strip = (buttons, attributes = {}, seeMore = null) => ({
    ...attributeHolder(attributes),
    buttons,
    seeMore,
    classList: classList(),
    style: {},
    addEventListener: vi.fn(),
    closest(selector) { return selector === WRAPPER ? this.owner : null; },
    querySelector(selector) {
        if (selector === '[data-fluent-cart-gallery-see-more]') return seeMore;
        return buttons.find((btn) => matchesThumb(btn, selector)) ?? null;
    },
    querySelectorAll(selector) { return buttons.filter((btn) => matchesThumb(btn, selector)); },
});

const mainImage = () => ({
    ...attributeHolder({src: 'default.jpg'}),
    dataset: {defaultImageUrl: 'default.jpg'},
    addEventListener: vi.fn(),
    closest(selector) { return selector === WRAPPER ? this.owner : null; },
    parentElement: {style: {}},
    tagName: 'IMG', complete: true,
});

// A gallery wrapper holding any number of Gallery Content images and Gallery Controls strips.
function gallery(images, strips, attributes = {}) {
    const buttons = () => strips.flatMap((one) => one.buttons);
    const holder = {
        ...attributeHolder({'data-product-id': '7', ...attributes}),
        classList: classList(),
        closest: () => null,
        querySelector: () => null,
        querySelectorAll(selector) {
            if (selector === '[data-fluent-cart-single-product-page-product-thumbnail]') return images;
            if (selector === '[data-fluent-cart-single-product-page-product-thumbnail-controls]') return strips;
            if (selector === '[data-fluent-cart-gallery-see-more]') return strips.map((one) => one.seeMore).filter(Boolean);
            return buttons().filter((btn) => matchesThumb(btn, selector));
        },
    };
    own(holder, [...images, ...strips, ...buttons(), ...strips.map((one) => one.seeMore).filter(Boolean)]);
    return holder;
}

const twoStrips = () => [
    strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg')]),
    // Cut short by its thumbnail limit.
    strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg')]),
];
const active = (one) => one.buttons.filter((btn) => btn.classList.contains('active')).map((btn) => btn.dataset.url);

const element = ({attributes = {}, classes = [], root = null} = {}) => ({
    addEventListener: vi.fn(), removeEventListener: vi.fn(), querySelectorAll: () => [], querySelector: () => null,
    getAttribute: (name) => (name in attributes ? attributes[name] : null), setAttribute: vi.fn(), dataset: {},
    classList: {contains: (name) => classes.includes(name)},
    closest(selector) { return selector === WRAPPER ? this.owner : root; },
    tagName: 'IMG', complete: true, parentElement: {style: {}}, style: {}, offsetHeight: 480,
});

// document.querySelector over the advanced selector wraps on the page, honouring a data-product-id filter.
const wrapsOnPage = (...wraps) => (selector) => (selector.startsWith('[data-primary-group-id]')
    ? wraps.find((wrap) => !selector.includes('[data-product-id=') || selector.includes(`[data-product-id="${wrap.getAttribute('data-product-id')}"]`)) ?? null
    : null);

describe('ImageGallery parts', () => {
    let ImageGallery;
    let xZoom;

    beforeEach(async () => {
        xZoom = vi.fn(() => ({}));
        vi.stubGlobal('xZoom', xZoom);
        vi.stubGlobal('window', {
            fluentcart_single_product_vars: {enable_image_zoom: 'yes'},
            addEventListener: vi.fn(),
            matchMedia: () => ({matches: false}),
        });
        vi.stubGlobal('document', {
            querySelector: () => null,
            querySelectorAll: () => [],
            createElement: () => ({style: {}}),
            body: {appendChild: vi.fn()},
        });
        lightbox.albums = [];
        vi.stubGlobal('requestAnimationFrame', (callback) => callback());
        ({default: ImageGallery} = await import('../../resources/public/single-product/ImageGallery.js'));
    });

    afterEach(() => vi.unstubAllGlobals());

    it('inits with only the image', () => {
        expect(() => new ImageGallery().init(container({image: element()}))).not.toThrow();
    });

    it('inits with only the strip', () => {
        expect(() => new ImageGallery().init(container({strip: element(), attributes: {'data-scrollable-thumbs': 'yes'}}))).not.toThrow();
    });

    it('zooms the image unless the block turns zoom off', () => {
        new ImageGallery().init(container({image: element()}));
        expect(xZoom).toHaveBeenCalledTimes(1);

        new ImageGallery().init(container({image: element(), attributes: {'data-enable-zoom': 'no'}}));
        expect(xZoom).toHaveBeenCalledTimes(1);
    });

    it('takes zoom off from the Gallery Content root', () => {
        const root = element({attributes: {'data-enable-zoom': 'no'}});
        new ImageGallery().init(container({image: element({root})}));
        expect(xZoom).not.toHaveBeenCalled();
    });

    // A vertical Gallery Controls block matches its height to the image, like the default left/right strip.
    it('reads scrollable from the strip first and vertical from is-vertical', () => {
        const imageRoot = element();
        const vertical = (scrollable) => element({classes: ['is-vertical'], attributes: {'data-scrollable-thumbs': scrollable}});

        const strip = vertical('yes');
        new ImageGallery().init(container({image: element(), imageRoot, strip, attributes: {'data-scrollable-thumbs': 'no'}}));
        expect(strip.style.maxHeight).toBe('480px');

        const off = vertical('no');
        new ImageGallery().init(container({image: element(), imageRoot, strip: off, attributes: {'data-scrollable-thumbs': 'yes'}}));
        expect(off.style.maxHeight).toBeUndefined();

        const horizontal = element({attributes: {'data-scrollable-thumbs': 'yes'}});
        new ImageGallery().init(container({image: element(), imageRoot, strip: horizontal}));
        expect(horizontal.style.maxHeight).toBeUndefined();
    });

    it('a thumb in one strip updates every image and every strip', () => {
        const images = [mainImage(), mainImage()];
        const strips = twoStrips();
        new ImageGallery().init(gallery(images, strips));

        strips[1].buttons[1].click();
        expect(images.map((image) => image.getAttribute('src'))).toEqual(['b.jpg', 'b.jpg']);
        expect(strips.map(active)).toEqual([['b.jpg'], ['b.jpg']]);
        expect(strips[0].buttons[1].getAttribute('aria-pressed')).toBe('true');

        // The second strip lacks c.jpg; its first thumb keeps it reachable by keyboard.
        strips[0].buttons[2].click();
        expect(strips.map(active)).toEqual([['c.jpg'], []]);
        expect(strips[1].buttons[0].getAttribute('tabindex')).toBe('0');
    });

    it('a variation change updates every image and every strip', () => {
        const images = [mainImage(), mainImage()];
        const strips = twoStrips();
        new ImageGallery().init(gallery(images, strips));

        const [, onVariationChange] = window.addEventListener.mock.calls
            .find(([name]) => name === 'fluentCartSingleProductVariationChanged');
        onVariationChange({detail: {productId: '7', variationId: '5'}});

        expect(images.map((image) => image.getAttribute('src'))).toEqual(['b.jpg', 'b.jpg']);
        expect(strips.map(active)).toEqual([['b.jpg'], ['b.jpg']]);
    });

    const variationChanged = (variationId) => {
        const [, onVariationChange] = window.addEventListener.mock.calls
            .find(([name]) => name === 'fluentCartSingleProductVariationChanged');
        onVariationChange({detail: {productId: '7', variationId}});
    };

    // A gallery of Gallery Content only has no strip; the wrapper carries the image data.
    it('a content-only gallery changes image on a variation and opens the lightbox', () => {
        const images = [mainImage(), mainImage()];
        new ImageGallery().init(gallery(images, [], {
            'data-variant-first-media-map': JSON.stringify({0: {id: 0, url: 'a.jpg'}, 5: {id: 0, url: 'b.jpg'}}),
            'data-all-gallery-images': JSON.stringify([
                {url: 'a.jpg', title: 'A', variation_id: '0'},
                {url: 'b.jpg', title: 'B', variation_id: '5'},
            ]),
        }));

        variationChanged('5');
        expect(images.map((image) => image.getAttribute('src'))).toEqual(['b.jpg', 'b.jpg']);

        const [, open] = images[0].addEventListener.mock.calls.find(([name]) => name === 'click');
        open({currentTarget: images[0], target: images[0]});
        expect(lightbox.albums).toHaveLength(1);
        expect(lightbox.albums[0].map((image) => image.link)).toEqual(['b.jpg', 'a.jpg']);
    });

    // Another product's gallery inside this one (e.g. through Product Info) binds its own parts.
    it('ignores the parts of a nested gallery', () => {
        const innerImage = mainImage();
        const innerStrip = strip([thumb('0', 'x.jpg'), thumb('9', 'y.jpg')]);
        gallery([innerImage], [innerStrip], {'data-product-id': '8'});

        const outerImage = mainImage();
        const outerStrip = strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg')]);
        new ImageGallery().init(gallery([outerImage, innerImage], [outerStrip, innerStrip]));

        outerStrip.buttons[1].click();
        expect(outerImage.getAttribute('src')).toBe('b.jpg');
        expect(innerImage.getAttribute('src')).toBe('default.jpg');
        expect(active(innerStrip)).toEqual([]);
        // The outer gallery attached nothing to the nested strip.
        expect(innerStrip.buttons[1].handlers.click).toBeUndefined();
        expect(innerImage.addEventListener).not.toHaveBeenCalled();
    });

    it('a single image and strip behave as before', () => {
        const image = mainImage();
        const only = strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg')]);
        new ImageGallery().init(gallery([image], [only]));

        only.buttons[1].click();
        expect(image.getAttribute('src')).toBe('b.jpg');
        expect(active(only)).toEqual(['b.jpg']);
        expect(only.buttons.map((btn) => btn.getAttribute('tabindex'))).toEqual(['-1', '0']);
    });
    // "Selected variation only": the strip shows the picked variant's images and the shared ones (variation 0).
    const byVariants = (attributes = {}, seeMore = null) => strip(
        [thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg')],
        {'data-thumbnail-mode': 'by-variants', 'data-selected-variation-id': '5', ...attributes},
        seeMore,
    );
    const shown = (one) => one.buttons.filter((btn) => !btn.classList.contains('is-hidden')).map((btn) => btn.dataset.url);

    it('a selected-variation strip shows only that variant and the shared images', () => {
        const image = mainImage();
        const filtered = byVariants();
        const all = strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg')]);
        new ImageGallery().init(gallery([image], [filtered, all]));

        variationChanged('6');
        expect(shown(filtered)).toEqual(['a.jpg', 'c.jpg']);
        // Each strip follows its own setting.
        expect(shown(all)).toEqual(['a.jpg', 'b.jpg', 'c.jpg']);
        expect(active(filtered)).toEqual(['c.jpg']);
        expect(image.getAttribute('src')).toBe('c.jpg');
    });

    it('a variant without images shows the shared images and selects the first', () => {
        const image = mainImage();
        const filtered = byVariants();
        new ImageGallery().init(gallery([image], [filtered]));

        variationChanged('6');
        variationChanged('9');
        expect(shown(filtered)).toEqual(['a.jpg']);
        expect(active(filtered)).toEqual(['a.jpg']);
        expect(image.getAttribute('src')).toBe('a.jpg');
        expect(filtered.buttons[0].getAttribute('tabindex')).toBe('0');
    });

    it('the thumbnail limit and See more count only the shown thumbs', () => {
        const count = {textContent: '1'};
        const seeMore = {...attributeHolder({'aria-label': 'View all 1 more images'}), classList: classList(['is-hidden']), querySelector: () => count, closest: () => null, addEventListener: vi.fn()};
        const filtered = strip(
            [thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg'), thumb('6', 'd.jpg'), thumb('6', 'e.jpg')],
            {'data-thumbnail-mode': 'by-variants', 'data-max-thumbnails': '2'},
            seeMore,
        );
        new ImageGallery().init(gallery([mainImage()], [filtered]));

        variationChanged('6');
        expect(shown(filtered)).toEqual(['a.jpg', 'c.jpg']);
        expect(seeMore.classList.contains('is-hidden')).toBe(false);
        expect(count.textContent).toBe('2');
        expect(seeMore.getAttribute('aria-label')).toBe('View all 2 more images');

        variationChanged('5');
        expect(shown(filtered)).toEqual(['a.jpg', 'b.jpg']);
        expect(seeMore.classList.contains('is-hidden')).toBe(true);
    });

    it('the lightbox album of a selected-variation strip holds that variant and the shared images', () => {
        const image = mainImage();
        new ImageGallery().init(gallery([image], [byVariants()]));

        variationChanged('6');
        const [, open] = image.addEventListener.mock.calls.find(([name]) => name === 'click');
        open({currentTarget: image, target: image});
        expect(lightbox.albums[0].map((one) => one.link)).toEqual(['a.jpg', 'c.jpg']);
    });

    // Advanced variations: sizes of one colour share its images, printed once under the colour's first variant.
    it('an advanced variant shows its colour group', () => {
        const wrap = {
            getAttribute: (name) => ({
                'data-primary-group-id': '1',
                'data-attribute-config': JSON.stringify({1: [10, 11], 2: [20, 21]}),
                'data-variation-map': JSON.stringify({'10_20': 5, '10_21': 6, '11_20': 7, '11_21': 8}),
                'data-product-id': '7',
            })[name] ?? null,
            querySelector: () => null,
        };
        document.querySelector = wrapsOnPage(wrap);
        const image = mainImage();
        const filtered = strip(
            [thumb('0', 'a.jpg'), thumb('5', 'red.jpg'), thumb('7', 'blue.jpg')],
            {
                'data-thumbnail-mode': 'by-variants',
                'data-variant-first-media-map': JSON.stringify({5: {id: 0, url: 'red.jpg'}, 6: {id: 0, url: 'red.jpg'}, 7: {id: 0, url: 'blue.jpg'}, 8: {id: 0, url: 'blue.jpg'}}),
            },
        );
        new ImageGallery().init(gallery([image], [filtered]));

        variationChanged('8');
        expect(shown(filtered)).toEqual(['a.jpg', 'blue.jpg']);
        expect(active(filtered)).toEqual(['blue.jpg']);

        variationChanged('6');
        expect(shown(filtered)).toEqual(['a.jpg', 'red.jpg']);
        expect(image.getAttribute('src')).toBe('red.jpg');

        // A colour picked before a full combination filters by the colour.
        const [, onColour] = window.addEventListener.mock.calls.find(([name]) => name === 'fluentCartAdvVariationImageChanged');
        onColour({detail: {productId: '7', termId: 11}});
        expect(shown(filtered)).toEqual(['a.jpg', 'blue.jpg']);
        expect(active(filtered)).toEqual(['blue.jpg']);
    });
    // A See more button of a fake strip: it opens the lightbox on click.
    const seeMoreOf = () => ({
        ...attributeHolder({'aria-label': 'View all 1 more images'}),
        classList: classList(),
        querySelector: () => null,
        handlers: {},
        addEventListener(type, handler) { this.handlers[type] = handler; },
        closest(selector) { return selector === WRAPPER ? this.owner : this.strip; },
    });

    // ?selected= picks a variant before the gallery listens: it reads the picked button.
    it('starts a selected-variation strip on the variant already picked', () => {
        const picked = {dataset: {cartId: '6'}, closest: () => ({getAttribute: () => '7'})};
        document.querySelectorAll = (selector) => (selector === '.selected[data-fluent-cart-product-variant]' ? [picked] : []);
        const image = mainImage();
        const filtered = byVariants();
        filtered.buttons[2].classList.add('is-hidden');
        new ImageGallery().init(gallery([image], [filtered]));

        expect(shown(filtered)).toEqual(['a.jpg', 'c.jpg']);
        expect(active(filtered)).toEqual(['c.jpg']);
        expect(image.getAttribute('src')).toBe('c.jpg');
    });

    it('starts on the colour the advanced selector already picked', () => {
        const swatch = {getAttribute: (name) => (name === 'data-term-id' ? '11' : null)};
        const wrap = {
            getAttribute: (name) => ({
                'data-primary-group-id': '1',
                'data-attribute-config': JSON.stringify({1: [10, 11], 2: [20, 21]}),
                'data-variation-map': JSON.stringify({'10_20': 5, '10_21': 6, '11_20': 7, '11_21': 8}),
                'data-product-id': '7',
            })[name] ?? null,
            querySelector: (selector) => (selector.includes('.fct-swatch-item') ? swatch : null),
        };
        document.querySelector = wrapsOnPage(wrap);
        const image = mainImage();
        const filtered = strip([thumb('0', 'a.jpg'), thumb('5', 'red.jpg'), thumb('7', 'blue.jpg')], {'data-thumbnail-mode': 'by-variants', 'data-selected-variation-id': '5'});
        filtered.buttons[2].classList.add('is-hidden');
        new ImageGallery().init(gallery([image], [filtered]));

        expect(shown(filtered)).toEqual(['a.jpg', 'blue.jpg']);
        expect(active(filtered)).toEqual(['blue.jpg']);
        expect(image.getAttribute('src')).toBe('blue.jpg');
    });

    it('a second, selected-variation strip opens See more on its variant', () => {
        const seeMore = seeMoreOf();
        const filtered = byVariants({'data-selected-variation-id': '6'}, seeMore);
        seeMore.strip = filtered;
        new ImageGallery().init(gallery([mainImage()], [strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg')]), filtered]));

        seeMore.handlers.click();
        expect(lightbox.albums[0].map((one) => one.link)).toEqual(['a.jpg', 'c.jpg']);
    });

    // A one-variant product prints no mode on its strip: the gallery's mode does not narrow the lightbox.
    it('a strip without a mode opens the lightbox on every image', () => {
        const image = mainImage();
        const only = strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg')]);
        new ImageGallery().init(gallery([image], [only], {'data-thumbnail-mode': 'by-variants'}));

        only.buttons[1].click();
        const [, open] = image.addEventListener.mock.calls.find(([name]) => name === 'click');
        open({currentTarget: image, target: image});
        expect(lightbox.albums).toHaveLength(1);
    });
    // An advanced photo of two colours prints once and lists both.
    it('a thumb shows for every variation it lists', () => {
        const filtered = byVariants();
        filtered.buttons[1].dataset.variationIds = '5,6';
        new ImageGallery().init(gallery([mainImage()], [filtered]));

        variationChanged('6');
        expect(shown(filtered)).toEqual(['a.jpg', 'b.jpg', 'c.jpg']);
        variationChanged('9');
        expect(shown(filtered)).toEqual(['a.jpg']);
    });

    it('the main image lightbox opens on a thumb the filtered strip hides', () => {
        const image = mainImage();
        const all = strip([thumb('0', 'a.jpg'), thumb('5', 'b.jpg'), thumb('6', 'c.jpg')]);
        new ImageGallery().init(gallery([image], [byVariants(), all]));

        all.buttons[2].click();
        const [, open] = image.addEventListener.mock.calls.find(([name]) => name === 'click');
        open({currentTarget: image, target: image});
        expect(lightbox.albums).toHaveLength(1);
        expect(lightbox.albums[0].map((one) => one.link)).toContain('c.jpg');
    });
    // The server already started on ?selected=, but the variation picker cleared the highlight before the gallery listened.
    it('selects a thumb when the picked variant has none highlighted', () => {
        const picked = {dataset: {cartId: '6'}, closest: () => ({getAttribute: () => '7'})};
        document.querySelectorAll = (selector) => (selector === '.selected[data-fluent-cart-product-variant]' ? [picked] : []);
        const image = mainImage();
        const filtered = byVariants({'data-selected-variation-id': '6'});
        filtered.buttons[1].classList.add('is-hidden');
        new ImageGallery().init(gallery([image], [filtered]));

        expect(active(filtered)).toEqual(['c.jpg']);
        expect(image.getAttribute('src')).toBe('c.jpg');
    });
    // Product 9's advanced selector sits on the page too; this simple product's strip must ignore it.
    it('another product\'s advanced selector leaves a selected-variation strip alone', () => {
        const other = {
            getAttribute: (name) => ({
                'data-primary-group-id': '1',
                'data-attribute-config': JSON.stringify({1: [10, 11]}),
                'data-variation-map': JSON.stringify({10: 90, 11: 91}),
                'data-product-id': '9',
            })[name] ?? null,
            // Its colour 10 is picked.
            querySelector: (selector) => (selector.includes('.fct-swatch-item') ? {getAttribute: () => '10'} : null),
        };
        document.querySelector = wrapsOnPage(other);
        const image = mainImage();
        const filtered = byVariants();
        filtered.buttons[2].classList.add('is-hidden');
        new ImageGallery().init(gallery([image], [filtered]));

        expect(shown(filtered)).toEqual(['a.jpg', 'b.jpg']);

        variationChanged('6');
        expect(shown(filtered)).toEqual(['a.jpg', 'c.jpg']);
        expect(active(filtered)).toEqual(['c.jpg']);
        expect(image.getAttribute('src')).toBe('c.jpg');
    });

    // A Quick View opening binds its own gallery; the page's galleries keep their state and zoom.
    it('opening a quick view binds only the new gallery', async () => {
        vi.resetModules();
        ({default: ImageGallery} = await import('../../resources/public/single-product/ImageGallery.js'));
        window.FluentCartImageGallery = ImageGallery;
        const listener = (type) => window.addEventListener.mock.calls.find(([name]) => name === type)[1];
        const pageGallery = gallery([mainImage()], [strip([thumb('0', 'a.jpg')])]);
        const modalGallery = gallery([mainImage()], [strip([thumb('0', 'x.jpg')])], {'data-product-id': '8'});
        const galleries = [pageGallery];
        document.querySelectorAll = (selector) => (selector === WRAPPER ? galleries : []);
        listener('fluent_cart_app_loaded')();

        const init = vi.spyOn(ImageGallery.prototype, 'init');
        galleries.push(modalGallery);
        listener('fluentCartSingleProductModalOpened')({detail: {productId: '8'}});

        expect(init.mock.calls.map(([bound]) => bound)).toEqual([modalGallery]);
    });

    // A host replaced one gallery's children and called FluentCartSingleProduct.reinit(root).
    it('a host reinit rebinds the galleries in its root and leaves the others alone', async () => {
        vi.resetModules();
        ({default: ImageGallery} = await import('../../resources/public/single-product/ImageGallery.js'));
        window.FluentCartImageGallery = ImageGallery;
        const listener = (type) => window.addEventListener.mock.calls.find(([name]) => name === type)[1];
        const hostImage = mainImage();
        const hostStrips = [strip([thumb('0', 'a.jpg')])];
        const hostGallery = gallery([hostImage], hostStrips, {'data-product-id': '8'});
        const pageImage = mainImage();
        const pageGallery = gallery([pageImage], [strip([thumb('0', 'p.jpg')])]);
        const clickSignal = (image) => image.addEventListener.mock.calls.find(([type]) => type === 'click')[2].signal;
        document.querySelectorAll = (selector) => (selector === WRAPPER ? [pageGallery, hostGallery] : []);
        listener('fluent_cart_app_loaded')();
        const firstBinding = clickSignal(hostImage);

        const fresh = strip([thumb('0', 'n1.jpg'), thumb('0', 'n2.jpg')]);
        hostStrips.splice(0, 1, fresh);
        own(hostGallery, [fresh, ...fresh.buttons]);
        const root = {matches: () => false, querySelectorAll: (selector) => (selector === WRAPPER ? [hostGallery] : [])};
        const init = vi.spyOn(ImageGallery.prototype, 'init');
        listener('fluentCartSingleProductModalOpened')({detail: {source: 'external', root}});

        expect(init.mock.calls.map(([bound]) => bound)).toEqual([hostGallery]);
        fresh.buttons[1].click();
        expect(hostImage.getAttribute('src')).toBe('n2.jpg');
        // The kept image is bound once: the first binding's listeners are gone.
        expect(firstBinding.aborted).toBe(true);
        expect(clickSignal(pageImage).aborted).toBe(false);
    });
});
