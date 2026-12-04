import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

// Scroll paging stopped after one extra page: the new last card reported while a load was
// finishing, that report was dropped, and threshold 1.0 never counted a cut-off card.

let observers;

class FakeIntersectionObserver {
    constructor(callback, options) {
        this.callback = callback;
        this.options = options;
        this.targets = [];
        this.paused = false; // a hidden tab: the browser sends no reports
        observers.push(this);
    }

    observe(target) {
        this.targets.push(target);
        // Like a real observer: one report of the current state, none after disconnect().
        queueMicrotask(() => {
            if (!this.paused && this.targets.includes(target)) {
                this.callback([{target, isIntersecting: target.visible}]);
            }
        });
    }

    disconnect() {
        this.targets = [];
    }
}

const node = (extra = {}) => ({
    getAttribute: () => null,
    removeAttribute: () => {},
    querySelector: () => null,
    querySelectorAll: () => [],
    ...extra,
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('ScrollPaginator loads the next page', () => {
    let ScrollPaginator;

    beforeEach(async () => {
        observers = [];
        globalThis.window = {
            fluentCartRestVars: {rest: {url: 'http://shop.test/wp-json/fluent-cart/v2'}},
            location: 'http://shop.test/shop/',
            addEventListener: () => {},
        };
        globalThis.document = {querySelector: () => null, querySelectorAll: () => []};
        globalThis.DOMParser = class {
            parseFromString() {
                return {querySelector: () => null};
            }
        };
        globalThis.IntersectionObserver = FakeIntersectionObserver;
        ScrollPaginator = (await import('../../resources/public/product-page/Paginator/ScrollPaginator.js')).default;
    });

    afterEach(() => {
        vi.useRealTimers();
        delete globalThis.window;
        delete globalThis.document;
        delete globalThis.DOMParser;
        delete globalThis.IntersectionObserver;
    });

    // The first load starts on page load, as the last server-rendered card is in view.
    async function start() {
        const cards = [node(), node({visible: true})];
        const productList = node({children: cards});
        const container = node({
            querySelector: (selector) => (selector === '[data-fluent-cart-shop-app-product-list]' ? productList : null),
            querySelectorAll: (selector) => (selector === '[data-fluent-cart-shop-app-single-product]' ? cards : []),
        });
        const paginator = new ScrollPaginator(container, {}, {}, 'shop', 4);
        paginator.loadData = vi.fn(() => {
            paginator.loading = true;
            paginator.onLoadingData();
        });
        paginator.renderNewProducts = () => cards.push(node({visible: true}));
        await flush();

        return {paginator, cards};
    }

    // A response with cards: they render, then the request finishes 500ms later.
    async function finishLoad(paginator, {withCards = true} = {}) {
        if (withCards) {
            paginator.onDataLoaded({products: {views: '<div></div>'}}, '<div></div>');
        } else {
            paginator.onDataLoadError(new Error('offline'));
        }
        await flush();
        vi.useFakeTimers();
        paginator.onApiCallFinished();
        vi.advanceTimersByTime(500);
        vi.useRealTimers();
        await flush();
    }

    it('counts a last card that is only partly on screen', async () => {
        await start();

        expect(observers[0].options.threshold).toContain(0);
    });

    it('loads on when the new last card came into view during the load', async () => {
        const {paginator} = await start();
        expect(paginator.loadData).toHaveBeenCalledTimes(1);

        await finishLoad(paginator);

        expect(paginator.loadData).toHaveBeenCalledTimes(2);
    });

    // Guards for the change above: each fails if the re-check loads without a real report.
    it('does not load again when the load added no card', async () => {
        const {paginator} = await start();

        await finishLoad(paginator, {withCards: false});

        expect(paginator.loadData).toHaveBeenCalledTimes(1);
    });

    it('does not load in a hidden tab, where the browser sends no reports', async () => {
        const {paginator} = await start();
        observers[0].paused = true;

        await finishLoad(paginator);

        expect(paginator.loadData).toHaveBeenCalledTimes(1);
    });

    it('does not load while another request, such as a filter, is still running', async () => {
        const {paginator} = await start();
        paginator.onLoadingData();

        await finishLoad(paginator);

        expect(paginator.loadData).toHaveBeenCalledTimes(1);
    });
});

// A filter applied during a scroll load: when the scroll response came back last, its
// old-filter products joined the new list and its cursor replaced the new one.
describe('ScrollPaginator drops a response that a filter replaced', () => {
    let ScrollPaginator;
    let responses;

    beforeEach(async () => {
        observers = [];
        responses = [];
        globalThis.window = {
            fluentCartRestVars: {rest: {url: 'http://shop.test/wp-json/fluent-cart/v2'}},
            location: 'http://shop.test/shop/',
            addEventListener: () => {},
        };
        globalThis.document = {querySelector: () => null, querySelectorAll: () => []};
        // The cursor of each response is read from its first card.
        globalThis.DOMParser = class {
            parseFromString(views) {
                return {querySelector: () => node({getAttribute: (name) => (name === 'data-fluent-cart-cursor' ? views + '-cursor' : null)})};
            }
        };
        globalThis.IntersectionObserver = FakeIntersectionObserver;
        // Like a browser: an aborted request rejects with an AbortError.
        globalThis.fetch = vi.fn((url, options = {}) => new Promise((resolve, reject) => {
            responses.push(resolve);
            if (options.signal) {
                options.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), {name: 'AbortError'})));
            }
        }));
        ScrollPaginator = (await import('../../resources/public/product-page/Paginator/ScrollPaginator.js')).default;
    });

    afterEach(() => {
        delete globalThis.window;
        delete globalThis.document;
        delete globalThis.DOMParser;
        delete globalThis.IntersectionObserver;
        delete globalThis.fetch;
    });

    const reply = async (index, views) => {
        responses[index]({json: () => ({products: {views, next_cursor: null}})});
        await flush();
    };

    it('keeps only the filter results and their cursor', async () => {
        const productList = node({children: []});
        const container = node({
            querySelector: (selector) => (selector === '[data-fluent-cart-shop-app-product-list]' ? productList : null),
        });
        const paginator = new ScrollPaginator(container, {}, {}, 'shop', 4);
        paginator.cursor = 'first-page-cursor';
        paginator.usingCursor = true;
        paginator.productView = {};
        const rendered = [];
        paginator.renderNewProducts = (views) => rendered.push(views);
        paginator.clearContainer = () => rendered.splice(0);

        paginator.loadData();
        paginator.beforeFiltering();
        paginator.loadData(true);
        await reply(1, 'new-filter');
        await reply(0, 'old-filter');

        expect(rendered).toEqual(['new-filter']);
        expect(paginator.cursor).toBe('new-filter-cursor');
    });

    // Released early, a scroll load could start with the new filters and drop the filter response.
    it('stays loading while the filter request still runs after the dropped one finished', async () => {
        const paginator = new ScrollPaginator(node({querySelector: () => null}), {}, {}, 'shop', 4);
        paginator.cursor = 'first-page-cursor';
        paginator.usingCursor = true;
        paginator.productView = {};
        paginator.renderNewProducts = () => {};
        paginator.clearContainer = () => {};

        vi.useFakeTimers();
        paginator.loadData();
        paginator.beforeFiltering();
        paginator.loadData(true);
        responses[0]({json: () => ({products: {views: 'old-filter'}})});
        await vi.advanceTimersByTimeAsync(500);
        const loadingWhileFilterRuns = paginator.loading;
        responses[1]({json: () => ({products: {views: 'new-filter'}})});
        await vi.advanceTimersByTimeAsync(500);
        vi.useRealTimers();

        expect(loadingWhileFilterRuns).toBe(true);
        expect(paginator.loading).toBe(false);
    });

    // The server ignored a cursor it could not resume and served page 1 again.
    it('replaces the list instead of appending when the server restarted the cursor', async () => {
        const paginator = new ScrollPaginator(node({querySelector: () => null}), {}, {}, 'shop', 4);
        paginator.cursor = 'stale-cursor';
        paginator.usingCursor = true;
        paginator.productView = {};
        const rendered = ['page-1', 'page-2'];
        paginator.renderNewProducts = (views) => rendered.push(views);
        paginator.clearContainer = () => rendered.splice(0);

        paginator.loadData();
        responses[0]({json: () => ({products: {views: 'restarted-page-1', cursor_restarted: true}})});
        await flush();

        expect(rendered).toEqual(['restarted-page-1']);
    });

    // A replaced request that hangs must not keep the new list from loading more.
    it('stops loading once the filter results render, even if the replaced request never ends', async () => {
        const paginator = new ScrollPaginator(node({querySelector: () => null}), {}, {}, 'shop', 4);
        paginator.cursor = 'first-page-cursor';
        paginator.usingCursor = true;
        paginator.productView = {};
        paginator.renderNewProducts = () => {};
        paginator.clearContainer = () => {};

        vi.useFakeTimers();
        paginator.loadData();
        paginator.beforeFiltering();
        paginator.loadData(true);
        responses[1]({json: () => ({products: {views: 'new-filter'}})});
        await vi.advanceTimersByTimeAsync(500);
        vi.useRealTimers();

        expect(paginator.loading).toBe(false);
        expect(paginator.cursor).toBe('new-filter-cursor');
    });
});
