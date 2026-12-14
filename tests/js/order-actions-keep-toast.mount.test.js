import {describe, expect, it, vi} from 'vitest';

/**
 * Generate missing licenses and Resend receipt only add data, so they refresh
 * the order in place. A full page reload would wipe the success message.
 */

vi.hoisted(() => {
    globalThis.window = globalThis.window || {location: {origin: 'https://store.test'}, navigator: {userAgent: ''}};
    globalThis.document = globalThis.document || {createElement: () => ({innerHTML: '', value: ''}), addEventListener: () => {}, removeEventListener: () => {}};
});

vi.mock('@/Bits/common', async (importOriginal) => ({...await importOriginal(), handleSuccess: vi.fn(), handleError: vi.fn()}));
vi.mock('@/utils/Notify', () => ({default: {success: vi.fn(), error: vi.fn()}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text, translateNumber: n => n, _x: text => text, pluralizeTranslate: (one, many, count) => (count === 1 ? one : many)}));
vi.mock('@/utils/http/Rest', () => ({default: {get: vi.fn(), post: vi.fn(), put: vi.fn()}}));
vi.mock('vue-router', () => ({useRoute: () => ({}), useRouter: () => ({})}));
vi.mock('@/utils/Theme', () => ({default: {}}));
vi.mock('echarts', () => ({}));
vi.mock('vue-easy-lightbox', () => ({default: {render: () => null}}));

import OrderBulkActions from '@/Modules/Orders/_OrderBulkActions.vue';
import SingleOrder from '@/Modules/Orders/SingleOrder.vue';
import Notify from '@/utils/Notify';

const run = async (method) => {
    const vm = {
        order: {id: 7},
        $post: vi.fn(() => Promise.resolve({message: 'Done.'})),
        $emit: vi.fn(),
    };
    await OrderBulkActions.methods[method].call(vm);
    await new Promise(resolve => setTimeout(resolve));
    return vm;
};

describe('order actions that only add data', () => {
    it.each(['generateLicenses', 'resendReceipt'])('%s shows the message and refreshes in place', async (method) => {
        const vm = await run(method);

        expect(Notify.success).toHaveBeenCalledWith('Done.');
        expect(vm.$emit).toHaveBeenCalledWith('refresh');
        expect(vm.$emit).not.toHaveBeenCalledWith('reload');
    });
});

describe('order page refresh', () => {
    it('drops queued item deletions with the other unsaved changes', () => {
        // Saving after a refresh must not delete an item the refresh restored.
        const vm = {changes_made: 3, deletedItems: [11, 12]};

        SingleOrder.methods.resetUnsaved.call(vm);

        expect(vm.changes_made).toBe(0);
        expect(vm.deletedItems).toEqual([]);
    });
});
