import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {Package} from "@/BlockEditor/Icons";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_bundle_items_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: Package,
    },
    category: "fluent-cart",
    // Inside a Buy Section only, so SingleProduct.js always has the section's container to bind.
    ancestor: ['fluent-cart/buy-section'],
    // Mirrors BundleItemsBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the section's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        title_color: {type: 'string', default: ''},
        title_font_size: {type: 'string', default: ''},
        item_color: {type: 'string', default: ''},
        item_font_size: {type: 'string', default: ''},
        toggle_color: {type: 'string', default: ''},
        toggle_font_size: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const blockProps = useBlockProps();
        const product = useSingleProductData(true)?.product;

        // The preview request has no Buy Section around it, so ask for the section's product.
        const previewAttributes = product?.ID ? {...attributes, product_id: product.ID} : attributes;

        // The storefront's See More toggle (FluentCartApp.js) does not run in the editor.
        const toggleBundleList = (event) => {
            const toggle = event.target.closest('[data-fluent-cart-collapsible-toggle]');
            if (!toggle) return;
            event.preventDefault();
            toggle.closest('[data-fluent-cart-collapsibles]')?.classList.toggle('show-all');
        };

        return (
            <div {...blockProps} onClick={toggleBundleList}>
                <PartStyleSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    clientId={clientId}
                    colors={[
                        [blocktranslate('Heading'), 'title_color'],
                        [blocktranslate('Item name'), 'item_color'],
                        [blocktranslate('See more link'), 'toggle_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Heading'), 'title_font_size'],
                        [blocktranslate('Item name'), 'item_font_size'],
                        [blocktranslate('See more link'), 'toggle_font_size'],
                    ]}
                />

                {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    skipBlockSupportAttributes
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('The items of a bundle product show here.')}</div>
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
