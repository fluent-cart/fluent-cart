import {beforeEach, describe, expect, it, vi} from 'vitest';
import {h, nextTick} from 'vue';

/** Downloadable file picker: a failed delete shows the server's message, not "Something went wrong!". */

vi.hoisted(() => {
    globalThis.window = globalThis.window || {};
    globalThis.window.addEventListener = globalThis.window.addEventListener || (() => {});
    globalThis.window.removeEventListener = globalThis.window.removeEventListener || (() => {});
});

const rest = vi.hoisted(() => ({delete: vi.fn()}));
const notify = vi.hoisted(() => ({success: vi.fn(), error: vi.fn()}));

vi.mock('@/utils/http/Rest', () => ({default: rest}));
vi.mock('@/utils/Notify', () => ({default: notify}));
vi.mock('@/utils/translator/Translator', () => ({default: (text) => text}));
vi.mock('@/utils/Storage', () => ({default: {readableFileSizeFromBytes: () => ''}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Buttons/IconButton.vue', () => ({default: {render: () => null}}));

import FileList from '@/Bits/Components/DownloadableFileSelector/FileList.vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

const flush = async () => {
    for (let tick = 0; tick < 6; tick++) {
        await Promise.resolve();
        await nextTick();
    }
};

const mountList = async () => {
    const model = {
        needsReconfigure: () => false,
        getFileList: () => Promise.resolve([{name: 'a.zip', path: 'a.zip', size: 10}]),
        onFileUploaded: () => {},
    };
    const root = new FakeNode('div');
    const app = renderer.createApp(FileList, {driver: 'local', storageDriverModel: model});
    app.component('fct-table', {setup: (_, {slots}) => () => h('div', slots.default?.())});
    app.component('fct-table-column', {setup: (_, {slots}) => () => slots.default ? h('div', slots.default({row: {name: 'a.zip', path: 'a.zip', size: 10}, index: 0})) : null});
    app.component('fct-popover', {setup: (_, {attrs}) => () => h('button', {onClick: attrs.onConfirm})});
    for (const name of ['fct-input', 'fct-skeleton', 'fct-choice']) {
        app.component(name, {render: () => null});
    }
    app.component('el-alert', {render: () => null});
    app.mount(root);
    await flush();
    return root;
};

const clickDelete = async (root) => {
    root.findAll(node => node.tagName === 'button')[0].listeners.click();
    await flush();
};

describe('FileList delete', () => {
    beforeEach(() => {
        rest.delete.mockReset();
        notify.success.mockReset();
        notify.error.mockReset();
    });

    it('shows the server message when the delete is rejected', async () => {
        rest.delete.mockRejectedValue({data: {message: 'Failed To Delete File'}});
        await clickDelete(await mountList());

        expect(notify.error).toHaveBeenCalledWith('Failed To Delete File');
    });

    it('shows the response message on success', async () => {
        rest.delete.mockResolvedValue({message: 'File deleted'});
        await clickDelete(await mountList());

        expect(notify.success).toHaveBeenCalledWith('File deleted');
    });
});
