import {describe, expect, it, vi} from 'vitest';
import {readFileSync} from 'node:fs';
import {applyFieldConditions, cleanValue, createJudge, setRequired} from '../../resources/public/checkout/customFieldConditions.js';

// The same table CheckoutCustomFieldValueConditionsTest runs through PHP, so the page and Place Order agree.
const table = JSON.parse(readFileSync(new URL('./fixtures/checkout-field-conditions.json', import.meta.url), 'utf8'));

// What the server prints: a group whose other rows fail dropped (none left = never, false), rows on a deleted field
// dropped, a group left empty = always (null).
function reduce(groups, names, cartPasses) {
    if (!groups || !groups.length) return null;
    const live = [];
    for (const rows of groups) {
        const isField = (row) => row.key.startsWith('field.');
        if (rows.some((row) => !isField(row)) && !cartPasses) continue;
        const kept = rows.filter((row) => isField(row) && names.includes(row.key.slice(6)));
        if (!kept.length) return null;
        live.push(kept);
    }
    return live.length ? live : false;
}

// The page can only show an answer that is still one of the options; both sides are cleaned the same way.
function pageValue(field, type, raw) {
    const value = cleanValue(type, raw);
    if (!field.options) return value;
    const options = field.options.map((option) => cleanValue('text', option));
    return Array.isArray(value) ? value.filter((item) => options.includes(item)) : (options.includes(value) ? value : '');
}

function pageOf(testCase) {
    const cartPasses = testCase.cart !== false;
    const names = testCase.fields.map((field) => field.name);
    const cards = {extra: null};
    (testCase.cards || []).forEach((card) => { cards[card.id] = reduce(card.show_when, names, cartPasses); });
    const fields = {};
    testCase.fields.forEach((field) => {
        const type = field.type || 'text';
        const section = field.section ?? 'extra';
        const custom = section in cards;
        const show = reduce(field.show_when, names, cartPasses);
        // Disabled and file fields are not rendered, nor one a cart row hides, nor a field of a never-shown card.
        if (field.enabled === false || type === 'file' || show === false || (custom && cards[section] === false)) return;
        const required = field.required ? reduce(field.required_when, names, cartPasses) : null;
        fields[field.name] = {
            type,
            card: custom ? section : '',
            business: section === 'business_details',
            // A hidden field's input carries its default.
            value: pageValue(field, type, type === 'hidden' ? field.default_value : (testCase.values || {})[field.name]),
            show,
            required: !!field.required,
            requiredWhen: !field.required ? null : (required === false ? [] : (required || [[]])),
        };
    });
    return {fields, cards};
}

describe('custom field value conditions', () => {
    it.each(table.cases.map((testCase) => [testCase.name, testCase]))('%s', (name, testCase) => {
        const {fields, cards} = pageOf(testCase);
        const judge = createJudge(fields, cards, !!testCase.is_business);
        const shown = Object.keys(fields).filter((field) => !fields[field].business && judge.visible(field));

        expect(shown.sort()).toEqual([...testCase.visible].sort());
        expect(shown.filter((field) => judge.required(field)).sort()).toEqual([...testCase.required].sort());
    });

    it.each(table.clean.map((entry) => [entry.type, entry.raw, entry]))('cleans %s %j as sanitize_text_field does', (type, raw, entry) => {
        expect(cleanValue(type, raw)).toBe(entry.clean);
    });

    it('matches a typed "a<b" against the stored "a&lt;b" the server prints hex-escaped', () => {
        const show = JSON.parse('[[{"key":"field.n","operator":"is","value":"a\\u0026lt;b"}]]');
        const fields = {n: {type: 'text', card: '', value: cleanValue('text', 'a<b')}, g: {type: 'text', card: '', value: '', show}};
        expect(createJudge(fields, {}, false).visible('g')).toBe(true);
    });

    it('cleans values as the server does', () => {
        expect(cleanValue('text', '  a \n\t b  ')).toBe('a b');
        expect(cleanValue('textarea', ' a\nb ')).toBe('a\nb');
        expect(cleanValue('text', '<b>x</b>')).toBe('x');
        expect(cleanValue('checkbox', 'yes')).toBe('Yes');
        expect(cleanValue('checkbox', '')).toBe('No');
        expect(cleanValue('terms-and-conditions', 'Accepted')).toBe('Accepted');
        expect(cleanValue('multi-select', [' Red ', ''])).toEqual(['Red']);
        expect(cleanValue('text', ['x'])).toBe('');
    });
});

// A small stand-in for the wrapper FormFieldRenderer prints.
function control(attributes = {}) {
    return {
        ...attributes,
        attrs: {},
        hasAttribute(name) { return name in this.attrs; },
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
    };
}

describe('setRequired', () => {
    it('rebuilds the "Label *" placeholder of an input-type field', () => {
        const input = control({name: 'custom_fields[po]', type: 'text', required: false});
        input.attrs.placeholder = 'PO';
        const wrapper = {dataset: {fctCfLabel: 'PO', fctLabel: 'PO'}, matches: () => false, querySelector: () => null, querySelectorAll: () => [input]};

        setRequired(wrapper, true);
        expect([input.required, input.attrs['aria-required'], input.attrs.placeholder, wrapper.dataset.fctLabel]).toEqual([true, 'true', 'PO *', 'PO *']);

        setRequired(wrapper, false);
        expect([input.required, 'aria-required' in input.attrs, input.attrs.placeholder, wrapper.dataset.fctLabel]).toEqual([false, false, 'PO', 'PO']);
    });

    it('follows a searchable dropdown', () => {
        const empty = {textContent: 'Size'};
        const nice = {placeholder: 'Size', config: {clearable: false}, _renderSelectedItems: vi.fn()};
        const select = control({name: 'custom_fields[size]', tagName: 'SELECT', _niceSelect: nice, querySelector: () => empty});
        const wrapper = {dataset: {fctCfLabel: 'Size'}, matches: () => false, querySelector: () => null, querySelectorAll: () => [select]};

        setRequired(wrapper, true);
        expect([select.required, empty.textContent, nice.placeholder]).toEqual([true, 'Size *', 'Size *']);
        expect(nice._renderSelectedItems).toHaveBeenCalled();
    });

    it('marks a file field picker required for assistive tech, as it has no name', () => {
        const picker = control();
        const wrapper = {
            dataset: {},
            matches: () => false,
            querySelector: () => null,
            querySelectorAll: (selector) => selector === '[data-fct-file-input]' ? [picker] : [],
        };

        setRequired(wrapper, true);
        expect(picker.attrs['aria-required']).toBe('true');

        setRequired(wrapper, false);
        expect('aria-required' in picker.attrs).toBe(false);
    });

    it('adds and removes the star of a choice field, and sets a checkbox group as a whole', () => {
        const boxes = [control({name: 'custom_fields[days][]', type: 'checkbox'}), control({name: 'custom_fields[days][]', type: 'checkbox'})];
        const group = control();
        let mark = null;
        const legend = {
            insertAdjacentHTML: vi.fn(() => { mark = {remove: vi.fn(() => { mark = null; })}; }),
            querySelector: () => mark,
        };
        const wrapper = {
            dataset: {},
            matches: () => false,
            querySelector: (selector) => selector.includes('fieldset') ? group : legend,
            querySelectorAll: () => boxes,
        };

        setRequired(wrapper, true);
        expect(legend.insertAdjacentHTML).toHaveBeenCalledWith('beforeend', ' <span class="fct_required_mark" aria-hidden="true">*</span>');
        expect([group.attrs['aria-required'], group.attrs['data-required'], boxes[0].required]).toEqual(['true', 'yes', undefined]);

        setRequired(wrapper, true);
        expect(legend.insertAdjacentHTML).toHaveBeenCalledTimes(1);

        setRequired(wrapper, false);
        expect([mark, 'aria-required' in group.attrs]).toEqual([null, false]);
    });
});

// One live field `a` shown when `n` is filled, with an error printed under it.
function liveForm({nValue, requiredWhen, errorText = 'A is required.', required = true, card = null, business = null}) {
    const attrs = (node) => ({
        attrs: {},
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        setAttribute(name, value) { this.attrs[name] = String(value); },
        removeAttribute(name) { delete this.attrs[name]; },
        hasAttribute(name) { return name in this.attrs; },
        ...node,
    });
    const nInput = attrs({name: 'custom_fields[n]', value: nValue, matches: () => true});
    const aInput = attrs({name: 'custom_fields[a]', value: '', required, matches: () => true});
    aInput.attrs['aria-invalid'] = 'true';
    aInput.attrs['aria-describedby'] = 'hint a_error';
    const wrapper = (name, input, dataset) => attrs({
        dataset: {fctCf: name, ...dataset},
        className: 'fct_custom_field fct_custom_field_type_text',
        hidden: false,
        classList: {open: true, toggle(name, force) { if (name === 'is-open') this.open = force; }},
        // Only `a` sits in the card: a card shown by its own field would loop.
        parentElement: {closest: () => (name === 'a' ? card : null)},
        // `business`: {checked} of the B2B toggle; `a` then sits in the business section.
        closest: (selector) => (business && name === 'a' && selector === '[data-fluent-cart-b2b-section]' ? {} : null),
        matches: () => false,
        querySelector: () => null,
        querySelectorAll: () => [input],
    });
    const show = JSON.stringify([[{key: 'field.n', operator: 'is_filled', value: ''}]]);
    const wrappers = [wrapper('n', nInput, {}), wrapper('a', aInput, {fctShowWhen: show, ...(requiredWhen ? {fctRequiredWhen: requiredWhen} : {})})];
    let error = {id: 'a_error', dataset: {fctCustomFieldError: 'custom_fields[a]'}, textContent: errorText, remove: vi.fn(() => { error = null; })};
    const root = {
        querySelector: (selector) => {
            if (selector.startsWith('[data-fct-custom-field-error=')) return selector.includes('custom_fields[a]') ? error : null;
            if (selector.includes('data-fct-show-when')) return wrappers[1];
            if (selector === '[data-fluent-cart-b2b-toggle]') return business;
            return null;
        },
        querySelectorAll: (selector) => {
            if (selector === '[data-fct-cf]') return wrappers;
            if (selector === '[data-fct-cf-card]') return card ? [card] : [];
            if (selector.startsWith('[aria-describedby~=')) return error && selector.includes(error.id) ? [aInput] : [];
            return [];
        },
    };
    return {root, aInput, wrappers, error: () => error};
}

describe('applyFieldConditions errors', () => {
    it('drops the error of a field the page hides', () => {
        vi.stubGlobal('CSS', {escape: (value) => value});
        const {root, aInput, wrappers, error} = liveForm({nValue: ''});

        applyFieldConditions(root);

        // The field closes as a .fct-collapse; the hidden attribute would stop the animation.
        expect([wrappers[1].classList.open, wrappers[1].hidden, aInput.disabled]).toEqual([false, false, true]);
        expect(wrappers[0].classList.open).toBe(true);
        expect(error()).toBe(null);
        expect([aInput.hasAttribute('aria-invalid'), aInput.getAttribute('aria-describedby')]).toEqual([false, 'hint']);
        vi.unstubAllGlobals();
    });

    it('drops a required error once the field is optional, and keeps one while it is required', () => {
        vi.stubGlobal('CSS', {escape: (value) => value});
        const never = JSON.stringify([[{key: 'field.n', operator: 'is', value: 'no'}]]);
        const optional = liveForm({nValue: 'yes', requiredWhen: never});
        optional.error().dataset.fctRequiredError = '';
        applyFieldConditions(optional.root);
        expect([optional.wrappers[1].classList.open, optional.aInput.disabled]).toEqual([true, false]);
        expect(optional.error()).toBe(null);

        const still = liveForm({nValue: 'no', requiredWhen: never});
        still.error().dataset.fctRequiredError = '';
        applyFieldConditions(still.root);
        expect(still.error()).not.toBe(null);

        // An invalid-value error is not about required, so it stays.
        const invalid = liveForm({nValue: 'yes', requiredWhen: never, errorText: 'A is invalid.'});
        applyFieldConditions(invalid.root);
        expect(invalid.error()).not.toBe(null);
        vi.unstubAllGlobals();
    });
});

describe('applyFieldConditions business fields', () => {
    it('never requires a Business Details field while not buying as a business', () => {
        vi.stubGlobal('CSS', {escape: (value) => value});
        const always = JSON.stringify([[]]);
        const off = liveForm({nValue: 'yes', requiredWhen: always, required: false, business: {checked: false}});
        applyFieldConditions(off.root);
        expect(off.aInput.required).toBe(false);

        const on = liveForm({nValue: 'yes', requiredWhen: always, required: false, business: {checked: true}});
        applyFieldConditions(on.root);
        expect(on.aInput.required).toBe(true);
        vi.unstubAllGlobals();
    });
});

describe('applyFieldConditions cards', () => {
    it('opens and closes a live card as a .fct-collapse', () => {
        vi.stubGlobal('CSS', {escape: (value) => value});
        const show = JSON.stringify([[{key: 'field.n', operator: 'is_filled', value: ''}]]);
        const makeCard = () => ({dataset: {fctCfCard: 'gift', fctShowWhen: show}, hidden: false, classList: {open: true, toggle(name, force) { if (name === 'is-open') this.open = force; }}});

        const closed = makeCard();
        applyFieldConditions(liveForm({nValue: '', card: closed}).root);
        expect([closed.classList.open, closed.hidden]).toEqual([false, false]);

        const open = makeCard();
        open.classList.open = false;
        applyFieldConditions(liveForm({nValue: 'yes', card: open}).root);
        expect([open.classList.open, open.hidden]).toEqual([true, false]);
        vi.unstubAllGlobals();
    });
});

describe('setRequired on a searchable single select', () => {
    it('offers the clear choice only while the field is optional', () => {
        const nice = {placeholder: 'Size', multiple: false, config: {clearable: true}, _renderSelectedItems: vi.fn(), update: vi.fn()};
        const select = control({name: 'custom_fields[size]', tagName: 'SELECT', _niceSelect: nice, querySelector: () => null});
        const wrapper = {dataset: {fctCfLabel: 'Size'}, matches: () => false, querySelector: () => null, querySelectorAll: () => [select]};

        setRequired(wrapper, true);
        expect([nice.config.clearable, nice.update.mock.calls.length]).toEqual([false, 1]);

        setRequired(wrapper, true);
        expect(nice.update).toHaveBeenCalledTimes(1);

        setRequired(wrapper, false);
        expect([nice.config.clearable, nice.update.mock.calls.length]).toEqual([true, 2]);
    });
});
