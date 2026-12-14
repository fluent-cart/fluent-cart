// The server's Product::stockAllowsSale(); the raw stock column only when the payload lacks it.
export const isSoldOut = (product) => product?.stock_allows_sale === false
    || (product?.stock_allows_sale == null && product?.detail?.stock_availability === 'out-of-stock');

// The same for the variant a product page starts on, for a block that shows one variant (Stock in a Buy Section).
export const startsSoldOut = (product) => product?.start_allows_sale === false
    || (product?.start_allows_sale == null && isSoldOut(product));

// As on the storefront: a product with options shows View Options until the card's swatches pin a variant.
// Simple and sold-out products show their own button instead.
export const showsViewOptions = (product, buttonState) => !!product
    && product.detail?.variation_type !== 'simple'
    && !isSoldOut(product)
    && !buttonState;
