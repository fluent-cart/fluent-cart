import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {Swatches} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_variations_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: Swatches,
    },
    category: "fluent-cart",
    // Inside a Buy Section only, so SingleProduct.js always has the section's container to bind.
    ancestor: ['fluent-cart/buy-section'],
    // Mirrors VariationsBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the section's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        button_color: {type: 'string', default: ''},
        button_font_size: {type: 'string', default: ''},
        button_bg_color: {type: 'string', default: ''},
        button_border_color: {type: 'string', default: ''},
        selected_color: {type: 'string', default: ''},
        selected_bg_color: {type: 'string', default: ''},
        selected_border_color: {type: 'string', default: ''},
        tab_color: {type: 'string', default: ''},
        tab_active_color: {type: 'string', default: ''},
        label_color: {type: 'string', default: ''},
        label_font_size: {type: 'string', default: ''},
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
                        [blocktranslate('Button text'), 'button_color'],
                        [blocktranslate('Button background'), 'button_bg_color'],
                        [blocktranslate('Button border'), 'button_border_color'],
                        [blocktranslate('Selected button text'), 'selected_color'],
                        [blocktranslate('Selected button background'), 'selected_bg_color'],
                        [blocktranslate('Selected button border'), 'selected_border_color'],
                        [blocktranslate('Tab'), 'tab_color'],
                        [blocktranslate('Active tab'), 'tab_active_color'],
                        [blocktranslate('Option label'), 'label_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Button text'), 'button_font_size'],
                        [blocktranslate('Option label'), 'label_font_size'],
                    ]}
                />

                {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    skipBlockSupportAttributes
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('The variation picker shows here for a product with variations.')}</div>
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
