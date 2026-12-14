import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {ProductImage} from "@/BlockEditor/Icons";
import InspectorSettings from "@/BlockEditor/GalleryContent/Components/InspectorSettings";
import {GALLERY} from "@/BlockEditor/ProductGallery/galleryLayout";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_gallery_content_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: ProductImage,
    },
    category: "fluent-cart",
    // Inside a Product Gallery only, so ImageGallery.js always has the gallery's container to bind.
    ancestor: [GALLERY],
    // Mirrors GalleryContentBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the gallery's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        enableImageZoom: {type: 'string', default: 'yes'},
        border_radius: {type: 'string', default: ''},
        border_width: {type: 'string', default: ''},
        border_color: {type: 'string', default: ''},
        bg_color: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes}) => {
        // The support styles go on the storefront root, which the preview renders; on this wrapper they would land outside it.
        const {style: supportStyle, ...blockProps} = useBlockProps();
        const product = useSingleProductData(true)?.product;

        // The preview request has no gallery around it, so ask for the gallery's product.
        const previewAttributes = product?.ID ? {...attributes, product_id: product.ID} : attributes;

        return (
            <div {...blockProps}>
                <InspectorSettings attributes={attributes} setAttributes={setAttributes}/>

                <ServerSideRender
                    block={blockEditorData.slug + '/' + blockEditorData.name}
                    attributes={previewAttributes}
                    EmptyResponsePlaceholder={() => (
                        <div>{blocktranslate('The product image shows here.')}</div>
                    )}
                />
            </div>
        );
    },

    save: () => null,

    supports: {
        html: false,
        spacing: {
            margin: true,
            padding: true,
        },
        shadow: true,
    },
});
