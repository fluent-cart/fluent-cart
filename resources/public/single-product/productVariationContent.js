const SELECTOR = '.fluent-cart-product-variation-content[data-variation-id]';

const ownId = el => el.getAttribute('data-product-id');
const nearestId = el => el.closest('[data-product-id]')?.getAttribute('data-product-id');

// What sits in scope (untagged elements too, as before) plus what is tagged with this product anywhere on the page.
function collect(scope, productId, selector, idOf) {
    const mine = el => !productId || !idOf(el) || idOf(el) === String(productId);
    const inScope = scope ? [...scope.querySelectorAll(selector)].filter(mine) : [];
    const onPage = productId ? [...document.querySelectorAll(selector)].filter(el => idOf(el) === String(productId)) : [];
    return [...new Set([...inScope, ...onPage])];
}

/**
 * One product's variant content, e.g. a standalone Variation Price outside the scope.
 */
export default function productVariationContent(scope, productId) {
    return collect(scope, productId, SELECTOR, ownId);
}

// Shows the element when it belongs to the variant; one printed `hidden` (no flash before its CSS) drops that too.
export function showVariationContent(element, variationId) {
    const shown = element.getAttribute('data-variation-id') === String(variationId);
    element.classList.toggle('is-hidden', !shown);
    if (shown) element.removeAttribute('hidden');
}

// SKU and stock text sits inside its block root, so the nearest data-product-id names its product.
export function productElements(scope, productId, selector) {
    return collect(scope, productId, selector, nearestId);
}

// A block given its own variant in the editor: page load leaves it on that variant, a pick moves it.
export const pinned = element => !!element.closest('[data-fct-pinned-variant]');

// On load a stock badge the server printed with this status keeps its text, which may be a filter's custom label.
export const stockBadgeAsRendered = (badge, status) => pinned(badge) || badge.classList.contains('fct_status_badge_' + status);

// A SKU printed once per variant is already right (the variant switch shows it); a single SKU gets the text.
export function updateSku(scope, productId, sku) {
    productElements(scope, productId, '[data-fluent-cart-product-sku]')
        .filter(skuElement => !skuElement.closest('.fluent-cart-product-variation-content'))
        .forEach(skuElement => {
            skuElement.textContent = sku;
            const skuWrapper = skuElement.closest('.fct-product-sku');
            if (skuWrapper) {
                skuWrapper.style.display = sku ? '' : 'none';
            }
        });
}

// The Add To Cart text the button was printed with, kept on it before the first "Not Available" swap.
export function cartButtonText(button) {
    if (!button.hasAttribute('data-cart-text') && !button.classList.contains('out-of-stock')) {
        const textEl = button.querySelector('.text');
        const text = (textEl?.querySelector('span') || textEl)?.textContent.trim();
        if (text) button.setAttribute('data-cart-text', text);
    }
    return button.getAttribute('data-cart-text') || window.fluentcart_single_product_vars?.cart_button_text;
}
