import {describe, expect, it, vi} from 'vitest';
import {createSSRApp, h} from 'vue';
import {renderToString} from 'vue/server-renderer';

// The condition builder is shared with add-ons (`ConditionBuilder` in @fluent-cart/ui), which pass their own attribute list.
vi.mock('@/utils/translator/Translator', () => ({default: (text, ...args) => args.reduce((out, arg, i) => out.replace(`%${i + 1}$s`, arg), text)}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => fallback}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Inputs/PriceInput.vue', () => ({default: {render: () => h('input', {'data-price': ''})}}));
vi.mock('@/Modules/DynamicPricing/parts/ResourceSelector.vue', () => ({default: {render: () => null}}));

const {default: ConditionBuilder} = await import('@/Modules/DynamicPricing/parts/PricingRuleConditions.vue');

const slot = (tag) => ({setup: (props, {slots}) => () => h(tag, [slots.default && slots.default(), slots.reference && slots.reference()])});

const render = (props) => {
    const app = createSSRApp({render: () => h(ConditionBuilder, props)});
    ['fct-popover', 'fct-button', 'fct-select', 'fct-input', 'el-cascader-panel'].forEach((name) => app.component(name, slot('div')));
    return renderToString(app);
};

const groups = () => [[{key: 'cart_subtotal', operator: 'is_at_least', value: 10000}]];
const attributes = [{label: 'Cart', value: 'cart', children: [
    {label: 'Subtotal', value: 'cart_subtotal', input_type: 'currency', operators: {is_at_least: 'is at least'}},
]}];

describe('condition builder attribute list', () => {
    it('resolves rows from the attributes it is given', async () => {
        const html = await render({modelValue: groups(), attributes});

        expect(html).toContain('Subtotal');
        expect(html).toContain('data-price');
        expect(html).not.toContain('(unavailable)');
    });

    it('falls back to the dynamic pricing list, as the rule editor uses it', async () => {
        // AppConfig has no dynamic_pricing_condition_attributes here, so the row is unknown.
        const html = await render({modelValue: groups()});

        expect(html).toContain('cart_subtotal (unavailable)');
    });

    it('shows the given empty text, else the dynamic pricing one', async () => {
        expect(await render({modelValue: [], attributes, emptyText: 'Add a condition.'})).toMatch(/<p[^>]*>\s*Add a condition\.\s*<\/p>/);
        expect(await render({modelValue: []})).toContain('To get started, add some conditions for this dynamic price');
    });
});
