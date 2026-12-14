import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {ProductGallery} from "@/BlockEditor/Icons";
import InspectorSettings from "@/BlockEditor/GalleryControls/Components/InspectorSettings";
import {GALLERY} from "@/BlockEditor/ProductGallery/galleryLayout";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_gallery_controls_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: ProductGallery,
    },
    category: "fluent-cart",
    // Inside a Product Gallery only, so ImageGallery.js always has the gallery's container to bind.
    ancestor: [GALLERY],
    // Mirrors GalleryControlsBlockEditor::blockAttributes().
    attributes: {
        // Editor preview only: the gallery's product.
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        orientation: {type: 'string', default: 'horizontal'},
        scrollableThumbs: {type: 'string', default: 'no'},
        maxThumbnails: {type: 'string', default: ''},
        thumbnailMode: {type: 'string', default: 'all'},
        thumb_size: {type: 'string', default: ''},
        gap: {type: 'string', default: ''},
        border_radius: {type: 'string', default: ''},
        border_color: {type: 'string', default: ''},
        active_border_color: {type: 'string', default: ''},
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
                        <div>{blocktranslate('The thumbnails show here for a product with more than one image.')}</div>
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
    },
});
