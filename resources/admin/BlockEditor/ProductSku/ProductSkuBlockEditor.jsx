import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import InspectorSettings from "@/BlockEditor/ProductSku/Components/InspectorSettings";
import {useInsideProductReviews, useReviewBlockProduct} from "@/BlockEditor/ProductReviews/Components/reviewBlockShared";
import {Sku} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useEffect, useState} = wp.element;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_product_sku_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: Sku,
    },
    category: "fluent-cart",
    example: {
        attributes: {
            show_label: true,
            label: 'SKU:',
        },
    },
    attributes: {
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        variant_id: {
            type: ['string', 'number'],
            default: '',
        },
        show_label: {
            type: 'boolean',
            default: true,
        },
        label: {
            type: 'string',
            default: blocktranslate('SKU:'),
        },
        query_type: {
            type: 'string',
            default: 'default',
        },
        inside_product_info: {
            type: 'string',
            default: '-',
        },
        label_color: {type: 'string', default: ''},
        label_font_size: {type: 'string', default: ''},
        value_color: {type: 'string', default: ''},
        value_font_size: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const blockProps = useBlockProps();
        const insideParent = useInsideProductReviews(clientId);
        const {selectedProduct, setSelectedProduct} = useReviewBlockProduct(attributes, insideParent);

        const [selectedVariations, setSelectedVariations] = useState({});

        // Records placement only, so no Undo step.
        useEffect(() => {
            const inside = insideParent ? 'yes' : 'no';
            const custom = !insideParent && attributes.query_type !== 'custom';
            if (attributes.inside_product_info !== inside || custom) {
                wp.data.dispatch('core/block-editor').__unstableMarkNextChangeAsNotPersistent?.();
                setAttributes({inside_product_info: inside, ...(custom ? {query_type: 'custom'} : {})});
            }
        }, [insideParent, attributes.inside_product_info, attributes.query_type]);

        // A block moved into a parent takes the parent's product; the hidden picker could not clear these.
        useEffect(() => {
            if (insideParent && (attributes.variant_id || attributes.product_id)) {
                setAttributes({variant_id: '', product_id: ''});
            }
        }, [insideParent, attributes.variant_id, attributes.product_id]);

        // Restores the picker's chip from the saved variation once the product has loaded.
        useEffect(() => {
            const saved = attributes.variant_id
                ? selectedProduct?.variants?.find((variant) => String(variant.id) === String(attributes.variant_id))
                : null;
            setSelectedVariations(saved ? {[saved.id]: saved} : {});
        }, [selectedProduct, attributes.variant_id]);

        // The preview request has no parent block around it, so ask for the product the editor already knows.
        const previewAttributes = selectedProduct?.ID
            ? {...attributes, query_type: 'custom', product_id: selectedProduct.ID, inside_product_info: 'no'}
            : attributes;

        return (
            <div {...blockProps}>
                <PartStyleSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    clientId={clientId}
                    colors={[
                        [blocktranslate('Label'), 'label_color'],
                        [blocktranslate('Value'), 'value_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Label'), 'label_font_size'],
                        [blocktranslate('Value'), 'value_font_size'],
                    ]}
                />
                <InspectorSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    selectedProduct={selectedProduct}
                    setSelectedProduct={setSelectedProduct}
                    selectedVariations={selectedVariations}
                    setSelectedVariations={setSelectedVariations}
                    isInsideProductInfo={insideParent}
                />

                {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    skipBlockSupportAttributes
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('Pick a product with a SKU to show it here.')}</div>
                    )}
                />
            </div>
        );
    },

    save: () => null,

    supports: {
        html: false,
        align: ["left", "center", "right"],
        typography: {
            fontSize: true,
            lineHeight: true,
            __experimentalFontFamily: true,
            __experimentalFontWeight: true,
            __experimentalFontStyle: true,
            __experimentalTextTransform: true,
            __experimentalLetterSpacing: true,
            __experimentalDefaultControls: {
                fontSize: true,
            },
        },
        color: {
            text: true,
            background: true,
        },
        spacing: {
            margin: true,
            padding: true,
        },
        __experimentalBorder: {
            color: true,
            radius: true,
            style: true,
            width: true,
        },
        shadow: true,
    },
});
