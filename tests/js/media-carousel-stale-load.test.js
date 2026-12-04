import {describe, expect, it, vi} from 'vitest';
import React from 'react';

/**
 * A product load that is still running when the author empties the carousel's selection must
 * not bring the cleared products back when it returns.
 */

const Inspector = () => null;

const mountEdit = async (attributes) => {
    vi.resetModules();
    const pendingLoads = [];
    vi.doMock('@wordpress/api-fetch', () => ({
        default: () => new Promise((resolve) => pendingLoads.push(resolve)),
    }));
    vi.doMock('@wordpress/url', () => ({addQueryArgs: (path) => path}));
    vi.doMock('@/BlockEditor/MediaCarousel/Components/InspectorSettings.jsx', () => ({default: Inspector}));
    vi.doMock('@/BlockEditor/ShopApp/Context/SingleProductContext.jsx', () => ({SingleProductDataProvider: 'Provider'}));
    vi.doMock('@/BlockEditor/ShopApp/Context/SingleProductContext', () => ({useSingleProductData: () => ({})}));
    vi.doMock('@/BlockEditor/ShopApp/Context/ProductContext', () => ({ParentDataProvider: 'ParentDataProvider'}));
    vi.doMock('@/BlockEditor/BlockEditorTranslator', () => ({default: (text) => text}));

    const states = [];
    const refs = [];
    const effects = [];
    let stateIndex = 0;
    let refIndex = 0;
    let effectIndex = 0;
    let pending = [];
    let blockConfig = null;
    const current = {tree: null};

    const render = () => {
        stateIndex = 0;
        refIndex = 0;
        effectIndex = 0;
        pending = [];
        current.tree = blockConfig.edit({attributes: current.attributes, setAttributes, clientId: 'c1'});
        const run = pending;
        pending = [];
        run.forEach((index) => {
            const effect = effects[index];
            if (typeof effect.cleanup === 'function') {
                effect.cleanup();
            }
            effect.cleanup = effect.callback();
        });
    };
    const setAttributes = (values) => {
        current.attributes = {...current.attributes, ...values};
    };
    current.attributes = attributes;

    const editorStore = {getBlocks: () => [], getBlock: () => null, getBlockParents: () => [], getBlockName: () => ''};
    globalThis.React = React;
    globalThis.window = {
        fluent_cart_media_carousel_block_editor_data: {slug: 'fluent-cart', name: 'media-carousel'},
        fluentCartRestVars: {rest: {url: '/fct', nonce: 'n'}},
    };
    globalThis.wp = {
        blocks: {registerBlockType: (name, config) => { blockConfig = config; }},
        blockEditor: {
            InnerBlocks: 'InnerBlocks',
            useBlockProps: () => ({}),
            useInnerBlocksProps: () => ({}),
            store: 'core/block-editor',
        },
        data: {useSelect: (selector) => selector(() => editorStore)},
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
            useRef: (initial) => {
                const index = refIndex++;
                refs[index] = refs[index] || {current: initial};
                return refs[index];
            },
            useMemo: (factory) => factory(),
            useEffect: (callback, deps) => {
                const index = effectIndex++;
                const previous = effects[index];
                if (!previous || !deps || deps.some((dep, key) => dep !== previous.deps[key])) {
                    effects[index] = {callback, deps, cleanup: previous && previous.cleanup};
                    pending.push(index);
                }
            },
        },
    };

    await import('@/BlockEditor/MediaCarousel/MediaCarouselBlockEditor.jsx');
    render();

    const inspector = () => {
        const find = (node) => {
            if (Array.isArray(node)) {
                return node.map(find).find(Boolean);
            }
            if (!node || typeof node !== 'object' || !node.props) {
                return null;
            }
            return node.type === Inspector ? node : find(node.props.children);
        };
        return find(current.tree).props;
    };

    return {pendingLoads, inspector, render, setAttributes};
};

describe('Media Carousel product load', () => {
    it('a load that returns after the selection was emptied does not restore it', async () => {
        const block = await mountEdit({
            product_id: 5, variation_ids: [11], query_type: 'custom', carousel_settings: {},
        });
        expect(block.pendingLoads).toHaveLength(1);

        // The author confirms an empty pick while the load is still running.
        block.setAttributes({variation_ids: [], product_id: ''});
        block.inspector().setSelectedVariations({});
        block.inspector().setSelectedProduct([]);
        block.render();

        block.pendingLoads[0]({product: {ID: 5, variants: [{id: 11}]}});
        await new Promise((resolve) => setTimeout(resolve, 0));
        block.render();

        expect(block.inspector().selectedProduct).toEqual([]);
        expect(block.inspector().selectedVariations).toEqual({});
    });
});
