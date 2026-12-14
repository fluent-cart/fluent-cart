import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {PriceRange} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_variation_price_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: PriceRange,
    },
    category: "fluent-cart",
    // Inside a Buy Section only, so SingleProduct.js always has the section's container to bind.
    ancestor: ['fluent-cart/buy-section'],
    // Mirrors VariationPriceBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the section's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        compare_color: {type: 'string', default: ''},
        compare_font_size: {type: 'string', default: ''},
        terms_color: {type: 'string', default: ''},
        terms_font_size: {type: 'string', default: ''},
        suffix_color: {type: 'string', default: ''},
        suffix_font_size: {type: 'string', default: ''},
        sale_color: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const blockProps = useBlockProps();
        const product = useSingleProductData(true)?.product;

        // The preview request has no Buy Section around it, so ask for the section's product.
        const previewAttributes = product?.ID ? {...attributes, product_id: product.ID} : attributes;

        return (
            <div {...blockProps}>
                <PartStyleSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    clientId={clientId}
                    colors={[
                        [blocktranslate('Sale price'), 'sale_color'],
                        [blocktranslate('Compare price'), 'compare_color'],
                        [blocktranslate('Subscription terms'), 'terms_color'],
                        [blocktranslate('Tax label'), 'suffix_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Compare price'), 'compare_font_size'],
                        [blocktranslate('Subscription terms'), 'terms_font_size'],
                        [blocktranslate('Tax label'), 'suffix_font_size'],
                    ]}
                />

                {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    skipBlockSupportAttributes
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('The price of the selected variation shows here.')}</div>
                    )}
                />
            </div>
        );
    },

    save: () => null,

    supports: {
        html: false,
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
    },
});
