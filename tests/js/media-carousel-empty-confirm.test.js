import {describe, expect, it, vi} from 'vitest';
import React from 'react';

/**
 * Confirming the carousel's product picker with nothing ticked clears the saved selection. The
 * "Selected products" chips and the preview read selectedProduct, so it must be emptied too: the
 * block's loader effect returns early when there are no variations and never does it.
 */

const SENTINEL_MODAL = () => null;

const confirmEmpty = async () => {
    vi.resetModules();
    vi.doMock('@/BlockEditor/Components/ProductPicker/SelectVariationModal.jsx', () => ({default: SENTINEL_MODAL}));
    vi.doMock('@/BlockEditor/Components/EditorPanel', () => ({default: 'EditorPanel'}));
    vi.doMock('@/BlockEditor/Components/EditorPanelRow', () => ({default: 'EditorPanelRow'}));
    vi.doMock('@/BlockEditor/BlockEditorTranslator', () => ({default: (text) => text}));

    globalThis.React = React;
    globalThis.wp = {
        blockEditor: {InspectorControls: 'InspectorControls'},
        components: new Proxy({}, {get: (target, name) => String(name)}),
    };

    const {default: InspectorSettings} = await import('@/BlockEditor/MediaCarousel/Components/InspectorSettings.jsx');

    const calls = {setAttributes: vi.fn(), setSelectedProduct: vi.fn(), setSelectedVariations: vi.fn()};
    const tree = InspectorSettings({
        attributes: {query_type: 'custom', carousel_settings: {}},
        setAttributes: calls.setAttributes,
        selectedProduct: [{ID: 5, post_title: 'Shoes'}],
        setSelectedProduct: calls.setSelectedProduct,
        selectedVariations: {11: {id: 11}},
        setSelectedVariations: calls.setSelectedVariations,
        isInsideProductInfo: false,
    });

    const findModal = (node) => {
        if (Array.isArray(node)) {
            return node.map(findModal).find(Boolean);
        }
        if (!node || typeof node !== 'object' || !node.props) {
            return null;
        }
        return node.type === SENTINEL_MODAL ? node : findModal(node.props.children);
    };

    findModal(tree).props.onModalClosed({});

    return calls;
};

describe('Media Carousel product picker', () => {
    it('an empty confirm clears the attributes, the variations and the selected products', async () => {
        const calls = await confirmEmpty();

        expect(calls.setAttributes).toHaveBeenCalledWith({variation_ids: [], product_id: ''});
        expect(calls.setSelectedVariations).toHaveBeenCalledWith({});
        expect(calls.setSelectedProduct).toHaveBeenCalledWith([]);
    });
});
