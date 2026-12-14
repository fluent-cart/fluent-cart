const PICKER = 'fluent-cart/variations';
const BUY_NOW = 'fluent-cart/buy-now-button';
const ADD_TO_CART = 'fluent-cart/add-to-cart-button';

const BUY_SECTION = 'fluent-cart/buy-section';

// A nested Buy Section renders nothing, so its blocks do not count.
const blockNames = (blocks) => blocks.flatMap((block) => block.name === BUY_SECTION ? [] : [block.name, ...blockNames(block.innerBlocks || [])]);

// A loaded product without variants (a carousel slide): its picker and subscription needs are unknown.
export const variantsUnknown = (product) => !!product?.ID && !Array.isArray(product.variants);

/**
 * What a custom Buy Section lacks for its product: 'button', 'picker' and/or 'buy_now'.
 * Product checks wait until the editor has the product's variants.
 * unknownProduct: the page decides the product, so assume it may have variations and be a subscription.
 */
export const buySectionWarnings = (innerBlocks, product, unknownProduct = false) => {
    // Empty: the storefront shows the default layout, which has everything.
    if (!innerBlocks?.length) {
        return [];
    }

    const names = blockNames(innerBlocks);
    const hasPicker = names.includes(PICKER);
    const hasBuyNow = names.includes(BUY_NOW);
    const hasButton = hasBuyNow || names.includes(ADD_TO_CART);

    const type = product?.detail?.variation_type;
    const variants = product?.variants || [];
    // As ProductRenderer::startingVariant(): advanced products offer only active variants.
    const offered = type === 'advanced_variations' ? variants.filter((variant) => variant.item_status === 'active') : variants;
    // A simple product never shows a picker.
    const hasChoice = unknownProduct || (type !== 'simple' && offered.length > 1);

    // Without a picker only the starting variant sells. Core hides Add to Cart for a subscription.
    const startId = String(product?.starting_variation_id || product?.detail?.default_variation_id || '');
    const sold = hasChoice && hasPicker ? offered : [offered.find((variant) => String(variant.id) === startId) || offered[0]];
    // Unknown product with no button: the button notice alone says it.
    const needsBuyNow = !hasBuyNow && (unknownProduct ? hasButton : sold.some((variant) => variant?.payment_type === 'subscription'));

    const warnings = [];
    if (!hasButton && !needsBuyNow) {
        warnings.push('button');
    }
    if (hasChoice && !hasPicker) {
        warnings.push('picker');
    }
    if (needsBuyNow) {
        warnings.push('buy_now');
    }
    return warnings;
};
