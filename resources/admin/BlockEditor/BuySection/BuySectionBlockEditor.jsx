import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import apiFetch from "@wordpress/api-fetch";
import {addQueryArgs} from "@wordpress/url";
import InspectorSettings from "@/BlockEditor/BuySection/Components/InspectorSettings";
import {useSingleProductData, SingleProductDataProvider} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import {productLoadFailure} from "@/BlockEditor/Components/ProductPicker/productLoadFailure";
import {BuySection} from "@/BlockEditor/Icons";
import BuySectionPreview from "./BuySection.png";
import safeProductId from '../Components/safeProductId.js';
import {useInsideBuySection} from "@/BlockEditor/Components/insideProductInfo";
import {buySectionWarnings, variantsUnknown} from "./buySectionWarnings";


const {useBlockProps, InnerBlocks} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useEffect, useState} = wp.element;
const {useSelect} = wp.data;
const {Notice} = wp.components;
const {store: blockEditorStore} = wp.blockEditor;


const blockEditorData = window.fluent_cart_buy_section_data;
const placeholderImage = blockEditorData.placeholder_image;
const rest = window['fluentCartRestVars'].rest;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: BuySection,
    },
    example: {
        attributes: {
        },
        innerBlocks: [
            {
                name: 'core/image',
                attributes: {
                    url: BuySectionPreview,
                    alt: 'Buy Section Preview',
                    style: {
                        width: '100%',
                        height: 'auto',
                    }
                }
            },
        ],
    },
    category: "fluent-cart",
    usesContext: ['postId', 'postType'],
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
        }
    },
    edit: ({attributes, setAttributes, clientId, context = {}}) => {
        const blockProps = useBlockProps();
        const [selectedProduct, setSelectedProduct] = useState({});

        const singleProductData = useSingleProductData(true);

        const isInsideProductInfo = useSelect((select) => {
            const { getBlockParents, getBlockName } = select(blockEditorStore);

            // Get all parent block IDs of this block
            const parents = getBlockParents(clientId);

            // Check if any parent has blockName 'product-info'
            return parents.some((parentId) => {
                const name = getBlockName(parentId);
                return [
                    'fluent-cart/product-info',
                    'fluent-cart/product-carousel',
                ].includes(name);
            });
        }, [clientId]);
        
        setAttributes({inside_product_info: isInsideProductInfo ? 'yes' : 'no'});

        // The nearest Product Info fixes the product only with a chosen one; a carousel's are always chosen.
        const parentPicksProduct = useSelect((select) => {
            const {getBlockParents, getBlockName, getBlockAttributes} = select(blockEditorStore);
            const parentId = getBlockParents(clientId, true).find((id) => ['fluent-cart/product-info', 'fluent-cart/product-carousel'].includes(getBlockName(id)));
            return !!parentId && (getBlockName(parentId) === 'fluent-cart/product-carousel' || getBlockAttributes(parentId)?.query_type === 'custom');
        }, [clientId]);


        const fetchProduct = (productId, isStale) => {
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
                if (!isStale()) {
                    setSelectedProduct(response.product || {missing: true});
                }
            }).catch((error) => {
                if (!isStale()) {
                    setSelectedProduct(productLoadFailure(error));
                }
            });
        }

        // Inside Product Info or a carousel: the parent's product. Custom: the saved one.
        // Default: the product a card, loop or Product Info provides, else the product page's own.
        const providedProduct = singleProductData?.product?.ID ? singleProductData.product : null;
        const isCustom = attributes.query_type === 'custom';
        // The page decides the product, so the warnings cannot trust the preview one.
        const unknownProduct = (isInsideProductInfo ? !parentPicksProduct : !isCustom) || variantsUnknown(selectedProduct);
        const pageProductId = context.postType === 'fluent-products' ? context.postId : null;
        const productIdToLoad = isInsideProductInfo
            ? null
            : (isCustom ? attributes.product_id : (providedProduct ? null : pageProductId));

        // A slower earlier request must not overwrite the product picked after it.
        useEffect(() => {
            let stale = false;
            if (productIdToLoad) {
                fetchProduct(productIdToLoad, () => stale);
            } else {
                setSelectedProduct(isInsideProductInfo || !isCustom ? (providedProduct || {}) : {});
            }

            return () => {
                stale = true;
            };
        // The whole product, not its id: a parent swaps the picker's copy for the full record.
        }, [productIdToLoad, isCustom, isInsideProductInfo, providedProduct]);


        const isEmpty = useSelect((select) => select(blockEditorStore).getBlockCount(clientId) === 0, [clientId]);
        const innerBlocks = useSelect((select) => select(blockEditorStore).getBlocks(clientId), [clientId]);
        const warningText = {
            button: blocktranslate('Shoppers cannot buy here: add a Buy Now or Add to Cart button.'),
            picker: unknownProduct
                ? blocktranslate('If this product has variations, shoppers cannot choose one: add a Variation Selector.')
                : blocktranslate('Shoppers cannot choose a variation: add a Variation Selector, or the section sells only the default one.'),
            buy_now: unknownProduct
                ? blocktranslate('If this product is a subscription, shoppers cannot buy it: add a Buy Now button, because Add to Cart is hidden for subscriptions.')
                : blocktranslate('Add a Buy Now button: this product sells as a subscription, and Add to Cart is hidden for subscriptions.'),
        };
        const insideBuySection = useInsideBuySection(clientId);

        // The storefront renders nothing for it.
        if (insideBuySection) {
            return (
                <div {...blockProps}>
                    <p className="fct-admin-notice">{blocktranslate('A Buy Section cannot go inside another Buy Section.')}</p>
                </div>
            );
        }

        return (
            <div {...blockProps}>
                {!isInsideProductInfo ? (
                    <InspectorSettings
                        attributes={attributes}
                        setAttributes={setAttributes}
                        selectedProduct={selectedProduct}
                        setSelectedProduct={setSelectedProduct}
                    />
                ) : ''}

                {isEmpty && (
                <div className="fct_buy_section">
                    {selectedProduct?.variants && new Set(selectedProduct.variants.map(v => v.other_info?.payment_type)).size > 1 && (
                        <div className="fct-product-tab-nav">
                            {[...new Set(selectedProduct.variants.map(v => v.other_info?.payment_type))]
                            .filter(Boolean)
                            .map((paymentType, index) => (
                                <div
                                    key={paymentType}
                                    className={`fct-product-tab-nav-item ${index === 0 ? 'active' : ''}`}
                                >
                                    {paymentType}
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="fct-product-variants">
                        {selectedProduct?.variants?.length ? (
                            selectedProduct.variants.map((variant, index) => (
                                <div className={`fct-product-variant-item ${index === 0 ? 'selected' : ''}`} key={variant.id ?? index}>
                                    <div className="variant-content">
                                        <div className="fct-product-variant-image">
                                            <img
                                                src={variant.thumbnail ?? placeholderImage}
                                                alt={variant.variation_title ?? ''}
                                            />
                                        </div>
                                        <div className="fct-product-variant-title">
                                            {variant.variation_title ?? blocktranslate('Select a product')}
                                        </div>
                                    </div>
                                </div>
                            ))
                        ) : (
                            <div className="fct-product-variant-item">
                                <div className="variant-content">
                                    <div className="fct-product-variant-image">
                                    <img
                                        src={selectedProduct?.detail?.featured_media?.url ?? placeholderImage}
                                        alt={selectedProduct?.post_title ?? ''}
                                    />
                                    </div>
                                    <div className="fct-product-variant-title">
                                        {selectedProduct?.post_title ?? blocktranslate('Select a product')}
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>


                    <div className="fct-product-item-price">
                        {
                        selectedProduct?.variants?.[0]
                            ? `$${parseFloat((selectedProduct.variants[0].item_price / 100).toFixed(2))}`
                            : '$0'
                        }
                    </div>

                    <div className="fct-product-quantity-container">
                        <h5 className="quantity-title">
                            {blocktranslate('Quantity')}
                        </h5>

                        <div className="fct-product-quantity">
                            <button className="fct-quantity-decrease-button">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="2" viewBox="0 0 14 2" fill="none">
                                    <path d="M12.3333 1L1.66659 1" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round"></path>
                                </svg>
                            </button>

                            <input type="text" className="fct-quantity-input" value="1" min="1" max="10000"/>

                            <button className="fct-quantity-increase-button">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 14 14" fill="none">
                                    <path d="M6.99996 1.66666L6.99996 12.3333M12.3333 6.99999L1.66663 6.99999" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round"></path>
                                </svg>
                            </button>

                        </div>
                    </div>

                    <div className="fct-product-buttons-wrap">
                        <button className="fluent-cart-direct-checkout-button">
                            {blocktranslate('Buy Now')}
                        </button>
                        <button className="fluent-cart-add-to-cart-button">
                            {blocktranslate('Add To Cart')}
                        </button>
                    </div>

              </div>
                )}

                <SingleProductDataProvider value={{
                    // Not the missing / loadError markers: the inner blocks read product fields.
                    product: selectedProduct?.ID ? selectedProduct : null
                }}>
                    {buySectionWarnings(innerBlocks, selectedProduct, unknownProduct).map((key) => (
                        <Notice key={key} status="warning" isDismissible={false} className="fct-buy-section-warning">
                            {warningText[key]}
                        </Notice>
                    ))}
                    {isEmpty && <p className="fct-buy-section-hint">{blocktranslate('Add blocks to build your own layout. Leave it empty to show the default layout.')}</p>}
                    <InnerBlocks templateLock={false} renderAppender={InnerBlocks.ButtonBlockAppender}/>
                </SingleProductDataProvider>
        </div>
    );
    },

    save: () => <InnerBlocks.Content/>,
    });
