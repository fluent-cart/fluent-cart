import {Cart} from "@/BlockEditor/Icons";
import InspectorSettings from "@/BlockEditor/Stock/Components/InspectorSettings.jsx";
import apiFetch from "@wordpress/api-fetch";
import {addQueryArgs} from "@wordpress/url";
import {useSingleProductData} from "@/BlockEditor/ShopApp/Context/SingleProductContext";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import safeProductId from '../Components/safeProductId.js';
import {startsSoldOut} from "@/BlockEditor/ShopApp/InnerBlocks/cardButtonState";
import PartStyleSettings from "@/BlockEditor/Components/PartStyleSettings";

const {useBlockProps} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useEffect, useState} = wp.element;
const {useSelect} = wp.data;
const {store: blockEditorStore} = wp.blockEditor;
const ServerSideRender = wp.serverSideRender;

const blockEditorData = window.fluent_cart_stock_data;
const rest = window['fluentCartRestVars'].rest;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: Cart,
    },
    category: "fluent-cart",
    // Mirrors StockBlock::blockAttributes().
    attributes: {
        product_id: {
            type: ['string', 'number'],
            default: '',
        },
        variant_id: {
            type: 'string',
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
        in_stock_color: {type: 'string', default: ''},
        out_of_stock_color: {type: 'string', default: ''},
        status_font_size: {type: 'string', default: ''},
    },
    edit: ({attributes, setAttributes, clientId}) => {
        const [selectedProduct, setSelectedProduct] = useState({});
        const [selectedVariations, setSelectedVariations] = useState({});
        const singleProductData = useSingleProductData();

        const isInsideProductInfo = useSelect((select) => {
            const {getBlockParents, getBlockName} = select(blockEditorStore);

            return getBlockParents(clientId).some((parentId) => [
                'fluent-cart/product-info',
                'fluent-cart/products',
                'fluent-cart/shopapp-product-container',
                'fluent-cart/shopapp-product-loop',
                'fluent-cart/product-carousel',
                'fluent-cart/buy-section',
            ].includes(getBlockName(parentId)));
        }, [clientId]);

        // Inside a parent the markup below is the preview; standalone it is the server render, which brings its own wrapper.
        const blockProps = useBlockProps(isInsideProductInfo ? {
            className: 'fct-product-stock',
            style: {
                '--fct-stock-in-stock-color': attributes.in_stock_color || undefined,
                '--fct-stock-out-of-stock-color': attributes.out_of_stock_color || undefined,
                '--fct-stock-status-size': attributes.status_font_size || undefined,
            },
        } : {});

        useEffect(() => {
            setAttributes({
                inside_product_info: isInsideProductInfo ? 'yes' : 'no',
                ...(!isInsideProductInfo ? {query_type: 'custom'} : {}),
                // The picker is hidden inside a parent, so a leftover standalone pick would go stale.
                ...(isInsideProductInfo && attributes.variant_id ? {variant_id: ''} : {})
            });
        }, [isInsideProductInfo]);

        const getStockLabel = (status) => {
            switch (status) {
                case 'in-stock':
                    return blocktranslate('In Stock');

                case 'out-of-stock':
                    return blocktranslate('Out of Stock');

                case 'backorder':
                    return blocktranslate('Available on Backorder');

                case 'low-stock':
                    return blocktranslate('Low Stock');

                default:
                    return blocktranslate('Stock Availability');
            }
        };

        // Standalone: restore the picked product and variation after a reload.
        useEffect(() => {
            if (isInsideProductInfo || !attributes.product_id) {
                return;
            }

            apiFetch({
                path: addQueryArgs(rest.url + '/products/' + safeProductId(attributes.product_id), {
                    // Screen key, not a relation name — ProductController::allowedWiths()
                    // owns what it resolves to (detail + variants).
                    with: ['block_product_detail']
                }),
                headers: {
                    'X-WP-Nonce': rest.nonce
                },
            }).then((response) => {
                const product = response.product || {};
                setSelectedProduct(product);

                const variant = (product.variants || []).find((item) => String(item.id) === String(attributes.variant_id));
                setSelectedVariations(variant ? {[String(variant.id)]: variant} : {});
            });
        }, [attributes.product_id]);

        // Inside a parent: the parent's product.
        useEffect(() => {
            if (isInsideProductInfo && singleProductData?.product) {
                setSelectedProduct(singleProductData.product);
            }
        }, [isInsideProductInfo, singleProductData?.product]);

        // Shown only in a Buy Section, as the variant the page starts on; standalone the server renders it.
        const stockStatus = startsSoldOut(selectedProduct) ? 'out-of-stock'
            : (selectedProduct?.detail?.stock_availability === 'out-of-stock' ? 'in-stock' : selectedProduct?.detail?.stock_availability);
        const stockAvailability = getStockLabel(stockStatus) || blocktranslate('Stock Availability');

        return (
            <div {...blockProps}>
                <PartStyleSettings
                    attributes={attributes}
                    setAttributes={setAttributes}
                    clientId={clientId}
                    colors={[
                        [blocktranslate('In stock'), 'in_stock_color'],
                        [blocktranslate('Out of stock'), 'out_of_stock_color'],
                    ]}
                    sizes={[
                        [blocktranslate('Stock status'), 'status_font_size'],
                    ]}
                />

                {isInsideProductInfo ? (
                    <>
                        <span className="fct-stock-label">{blocktranslate('Availability:')}</span>
                        <span className={'fct-stock-badge fct_status_badge_' + (stockStatus || 'in-stock')}>
                            {stockAvailability}
                        </span>
                    </>
                ) : (
                    <>
                        <InspectorSettings
                            attributes={attributes}
                            setAttributes={setAttributes}
                            selectedProduct={selectedProduct}
                            setSelectedProduct={setSelectedProduct}
                            selectedVariations={selectedVariations}
                            setSelectedVariations={setSelectedVariations}
                        />

                        {/* Design styles already sit on blockProps; skip them in the markup so they are not applied twice. */}
                        <ServerSideRender
                            block={blockEditorData.slug + '/' + blockEditorData.name}
                            attributes={{...attributes, query_type: 'custom', inside_product_info: 'no'}}
                            skipBlockSupportAttributes
                            EmptyResponsePlaceholder={() => (
                                <div>{blocktranslate('Pick a product and variation to preview its stock.')}</div>
                            )}
                        />
                    </>
                )}
            </div>
        );
    },
    save: function (props) {
        return null;
    },
    // Mirrors StockBlock::supports().
    supports: {
        html: false,
        align: ["left", "center", "right"],
        typography: {
            fontSize: true,
            lineHeight: true,
        },
        color: {
            text: true,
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
    }
});
