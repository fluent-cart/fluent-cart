import {describe, expect, it, vi} from 'vitest';

/**
 * Customer portal → Purchase History: closing the search box must drop any search that
 * still filters the list, also when the input is already empty.
 */

const stub = vi.hoisted(() => ({render: () => null}));
vi.mock('../../resources/public/customer-profile/Vue/parts/OrderTable.vue', () => ({default: stub}));
vi.mock('../../resources/public/customer-profile/Vue/parts/OrderTableLoader.vue', () => ({default: stub}));
vi.mock('../../resources/public/customer-profile/Vue/parts/Pagination.vue', () => ({default: stub}));
vi.mock('../../resources/public/customer-profile/Vue/parts/SortDropdown.vue', () => ({default: stub}));
vi.mock('../../resources/public/customer-profile/Vue/parts/FilterTabs.vue', () => ({default: stub}));
vi.mock('../../resources/public/customer-profile/Vue/EmptyState.vue', () => ({default: stub}));
vi.mock('@/Bits/Components/Buttons/IconButton.vue', () => ({default: stub}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: stub}));
vi.mock('@/Bits/common', () => ({formatOrderItems: (items) => items}));
vi.mock('../../resources/public/customer-profile/utils/statusLabels', () => ({default: (status) => status}));
vi.mock('../../resources/public/customer-profile/translator/Translator', () => ({_x: (text) => text, default: (text) => text}));

import PurchaseHistory from '../../resources/public/customer-profile/Vue/PurchaseHistory.vue';

// The open search box with the given state; toggleSearch closes it.
const openBox = (state) => ({showSearch: true, search: '', appliedSearch: '', loading: false, applyFilters: vi.fn(), ...state});
const close = (ctx) => PurchaseHistory.methods.toggleSearch.call(ctx);

describe('Purchase History: closing the search box', () => {
    it('clears typed text and fetches again', () => {
        const ctx = openBox({search: 'foo', appliedSearch: 'foo'});
        close(ctx);
        expect(ctx.showSearch, 'the box closes').toBe(false);
        expect(ctx.search, 'the text is cleared').toBe('');
        expect(ctx.applyFilters, 'the list is fetched without the search').toHaveBeenCalledTimes(1);
    });

    it('fetches again when the input was emptied but the list is still filtered', () => {
        const ctx = openBox({search: '', appliedSearch: 'foo'});
        close(ctx);
        expect(ctx.applyFilters, 'a hidden applied search must not keep filtering').toHaveBeenCalledTimes(1);
    });

    it('fetches again when a search request is still on its way', () => {
        const ctx = openBox({search: '', appliedSearch: '', loading: true});
        close(ctx);
        expect(ctx.applyFilters, 'the in-flight search must be replaced by an unfiltered fetch').toHaveBeenCalledTimes(1);
    });

    it('does not fetch when no search was typed or sent', () => {
        const ctx = openBox({});
        close(ctx);
        expect(ctx.applyFilters, 'closing an unused box needs no request').not.toHaveBeenCalled();
    });

    it('does not fetch when the box opens', () => {
        const ctx = openBox({showSearch: false, appliedSearch: 'foo'});
        close(ctx);
        expect(ctx.showSearch, 'the box opens').toBe(true);
        expect(ctx.applyFilters, 'opening the box changes nothing').not.toHaveBeenCalled();
    });
});
