const RESTRICTED_PARENTS = [
    'fluent-cart/product-info',
    'fluent-cart/products',
    'fluent-cart/shopapp-product-container',
    'fluent-cart/shopapp-product-loop',
    'fluent-cart/product-carousel',
];

// Inside a Buy Section the button follows the section's product, so the product containers around it don't matter.
export const isRestrictedPlacement = (parentNames) => !parentNames.includes('fluent-cart/buy-section')
    && parentNames.some((name) => RESTRICTED_PARENTS.includes(name));
