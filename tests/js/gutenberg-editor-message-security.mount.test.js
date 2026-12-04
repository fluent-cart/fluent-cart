import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {h, nextTick} from 'vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

vi.mock('vue-router', () => ({useRoute: () => ({})}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => fallback}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@element-plus/icons-vue', () => ({Loading: {render: () => null}}));

import GutenbergEditor from '@/Bits/Components/Inputs/GutenbergEditor.vue';

const ORIGIN = 'https://shop.test';
const ADMIN_URL = `${ORIGIN}/wp-admin/admin.php?page=fluent-cart#/products/654`;
let app;
let root;
let listeners;
let reloader;

const preview = () => root.findAll(node => node.className.includes('preview-iframe'))[0];
const dialog = () => root.findAll(node => node.className.includes('dialog-iframe'))[0];
const send = (data, source = dialog()?.contentWindow, origin = ORIGIN) => {
    listeners.get('message')({data, source, origin});
};

const openEditor = async () => {
    root.findAll(node => node.tagName === 'button')[0].listeners.click();
    await nextTick();
    dialog().contentWindow = {};
    dialog().src = dialog().attrs.src;
};

const clickEditorLink = (href) => {
    const document = {addEventListener: vi.fn()};
    dialog().contentDocument = document;
    dialog().listeners.load();
    const callback = document.addEventListener.mock.calls[0][1];
    const link = {target: '', getAttribute: name => name === 'href' ? href : null};
    const event = {target: {closest: () => link}, preventDefault: vi.fn()};
    callback(event);
    return event;
};

beforeEach(async () => {
    vi.useFakeTimers();
    listeners = new Map();
    reloader = vi.fn();
    vi.stubGlobal('window', {
        location: {origin: ORIGIN, href: ADMIN_URL},
        parent: {postMessage: vi.fn()},
        addEventListener: (type, callback) => listeners.set(type, callback),
        removeEventListener: (type, callback) => {
            if (listeners.get(type) === callback) listeners.delete(type);
        },
    });
    root = new FakeNode('div');
    app = renderer.createApp({
        render: () => h(GutenbergEditor, {
            post_id: 654,
            product: {ID: 654, post_title: 'Product'},
            productEditModel: {data: {reloader}},
        }),
    });
    app.component('fct-button', {setup: (_, {slots}) => () => h('button', {}, slots.default?.())});
    app.component('fct-dialog', {
        props: ['modelValue'],
        setup: (props, {slots}) => () => props.modelValue ? h('div', {}, slots.default?.()) : null,
    });
    app.component('el-icon', {setup: (_, {slots}) => () => h('span', {}, slots.default?.())});
    app.component('el-breadcrumb', {render: () => null});
    app.component('el-breadcrumb-item', {render: () => null});
    app.mount(root);
    await nextTick();
});

afterEach(() => {
    app.unmount();
    vi.clearAllTimers();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('product editor message security', () => {
    it('rejects an attacker message before the editor dialog is opened', async () => {
        const originalPreview = preview().attrs.src;
        send({type: 'navigateTo', content: 'javascript:void(0)'}, {}, 'https://attacker.test');
        await nextTick();

        expect(window.location.href).toBe(ADMIN_URL);
        expect(preview().attrs.src).toBe(originalPreview);
        expect(reloader).not.toHaveBeenCalled();
    });

    it('rejects a message with no source when the editor iframe does not exist', () => {
        send({type: 'navigateTo', content: '/wp-admin/edit.php'}, null);

        expect(window.location.href).toBe(ADMIN_URL);
        expect(reloader).not.toHaveBeenCalled();
    });

    it.each(['navigateTo', 'gutenbergContentChanged', 'classicEditorSaved'])(
        'rejects %s from another origin or another window', async type => {
            await openEditor();
            const originalPreview = preview().attrs.src;
            const data = {type, content: `${ORIGIN}/wp-admin/edit.php`};
            send(data, dialog().contentWindow, 'https://attacker.test');
            send(data, {});
            send(data, null);
            preview().contentWindow = {};
            send(data, preview().contentWindow);
            await nextTick();

            expect(window.location.href).toBe(ADMIN_URL);
            expect(preview().attrs.src).toBe(originalPreview);
            expect(dialog()).toBeDefined();
            expect(reloader).not.toHaveBeenCalled();
        }
    );

    it.each([null, undefined, 'navigateTo', 42, [], {type: 'unknown'}])(
        'ignores malformed or unknown message data: %j', async data => {
            await openEditor();
            expect(() => send(data)).not.toThrow();
            await nextTick();
            expect(window.location.href).toBe(ADMIN_URL);
            expect(dialog()).toBeDefined();
            expect(reloader).not.toHaveBeenCalled();
        }
    );

    it.each([
        'javascript:void(0)', ' JaVaScRiPt:void(0)', 'java\nscript:void(0)',
        'data:text/html,blocked', 'https://attacker.test/landed', '//attacker.test/landed',
        'https://shop.test@attacker.test/landed', 'http://shop.test/wp-admin/',
        'https://shop.test:444/wp-admin/', 'https://[', '', '  ', null, 42, {},
    ])('rejects an unsafe navigation target: %j', async content => {
        await openEditor();
        const originalPreview = preview().attrs.src;
        send({type: 'navigateTo', content});
        await nextTick();

        expect(window.location.href).toBe(ADMIN_URL);
        expect(preview().attrs.src).toBe(originalPreview);
        expect(dialog()).toBeDefined();
        expect(reloader).not.toHaveBeenCalled();
    });

    it.each(['/wp-admin/edit.php', `${ORIGIN}/wp-admin/edit.php`])(
        'ignores a navigateTo message from the editor, even to %s', async content => {
            await openEditor();
            send({type: 'navigateTo', content});
            await nextTick();

            expect(window.location.href).toBe(ADMIN_URL);
            expect(dialog()).toBeDefined();
            expect(reloader).not.toHaveBeenCalled();
        }
    );

    it('refreshes the preview after a content update from the editor', async () => {
        await openEditor();
        const originalPreview = preview().attrs.src;
        send({type: 'gutenbergContentChanged'});
        await nextTick();

        expect(preview().attrs.src).not.toBe(originalPreview);
        expect(dialog()).toBeDefined();
        expect(reloader).not.toHaveBeenCalled();
    });

    it('closes and refreshes after a Classic Editor save', async () => {
        await openEditor();
        const originalPreview = preview().attrs.src;
        send({type: 'classicEditorSaved'});
        await nextTick();

        expect(preview().attrs.src).not.toBe(originalPreview);
        expect(dialog()).toBeUndefined();
        expect(reloader).toHaveBeenCalledOnce();
    });

    it('navigates from the iframe link callback without posting to the outer parent', async () => {
        await openEditor();
        const event = clickEditorLink('/wp-admin/edit.php');
        await nextTick();

        expect(event.preventDefault).toHaveBeenCalledOnce();
        expect(window.location.href).toBe(`${ORIGIN}/wp-admin/edit.php`);
        expect(window.parent.postMessage).not.toHaveBeenCalled();
        expect(dialog()).toBeUndefined();
        expect(reloader).toHaveBeenCalledOnce();
    });

    it.each(['//attacker.test/landed', 'https://attacker.test/landed', '/\\attacker.test/landed'])(
        'leaves an off-site link %j from the iframe callback to the iframe', async href => {
        await openEditor();
        const event = clickEditorLink(href);
        await nextTick();

        expect(event.preventDefault).not.toHaveBeenCalled();
        expect(window.location.href).toBe(ADMIN_URL);
        expect(window.parent.postMessage).not.toHaveBeenCalled();
        expect(dialog()).toBeDefined();
        expect(reloader).not.toHaveBeenCalled();
    });

    it('removes the message listener when the product editor is unmounted', () => {
        expect(listeners.has('message')).toBe(true);
        app.unmount();
        expect(listeners.has('message')).toBe(false);
    });
});
