import {afterEach, describe, expect, it, vi} from 'vitest';
import {formatSize, hintText, initFileFields, precheck, send, sizeLimit} from '../../resources/public/checkout/customFieldFiles.js';

describe('checkout file fields', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('reads the field size limit as the server does', () => {
        expect(sizeLimit('2mb')).toBe(2 * 1024 * 1024);
        expect(sizeLimit('500kb')).toBe(500 * 1024);
        expect(sizeLimit('')).toBe(Infinity);
    });

    it('prints a size as the server does', () => {
        expect([formatSize(512), formatSize(2048), formatSize(1536 * 1024)]).toEqual(['512 B', '2 KB', '2 MB']);
    });

    it('stops a file the server would refuse for its size or count before it goes up', () => {
        const limits = {maxSize: '1kb', maxFiles: 2};
        expect(precheck({size: 1024}, {...limits, count: 1})).toBe('');
        expect(precheck({size: 1025}, {...limits, count: 1})).toBe('The file is larger than %1$s.');
        expect(precheck({size: 10}, {...limits, count: 2})).toBe('You can add up to %1$s files.');
    });

    it('words the count limit of a one-file field in the singular, as the server does', () => {
        expect(precheck({size: 10}, {maxSize: '', maxFiles: 1, count: 1})).toBe('You can add %1$s file.');
    });

    it('words the box hint for empty, some files and full', () => {
        expect([hintText(0, 1), hintText(0, 3), hintText(2, 3)]).toEqual(['Drag a file here or', 'Drag files here or', 'Drag more files here or']);
        expect([hintText(1, 1), hintText(3, 3)]).toEqual(['File added. Remove it to choose another.', '%1$s of %2$s files added. Remove one to add another.']);
    });

    it('keeps a drop on a full box from leaving the checkout, and uploads nothing', () => {
        const input = {disabled: true};
        const control = {querySelector: () => input, classList: {add: vi.fn(), remove: vi.fn()}};
        const listeners = {};
        initFileFields({addEventListener: (type, listener) => { listeners[type] = listener; }});
        const dragEvent = (files = []) => ({target: {closest: () => control}, preventDefault: vi.fn(), dataTransfer: {files}});

        const over = dragEvent();
        listeners.dragover(over);
        const drop = dragEvent([{name: 'extra.pdf', size: 5}]);
        listeners.drop(drop);

        expect(over.preventDefault, 'a drag over a full box keeps the browser from taking the file').toHaveBeenCalled();
        expect(drop.preventDefault, 'a drop on a full box keeps the browser from opening the file').toHaveBeenCalled();
        expect(control.classList.add, 'a full box shows no drop highlight').not.toHaveBeenCalled();
    });

    it('drops the field error once a file is stored', async () => {
        let xhr;
        class FakeXhr {
            constructor() {
                xhr = this;
                this.listeners = {};
                this.upload = {addEventListener: vi.fn()};
            }
            addEventListener(name, listener) { this.listeners[name] = listener; }
            open() {}
            setRequestHeader() {}
            send() {}
        }
        const element = () => ({
            dataset: {},
            classList: {add: vi.fn(), remove: vi.fn()},
            isConnected: true,
            setAttribute: vi.fn(),
            after: vi.fn(),
            append: vi.fn(),
            remove: vi.fn(),
            querySelector: () => element(),
            querySelectorAll: () => [],
        });
        vi.stubGlobal('window', {location: {search: ''}});
        vi.stubGlobal('document', {createElement: element});
        vi.stubGlobal('CSS', {escape: (text) => text});
        vi.stubGlobal('XMLHttpRequest', FakeXhr);
        vi.stubGlobal('FormData', class { append() {} });

        const name = 'custom_fields[brief]';
        const error = {id: 'fct_wrapper_brief_error', dataset: {fctCustomFieldError: name}, remove: vi.fn()};
        const list = {append: vi.fn(), querySelectorAll: () => list.append.mock.calls.map(([row]) => row)};
        const input = {
            dataset: {fctFileInput: name, uploadUrl: 'https://example.test/upload', maxFiles: '1', maxSize: ''},
            files: [{name: 'brief.pdf', size: 5}],
            matches: (selector) => selector === '[data-fct-file-input]',
        };
        // The wrapper and the .fct_file_control box in one.
        const box = {
            querySelector: (selector) => (selector === '[data-fct-file-input]' ? input : selector === '[data-fct-file-list]' ? list : null),
            classList: {contains: () => false, toggle: vi.fn()},
        };
        input.closest = () => box;
        const listeners = {};
        const form = {
            addEventListener: (type, listener) => { listeners[type] = listener; },
            querySelector: (selector) => selector.startsWith('[data-fct-custom-field-error=') ? error : input,
            querySelectorAll: () => [],
        };

        initFileFields(form);
        listeners.change({target: input});
        xhr.status = 200;
        xhr.response = {file: {id: 'AbCdEfGhIjKlMnOpQrStUvWxYz012345', name: 'brief.pdf', size: 5}};
        xhr.listeners.loadend();
        await new Promise((resolve) => setTimeout(resolve));

        expect(error.remove).toHaveBeenCalled();
        expect(input.disabled).toBe(true);
        expect(box.classList.toggle).toHaveBeenCalledWith('is-full', true);
    });

    it('holds Place Order until the request ends, then reports the server error', async () => {
        const ui = {holdCheckoutButton: vi.fn(), releaseCheckoutButton: vi.fn()};
        const sent = [];
        let xhr;
        class FakeXhr {
            constructor() {
                xhr = this;
                this.listeners = {};
                this.upload = {addEventListener: vi.fn()};
            }
            addEventListener(name, listener) { this.listeners[name] = listener; }
            open(method, url) { this.url = url; }
            setRequestHeader() {}
            send(body) { sent.push(body); }
        }
        class FakeFormData {
            constructor() { this.entries = []; }
            append(key, value) { this.entries.push([key, value]); }
        }
        vi.stubGlobal('window', {fluent_cart_checkout_ui_service: ui, fluentcart_checkout_info: {checkout_nonce: 'n'}, location: {search: ''}});
        vi.stubGlobal('XMLHttpRequest', FakeXhr);
        vi.stubGlobal('FormData', FakeFormData);

        const request = send({}, 'https://example.test/upload', {fct_field: 'brief', fct_remove: 'AbCdEfGhIjKlMnOpQrStUvWxYz012345'});

        expect(ui.holdCheckoutButton).toHaveBeenCalledTimes(1);
        expect(ui.releaseCheckoutButton).not.toHaveBeenCalled();
        expect(sent[0].entries).toEqual([['fct_field', 'brief'], ['fct_remove', 'AbCdEfGhIjKlMnOpQrStUvWxYz012345']]);

        xhr.status = 422;
        xhr.response = {message: 'This file type is not allowed.'};
        xhr.listeners.loadend();

        await expect(request.done).resolves.toEqual({error: 'This file type is not allowed.'});
        expect(ui.releaseCheckoutButton).toHaveBeenCalledWith(ui.holdCheckoutButton.mock.calls[0][0]);
    });
    it('removes a cancelled upload by its id once the server answers, and never shows it', async () => {
        const xhrs = [];
        class FakeXhr {
            constructor() {
                xhrs.push(this);
                this.listeners = {};
                this.upload = {addEventListener: vi.fn()};
                this.abort = vi.fn();
            }
            addEventListener(name, listener) { this.listeners[name] = listener; }
            open() {}
            setRequestHeader() {}
            send(body) { this.body = body; }
        }
        const created = [];
        const element = () => {
            const node = {
                dataset: {},
                classList: {add: vi.fn(), remove: vi.fn()},
                isConnected: true,
                setAttribute: vi.fn(),
                after: vi.fn(),
                append: vi.fn(),
                remove: vi.fn(() => { node.isConnected = false; }),
                querySelector: () => element(),
                querySelectorAll: () => [],
            };
            created.push(node);
            return node;
        };
        vi.stubGlobal('window', {location: {search: ''}});
        vi.stubGlobal('document', {createElement: element});
        vi.stubGlobal('CSS', {escape: (text) => text});
        vi.stubGlobal('XMLHttpRequest', FakeXhr);
        vi.stubGlobal('FormData', class { constructor() { this.entries = []; } append(key, value) { this.entries.push([key, value]); } });

        const name = 'custom_fields[brief]';
        const list = {append: vi.fn(), querySelectorAll: () => [], querySelector: () => null};
        const input = {
            dataset: {fctFileInput: name, uploadUrl: 'https://example.test/upload', maxFiles: '1', maxSize: ''},
            files: [{name: 'brief.pdf', size: 5}],
            matches: (selector) => selector === '[data-fct-file-input]',
        };
        // The wrapper and the .fct_file_control box in one.
        const box = {
            querySelector: (selector) => (selector === '[data-fct-file-input]' ? input : selector === '[data-fct-file-list]' ? list : null),
            classList: {contains: () => false, toggle: vi.fn()},
        };
        input.closest = () => box;
        const listeners = {};
        const form = {
            addEventListener: (type, listener) => { listeners[type] = listener; },
            querySelector: () => input,
            querySelectorAll: () => [],
        };

        initFileFields(form);
        listeners.change({target: input});
        const row = created.find((node) => node.className === 'fct_file_item');
        const button = created.find((node) => 'fctFileRemove' in node.dataset);
        button.closest = () => row;
        row.closest = () => box;
        listeners.click({target: {closest: () => button}});
        expect(row.remove).toHaveBeenCalled();

        // The server stored the file anyway.
        xhrs[0].status = 200;
        xhrs[0].response = {file: {id: 'AbCdEfGhIjKlMnOpQrStUvWxYz012345', name: 'brief.pdf', size: 5}};
        xhrs[0].listeners.loadend();
        await new Promise((resolve) => setTimeout(resolve));

        expect(xhrs).toHaveLength(2);
        expect(xhrs[1].body.entries).toEqual([['fct_field', 'brief'], ['fct_remove', 'AbCdEfGhIjKlMnOpQrStUvWxYz012345']]);
        expect(list.append).toHaveBeenCalledTimes(1);
        expect(row.dataset.fctFile).toBeUndefined();
    });
});
