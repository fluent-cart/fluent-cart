import {describe, expect, it} from 'vitest';
import NiceSelect from '../../resources/public/components/select/NiceSelect.js';

// Runs the real search handler on a stub instance; vitest has no DOM env here.
const search = (value) => {
    const options = ['United States (US)', 'United Kingdom (UK)', 'Canada']
        .map((text) => ({data: {text}, element: {style: {display: ''}}}));
    const select = {
        options,
        dropdown: {classList: {contains: () => true}, querySelector: () => null, querySelectorAll: () => []},
        _findNext: () => null,
    };
    NiceSelect.prototype._onSearchChanged.call(select, {target: {value}});
    return options.filter((item) => item.element.style.display === '').map((item) => item.data.text);
};

describe('NiceSelect search', () => {
    it('treats "(" as plain text', () => {
        expect(search('(')).toEqual(['United States (US)', 'United Kingdom (UK)']);
    });

    it('matches the full option label', () => {
        expect(search('United States (US)')).toEqual(['United States (US)']);
    });

    it('does not throw on other regex characters', () => {
        ['[', '*', '+', '?', '\\'].forEach((text) => {
            expect(search(text)).toEqual([]);
        });
    });
});

describe('NiceSelect disable / enable', () => {
    // Built disabled (a hidden live field), the dropdown starts with no tab stop.
    const dropdown = () => ({tabIndex: -1, classList: {add() {}, remove() {}}});

    it('takes the dropdown out of the tab order and back', () => {
        const select = {disabled: false, dropdown: dropdown()};
        select.dropdown.tabIndex = 0;
        NiceSelect.prototype.disable.call(select);
        expect(select.dropdown.tabIndex).toBe(-1);

        NiceSelect.prototype.enable.call(select);
        expect(select.dropdown.tabIndex).toBe(0);
    });
});
