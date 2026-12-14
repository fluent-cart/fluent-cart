import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {ExpandUpDown} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";
import InspectorSettings from "@/BlockEditor/Quantity/Components/InspectorSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_quantity_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: ExpandUpDown,
    },
    category: "fluent-cart",
    // Inside a Buy Section only, so SingleProduct.js always has the section's container to bind.
    ancestor: ['fluent-cart/buy-section'],
    // Mirrors QuantityBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the section's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        show_label: {type: 'boolean', default: true},
        label: {type: 'string', default: blocktranslate('Quantity')},
        label_color: {type: 'string', default: ''},
        label_font_size: {type: 'string', default: ''},
        input_color: {type: 'string', default: ''},
        button_color: {type: 'string', default: ''},
        button_bg_color: {type: 'string', default: ''},
        border_radius: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const blockProps = useBlockProps();
        const product = useSingleProductData(true)?.product;

        // The preview request has no Buy Section around it, so ask for the section's product.
        const previewAttributes = product?.ID ? {...attributes, product_id: product.ID} : attributes;

        return (
            <div {...blockProps}>
                <InspectorSettings attributes={attributes} setAttributes={setAttributes}/>
                <PartStyleSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    clientId={clientId}
                    colors={[
                        [blocktranslate('Label'), 'label_color'],
                        [blocktranslate('Quantity text'), 'input_color'],
                        [blocktranslate('Plus and minus'), 'button_color'],
                        [blocktranslate('Plus and minus background'), 'button_bg_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Label'), 'label_font_size'],
                    ]}
                />

                {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    skipBlockSupportAttributes
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('The quantity picker shows here for a product with a one-time price.')}</div>
                    )}
                />
            </div>
        );
    },

    save: () => null,

    supports: {
        html: false,
        color: {
            text: true,
            background: true,
        },
        spacing: {
            margin: true,
            padding: true,
        },
    },
});
