import {describe, expect, it, vi} from 'vitest';
import React from 'react';

/**
 * The picker reopens pre-checked from preSelectedVariations, so a confirm must update it.
 * Otherwise an emptied table reopens with the removed variations ticked, and a confirm
 * brings them back.
 */

const PickerModal = () => null;

const mountEdit = async (attributes, savedVariants = []) => {
    vi.resetModules();
    vi.doMock('@/BlockEditor/Components/ProductPicker/SelectVariationModal.jsx', () => ({default: PickerModal}));
    vi.doMock('@/BlockEditor/PricingTable/InspectorSettings', () => ({default: () => null}));
    vi.doMock('@/BlockEditor/Components/CustomSelect', () => ({default: () => null}));
    vi.doMock('@/BlockEditor/Components/Empty', () => ({default: () => null}));
    vi.doMock('@/BlockEditor/BlockEditorTranslator', () => ({default: (text) => text}));
    vi.doMock('@wordpress/api-fetch', () => ({default: () => Promise.resolve({variants: savedVariants})}));
    vi.doMock('@wordpress/url', () => ({addQueryArgs: (path) => path}));

    const states = [];
    const ranEffects = new Set();
    let stateIndex = 0;
    let effectIndex = 0;
    let pendingEffects = [];
    let blockConfig = null;
    const current = {tree: null};
    const setAttributes = (values) => Object.assign(attributes, values);

    const render = () => {
        stateIndex = 0;
        effectIndex = 0;
        const pending = [];
        pendingEffects = pending;
        current.tree = blockConfig.edit({attributes, setAttributes});
        pending.forEach((effect) => effect());
    };

    globalThis.React = React;
    globalThis.window = {
        fluent_cart_product_pricing_table_data: {slug: 'fluent-cart', name: 'pricing-table'},
        fluentCartRestVars: {rest: {url: '/fct', nonce: 'n'}},
    };
    globalThis.wp = {
        editor: {InspectorControls: 'InspectorControls'},
        blocks: {registerBlockType: (name, config) => { blockConfig = config; }},
        components: new Proxy({}, {get: (target, name) => String(name)}),
        blockEditor: {useBlockProps: () => ({})},
        element: {
            useState: (initial) => {
                const index = stateIndex++;
                if (!(index in states)) {
                    states[index] = initial;
                }
                return [states[index], (value) => {
                    states[index] = typeof value === 'function' ? value(states[index]) : value;
                }];
            },
            // The block's only effect loads the saved variants once, after the first render.
            useEffect: (effect) => {
                const index = effectIndex++;
                if (!ranEffects.has(index)) {
                    ranEffects.add(index);
                    pendingEffects.push(effect);
                }
            },
        },
    };

    await import('@/BlockEditor/PricingTable/PricingTableBlockEditor.jsx');
    render();
    await new Promise((resolve) => setTimeout(resolve, 0));
    render();

    const findPicker = (node) => {
        if (Array.isArray(node)) {
            return node.map(findPicker).find(Boolean);
        }
        if (!node || typeof node !== 'object' || !node.props) {
            return null;
        }
        return node.type === PickerModal ? node : findPicker(node.props.children);
    };

    return {
        confirm: (selection) => {
            findPicker(current.tree).props.onModalClosed(selection);
            render();
        },
        preSelected: () => findPicker(current.tree).props.preSelectedVariations,
        attributes,
    };
};

const variation = (title, repeatInterval) => ({
    other_info: {payment_type: repeatInterval ? 'subscription' : 'onetime', ...(repeatInterval ? {repeat_interval: repeatInterval} : {})},
    variation_title: title,
});

describe('Pricing Table product picker', () => {
    it('reopens with the confirmed variations ticked', async () => {
        const block = await mountEdit({group_by: 'none', active_tab: 0, tabContent: [], variations: []});

        block.confirm({7: variation('Basic'), 8: variation('Pro')});

        expect(block.preSelected()).toEqual({7: variation('Basic'), 8: variation('Pro')});
    });

    it('reopens with nothing ticked after emptying a saved table', async () => {
        const block = await mountEdit(
            {group_by: 'repeat_interval', active_tab: 1, tabContent: [], variations: ['7', '9']},
            [{id: 7, ...variation('Basic', 'monthly')}, {id: 9, ...variation('Yearly', 'yearly')}]
        );
        expect(Object.keys(block.preSelected())).toEqual(['7', '9']);
        expect(block.attributes.active_tab).toBe(1);

        block.confirm({});

        expect(block.preSelected()).toEqual({});
        expect(block.attributes.variations).toEqual([]);
        expect(block.attributes.active_tab).toBe(0);
    });
});
