// Live custom-field conditions: the server prints each live item's reduced rows (`field.<name>` only) and this
// judges them on the typed values. Mirrors CheckoutCustomFieldService, so the page and Place Order agree.

const NUMERIC = /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/;
const TYPE = /\bfct_custom_field_type_([a-z-]+)/;
const CONTROLS = '[name^="custom_fields["]';
const OPERATORS = ['is_filled', 'is_empty', 'is_checked', 'is'];

// PHP's trim(): a no-break space stays.
const phpTrim = (text) => text.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');

// esc_html(): an existing entity is kept. shortcut: any well-formed entity counts, WP checks a list of names.
const escHtml = (text) => text
    .replace(/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#\d+|#x[0-9a-fA-F]+);)/g, '&amp;')
    .replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');

// PHP strip_tags(): a "<" before ASCII whitespace is text; quotes inside a tag can hold ">"; NUL bytes go.
function stripTags(text) {
    let out = '';
    for (let index = 0; index < text.length; index++) {
        const char = text[index];
        if (char === '\0') continue;
        if (char !== '<' || /[ \t\n\v\f\r]/.test(text[index + 1] || '')) {
            out += char;
            continue;
        }
        if (text.startsWith('<!--', index)) {
            const end = text.indexOf('-->', index + 4);
            index = end === -1 ? text.length : end + 2;
            continue;
        }
        let quote = '';
        for (index++; index < text.length; index++) {
            const inner = text[index];
            if (quote) {
                if (inner === quote) quote = '';
            } else if (inner === '"' || inner === "'") {
                quote = inner;
            } else if (inner === '>') {
                break;
            }
        }
    }
    return out;
}

// sanitize_text_field() / sanitize_textarea_field(), step by step as WordPress runs them.
function wpSanitize(text, keepLines) {
    if (text.includes('<')) {
        text = text.replace(/<[^>]*?((?=<)|>|$)/g, (match) => match.includes('>') ? match : escHtml(match));
        text = phpTrim(stripTags(text.replace(/<(script|style)[^>]*?>[\s\S]*?<\/\1>/gi, '')));
        text = text.split('<\n').join('&lt;\n');
    }
    if (!keepLines) text = text.replace(/[\r\n\t ]+/g, ' ');
    text = phpTrim(text);

    let found = false;
    let match;
    while ((match = text.match(/%[a-f0-9]{2}/i))) {
        text = text.split(match[0]).join('');
        found = true;
    }
    return found ? phpTrim(text.replace(/ +/g, ' ')) : text;
}

// As CheckoutCustomFieldService::sanitizeText(): a "<" that cannot open a tag is kept as typed.
function sanitizeText(value, keepLines) {
    const text = wpSanitize(String(value ?? '').split('\x01').join('').replace(/<(?![a-zA-Z/!?])/g, '\x01'), keepLines);
    return text.split('\x01').join('<').replace(/<(?=[a-zA-Z/!?])/g, '&lt;');
}

// As the server cleans a posted answer (sanitize_text_field, sanitize_textarea_field, checkbox and terms values).
export function cleanValue(type, raw) {
    if (type === 'multi-select' || type === 'checkbox-group') {
        return (Array.isArray(raw) ? raw : (raw === undefined || raw === null || raw === '' ? [] : [raw])).map((value) => sanitizeText(value)).filter((value) => value !== '');
    }
    const value = Array.isArray(raw) ? '' : raw;
    if (type === 'checkbox') {
        return String(value ?? '').toLowerCase() === 'yes' ? 'Yes' : 'No';
    }
    if (type === 'terms-and-conditions') {
        return value === 'Accepted' ? 'Accepted' : 'Not Accepted';
    }
    return sanitizeText(value, type === 'textarea');
}

const isFilled = (type, value) => {
    if (type === 'checkbox') return value === 'Yes';
    if (type === 'terms-and-conditions') return value === 'Accepted';
    return Array.isArray(value) ? value.length > 0 : value !== '';
};

/**
 * fields: name => {type, value (cleaned), card (live card id or ''), business, show, required, requiredWhen} for the
 * fields on the page; cards: id => show groups or null. A field not on the page counts as empty.
 */
export function createJudge(fields, cards, isBusiness) {
    const memo = new Map();
    const visiting = new Set();
    let cut = false;

    // Loop guard: reached again while judged = hidden; a result that met a cut depends on the path, so no memo.
    const guarded = (key, judgeIt) => {
        if (memo.has(key)) return memo.get(key);
        if (visiting.has(key)) {
            cut = true;
            return false;
        }
        const outerCut = cut;
        cut = false;
        visiting.add(key);
        const result = !!judgeIt();
        visiting.delete(key);
        if (!cut) memo.set(key, result);
        cut = cut || outerCut;
        return result;
    };

    // An unknown operator is ignored, as the server does.
    const matches = (groups) => !groups || groups.some((rows) => rows.filter((row) => OPERATORS.includes(row.operator)).every(rowMatches));
    const cardVisible = (id) => guarded('card:' + id, () => matches(cards[id]));
    const visible = (name) => guarded('field:' + name, () => {
        const field = fields[name];
        return !!field && (!field.card || cardVisible(field.card)) && matches(field.show);
    });
    const value = (name) => {
        const field = fields[name];
        return !field || (field.business && !isBusiness) || !visible(name) ? '' : field.value;
    };

    function rowMatches(row) {
        const name = String(row.key).slice('field.'.length);
        const current = value(name);
        const type = fields[name]?.type;
        if (row.operator === 'is_filled' || row.operator === 'is_checked') return isFilled(type, current);
        if (row.operator === 'is_empty') return !isFilled(type, current);

        // Cleaned as the answer is, as the server cleans the row.
        const wanted = sanitizeText(row.value, type === 'textarea');
        if (Array.isArray(current)) return current.includes(wanted);
        if (type === 'number') return NUMERIC.test(current) && NUMERIC.test(wanted) && Number(current) === Number(wanted);
        return current === wanted;
    }

    const required = (name) => visible(name) && (fields[name].requiredWhen ? matches(fields[name].requiredWhen) : !!fields[name].required);

    return {visible, required, cardVisible};
}

const parse = (json) => {
    try {
        return json ? JSON.parse(json) : null;
    } catch (error) {
        return null;
    }
};

const controlsOf = (wrapper) => wrapper.matches(CONTROLS) ? [wrapper] : Array.from(wrapper.querySelectorAll(CONTROLS));

function readValue(wrapper, type) {
    const controls = controlsOf(wrapper);
    if (type === 'multi-select') return Array.from(controls[0]?.selectedOptions || [], (option) => option.value);
    if (type === 'checkbox-group') return controls.filter((control) => control.checked).map((control) => control.value);
    if (type === 'radio' || type === 'checkbox' || type === 'terms-and-conditions') return controls.find((control) => control.checked)?.value ?? '';
    return controls[0]?.value ?? '';
}

function readPage(root) {
    const fields = {};
    const cards = {};
    root.querySelectorAll('[data-fct-cf]').forEach((wrapper) => {
        const name = wrapper.dataset.fctCf;
        if (fields[name]) return;
        const type = (String(wrapper.className).match(TYPE) || [])[1] || 'text';
        const card = wrapper.parentElement?.closest('[data-fct-cf-card]');
        const cardId = card ? card.dataset.fctCfCard : '';
        if (card && !(cardId in cards)) cards[cardId] = parse(card.dataset.fctShowWhen);
        fields[name] = {
            wrapper,
            type,
            card: cardId,
            business: !!wrapper.closest('[data-fluent-cart-b2b-section]'),
            value: cleanValue(type, readValue(wrapper, type)),
            show: parse(wrapper.dataset.fctShowWhen),
            requiredWhen: parse(wrapper.dataset.fctRequiredWhen),
        };
    });
    // B2B Only Mode prints no toggle: the business card always shows.
    const toggle = root.querySelector('[data-fluent-cart-b2b-toggle]');

    return {fields, cards, isBusiness: toggle ? toggle.checked : true};
}

// Disabled inputs post nothing and skip browser validation.
function setDisabled(wrapper, disabled) {
    controlsOf(wrapper).forEach((control) => {
        control.disabled = disabled;
        control._niceSelect?.[disabled ? 'disable' : 'enable']();
    });
    // A file field's picker and remove buttons have no name.
    wrapper.querySelectorAll?.('[data-fct-file-input], [data-fct-file-remove]').forEach((control) => {
        // A full file field keeps its picker off.
        control.disabled = disabled || !!control.closest?.('.is-full');
    });
}

const toggleAttribute = (element, name, value) => value === null ? element.removeAttribute(name) : element.setAttribute(name, value);

// The `required` attribute, aria-required and the visible star, as FormFieldRenderer prints them.
export function setRequired(wrapper, required) {
    const group = wrapper.querySelector('.fct_input_group[role="radiogroup"], fieldset.fct_input_group');
    const controls = controlsOf(wrapper);
    controls.forEach((control) => {
        // A checkbox group is checked as a whole on the server; a native required would demand every box.
        if (group && control.type === 'checkbox') return;
        control.required = required;
        if (control.type !== 'radio') toggleAttribute(control, 'aria-required', required ? 'true' : null);
    });
    // A file field's picker has no name, and no native required: the server checks it.
    wrapper.querySelectorAll('[data-fct-file-input]').forEach((picker) => toggleAttribute(picker, 'aria-required', required ? 'true' : null));
    if (group) {
        toggleAttribute(group, 'aria-required', required ? 'true' : null);
        toggleAttribute(group, 'data-required', required ? 'yes' : null);
    }

    const label = wrapper.dataset.fctCfLabel;
    if (label !== undefined) {
        // Input-type fields carry "Label *" in the placeholder, the docked label and the searchable select.
        const text = label + (required ? ' *' : '');
        controls.forEach((control) => {
            if (control.tagName === 'SELECT') {
                const empty = control.querySelector('option[value=""]');
                if (empty) empty.textContent = text;
                const nice = control._niceSelect;
                if (nice) {
                    nice.placeholder = text;
                    nice._renderSelectedItems();
                    // The "no answer" choice is for an optional single select; the list is rebuilt to add or drop it.
                    if (!nice.multiple && nice.config.clearable === required) {
                        nice.config.clearable = !required;
                        nice.update();
                    }
                }
            } else if (control.hasAttribute('placeholder')) {
                control.setAttribute('placeholder', text);
            }
        });
        if (wrapper.dataset.fctLabel !== undefined) wrapper.dataset.fctLabel = text;
        return;
    }

    const host = wrapper.querySelector('legend.fct_input_label, span.fct_input_label, label.fct_input_label');
    const mark = host?.querySelector('.fct_required_mark');
    if (required && host && !mark) {
        host.insertAdjacentHTML('beforeend', ' <span class="fct_required_mark" aria-hidden="true">*</span>');
    } else if (!required && mark) {
        mark.remove();
    }
}

// Removes a field's error and its aria links. The key is the input name without `[]`.
export function clearCustomFieldError(root, name) {
    const errorEl = root.querySelector(`[data-fct-custom-field-error="${CSS.escape(name)}"]`);
    if (!errorEl) return;

    root.querySelectorAll(`[aria-describedby~="${CSS.escape(errorEl.id)}"]`).forEach((input) => {
        input.removeAttribute('aria-invalid');
        const describedBy = input.getAttribute('aria-describedby').split(' ').filter((id) => id && id !== errorEl.id);
        describedBy.length ? input.setAttribute('aria-describedby', describedBy.join(' ')) : input.removeAttribute('aria-describedby');
    });
    errorEl.remove();
}

export function applyFieldConditions(root) {
    if (!root?.querySelector || !root.querySelector('[data-fct-show-when], [data-fct-required-when]')) return;

    const {fields, cards, isBusiness} = readPage(root);
    const judge = createJudge(fields, cards, isBusiness);
    Object.entries(fields).forEach(([name, field]) => {
        if (!field.show && !field.requiredWhen && !cards[field.card]) return;
        const shown = judge.visible(name);
        // The server rendered it as a .fct-collapse; only is-open changes, so it animates.
        if (field.show) field.wrapper.classList.toggle('is-open', shown);
        setDisabled(field.wrapper, !shown);
        // A business field waits for the B2B toggle; its section is hidden until then.
        const required = field.requiredWhen ? judge.required(name) && (!field.business || isBusiness) : null;
        if (required !== null) setRequired(field.wrapper, required);
        // An error on a field the shopper cannot see, or "is required" on one now optional, is stale.
        const error = root.querySelector(`[data-fct-custom-field-error="custom_fields[${name}]"]`);
        if (error && (!shown || (required === false && 'fctRequiredError' in error.dataset))) {
            clearCustomFieldError(root, error.dataset.fctCustomFieldError);
        }
    });

    // A card with nothing left to show closes, heading and all.
    root.querySelectorAll('[data-fct-cf-card]').forEach((card) => {
        const id = card.dataset.fctCfCard;
        card.classList.toggle('is-open', Object.entries(fields).some(([name, field]) => field.card === id && field.type !== 'hidden' && judge.visible(name)));
    });
}
