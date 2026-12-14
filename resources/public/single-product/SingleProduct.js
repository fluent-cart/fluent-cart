import Tab from "./tab/Tab.js";
import ImageGallery from "./ImageGallery";
import productVariationContent, {cartButtonText, pinned, productElements, showVariationContent, stockBadgeAsRendered, updateSku} from "./productVariationContent.js";

window.FluentCartImageGallery = ImageGallery;

document.addEventListener('DOMContentLoaded', () => {
    // Pricing section -> its live instance; a reinit replaces the entry, so the old one stops following.
    const instances = new WeakMap();
    // Names each section's cart-updated action; callers' indexes repeat (Quick View passes 0).
    let sectionCount = 0;

    class FluentCartSingleProduct {
        static #instance = null;
        #container;
        #variationButtons;
        // Every Quantity block in the section; they share one value.
        #quantities;
        #quantityContainer;
        #increaseButtons;
        #decreaseButtons;
        #addToCartButtons;
        #buyNowButtons;
        #thumbnailControls;
        #thumbnailControlsWrapper;
        #tab;
        #index;
        #currentlySelectedVariationId = 0;
        #itemPrice;
        #subscriptionInfo;
        #productId;
        #pricingSection;
        #variationController;
        // One per Variation Selector in the section; #variationController is the first.
        #variationControllers = [];
        #syncingPickers = false;
        // Setup and follow selections are not broadcast: siblings must not copy them.
        #quiet = true;

        toTitleCase(str) {
            return str.replace(
                /\w\S*/g,
                function (txt) {
                    return txt.charAt(0).toUpperCase() + txt.substr(1).toLowerCase();
                }
            );
        }

        $t(str) {
            return window.fluentcart_single_product_vars.trans[str] || str;
        }

        // Helper method to find elements within container
        findInContainer(selector) {
            return this.#container.querySelectorAll(selector);
        }

        findOneInContainer(selector) {
            return this.#container.querySelector(selector);
        }

        init(container) {
            this.#index = sectionCount++;
            this.#container = container;

            this.#variationButtons = this.findInContainer('[data-fluent-cart-product-variant]');
            this.#productId = this.#container.getAttribute('data-product-id');

            this.#increaseButtons = this.findInContainer('[data-fluent-cart-product-qty-increase-button]');
            this.#decreaseButtons = this.findInContainer('[data-fluent-cart-product-qty-decrease-button]');
            this.#quantities = this.findInContainer('[data-fluent-cart-single-product-page-product-quantity-input]');
            this.#quantityContainer = this.findOneInContainer('[data-fluent-cart-product-quantity-container]');
            this.#addToCartButtons = this.findInContainer('[data-fluent-cart-add-to-cart-button]');
            this.#buyNowButtons = this.findInContainer('[data-fluent-cart-direct-checkout-button]');
            this.#thumbnailControls = this.findInContainer('[data-fluent-cart-thumb-control-button]');
            this.#thumbnailControlsWrapper = this.findOneInContainer('[data-fluent-cart-single-product-page-product-thumbnail-controls]');
            this.#itemPrice = this.findOneInContainer('[data-fluent-cart-product-item-price]');
            this.#subscriptionInfo = this.findOneInContainer('[data-fluent-cart-product-payment-type]');
            this.#pricingSection = this.findOneInContainer('[data-fluent-cart-product-pricing-section]');

            this.#setupIncreaseButton();
            this.#setupDecreaseButton();
            this.#setupQuantityInput();
            this.#setupCartButtons();

            // Hand off to the advanced-variation controller (registered by Pro
            // via window.FluentCartVariationControllers.advanced) when this
            // product is an advanced variation. Falls back to the standard
            // variation-button setup when the controller is unavailable —
            // either Pro is inactive, or this is a simple-variation product.
            FluentCartSingleProduct.#instance = this;
            window.fluentCartSingleProduct = this;

            const advancedWraps = this.findInContainer('.fct-advanced-variation-wrap');
            const Controller = (window.FluentCartVariationControllers || {}).advanced || null;
            if (advancedWraps.length && Controller) {
                advancedWraps.forEach(wrap => this.#variationControllers.push(new Controller().init(wrap, this)));
                this.#variationController = this.#variationControllers[0];
            } else {
                this.#setupVariationButtons();
            }

            // Before #setup: a ?selected= link switches the tab too.
            this.#initTabOnDemand();
            this.#setup();

            // #setup writes the store-wide default stock; the advanced selector writes its variant last.
            if (this.#variationController && typeof this.#variationController.refreshVariantDisplay === 'function') {
                this.#variationController.refreshVariantDisplay();
            }

            this.#quiet = false;
            instances.set(container, this);
            window.addEventListener('fluentCartSingleProductVariationChanged', event => this.#follow(event.detail || {}));

            this.#setMobileViewClass();
            this.#listenWindowResize();

            return this;
        }

        #listenWindowResize() {
            window.addEventListener('resize', _ => {
                this.#setMobileViewClass();
            });
        }

        #setMobileViewClass() {
            const productPage = document.querySelector('.fluent-cart-single-product-page');
            if (!productPage) return;
            if (productPage.offsetWidth <= 815) {
                productPage.classList.add('is-mobile');
            } else {
                productPage.classList.remove('is-mobile');
            }
        }

        #getImageIndexFromAlbum(album, imageSrc) {
            if (!Array.isArray(album)) {
                return -1;
            }
            return album.findIndex(item => item.link === imageSrc);
        }

        #initTabOnDemand() {
            const tabContainer = this.findOneInContainer('[data-fluent-cart-product-tab]');
            if (tabContainer) {
                this.#tab = new Tab(this.#container);
                this.#tab.init();
            }
        }


        #setup() {
            const activeVariationButton = this.findOneInContainer('.selected[data-fluent-cart-product-variant]');

            const cartId = activeVariationButton?.dataset.cartId;
            const itemPrice = activeVariationButton?.dataset.itemPrice;
            const subscriptionTerms = activeVariationButton?.dataset.subscriptionTerms;
            // const stockStatus = activeVariationButton?.dataset.itemStock;

            let checkStockStatus = window.fluentcart_single_product_vars?.in_stock_status;
            let stockManagement = activeVariationButton?.dataset.stockManagement;
            let stockStatus = checkStockStatus;
            if (stockManagement === 'yes') {
                stockStatus = activeVariationButton?.dataset.itemStock;
            }

            // For simple products, also check product-level stock from the buy now button
            const buyNowStockAttr = this.#buyNowButtons[0]?.dataset.stockAvailability;
            if (buyNowStockAttr === window.fluentcart_single_product_vars?.out_of_stock_status) {
                stockStatus = buyNowStockAttr;
            }

            // if (this.#itemPrice && itemPrice) {
            //     this.#itemPrice.textContent = itemPrice;
            //     const priceSuffix = activeVariationButton?.dataset.priceSuffix;
            //     if (priceSuffix) {
            //         this.#itemPrice.insertAdjacentHTML('beforeend', ' <span class="fct_price_suffix">' + priceSuffix + '</span>');
            //     }
            // }

            // if (this.#subscriptionInfo && subscriptionTerms) {
            //     this.#subscriptionInfo.innerHTML = subscriptionTerms;
            // }

            // if (activeVariationButton?.dataset.comparePrice && this.#subscriptionInfo) {
            //     this.#subscriptionInfo.insertAdjacentHTML('afterbegin', ' <span class="fct-compare-price" style="margin-right: 4px;"><del> ' + activeVariationButton?.dataset.comparePrice + '</del></span>');
            //     this.#subscriptionInfo.classList.remove('is-hidden');
            // }

            if (cartId !== undefined) {
                this.#addToCartButtons.forEach(button => {
                    button.setAttribute('data-cart-id', cartId);
                });
                this.#setupBuyNowButton(cartId, stockStatus);
            }

            // set direct checkout button for simple product
            if (cartId === undefined && this.#variationButtons.length === 0) {
                const cartId = this.#buyNowButtons[0]?.dataset.cartId;
                const status = this.#buyNowButtons[0]?.dataset.stockAvailability;
                this.#setupBuyNowButton(cartId, status);
            }

            const controlButtons = this.#thumbnailControlsWrapper?.querySelectorAll('[data-fluent-cart-thumb-control-button]:not(.is-hidden)');
            // The Quantity cap reads it.
            this.#currentlySelectedVariationId = cartId || 0;
            this.#setupControlWrapper(controlButtons);

            const url = new URL(window.location.href);
            const searchParams = url.searchParams;
            let pickedInUrl = false;
            // A plain number only: raw text in the selector below would throw and stop the page's setup.
            const selected = searchParams.get('selected') || '';
            const variationId = /^\d+$/.test(selected) ? Number(selected) : 0;
            if (variationId) {
                const button = this.findOneInContainer(`[data-fluent-cart-product-variant][data-cart-id="${variationId}"]`);
                if (button) {
                    this.#tab?.handleVariationChange(button);
                    this.#handleVariationChange(button);
                    pickedInUrl = true;
                }
            }

            this.#initiallyHideAddToCartButton();

            const paymentType = this.#variationButtons[0]?.dataset.paymentType || this.#quantityContainer?.dataset.paymentType;
            const variationType = this.#buyNowButtons[0]?.dataset.variationType || this.#quantityContainer?.dataset.variationType;

            if (paymentType === 'subscription' && variationType === 'simple') {
                this.#subscriptionInfo?.classList.remove('is-hidden');
            }

            // if(variationType === 'simple' && paymentType !== 'subscription') {
            //     this.#quantityContainer?.classList.remove('is-hidden');
            // }

            // stockStatus is the starting variant's; a ?selected= pick already showed the selected one's.
            if (!pickedInUrl) {
                this.#updateProductStatus(stockStatus, false);
            }
        }

        #setupBuyNowButton(cartId, status) {
            const st = (window.fluentcart_single_product_vars?.out_of_stock_status || '').toString();

            this.#buyNowButtons.forEach(button => {
                if (status !== st) {
                    const quantity = button.dataset.quantity;
                    let url = button.getAttribute('data-url') + cartId + '&quantity=' + quantity;
                    button.setAttribute('href', url);
                    button.setAttribute('data-cart-id', cartId);
                    button.classList.remove('is-hidden');
                } else {
                    button.removeAttribute('href');
                    button.classList.add('is-hidden');
                }
            });
        }

        #updateBuyNowButtonUrl(quantity) {
            this.#buyNowButtons.forEach(button => {
                button.setAttribute('data-quantity', quantity);
                const cartId = button.getAttribute('data-cart-id');
                if (cartId) {
                    let url = button.getAttribute('data-url') + cartId + '&quantity=' + quantity;
                    button.setAttribute('href', url);
                }
            });
        }

        #updateAddToCartQuantity(quantity) {
            this.#addToCartButtons.forEach(button => {
                button.setAttribute('data-quantity', quantity);
            });
        }

        #setupVariationButtons() {
            this.#variationButtons.forEach(button => {
                button.addEventListener('click', (event) => {
                    this.#handleVariationChange(button);
                });

                button.addEventListener('keydown', (event) => {
                    const radiogroup = button.closest('[role="radiogroup"]');
                    if (!radiogroup) return;

                    const radios = Array.from(radiogroup.querySelectorAll('[role="radio"]'));
                    const currentIndex = radios.indexOf(button);
                    let targetIndex = -1;
                    let key = event.key;

                    // Left/right swap meaning on RTL pages.
                    if (getComputedStyle(button).direction === 'rtl' && (key === 'ArrowLeft' || key === 'ArrowRight')) {
                        key = key === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
                    }

                    switch (key) {
                        case 'Enter':
                        case ' ':
                            event.preventDefault();
                            this.#handleVariationChange(button);
                            return;
                        case 'ArrowDown':
                        case 'ArrowRight':
                            event.preventDefault();
                            targetIndex = (currentIndex + 1) % radios.length;
                            break;
                        case 'ArrowUp':
                        case 'ArrowLeft':
                            event.preventDefault();
                            targetIndex = (currentIndex - 1 + radios.length) % radios.length;
                            break;
                        case 'Home':
                            event.preventDefault();
                            targetIndex = 0;
                            break;
                        case 'End':
                            event.preventDefault();
                            targetIndex = radios.length - 1;
                            break;
                        default:
                            return;
                    }

                    if (targetIndex >= 0) {
                        radios[targetIndex].focus();
                        this.#handleVariationChange(radios[targetIndex]);
                    }
                });
            });
        }

        #setupControlWrapper(controlButtons) {
            if (controlButtons && controlButtons.length > 0) {
                const control = controlButtons[0];
                control.classList.add('active');
                this.#setThumbImage(control);
            }
        }

        #handleVariationChange(button) {
            this.#variationButtons.forEach(btn => {
                btn.classList.remove('selected');
                btn.setAttribute('aria-checked', 'false');
                btn.setAttribute('tabindex', '-1');
            });

            const variationId = button.dataset.cartId;

            // Every Variation Selector in the section prints this variant; select it in each.
            this.#variationButtons.forEach(btn => {
                if (btn.dataset.cartId !== variationId) return;
                btn.setAttribute('aria-checked', 'true');
                btn.setAttribute('tabindex', '0');
                btn.classList.add('selected');
            });

            // Clear the stale thumbnail highlight BEFORE selectVariation(). That
            // call dispatches fluentCartSingleProductVariationChanged synchronously,
            // and ImageGallery reacts by activating this variant's thumbnail. Doing
            // the removal afterwards (as before) wiped the class ImageGallery had
            // just set, leaving the image swapped but no thumbnail selected.
            this.#thumbnailControls.forEach(control => control.classList.remove('active'));

            this.selectVariation(variationId);
            this.#currentlySelectedVariationId = variationId;

            const productScope = this.#container.closest('.fct-product-summary') || this.#container.closest('.product-info-block-wrapper') || this.#container.parentElement;

            let status = window.fluentcart_single_product_vars?.in_stock_status;
            if (button.dataset.stockManagement === 'yes') {
                status = button.dataset.itemStock;
            }

            if (variationId !== undefined) {
                this.#addToCartButtons.forEach(btn => btn.setAttribute('data-cart-id', variationId));
                this.#setupBuyNowButton(variationId, status);

                if (button.dataset.paymentType !== 'subscription') {
                    this.#addToCartButtons.forEach(btn => {
                        btn.classList.remove('is-hidden');
                        btn.setAttribute('data-cart-id', variationId);
                    });
                }
            }

            if (status !== undefined) {
                this.#updateProductStatus(status);
            }

            // For in-stock subscriptions, hide add-to-cart
            const outOfStockSt = window.fluentcart_single_product_vars.out_of_stock_status;
            if (button.dataset.paymentType === 'subscription' && status !== outOfStockSt) {
                this.#addToCartButtons.forEach(btn => btn.classList.add('is-hidden'));
            }

            updateSku(productScope, this.#productId, button.dataset.sku || '');

            // Update aria-labels on purchase buttons
            const variantName = button.getAttribute('aria-label') || '';
            if (variantName) {
                this.#buyNowButtons.forEach(btn => {
                    btn.setAttribute('aria-label', btn.textContent.trim() + ' - ' + variantName);
                });
                this.#addToCartButtons.forEach(btn => {
                    const textEl = btn.querySelector('.text');
                    const baseText = textEl ? textEl.textContent.trim() : btn.textContent.trim();
                    btn.setAttribute('aria-label', baseText + ' - ' + variantName);
                });
            }

            // Update variant price info
            this.findInContainer('[data-fluent-cart-single-product-page-product-variant-price-info]')
                .forEach(el => el.classList.remove('selected'));
            this.findOneInContainer(`[data-fluent-cart-single-product-page-product-variant-price-info][data-cart-id="${variationId}"]`)
                ?.classList.add('selected');

            // Update quantity elements
            this.findInContainer(`[data-fluent-cart-single-product-page-product-quantity][data-cart-id="${variationId}"]`)
                .forEach(el => el.classList.add('selected'));
        }

        // fromPick false: the selector's starting variant, which leaves blocks with their own variant as rendered.
        selectVariation(variationId, fromPick = true) {
            // A sibling picker taking the pick below resolves to this same variant: nothing more to do.
            if (this.#syncingPickers) return;

            // A subscription is always quantity 1: every Quantity block of the section hides for it, shows for one-time.
            const paymentType = this.findOneInContainer(`[data-fluent-cart-product-variant][data-cart-id="${variationId}"]`)?.dataset.paymentType
                ?? this.#variationController?.paymentType?.(variationId);
            if (paymentType) {
                this.findInContainer('[data-fluent-cart-product-quantity-container]')
                    .forEach(el => el.classList.toggle('is-hidden', paymentType === 'subscription'));
            }
            this.#syncingPickers = true;
            try {
                this.#variationControllers.forEach(controller => controller.selectVariant(variationId));
            } finally {
                this.#syncingPickers = false;
            }

            const productScope = this.#container.closest('.fct-product-summary') || this.#container.closest('.product-info-block-wrapper') || this.#container.parentElement;
            const scope = productScope || this.#pricingSection;
            productVariationContent(scope, this.#productId)
                .filter(el => fromPick || !pinned(el))
                .forEach(el => showVariationContent(el, variationId));
            this.#currentlySelectedVariationId = variationId;
            this.#resetQuantity();

            window.dispatchEvent(new CustomEvent('fluentCartSingleProductVariationChanged', {
                detail: {
                    productId:   this.#productId,
                    variationId: variationId,
                    synced:      this.#quiet,
                }
            }));
        }

        // Another picker of this product chose a variant: select it here too, as a click would.
        #follow({productId, variationId, synced}) {
            if (synced || String(productId) !== this.#productId || String(variationId) === String(this.#currentlySelectedVariationId)
                || instances.get(this.#container) !== this) {
                return;
            }
            this.#quiet = true;
            try {
                if (this.#variationController) {
                    this.#variationController.selectVariant?.(variationId);
                } else {
                    const button = this.findOneInContainer(`[data-fluent-cart-product-variant][data-cart-id="${variationId}"]`);
                    if (button) {
                        this.#tab?.handleVariationChange(button);
                        this.#handleVariationChange(button);
                    }
                }
            } finally {
                this.#quiet = false;
            }
        }

        #updateButtonText(button, newText) {
            // If button is explicitly icon-only, don't update text
            if (button.getAttribute('data-icon-only') === 'true') {
                return;
            }

            const textEl = button.querySelector('.text');
            if (!textEl) return;

            // Check if there's an existing text span (for icon + text buttons)
            let textSpan = textEl.querySelector('span');

            if (textSpan) {
                // Update existing text span
                textSpan.textContent = newText;
            } else {
                // No text span found, just replace the text
                textEl.textContent = newText;
            }
        }

        #updateProductStatus(status, fromPick = true) {

            if (!status) return;
            const outOfStockStatus = window.fluentcart_single_product_vars.out_of_stock_status;
            const isOutOfStock = status === outOfStockStatus;

            // Update stock badge text and classes
            // Stock badge is outside the pricing section container, so search in the broader product scope
            const productScope = this.#container.closest('.fct-product-summary') || this.#container.closest('.product-info-block-wrapper') || this.#container.parentElement;
            // On load an advanced product's badge is its selector's: this status is the store-wide default, not a variant's.
            productElements(productScope, this.#productId, '[data-fluent-cart-product-stock]').filter(el => fromPick || (!this.#variationController && !stockBadgeAsRendered(el, status))).forEach(statusElement => {
                // Prefer a per-status custom label (e.g. from the Bricks Product Stock
                // element) when present; otherwise fall back to the generic label map.
                const customText = isOutOfStock
                    ? statusElement.getAttribute('data-out-of-stock-text')
                    : statusElement.getAttribute('data-in-stock-text');
                if (customText) {
                    // getAttribute() returns the decoded string, so assign via textContent
                    // to avoid reparsing any markup as HTML (matches the advanced-selector path).
                    statusElement.textContent = customText;
                } else {
                    statusElement.innerHTML = this.$t(this.toTitleCase(status.replaceAll('-', ' ')));
                }

                // Update badge class (fct_status_badge_*)
                statusElement.className = statusElement.className.replace(/fct_status_badge_[\w-]+/g, '');
                statusElement.classList.add('fct_status_badge_' + status);

                // Update parent wrapper class
                const stockWrapper = statusElement.closest('.fct-product-stock');
                if (stockWrapper) {
                    stockWrapper.classList.remove('in-stock', 'out-of-stock');
                    stockWrapper.classList.add(status);
                }
            });

            if (isOutOfStock) {
                this.#addToCartButtons.forEach(button => {
                    cartButtonText(button);
                    this.#updateButtonText(button, window.fluentcart_single_product_vars.out_of_stock_button_text);
                    button.setAttribute('disabled', 'disabled');
                    button.classList.add('out-of-stock');
                    // Always show "Not Available" button, even for subscriptions
                    button.classList.remove('is-hidden');
                });

                // Hide Buy Now button when out of stock
                this.#buyNowButtons.forEach(button => {
                    button.classList.add('is-hidden');
                    button.removeAttribute('href');
                });
            } else {
                this.#addToCartButtons.forEach(button => {
                    this.#updateButtonText(button, cartButtonText(button));
                    button.classList.remove('out-of-stock');
                    button.removeAttribute('disabled');
                });
                // Show Buy Now button when in stock
                this.#buyNowButtons.forEach(button => {
                    button.classList.remove('is-hidden');
                });
            }
        }

        // The input in the stepper's own Quantity block, else the first one.
        #quantityFor(button) {
            return button.closest('[data-fluent-cart-product-quantity-container]')?.querySelector('[data-fluent-cart-single-product-page-product-quantity-input]')
                || this.#quantities[0];
        }

        #setupIncreaseButton() {
            this.#increaseButtons.forEach(button => button.addEventListener('click', async (event) => {
                event.preventDefault();
                const input = this.#quantityFor(button);
                if (!input) return;


                const variantCurrentSelector = this.findOneInContainer(`[data-fluent-cart-product-variant][data-cart-id="${this.#currentlySelectedVariationId}"]`);
                const availableStock = variantCurrentSelector?.dataset.availableStock
                    ?? this.#variationController?.availableStock?.(this.#currentlySelectedVariationId);

                // Get current quantity, defaulting to 1 if empty
                let quantity = parseInt(input.value, 10) || 1;
                let maxAttr = input.getAttribute('max');
                let maxQuantity = maxAttr ? parseInt(maxAttr, 10) : 10000;

                // Stop if already at max
                if (quantity >= maxQuantity) {
                    if (window.Toastify) {
                        new Toastify({
                            text: `You can only purchase a maximum of ${maxQuantity} item${maxQuantity > 1 ? 's' : ''}.`,
                            className: "warning",
                            duration: 3000,
                            gravity: "top",
                            position: 'right',
                            slideFrom: "right",
                            type: "warning",
                        }).showToast();
                    }

                    return;
                }

                // Increase quantity, but not above max
                quantity++;

                if (availableStock !== 'unlimited' && quantity > parseInt(availableStock)) {
                    // Using Toastify if available, otherwise could use alert or custom notification
                    if (window.Toastify) {
                        new Toastify({
                            text: 'You have reached the maximum quantity.',
                            className: "warning",
                            duration: 3000,
                            gravity: "top",
                            position: 'right',
                            slideFrom: "right",
                            type: "warning",
                        }).showToast();
                    }
                    return;
                }

                // Update the quantity field with the new value
                input.value = quantity;
                input.dispatchEvent(new Event('input'));
            }));
        }

        #setupDecreaseButton() {
            this.#decreaseButtons.forEach(button => button.addEventListener('click', (event) => {
                event.preventDefault();
                const input = this.#quantityFor(button);
                if (!input) return;

                // Get current quantity, defaulting to 1 if empty
                let quantity = parseInt(input.value, 10) || 1;

                // Decrease quantity, ensuring it doesn't go below 1
                if (quantity > 1) {
                    quantity--;
                }

                // Update the quantity field with the new value
                input.value = quantity;
                input.dispatchEvent(new Event('input'));
            }));
        }

        #setupQuantityInput() {
            this.#quantities.forEach(input => input.addEventListener('input', () => {
                let quantity = parseInt(input.value, 10);

                // Ensure the input is a valid number and doesn't exceed 10,000
                if (isNaN(quantity) || quantity < 1) {
                    quantity = 1;
                } else if (quantity > 10000) {
                    quantity = 10000;
                }

                // Update every quantity input with the validated value
                this.#quantities.forEach(other => {
                    other.value = quantity;
                });
                this.#updateBuyNowButtonUrl(quantity);
                this.#updateAddToCartQuantity(quantity);
            }));
        }

        #resetQuantity() {
            const input = this.#quantities[0];
            if (input) {
                input.value = 1;
                input.dispatchEvent(new Event('input'));
            }
        }

        #setupCartButtons() {
            const actionName = 'single_product_page_cart_updated_' + this.#index;
            this.#addToCartButtons.forEach(button => {
                button.setAttribute('data-action-name', actionName);
                button.setAttribute('data-error-action-name', actionName);
            });

            document.addEventListener(actionName, () => {
                this.#resetQuantity();
            });
        }

        #initiallyHideAddToCartButton() {
            // The variant shown, not the first button: the start skips a sold-out first variant.
            const shown = this.findOneInContainer('.selected[data-fluent-cart-product-variant]') || this.#variationButtons[0];
            if (shown?.dataset.paymentType === 'subscription') {
                this.#addToCartButtons.forEach(button => {
                    button.setAttribute('data-cart-id', '');
                });
            }
        }

        #disabledAddToCartButton() {
            this.#addToCartButtons.forEach(button => {
                button.setAttribute('data-cart-id', '');
            });
        }

        #setupThumbnailControls() {
            this.#thumbnailControls.forEach(control => {
                control.addEventListener('click', (event) => {
                    this.#handleThumbnailChange(control);
                });
            });
        }

        #handleThumbnailChange(control) {
            this.#thumbnailControls.forEach(ctrl => {
                ctrl.classList.remove('active');
                ctrl.setAttribute('aria-pressed', 'false');
            });
            control.classList.add('active');
            control.setAttribute('aria-pressed', 'true');
            this.#setThumbImage(control);
        }

        #setThumbImage(control) {
            const productThumbnail = this.findOneInContainer('[data-fluent-cart-single-product-page-product-thumbnail]');
            if (!productThumbnail) return;

            let thumbnailUrl = control.dataset.url;
            if (thumbnailUrl === undefined) {
                thumbnailUrl = productThumbnail.dataset.defaultImageUrl;
            }

            productThumbnail.setAttribute('src', thumbnailUrl);
        }

    }

    // init - host plugins call this after injecting FluentCart product HTML.
    // Idempotent — sections already wired by an earlier call are skipped.
    FluentCartSingleProduct.init = function (root) {
        (root || document).querySelectorAll(
            '[data-fluent-cart-product-pricing-section]:not([data-fluent-cart-single-product-initialized])'
        ).forEach(container => {
            container.setAttribute('data-fluent-cart-single-product-initialized', '1');
            new FluentCartSingleProduct().init(container);
        });
    };

    // reinit - call this when the host replaces our HTML after first init
    // (e.g. Elementor's innerHTML wipe on popup/show drops our listeners).
    // Clears stale init flags, re-binds, and signals ImageGallery to rebind.
    FluentCartSingleProduct.reinit = function (root, source) {
        if (!root) return;
        root.querySelectorAll('[data-fluent-cart-product-pricing-section][data-fluent-cart-single-product-initialized]')
            .forEach(c => c.removeAttribute('data-fluent-cart-single-product-initialized'));
        FluentCartSingleProduct.init(root);
        window.dispatchEvent(new CustomEvent('fluentCartSingleProductModalOpened', {
            detail: { source: source || 'external', root }
        }));
    };

    FluentCartSingleProduct.init(document);

    window.FluentCartSingleProduct = FluentCartSingleProduct;
});
