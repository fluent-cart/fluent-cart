import {describe, expect, it} from 'vitest';
import {defineComponent, h} from 'vue';

/**
 * ResizeableColumns: only the inner .resizable-table scrolls sideways. A second scroll owner
 * around it draws a second horizontal scrollbar under the table (23554).
 */

globalThis.ResizeObserver ??= class {
    observe() {}

    disconnect() {}
};

import ResizeableColumns from '@/Modules/Products/BulkInsert/ResizeableColumns.vue';
import {byClass, FakeNode, renderer} from './support/fake-dom-renderer.js';

describe('ResizeableColumns scroll owner', () => {
    it('leaves horizontal scrolling to the inner table alone', () => {
        const root = new FakeNode('div');
        const app = renderer.createApp(defineComponent({
            setup: () => () => h(ResizeableColumns, {columns: [{key: 'sku', title: 'SKU', width: 120}]}),
        }));
        app.mount(root);

        const wrapper = root.children[0];
        expect(String(wrapper.className).split(/\s+/)).not.toContain('overflow-x-scroll');
        expect(byClass(root, 'resizable-table')).toHaveLength(1);
    });
});
