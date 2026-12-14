import {afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {defineComponent, h, nextTick} from 'vue';

/**
 * Bulk Edit table. A first page shorter than the table loads the next page without a scroll
 * (24231). A list emptied by a search comes back at the top, not at the old scroll offset (24232).
 * The Image and Status columns are wide enough for their translated headers (23554).
 */

const hoisted = vi.hoisted(() => ({scrollEmit: null, props: null}));

vi.hoisted(() => {
    globalThis.window = globalThis.window || {};
    globalThis.window.addEventListener = globalThis.window.addEventListener || (() => {});
    globalThis.window.removeEventListener = globalThis.window.removeEventListener || (() => {});
    // Vue reads document.createElement once at import; the fake renderer does the rest.
    globalThis.document = globalThis.document || {createElement: () => ({}), body: {classList: {add() {}, remove() {}}}};
});

const rest = vi.hoisted(() => ({get: vi.fn(), post: vi.fn(), delete: vi.fn()}));

vi.mock('@/utils/http/Rest', () => ({default: rest}));
vi.mock('@/utils/Notify', () => ({default: {success() {}, error() {}, info() {}}}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text, translateNumber: n => String(n)}));
vi.mock('@/utils/Storage', () => ({default: {get: () => '', set() {}}}));
vi.mock('vue-router', () => ({useRoute: () => ({query: {}})}));
vi.mock('element-plus', () => ({ElMessageBox: {confirm: vi.fn()}}));
vi.mock('@element-plus/icons-vue', () => ({Loading: {render: () => null}, WarningFilled: {render: () => null}}));
vi.mock('@/utils/KeyboardShortcut', () => ({default: () => ({bind() {}, reset() {}})}));
vi.mock('@/Bits/Components/Card/Card.js', async () => {
    const {defineComponent: define, h: create} = await import('vue');
    const box = define({setup: (props, {slots}) => () => create('div', slots.default?.())});
    return {Container: box, Header: box, Body: box, __v_isRef: false, __v_skip: true};
});
vi.mock('@/Modules/Products/BulkInsert/ResizeableColumns.vue', async () => {
    const {defineComponent: define, h: create} = await import('vue');
    return {
        default: define({
            props: {columns: Array, stickyLast: Boolean},
            emits: ['scroll', 'resize-end'],
            setup(props, {slots, emit}) {
                hoisted.props = props;
                hoisted.scrollEmit = (event) => emit('scroll', event);
                return () => create('div', {class: 'resizable-stub'}, slots.default ? slots.default() : []);
            },
        }),
    };
});
vi.mock('@/Bits/Components/Layout/PageHeading.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Animation.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/TableNew/Components/AdvancedFilter/AdvancedFilter.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/TableNew/FilterTabs.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Buttons/IconButton.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkPriceInput.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkPaymentTypeCell.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkIntervalSelect.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkTrialDaysInput.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkComparePriceInput.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkCategorySelect.vue', () => ({default: {render: () => null}}));
vi.mock('@/Modules/Products/BulkShared/BulkEditorCell.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Attachment/BulkMediaPicker.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Inputs/WpEditor.vue', () => ({default: {render: () => null}}));

import BulkEdit from '@/Modules/Products/BulkEdit/BulkEdit.vue';
import bulkEditModel from '@/Models/BulkEditModel';
import {byClass, FakeNode, renderer} from './support/fake-dom-renderer.js';

const ROW_HEIGHT = 43;
const VIEWPORT = 418;

// What the browser reports for the table: the rows' height, and the scroll box's viewport.
const view = {clientHeight: VIEWPORT, scrollTop: 0};
const rowsHeight = (product) => ROW_HEIGHT * (product.detail.variation_type === 'simple' ? 1 : 1 + product.variants.length);
const heightOf = (products) => products.reduce((sum, product) => sum + rowsHeight(product), 0);

// The scroll height never drops: a variant collapse animates, so the DOM still shows the old height
// when the page checks for more products.
const originalQuerySelector = FakeNode.prototype.querySelector;
beforeAll(() => {
    FakeNode.prototype.querySelector = function (selector) {
        if (selector !== '.resizable-table' || !bulkEditModel.data.products.length) return null;
        return {
            clientHeight: view.clientHeight,
            scrollHeight: heightOf(bulkEditModel.data.products),
            scrollTop: view.scrollTop,
        };
    };
});
afterAll(() => {
    FakeNode.prototype.querySelector = originalQuerySelector;
});

const simple = (id) => ({
    ID: id,
    post_title: `Product ${id}`,
    post_status: 'publish',
    post_content: '',
    post_excerpt: '',
    gallery: [],
    categories: [],
    view_url: '',
    detail: {variation_type: 'simple', fulfillment_type: 'physical', manage_stock: 0},
    variants: [{id: id * 10, sku: '', item_price: 0, other_info: {payment_type: 'onetime'}}],
});

const variable = (id, count) => ({
    ...simple(id),
    detail: {variation_type: 'simple_variations', fulfillment_type: 'physical', manage_stock: 0},
    variants: Array.from({length: count}, (_, i) => ({id: id * 100 + i, variation_title: `V${i}`, sku: '', item_price: 0, other_info: {payment_type: 'onetime'}})),
});

let catalog = [];
const pageOf = ({page = 1, per_page: perPage = 5, search = ''} = {}) => {
    const list = search ? [] : catalog;
    return {products: list.slice((page - 1) * perPage, page * perPage), page, per_page: perPage, total: list.length};
};

const settle = async () => {
    for (let tick = 0; tick < 40; tick++) {
        await Promise.resolve();
        await nextTick();
    }
};

const scrollTo = async (top) => {
    view.scrollTop = top;
    hoisted.scrollEmit({target: {scrollTop: top}});
    await settle();
};

const bulkEditCalls = () => rest.get.mock.calls.filter(([url]) => url === 'products/bulk-edit-data');

let app = null;
let root = null;

const mountPage = async () => {
    app = renderer.createApp(BulkEdit);
    const translate = (text, ...args) => args.reduce((out, arg) => out.replace('%s', arg), text);
    // The script reads self.$t from the instance context, which app globals do not reach.
    app.mixin({beforeCreate() { this.$t = translate; }});
    root = new FakeNode('div');
    app.mount(root);
    await settle();
    return root;
};

beforeEach(() => {
    let clock = 0;
    vi.spyOn(Date, 'now').mockImplementation(() => (clock += 1000));
    catalog = Array.from({length: 40}, (_, i) => simple(i + 1));
    rest.get.mockImplementation(async (url, params = {}) => {
        if (url === 'products/fetch-term') return {taxonomies: {}};
        return pageOf(params);
    });
    bulkEditModel.data.products = [];
    bulkEditModel.data.search = '';
    bulkEditModel.data.searching = false;
    bulkEditModel.data.selectedView = 'all';
    bulkEditModel.data.filterType = 'simple';
    bulkEditModel.data.pagination = {page: 1, per_page: 5, total: 0, hasMore: false};
    view.clientHeight = VIEWPORT;
    view.scrollTop = 0;
});

afterEach(() => {
    app?.unmount();
    app = null;
    root = null;
});

describe('Bulk Edit table', () => {
    it('loads the next page when the first page is shorter than the table, and stops once the rows fill it', async () => {
        await mountPage();

        // 5 rows (215px) do not fill the 418px table, so page 2 loads. 10 rows (430px) fill it,
        // even though they sit within the 200px prefetch distance. Nothing scrolled.
        expect(bulkEditCalls().map(([, params]) => params.page)).toEqual([1, 2]);
        expect(bulkEditModel.data.products.length).toBe(10);
    });

    it('still prefetches the next page when a scroll comes within 200px of the bottom', async () => {
        await mountPage();
        expect(bulkEditModel.data.products.length).toBe(10);

        // 430px of rows in a 418px box: the rows end 12px below the box, inside the prefetch distance.
        await scrollTo(0);

        expect(bulkEditCalls().map(([, params]) => params.page)).toEqual([1, 2, 3]);
    });

    it('does not load more when the first page already overflows the table', async () => {
        catalog = Array.from({length: 40}, (_, i) => variable(i + 1, 10));
        await mountPage();

        expect(bulkEditCalls().length).toBe(1);
        expect(bulkEditModel.data.products.length).toBe(5);
    });

    it('loads more when a new view replaces the page with the same number of products', async () => {
        catalog = Array.from({length: 40}, (_, i) => variable(i + 1, 10));
        await mountPage();
        expect(bulkEditModel.data.products.length).toBe(5);

        // Five short rows replace five tall ones, so the count stays 5 but the table no longer fills the box.
        catalog = Array.from({length: 40}, (_, i) => simple(i + 1));
        bulkEditModel.handleTabChanged('draft');
        await settle();

        expect(bulkEditModel.data.products.length).toBeGreaterThan(5);
    });

    it('loads more when collapsing variants leaves the table shorter than its box', async () => {
        catalog = Array.from({length: 40}, (_, i) => variable(i + 1, 3));
        await mountPage();
        expect(bulkEditCalls().length).toBe(1);

        // Four rows each fill 860px. Collapsed, they are 215px, so the next page is due.
        byClass(root, 'bulk-collapse-btn').forEach(button => button.listeners.click({preventDefault() {}}));
        await settle();

        expect(bulkEditCalls().length).toBeGreaterThan(1);
    });

    it('renders the rows again after a no-match search is cleared from a scrolled list', async () => {
        await mountPage();
        for (let step = 0; step < 12; step++) {
            await scrollTo(Math.max(0, heightOf(bulkEditModel.data.products) - VIEWPORT));
        }
        expect(bulkEditModel.data.products.length).toBe(40);
        expect(view.scrollTop).toBeGreaterThan(1000);

        bulkEditModel.data.search = 'zzqxnomatch';
        await bulkEditModel.search();
        await settle();
        expect(byClass(root, 'bulk-product-row').length).toBe(0);
        // The table unmounted with the empty list, so the browser starts the next one at the top.
        view.scrollTop = 0;

        bulkEditModel.data.search = '';
        await bulkEditModel.search();
        await settle();

        const rows = byClass(root, 'bulk-product-row').length;
        expect(rows).toBeGreaterThan(0);
        expect(rows).toBe(bulkEditModel.data.products.length);
    });

    it('gives the Image and Status columns room for translated headers', async () => {
        await mountPage();

        const width = (key) => hoisted.props.columns.find(column => column.key === key).width;
        expect(width('image')).toBeGreaterThanOrEqual(100);
        expect(width('status')).toBeGreaterThanOrEqual(135);
    });
});
