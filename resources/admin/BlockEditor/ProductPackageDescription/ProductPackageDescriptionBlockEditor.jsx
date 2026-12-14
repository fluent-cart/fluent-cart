import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import InspectorSettings from "@/BlockEditor/ProductPackageDescription/Components/InspectorSettings";
import ErrorBoundary from "@/BlockEditor/Components/ErrorBoundary";
import {useReviewBlockProduct} from "@/BlockEditor/ProductReviews/Components/reviewBlockShared";
import {Package} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useEffect, useState} = wp.element;
const {useSelect} = wp.data;
const {store: blockEditorStore} = wp.blockEditor;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_product_package_description_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: Package,
    },
    category: "fluent-cart",
    example: {
        attributes: {
            show_name: true,
            show_dimensions: true,
            show_product_weight: true,
            show_total_weight: true,
        },
    },
    // Mirrors ProductPackageDescriptionBlockEditor::blockAttributes().
    attributes: {
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        variant_id: {
            type: ['string', 'number'],
            default: '',
        },
        show_name: {
            type: 'boolean',
            default: true,
        },
        show_dimensions: {
            type: 'boolean',
            default: true,
        },
        show_product_weight: {
            type: 'boolean',
            default: true,
        },
        show_total_weight: {
            type: 'boolean',
            default: true,
        },
        query_type: {
            type: 'string',
            default: 'default',
        },
        inside_product_info: {
            type: 'string',
            default: 'yes',
        },
        label_color: {type: 'string', default: ''},
        label_font_size: {type: 'string', default: ''},
        value_color: {type: 'string', default: ''},
        value_font_size: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        // The storefront text rules key off this class plus the block's text supports, which the skipped markup would carry.
        const blockProps = useBlockProps({className: 'fct-package-description'});
        const insideParent = useSelect((select) => {
            const {getBlockParents, getBlockName} = select(blockEditorStore);
            return getBlockParents(clientId).some((parentId) => [
                'fluent-cart/product-info',
                'fluent-cart/products',
                'fluent-cart/shopapp-product-container',
                'fluent-cart/shopapp-product-loop',
                'fluent-cart/product-carousel',
                'fluent-cart/related-product',
                'fluent-cart/product-template',
                'fluent-cart/buy-section',
            ].includes(getBlockName(parentId)));
        }, [clientId]);
        const {selectedProduct, setSelectedProduct} = useReviewBlockProduct(attributes, insideParent);
        const [selectedVariations, setSelectedVariations] = useState({});

        // Records placement only, so no Undo step; standalone always uses the picked product.
        useEffect(() => {
            const inside = insideParent ? 'yes' : 'no';
            const stale = !insideParent ? attributes.query_type !== 'custom' : !!attributes.variant_id;
            if (attributes.inside_product_info !== inside || stale) {
                wp.data.dispatch('core/block-editor').__unstableMarkNextChangeAsNotPersistent?.();
                // Inside a parent the picker is hidden, so a leftover standalone variant must not stay.
                setAttributes({inside_product_info: inside, ...(insideParent ? {variant_id: ''} : {query_type: 'custom'})});
            }
        }, [insideParent, attributes.inside_product_info, attributes.query_type, attributes.variant_id]);

        // Restores the picked variant chip after a reload.
        useEffect(() => {
            const variant = selectedProduct?.variants?.find((item) => String(item.id) === String(attributes.variant_id));
            if (variant) {
                setSelectedVariations({[variant.id]: variant});
            }
        }, [selectedProduct, attributes.variant_id]);

        // The preview request has no parent block around it, so ask for the product the editor already knows.
        const previewAttributes = insideParent && selectedProduct?.ID
            ? {...attributes, query_type: 'custom', product_id: selectedProduct.ID, variant_id: '', inside_product_info: 'no'}
            : attributes;
        const needsProduct = !insideParent && !attributes.product_id;

        return (
            <div {...blockProps}>
                <ErrorBoundary>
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
                        insideParent={insideParent}
                        selectedProduct={selectedProduct}
                        setSelectedProduct={setSelectedProduct}
                        selectedVariations={selectedVariations}
                        setSelectedVariations={setSelectedVariations}
                    />

                    {needsProduct ? (
                        <div>{blocktranslate('Pick a product to show its package.')}</div>
                    ) : (
                        <ServerSideRender
                            block={blockEditorData.slug + '/' + blockEditorData.name}
                            attributes={previewAttributes}
                            skipBlockSupportAttributes
                            EmptyResponsePlaceholder={() => (
                                <div>{blocktranslate('The package shows here for a physical product with a package.')}</div>
                            )}
                        />
                    )}
                </ErrorBoundary>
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
