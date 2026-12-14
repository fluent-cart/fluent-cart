// Checkout file fields: a picked file uploads at once; the list shows its progress, error and a remove button, and
// keeps each file's id in a hidden custom_fields[<name>][] input. The form posts urlencoded, so no raw file is posted.
// The page only ever knows a file's id, name and size, never where it is stored.
import CheckoutHelper from './CheckoutHelper';
import {clearCustomFieldError} from './customFieldConditions';

const translate = (text, ...args) => (globalThis.window?.fluentcart?.$t ? window.fluentcart.$t(text, ...args) : text);

// "2mb" / "500kb" as bytes; anything else sets no limit (the server still checks).
export function sizeLimit(text) {
    const match = /^(\d+)(kb|mb)$/.exec(String(text || ''));
    return match ? Number(match[1]) * (match[2] === 'kb' ? 1024 : 1024 * 1024) : Infinity;
}

// What the server would refuse anyway, checked before the upload starts; '' when the file may go.
export function precheck(file, {maxSize, maxFiles, count}) {
    if (count >= maxFiles) {
        return maxFiles === 1 ? translate('You can add %1$s file.', maxFiles) : translate('You can add up to %1$s files.', maxFiles);
    }
    if (file.size > sizeLimit(maxSize)) {
        return translate('The file is larger than %1$s.', maxSize);
    }
    return '';
}

// As the server's size_format() prints it: "512 B", "2 KB", "1 MB".
export function formatSize(bytes) {
    const units = ['B', 'KB', 'MB', 'GB'];
    let size = Number(bytes) || 0;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit++;
    }
    return Math.round(size) + ' ' + units[unit];
}

// Same wording as FormFieldRenderer::getFileHint(), which prints the first one.
export function hintText(count, maxFiles) {
    if (count >= maxFiles) {
        return maxFiles > 1 ? translate('%1$s of %2$s files added. Remove one to add another.', count, maxFiles) : translate('File added. Remove it to choose another.');
    }
    if (count) {
        return translate('Drag more files here or');
    }
    return maxFiles > 1 ? translate('Drag files here or') : translate('Drag a file here or');
}

// Same icon as the server prints on its rows.
const DOC_ICON = '<svg class="fct_file_doc" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>';

// Found again on every use: a card refresh replaces the list.
const inputOf = (form, name) => form.querySelector(`[data-fct-file-input="${CSS.escape(name)}"]`);
const listOf = (form, name) => inputOf(form, name)?.closest('.fct_input_wrapper_file')?.querySelector('[data-fct-file-list]');

// The box counts the files kept or going up; a full field takes no more.
function refresh(form, name) {
    const input = inputOf(form, name);
    const control = input?.closest('.fct_file_control');
    const list = listOf(form, name);
    if (!control || !list) return;
    const maxFiles = Number(input.dataset.maxFiles) || 1;
    const count = list.querySelectorAll('.fct_file_item:not(.has-error)').length;
    // Disabled without is-full is a disabled or hidden field: not ours to switch on.
    if (!input.disabled || control.classList.contains('is-full')) {
        input.disabled = count >= maxFiles;
        control.classList.toggle('is-full', count >= maxFiles);
    }
    control.classList.toggle('has-files', count > 0);
    const hint = control.querySelector('.fct_file_hint');
    if (hint) hint.textContent = hintText(count, maxFiles);
}

function makeRow(name) {
    const row = document.createElement('li');
    row.className = 'fct_file_item';
    row.innerHTML = DOC_ICON;
    const label = document.createElement('span');
    label.className = 'fct_file_name';
    label.textContent = name;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'fct_file_remove';
    button.dataset.fctFileRemove = '';
    button.textContent = translate('Remove');
    button.setAttribute('aria-label', translate('Remove %1$s', name));
    row.append(label, button);
    return row;
}

function showStored(row, field, stored) {
    row.classList.remove('is-uploading', 'has-error');
    row.dataset.fctFile = stored.id;
    row.querySelectorAll('progress, .fct_file_error').forEach((element) => element.remove());
    const size = document.createElement('span');
    size.className = 'fct_file_size';
    size.textContent = formatSize(stored.size);
    row.querySelector('.fct_file_name').after(size);
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = field + '[]';
    hidden.value = stored.id;
    row.append(hidden);
}

function showError(row, message) {
    row.classList.remove('is-uploading');
    row.classList.add('has-error');
    row.querySelector('progress')?.remove();
    row.querySelector('.fct_file_error')?.remove();
    const error = document.createElement('span');
    error.className = 'fct_file_error';
    error.setAttribute('role', 'alert');
    error.textContent = message;
    row.append(error);
}

let holds = 0;

// Place Order waits while a file goes up or away, so it never posts a half-finished answer.
export function send(form, url, entries, onProgress) {
    const owner = 'custom_field_file_' + (++holds);
    const ui = window.fluent_cart_checkout_ui_service;
    ui?.holdCheckoutButton?.(owner);

    // The checkout form rides along, so the server judges the field's conditions as the page shows them.
    const body = new FormData(form);
    Object.entries(entries).forEach(([key, value]) => body.append(key, value));
    const xhr = new XMLHttpRequest();
    const done = new Promise((resolve) => {
        xhr.addEventListener('loadend', () => {
            ui?.releaseCheckoutButton?.(owner);
            const data = xhr.response && typeof xhr.response === 'object' ? xhr.response : {};
            resolve(xhr.status === 200 ? {data} : {error: data.message || translate('The file could not be uploaded.')});
        });
    });
    xhr.upload?.addEventListener('progress', (event) => event.lengthComputable && onProgress?.(event.loaded / event.total));
    xhr.open('POST', CheckoutHelper.buildUrl(url).toString());
    xhr.setRequestHeader('X-WP-Nonce', window.fluentcart_checkout_info?.checkout_nonce || '');
    xhr.withCredentials = true;
    xhr.responseType = 'json';
    xhr.send(body);

    return {done};
}

function upload(form, input, file) {
    const field = input.dataset.fctFileInput;
    const list = listOf(form, field);
    const count = list ? list.querySelectorAll('.fct_file_item:not(.has-error)').length : 0;
    let row = makeRow(file.name);
    list?.append(row);

    const error = precheck(file, {maxSize: input.dataset.maxSize, maxFiles: Number(input.dataset.maxFiles) || 1, count});
    if (error) {
        showError(row, error);
        return;
    }

    row.classList.add('is-uploading');
    const progress = document.createElement('progress');
    progress.max = 100;
    progress.value = 0;
    progress.setAttribute('aria-label', translate('Uploading %1$s', file.name));
    row.querySelector('.fct_file_name').after(progress);
    refresh(form, field);

    const key = field.slice('custom_fields['.length, -1);
    const request = send(form, input.dataset.uploadUrl, {fct_field: key, fct_file: file}, (share) => {
        progress.value = Math.round(share * 100);
    });
    request.done.then(({data, error: failed}) => {
        if (row.fctCancelled) {
            // Cancelled while going up: the server may have stored it anyway, so take it off the cart.
            if (data?.file?.id) {
                send(form, input.dataset.uploadUrl, {fct_field: key, fct_remove: data.file.id}).done.then(({error}) => {
                    if (!error) listOf(form, field)?.querySelector(`[data-fct-file="${CSS.escape(data.file.id)}"]`)?.remove();
                });
            }
            return;
        }
        // A card refresh drew the list again from the cart while the file went up.
        if (!row.isConnected) {
            const fresh = listOf(form, field);
            if (!fresh || (data?.file && fresh.querySelector(`[data-fct-file="${CSS.escape(data.file.id)}"]`))) return;
            row = makeRow(file.name);
            fresh.append(row);
        }
        if (failed || !data?.file) {
            showError(row, failed || translate('The file could not be uploaded.'));
            return;
        }
        showStored(row, field, data.file);
        // The picker has no name, so the form's input listener never clears a "required" error.
        clearCustomFieldError(form, field);
    }).then(() => refresh(form, field));
}

function remove(form, button) {
    const row = button.closest('.fct_file_item');
    const stored = row?.dataset.fctFile;
    if (!stored) {
        // Not on the cart: still going up, or refused. No abort: the answer carries the id to remove.
        if (row) row.fctCancelled = true;
        const field = row?.closest('.fct_input_wrapper_file')?.querySelector('[data-fct-file-input]')?.dataset.fctFileInput;
        row?.remove();
        if (field) refresh(form, field);
        return;
    }

    const input = row.closest('.fct_input_wrapper_file')?.querySelector('[data-fct-file-input]');
    if (!input) return;
    button.disabled = true;
    send(form, input.dataset.uploadUrl, {fct_field: input.dataset.fctFileInput.slice('custom_fields['.length, -1), fct_remove: stored}).done.then(({error}) => {
        button.disabled = false;
        error ? showError(row, error) : row.remove();
        refresh(form, input.dataset.fctFileInput);
        if (!error) input.focus();
    });
}

export function initFileFields(form) {
    form.addEventListener('change', (event) => {
        const input = event.target;
        if (!input?.matches?.('[data-fct-file-input]') || !input.files?.length) return;
        Array.from(input.files).forEach((file) => upload(form, input, file));
        // Picking the same file again must fire change again.
        input.value = '';
    });
    // A file dropped on the box goes up as if picked. A full or disabled box still swallows the drop,
    // or the browser would open the file and leave the checkout.
    const dropTarget = (event) => {
        const control = event.target?.closest?.('.fct_file_control');
        const input = control?.querySelector('[data-fct-file-input]');
        if (!input) return null;
        event.preventDefault();
        return input.disabled ? null : {control, input};
    };
    ['dragenter', 'dragover'].forEach((type) => form.addEventListener(type, (event) => {
        const target = dropTarget(event);
        if (!target) return;
        target.control.classList.add('is-dragover');
    }));
    form.addEventListener('dragleave', (event) => {
        const control = event.target?.closest?.('.fct_file_control');
        if (control && !control.contains(event.relatedTarget)) control.classList.remove('is-dragover');
    });
    form.addEventListener('drop', (event) => {
        const target = dropTarget(event);
        if (!target) return;
        target.control.classList.remove('is-dragover');
        Array.from(event.dataTransfer?.files || []).forEach((file) => upload(form, target.input, file));
    });
    form.addEventListener('click', (event) => {
        const button = event.target?.closest?.('[data-fct-file-remove]');
        if (button && !button.disabled) remove(form, button);
    });
}
