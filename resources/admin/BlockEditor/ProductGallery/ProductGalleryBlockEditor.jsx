import {ProductGallery} from "@/BlockEditor/Icons";
import SelectVariationModal from "@/BlockEditor/Components/ProductPicker/SelectVariationModal.jsx";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import apiFetch from "@wordpress/api-fetch";
import {addQueryArgs} from "@wordpress/url";
import InspectorSettings from "@/BlockEditor/ProductGallery/Components/InspectorSettings";
import {useSingleProductData, SingleProductDataProvider} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {CONTENT, CONTROLS, GALLERY, firstChildLayout, isConfigured, keepInsertedBlock, seedAttributes} from "@/BlockEditor/ProductGallery/galleryLayout";
import ProductGalleryPreview from "./ProductGallery.png";
import safeProductId from '../Components/safeProductId.js';

const blockDefaults = (name) => Object.fromEntries(Object.entries(wp.blocks.getBlockType(name).attributes)
    .map(([key, definition]) => [key, definition.default]));

const {useBlockProps, InnerBlocks} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useEffect, useRef, useState} = wp.element;


const blockEditorData = window.fluent_cart_product_gallery_data;
const placeholderImage = blockEditorData.placeholder_image;
const rest = window['fluentCartRestVars'].rest;
const {useSelect} = wp.data;
const {store: blockEditorStore} = wp.blockEditor;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    parent: ['fluent-cart/product-info'],
    description: blockEditorData.description,
    example: {
        attributes: {
        },
        innerBlocks: [
            {
                name: 'core/image',
                attributes: {
                    url: ProductGalleryPreview,
                    alt: 'Product Gallery Preview',
                    style: {
                        width: '100%',
                        height: 'auto',
                    }
                }
            },
        ],
    },
    icon: {
        src: ProductGallery,
    },
    category: "fluent-cart",
    attributes: {
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        query_type: {
            type: 'string',
            default: 'default',
        },
        inside_product_info: {
            type: 'string',
            default: '-',
        },
        enableImageZoom: {
            type: 'string',
            default: 'yes'
        },
        thumbPosition: {
            type: 'string',
            default: 'bottom'
        },
        scrollableThumbs: {
            type: 'string',
            default: 'no'
        },
        maxThumbnails: {
            type: 'string',
            default: ''
        },
        thumbnailMode: {
            type: 'string',
            default: 'all'
        }
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const blockProps = useBlockProps();
        const [selectedProduct, setSelectedProduct] = useState(null);

        const isInsideProductInfo = useSelect((select) => {
            const {getBlockParents, getBlockName} = select(blockEditorStore);
            const parents = getBlockParents(clientId);
            return parents.some((parentId) => getBlockName(parentId) === 'fluent-cart/product-info');
        }, [clientId]);

        useEffect(() => {
            setAttributes({inside_product_info: isInsideProductInfo ? 'yes' : 'no'});
        }, [isInsideProductInfo]);

        const singleProductData = useSingleProductData();

        // When inside Product Info, use the parent's product context
        useEffect(() => {
            if (singleProductData?.product) {
                setSelectedProduct(singleProductData.product);
            }
        }, [singleProductData?.product]);

        // When standalone (not inside Product Info), fetch product by ID
        useEffect(() => {
            if (isInsideProductInfo) return;

            const productId = attributes.product_id;
            if (!productId) {
                setSelectedProduct(null);
                return;
            }

            apiFetch({
                path: addQueryArgs(rest.url + '/products/' + safeProductId(productId), {
                    // Screen key, not a relation name — ProductController::allowedWiths()
                    // owns what it resolves to (detail + variants).
                    with: ['block_product_detail']
                }),
                headers: {
                    'X-WP-Nonce': rest.nonce
                }
            }).then((response) => {
                setSelectedProduct(response.product || null);
            });
        }, [attributes.product_id, isInsideProductInfo]);

        const innerBlocks = useSelect((select) => select(blockEditorStore).getBlocks(clientId), [clientId]);
        const innerBlockNames = innerBlocks.map((block) => block.name);
        const hasInnerBlocks = innerBlockNames.length > 0;

        // The first Gallery Content or Controls brings the layout the saved settings drew, so the look does not change.
        const previousCount = useRef(innerBlockNames.length);
        useEffect(() => {
            const wasEmpty = previousCount.current === 0;
            previousCount.current = innerBlockNames.length;
            const layout = wasEmpty ? firstChildLayout(attributes, innerBlockNames) : null;
            if (!layout) return;
            const {replaceInnerBlocks, __unstableMarkNextChangeAsNotPersistent} = wp.data.dispatch(blockEditorStore);
            // One Undo step with the insert.
            __unstableMarkNextChangeAsNotPersistent?.();
            const inserted = innerBlocks[0];
            replaceInnerBlocks(clientId, keepInsertedBlock(wp.blocks.createBlocksFromInnerBlocksTemplate(layout), inserted, blockDefaults(inserted.name)), false);
        }, [innerBlockNames.length]);

        // This gallery's Gallery Content / Controls at any depth, as a string so useSelect can compare it.
        const childIds = useSelect((select) => {
            const {getClientIdsOfDescendants, getBlockName, getBlockParentsByBlockName} = select(blockEditorStore);
            return getClientIdsOfDescendants([clientId])
                .filter((id) => [CONTENT, CONTROLS].includes(getBlockName(id))
                    && getBlockParentsByBlockName(id, GALLERY, true)[0] === clientId)
                .join(',');
        }, [clientId]);

        // A child inserted later takes the gallery's saved settings once; children already there are left alone.
        const knownChildren = useRef(null);
        useEffect(() => {
            const ids = childIds ? childIds.split(',') : [];
            const known = knownChildren.current;
            knownChildren.current = new Set(ids);
            if (!known) return;

            const {getBlockName, getBlockAttributes} = wp.data.select(blockEditorStore);
            const {updateBlockAttributes, __unstableMarkNextChangeAsNotPersistent} = wp.data.dispatch(blockEditorStore);
            ids.filter((id) => !known.has(id)).forEach((id) => {
                // A pasted or moved block keeps its own settings.
                if (isConfigured(getBlockAttributes(id), blockDefaults(getBlockName(id)))) return;
                const seed = seedAttributes(attributes, getBlockName(id), getBlockAttributes(id));
                if (!seed) return;
                // One Undo step with the insert.
                __unstableMarkNextChangeAsNotPersistent?.();
                updateBlockAttributes(id, seed);
            });
        }, [childIds]);

        return (
            <div {...blockProps}>
               <InspectorSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    selectedProduct={selectedProduct}
                    setSelectedProduct={setSelectedProduct}
                    isInsideProductInfo={isInsideProductInfo}
                    hasInnerBlocks={hasInnerBlocks}
                />


                {hasInnerBlocks ? null : selectedProduct?.ID ? (
                    <div className="fct-product-gallery-wrapper fct-gallery-editor-preview">
                        <div className="fct-product-gallery-thumb">
                            <img src={selectedProduct?.detail?.featured_media?.url ?? placeholderImage} alt=""/>
                        </div>

                        <div className="fct-gallery-thumb-controls">
                            {selectedProduct?.variants?.map((variant, index) => (
                                <div
                                    key={variant.id || index}
                                    className="fct-gallery-thumb-control-button"
                                >
                                    <img
                                        src={variant.thumbnail ?? placeholderImage}
                                        alt={variant.variation_title ?? ''}
                                    />
                                </div>
                            ))}
                        </div>
                    </div>
                ) : (
                    <div className="fluent-cart-empty">
                        <div className="fluent-cart-empty-message">
                            {blocktranslate('No product gallery')}
                        </div>
                    </div>
                )}

                <SingleProductDataProvider value={{product: selectedProduct?.ID ? selectedProduct : null}}>
                    {!hasInnerBlocks && <p className="fct-product-gallery-hint">{blocktranslate('Add blocks to build your own layout. Leave it empty to show the default layout.')}</p>}
                    <InnerBlocks templateLock={false} renderAppender={InnerBlocks.ButtonBlockAppender}/>
                </SingleProductDataProvider>
            </div>
        );
    },

    // A saved gallery without inner blocks saves nothing, as before.
    save: () => <InnerBlocks.Content/>,
});
