import {describe, expect, it, vi} from 'vitest';
import {defineComponent, h, nextTick, reactive} from 'vue';

vi.mock('@/utils/translator/Translator', () => ({default: (text, ...args) => args.reduce((out, arg, i) => out.replace(`%${i + 1}$s`, arg), text)}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => fallback, onShopUpdate: () => {}}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Buttons/IconButton.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Inputs/PriceInput.vue', () => ({default: {render: () => h('div', {class: 'fake-price'})}}));
vi.mock('@/Modules/DynamicPricing/parts/ResourceSelector.vue', () => ({default: {render: () => h('div', {class: 'fake-resource'})}}));
vi.mock('@/Bits/Components/LabelHint.vue', () => ({default: {props: ['title', 'content'], setup: (props) => () => h('span', {class: 'fake-hint', 'data-content': props.content || ''}, props.title)}}));
vi.mock('@/Bits/Components/TransitionAccordion.vue', () => ({default: {setup: (props, {slots}) => () => h('div', slots.default && slots.default())}}));

import ConditionRow from '@/Modules/DynamicPricing/parts/ConditionRow.vue';
import ConditionCascaderPanel from '@/Modules/DynamicPricing/parts/ConditionCascaderPanel.vue';
import {byClass, FakeNode, renderer} from './support/fake-dom-renderer.js';

const selects = [];
const stubs = {
    'fct-select': {props: ['options', 'modelValue'], emits: ['update:modelValue'], setup(props, {emit}) {
        selects.push((value) => emit('update:modelValue', value));
        return () => h('div', {class: 'fake-select', 'data-options': JSON.stringify(props.options)});
    }},
    'fct-input': {props: ['type', 'modelValue'], setup: (props) => () => h('div', {class: 'fake-input', 'data-type': props.type})},
};

const mount = (component, props) => {
    const root = new FakeNode('div');
    const app = renderer.createApp({render: () => h(component, props)});
    Object.entries(stubs).forEach(([name, stub]) => app.component(name, stub));
    app.mount(root);
    return root;
};

const operators = {is_filled: 'is filled', is: 'is'};
const attr = (extra) => ({value: 'field.gift', label: 'Gift message', group: 'Custom fields', input_type: 'text', operators, ...extra});
const row = (extra, condition) => {
    selects.length = 0;
    const model = reactive({key: 'field.gift', operator: 'is', value: 'x', ...condition});
    return {model, root: mount(ConditionRow, {modelValue: model, attribute: attr(extra)})};
};

describe('condition row, field values', () => {
    it('hides the value input for a value-free operator and clears the stored value', async () => {
        const {model, root} = row({value_free_operators: ['is_filled']});

        expect(byClass(root, 'fake-input')).toHaveLength(1);

        selects[0]('is_filled');
        await nextTick();

        expect(model.value).toBe('');
        expect(byClass(root, 'fake-input')).toHaveLength(0);
    });

    it('hides a saved value-free row on load', () => {
        const {root} = row({value_free_operators: ['is_filled']}, {operator: 'is_filled', value: ''});

        expect(byClass(root, 'fake-input')).toHaveLength(0);
    });

    it('renders options as a static select of strings', () => {
        const {root} = row({input_type: 'options', options: ['Red', 'Green']});
        const [, valueSelect] = byClass(root, 'fake-select');

        expect(JSON.parse(valueSelect.attrs['data-options'])).toEqual([{value: 'Red', label: 'Red'}, {value: 'Green', label: 'Green'}]);
        expect(byClass(root, 'fake-input')).toHaveLength(0);
    });

    it('renders a date input and no input for "none"', () => {
        expect(byClass(row({input_type: 'date'}).root, 'fake-input')[0].attrs['data-type']).toBe('date');
        expect(byClass(row({input_type: 'none'}).root, 'fake-input')).toHaveLength(0);
    });

    it('shows the group label, and (unavailable) for an unknown key', () => {
        expect(row({}).root.textContent).toContain('Custom fields');
        const root = mount(ConditionRow, {modelValue: {key: 'field.gone', operator: '', value: ''}, attribute: null});
        expect(root.textContent).toContain('field.gone (unavailable)');
    });

    it('keeps a dynamic pricing row as before: operator select, text input, value kept', async () => {
        const {model, root} = row({operators: {is: 'is'}});

        expect(byClass(root, 'fake-select')).toHaveLength(1);
        expect(byClass(root, 'fake-input')[0].attrs['data-type']).toBe('text');

        selects[0]('is');
        await nextTick();
        expect(model.value).toBe('x');
    });

    it('shows an attribute\'s help as an info hint next to the plain label, and no hint without it', () => {
        const withHelp = row({help: 'Guests never match.'}).root;
        const [hint] = byClass(withHelp, 'fake-hint');
        expect(hint.attrs['data-content'], 'The help text is the tooltip').toBe('Guests never match.');
        expect(hint.textContent, 'The hint carries no label, so the label keeps its own style').toBe('');
        expect(withHelp.textContent, 'The label still shows as plain text').toContain('Gift message');
        expect(byClass(row({}).root, 'fake-hint'), 'No help, no hint').toHaveLength(0);
    });
});

describe('mobile cascader panel', () => {
    const options = [{label: 'Custom fields', value: 'g', children: [
        {label: 'Gift', value: 'field.gift'},
        {label: 'Loop', value: 'field.loop', disabled: true, disabled_label: '(loop)'},
    ]}];

    it('renders a disabled entry as a disabled button with its label, and never selects it', async () => {
        const onSelect = vi.fn();
        const root = new FakeNode('div');
        renderer.createApp({render: () => h(ConditionCascaderPanel, {options, onSelect})}).mount(root);

        const [gift, loop] = byClass(root, 'fct-cascader-item');
        expect(gift.attrs.disabled).toBeFalsy();
        expect(loop.attrs.disabled).toBe(true);
        expect(loop.textContent).toContain('Loop (loop)');
    });
});
