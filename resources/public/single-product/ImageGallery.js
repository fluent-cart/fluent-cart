import Lightbox from "./lightbox/lightbox";

// Keyed by the gallery wrapper DOM element; avoids mutating DOM nodes with
// custom properties and lets the GC collect entries when elements are removed.
const galleryControllers = new WeakMap();

// The same thumb in another Gallery Controls strip of the gallery.
const thumbKey = (btn) => (btn.dataset.fctVideoMediaId !== undefined
    ? 'video:' + btn.dataset.fctVideoMediaId
    : [btn.dataset.variationId, btn.dataset.mediaId, btn.dataset.url].join('|'));

// Every variation a thumb's image belongs to; an advanced image prints once for all of them.
const thumbVariantIds = (btn) => (btn.dataset.variationIds || btn.dataset.variationId || '').split(',');

window.addEventListener("fluent_cart_app_loaded", function (event) {
    document.querySelectorAll('[data-fluent-cart-product-gallery-wrapper]').forEach((container, index) => {
        new window.FluentCartImageGallery().init(container);
    });
});

window.addEventListener('fluentCartSingleProductModalOpened', function (event) {
    let enableZoom = false;
    if (window.fluentcart_single_product_vars && window.fluentcart_single_product_vars.enable_image_zoom_in_modal === 'yes') {
        enableZoom = true;
    }

    // A reinit root may hold replaced children: rebind every gallery in it. Otherwise only the new ones,
    // since re-binding the page's would reset their state and zoom.
    const selector = '[data-fluent-cart-product-gallery-wrapper]';
    const root = event.detail?.root;
    const galleries = root ? [...(root.matches?.(selector) ? [root] : []), ...root.querySelectorAll(selector)]
        : [...document.querySelectorAll(selector)].filter((container) => !galleryControllers.has(container));
    galleries.forEach((container) => new window.FluentCartImageGallery().init(container, enableZoom));
});

export default class ImageGallery {
    // A gallery may hold several Gallery Content images and Gallery Controls strips; each strip drives every image.
    #images = [];
    #strips = [];
    #lightBox;
    #zoomers = [];
    #lightBoxImages;
    #currentlySelectedVariationId = 0;
    #enableZoom;
    #thumbnailControls;
    #thumbnailControlsWrapper;
    #productId;
    #thumbnailMode = 'all'; // all or by-variants
    // The variant a "Selected variation only" strip shows.
    #selectedVariantId = 0;
    #resizeController = null;
    // Advanced variation gallery grouping
    #primaryTermVariantMap = null; // { termId: [variantId, ...] } for the primary attribute group
    #variantFirstMediaMap  = null; // { variantId: { id: mediaId, url: firstUrl } }
    #currentPrimaryTermId  = 0;

    init(container, enableZoom = true) {
        // Abort the previous instance bound to this container (covers modal re-open
        // where a brand-new object is created) and this object if re-init'd directly.
        galleryControllers.get(container)?.abort();
        this.#resizeController?.abort();
        this.#resizeController = new AbortController();
        galleryControllers.set(container, this.#resizeController);
        this.container = container;
        this.#productId = this.container.getAttribute('data-product-id');

        this.#enableZoom = enableZoom;
        this.#thumbnailControls = this.findInContainer('[data-fluent-cart-thumb-control-button]');
        this.#strips = [...this.findInContainer('[data-fluent-cart-single-product-page-product-thumbnail-controls]')];
        this.#thumbnailControlsWrapper = this.#strips[0] || null;
        // Each strip filters by its own mode; the lightbox follows the first strip's. A strip without one shows all.
        this.#thumbnailMode = this.#thumbnailControlsWrapper?.getAttribute('data-thumbnail-mode') || 'all';
        this.#selectedVariantId = this.#byVariantStrips()[0]?.getAttribute('data-selected-variation-id') || 0;
        this.#images = [...this.findInContainer('[data-fluent-cart-single-product-page-product-thumbnail]')];

        try {
            this.#variantFirstMediaMap = JSON.parse(this.#galleryData('data-variant-first-media-map') || 'null');
        } catch (e) {
            this.#variantFirstMediaMap = null;
        }

        this.#listenForVariationChange();

        this.#initAdvVariationGallery();
        this.#setup();
        this.#initImageZoom();
        this.#initImageGallery();

        this.#prepareLightboxImages();
        this.#setupThumbnailControls();
        this.#initScrollableThumbs();
        this.#initSeeMoreButton();
        this.#startOnPickedVariant();
    }

    // ?selected= picks a variant before this gallery listens: start the filtered strips on the picked one.
    #startOnPickedVariant() {
        if (this.#primaryTermVariantMap || !this.#byVariantStrips().length) return;
        const scope = this.container.closest('[data-fluent-cart-single-product-page]') || document;
        const picked = [...scope.querySelectorAll('.selected[data-fluent-cart-product-variant]')]
            .find(btn => btn.closest('[data-product-id]')?.getAttribute('data-product-id') === this.#productId);
        const highlighted = this.#byVariantStrips().some(strip => this.#getVisibleThumbnails(strip).some(btn => btn.classList.contains('active')));
        if (picked && (String(picked.dataset.cartId) !== String(this.#selectedVariantId) || !highlighted)) {
            this.#currentlySelectedVariationId = picked.dataset.cartId;
            this.#showVariant(picked.dataset.cartId);
        }
    }

    #initAdvVariationGallery() {
        // Only applies to advanced variation products. The .fct-advanced-variation-wrap
        // element (rendered by AdvancedVariationRenderer.php) carries:
        //   data-primary-group-id  — the group whose terms drive gallery swapping
        //   data-attribute-config  — { groupId: [termId, ...] }
        //   data-variation-map     — { "termA_termB": variantId, ... }
        // From these we derive primaryTermVariantMap = { termId: [variantId, ...] }
        // so thumbnails can be activated by primary-group term instead of by variant ID.
        // The gallery and the selector are siblings; a standalone gallery searches the page, so match the product.
        const scope = this.container.closest('[data-fluent-cart-single-product-page]') || document;
        const variationWrap = scope.querySelector(`[data-primary-group-id][data-product-id="${this.#productId}"]`);

        if (!variationWrap) return;
        const primaryGroupId = parseInt(variationWrap.getAttribute('data-primary-group-id') || '0', 10);
        if (!primaryGroupId) return;

        let attributeConfig = {};
        let variationMap    = {};
        try {
            attributeConfig = JSON.parse(variationWrap.getAttribute('data-attribute-config') || '{}');
            variationMap    = JSON.parse(variationWrap.getAttribute('data-variation-map')     || '{}');
        } catch (e) {
            return;
        }

        const primaryTermIds = (attributeConfig[String(primaryGroupId)] || []).map(Number);
        if (!primaryTermIds.length) return;

        // Build { termId: [variantId, ...] } by checking each identifier for a primary-group term
        const primaryTermVariantMap = {};
        primaryTermIds.forEach(termId => { primaryTermVariantMap[termId] = []; });

        Object.entries(variationMap).forEach(([identifier, variantId]) => {
            const identifierTermIds = identifier.split('_').map(Number);
            primaryTermIds.forEach(termId => {
                if (identifierTermIds.includes(termId)) {
                    primaryTermVariantMap[termId].push(Number(variantId));
                }
            });
        });

        this.#primaryTermVariantMap = primaryTermVariantMap;

        // Activate the thumbnail for the initially selected primary-group term.
        // AdvancedVariationSelector may fire its default-selection event before this
        // listener is registered, so we read the current DOM state directly.
        let initialSelectedTermId = 0;
        const selectedSwatch = variationWrap.querySelector(
            `.fct-swatch-item[data-group-id="${primaryGroupId}"].selected, ` +
            `.fct-swatch-item[data-group-id="${primaryGroupId}"][aria-checked="true"]`
        );
        if (selectedSwatch) {
            initialSelectedTermId = parseInt(selectedSwatch.getAttribute('data-term-id') || '0', 10);
        }
        if (!initialSelectedTermId) {
            const selectedOption = variationWrap.querySelector(
                `[data-attribute-group="${primaryGroupId}"] [data-fct-select-option][aria-selected="true"]`
            );
            if (selectedOption) {
                initialSelectedTermId = parseInt(selectedOption.getAttribute('data-value') || '0', 10);
            }
        }
        if (initialSelectedTermId) {
            // The picked colour may not be the one the server filtered for (?selected=).
            this.updateGalleryByVariation(primaryTermVariantMap[initialSelectedTermId]?.[0] ?? 0);
            this.#filterGalleryByPrimaryTerm(initialSelectedTermId);
            this.#selectFirstShared(this.#variantGroup(this.#selectedVariantId));
        }
    }

    // Activate the first thumbnail belonging to the given primary-group term.
    // termId === 0 means the swatch was deselected — fall back to the first visible thumbnail.
    // Matches via data-variation-id using the JS-built primaryTermVariantMap,
    // so this works even when PHP's gallery_variation_data filter returns an empty variant_term_map.
    #filterGalleryByPrimaryTerm(termId) {
        if (!this.#primaryTermVariantMap) return;
        this.#currentPrimaryTermId = Number(termId);

        const visibleThumbnails = this.#getVisibleThumbnails();
        if (!visibleThumbnails.length) return;

        if (!this.#currentPrimaryTermId) {
            this.#handleThumbnailChange(visibleThumbnails[0]);
            return;
        }

        const termVariantIds = new Set((this.#primaryTermVariantMap[this.#currentPrimaryTermId] || []).map(String));
        const matchingThumb = termVariantIds.size
            ? visibleThumbnails.find(btn => thumbVariantIds(btn).some(id => termVariantIds.has(id)))
            : null;

        if (matchingThumb) {
            this.#handleThumbnailChange(matchingThumb);
        } else {
            // Selected term has no image of its own — reset to the product
            // default / placeholder instead of leaving the previously selected
            // term's image on screen.
            this.#resetMainImageToDefault();
        }
    }

    // Reset the main gallery image to the product default (featured image, or
    // the product placeholder the renderer emits when the product has no image) and
    // clear any active thumbnail, since no term/variant thumbnail represents it.
    #resetMainImageToDefault() {
        const defaultUrl = this.#images[0]?.dataset.defaultImageUrl;
        if (!defaultUrl) return;

        // The gallery's default view can be a video (a video-only product, or a
        // video the store put in front of every image): restore it, not the image.
        const defaultVideo = this.#getVideoRegions()[0]?.dataset.fctVideoDefault;
        if (defaultVideo) {
            this.#showInlineVideo(defaultVideo, { play: false });
        } else {
            this.#hideInlineVideo();
        }
        this.#images.forEach(image => image.setAttribute('src', defaultUrl));

        this.#thumbnailControls.forEach(ctrl => {
            const isDefaultVideo = defaultVideo && ctrl.dataset.fctVideoMediaId === String(defaultVideo);
            ctrl.classList.toggle('active', !!isDefaultVideo);
            ctrl.setAttribute('aria-pressed', isDefaultVideo ? 'true' : 'false');
            ctrl.setAttribute('tabindex', isDefaultVideo ? '0' : '-1');
        });
    }

    // Activate the thumbnail whose media matches the given variant's first image.
    // For advanced variation products, uses the PHP-emitted variant→first-media map:
    //   match by data-media-id when the WP attachment ID is known (id > 0),
    //   fall back to data-url for externally imported images (id = 0).
    // If the variant has no entry in the map, resets to the product default /
    // placeholder image instead of leaving the previous variant's image up.
    // For simple variation products (no map), falls back to lightbox URL lookup.
    #activateFirstThumbForVariant(variantId) {
        const visibleThumbnails = this.#getVisibleThumbnails();

        if (this.#variantFirstMediaMap) {
            const firstMedia = this.#variantFirstMediaMap[String(variantId)];
            if (!firstMedia) {
                // Variant has no media — show the product default / placeholder
                // rather than leaving the previously selected variant's image up.
                this.#resetMainImageToDefault();
                return;
            }

            let matchingThumb = null;
            if (firstMedia.id > 0) {
                matchingThumb = visibleThumbnails.find(btn => btn.getAttribute('data-media-id') === String(firstMedia.id));
            }
            if (!matchingThumb) {
                matchingThumb = visibleThumbnails.find(btn => btn.getAttribute('data-url') === firstMedia.url);
            }
            if (matchingThumb) {
                this.#handleThumbnailChange(matchingThumb);
            } else if (!this.#showVariantImage(variantId)) {
                this.#resetMainImageToDefault();
            }
            return;
        }

        if (!visibleThumbnails.length) return;

        // Simple variation fallback — URL match via lightbox images
        const variantLightboxImages = this.#lightBoxImages?.[String(variantId)];
        const firstImageUrl = variantLightboxImages?.[0]?.link ?? null;
        if (firstImageUrl) {
            const matchingThumb = visibleThumbnails.find(btn => btn.getAttribute('data-url') === firstImageUrl);
            if (matchingThumb) this.#handleThumbnailChange(matchingThumb);
        }
    }

    #listenForVariationChange() {
        const signal = this.#resizeController.signal;

        // Batch gallery updates into one paint frame to prevent flicker when both
        // fluentCartAdvVariationImageChanged (primary-group term) and
        // fluentCartSingleProductVariationChanged (full combination) fire in the same tick.
        // The variant-specific update always wins over the term-group update.
        let pendingTermId    = null;
        let pendingVariantId = null;
        let rafScheduled     = false;

        const flushGalleryUpdate = () => {
            rafScheduled = false;
            // A colour picked without a full combination filters by the colour's variants.
            const variantId = pendingVariantId ?? this.#primaryTermVariantMap[pendingTermId]?.[0] ?? 0;
            this.updateGalleryByVariation(variantId);
            if (pendingVariantId !== null) {
                this.#activateFirstThumbForVariant(pendingVariantId);
            } else if (pendingTermId !== null) {
                this.#filterGalleryByPrimaryTerm(pendingTermId);
            }
            this.#selectFirstShared(this.#variantGroup(variantId));
            pendingTermId    = null;
            pendingVariantId = null;
        };

        window.addEventListener("fluentCartSingleProductVariationChanged", (event) => {
            const eventProductId = event.detail.productId;
            if (eventProductId != this.#productId) {
                return;
            }
            this.#currentlySelectedVariationId = event.detail.variationId;

            if (this.#primaryTermVariantMap) {
                pendingVariantId = this.#currentlySelectedVariationId;
                pendingTermId    = null;
                if (!rafScheduled) { rafScheduled = true; requestAnimationFrame(flushGalleryUpdate); }
                return;
            }

            this.#showVariant(this.#currentlySelectedVariationId);
        }, { signal });

        window.addEventListener("fluentCartAdvVariationImageChanged", (event) => {
            if (event.detail.productId != this.#productId) {
                return;
            }

            // termId > 0 → activate that primary-group term. termId === 0 → swatch deselected, reset.
            if (this.#primaryTermVariantMap) {
                pendingTermId    = event.detail.termId;
                pendingVariantId = null;
                if (!rafScheduled) { rafScheduled = true; requestAnimationFrame(flushGalleryUpdate); }
                return;
            }

            // Fallback for non-adv products: direct src swap
            if (this.#images.length) {
                this.#hideInlineVideo();
                this.#images.forEach(image => image.setAttribute('src', event.detail.url));
            }
        }, { signal });
    }

    #showVariant(variantId) {
        this.updateGalleryByVariation(variantId);
        this.#setupControlWrapper(this.findInContainer(`[data-fluent-cart-thumb-control-button][data-variation-id="${variantId}"]`));
        this.#selectFirstShared(this.#variantGroup(variantId));
    }

    #setup() {
        const controlButtons = this.#thumbnailControlsWrapper?.querySelectorAll('[data-fluent-cart-thumb-control-button]:not(.is-hidden)');
        const activeControl = this.#thumbnailControlsWrapper?.querySelector('.active[data-fluent-cart-thumb-control-button]:not(.is-hidden)');

        if (activeControl) {
            this.#currentlySelectedVariationId = activeControl.dataset.variationId;
        } else {
            this.#currentlySelectedVariationId = controlButtons?.[0]?.dataset?.variationId || 0;
        }
    }


    #initImageGallery() {
        this.#lightBox = new Lightbox({}, []);
        this.#images.forEach(image => image.addEventListener('click', this.#openLightBox.bind(this), { signal: this.#resizeController.signal }));
    }


    #openLightBox(event) {
        const imageParentContainer = event.currentTarget.parentElement;

        // Check if position is already relative
        const originalPosition = imageParentContainer.style.position;
        const positionWasEmpty = !originalPosition || originalPosition === '';
        const modal = document.querySelector('[data-fluent-cart-shop-app-single-product-modal]');

        if (modal) {
            window.FluentCartSingleProductModal.closeModal(modal);
        }

        if (positionWasEmpty) {
            imageParentContainer.style.position = 'relative';
        }

        const overlayDiv = document.createElement('div');
        overlayDiv.style.position = 'fixed';
        overlayDiv.style.top = '0';
        overlayDiv.style.left = '0';
        overlayDiv.style.right = '0';
        overlayDiv.style.bottom = '0';
        overlayDiv.style.zIndex = '99999';
        document.body.appendChild(overlayDiv);

        this.#zoomers.forEach(zoomer => zoomer?.closezoom?.());

        setTimeout(() => {
            if (overlayDiv.parentNode) {
                overlayDiv.parentNode.removeChild(overlayDiv);
            }

            // Remove inline position style only if we added it
            if (positionWasEmpty) {
                imageParentContainer.style.position = '';
            }
        }, 1000);

        const target = event.target;

        let lightboxAlbum = this.#getLightboxAlbumByMode();
        let imageIndex = this.#getImageIndexFromAlbum(lightboxAlbum, target.getAttribute('src'));
        // An unfiltered strip can show another variant's image.
        if (imageIndex < 0) {
            lightboxAlbum = this.#getAllImagesForLightbox();
            imageIndex = this.#getImageIndexFromAlbum(lightboxAlbum, target.getAttribute('src'));
        }
        if (imageIndex > -1) {
            this.#lightBox.setAlbum(lightboxAlbum);
            this.#lightBox.start(imageIndex, () => {
            });
        }
    }

    #getLightboxAlbumByMode(mode = this.#thumbnailMode) {
        let allowedVariantIds = null;
        if (mode === 'by-variants') {
            allowedVariantIds = this.#variantGroup(this.#selectedVariantId);
        } else if (this.#currentPrimaryTermId && this.#primaryTermVariantMap) {
            // Advanced variation with active color filter: show only that group's images
            allowedVariantIds = new Set((this.#primaryTermVariantMap[this.#currentPrimaryTermId] || []).map(String));
        }
        if (allowedVariantIds?.size) {
            const seen = new Set();
            const termAlbum = [];
            Object.entries(this.#lightBoxImages).forEach(([varId, images]) => {
                // The shared images (variation 0) too, so the featured image is viewable.
                if (allowedVariantIds.has(varId) || varId === '0') {
                    images.forEach(img => {
                        if (!seen.has(img.link)) {
                            seen.add(img.link);
                            termAlbum.push(img);
                        }
                    });
                }
            });
            if (termAlbum.length > 0) return termAlbum;
        }
        return this.#getAllImagesForLightbox();
    }

    #getAllImagesForLightbox() {
        const allImages = [];
        const addedVariationIds = new Set();

        const addImages = (variationId, images) => {
            const key = String(variationId);
            if (addedVariationIds.has(key)) return;
            addedVariationIds.add(key);
            if (Array.isArray(images)) {
                // An image of several variations is listed under each.
                images.forEach(img => {
                    if (!allImages.some(one => one.link === img.link)) allImages.push(img);
                });
            }
        };

        // First, add current variation images
        if (this.#currentlySelectedVariationId && this.#lightBoxImages[this.#currentlySelectedVariationId]) {
            addImages(this.#currentlySelectedVariationId, this.#lightBoxImages[this.#currentlySelectedVariationId]);
        }

        // Then add default/variation 0 images
        if (this.#lightBoxImages[0]) {
            addImages('0', this.#lightBoxImages[0]);
        }

        // Finally, add all other variation images
        Object.keys(this.#lightBoxImages).forEach(variationId => {
            addImages(variationId, this.#lightBoxImages[variationId]);
        });

        return allImages.length > 0 ? allImages : this.#lightBoxImages[0] || [];
    }

    // Filters each "Selected variation only" strip to the variant and the shared images (variation 0), as the server renders it.
    updateGalleryByVariation(variationId = 0) {
        this.#selectedVariantId = variationId;
        const ids = this.#variantGroup(variationId);

        this.#byVariantStrips().forEach(strip => {
            const thumbs = [...strip.querySelectorAll('[data-fluent-cart-thumb-control-button]:not([data-fct-video-media-id])')];
            let shown = thumbs.filter(btn => thumbVariantIds(btn).some(id => id === '0' || ids.has(id)));
            if (!shown.length) shown = thumbs;
            const max = parseInt(strip.getAttribute('data-max-thumbnails'), 10) || shown.length;
            thumbs.forEach(btn => {
                const index = shown.indexOf(btn);
                btn.classList.toggle('is-hidden', index < 0 || index >= max);
            });

            const seeMore = strip.querySelector('[data-fluent-cart-gallery-see-more]');
            if (seeMore) {
                const more = Math.max(shown.length - max, 0);
                seeMore.classList.toggle('is-hidden', !more);
                const count = seeMore.querySelector('.fct-see-more-count');
                if (count) count.textContent = String(more);
                seeMore.setAttribute('aria-label', (seeMore.getAttribute('aria-label') || '').replace(/\d+/, more));
            }
        });
        this.#keepStripsReachable();
    }

    #byVariantStrips() {
        return this.#strips.filter(strip => strip.getAttribute('data-thumbnail-mode') === 'by-variants');
    }

    // An advanced variant's colour shares its images, printed once under one of the colour's variants.
    #variantGroup(variantId) {
        const id = String(variantId);
        const ids = new Set([id]);
        Object.values(this.#primaryTermVariantMap || {}).forEach(list => {
            if (list.map(String).includes(id)) list.forEach(one => ids.add(String(one)));
        });
        return ids;
    }

    // A variant without images of its own leaves a strip of shared images: select its first.
    #selectFirstShared(ids) {
        this.#byVariantStrips().forEach(strip => {
            const thumbs = [...strip.querySelectorAll('[data-fluent-cart-thumb-control-button]')];
            if (thumbs.some(btn => thumbVariantIds(btn).some(id => id !== '0' && ids.has(id)))) return;
            const visible = this.#getVisibleThumbnails(strip);
            if (visible.length && !visible.some(btn => btn.classList.contains('active'))) {
                this.#handleThumbnailChange(visible[0]);
            }
        });
    }

    #initImageZoom() {
        const zoomEnabledOnPage = window.fluentcart_single_product_vars?.enable_image_zoom === 'yes';
        const zoomEnabledOnGallery = this.container.getAttribute('data-enable-zoom') !== 'no';

        if (zoomEnabledOnPage && zoomEnabledOnGallery && this.#enableZoom) {
            if (!this.#zoomers.length && this.#images.length) {
                window.onload = function () {
                    // Select your main image and any gallery thumbnails
                };

                // Each Gallery Content block can turn zoom off; missing = on, so builder markup keeps zooming.
                this.#zoomers = this.#images
                    .filter(image => image.closest('.fct-product-gallery-thumb')?.getAttribute('data-enable-zoom') !== 'no')
                    .map(image => xZoom(image, {
                        tint: false,
                        Yoffset: 120,
                        zoomWidth: 500,
                        zoomHeight: 400,
                        position: 'inside',
                        lensSize: 300,
                    }));
            }
        }
    }

    #getImageIndexFromAlbum(album, imageSrc) {
        if (!Array.isArray(album)) {
            return -1;
        }
        return album.findIndex(item => item.link === imageSrc);
    }

    // A gallery nested inside this one (e.g. another product's, through Product Info) binds its own parts.
    findInContainer(selector) {
        return [...this.container.querySelectorAll(selector)]
            .filter(el => el.closest('[data-fluent-cart-product-gallery-wrapper]') === this.container);
    }

    findOneInContainer(selector) {
        return this.findInContainer(selector)[0] || null;
    }


    #supportsHoverAndFinePointer() {
        return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    }

    #prepareLightboxImages() {
        const lightBoxImages = {};

        // Use JSON attribute when max thumbnails is limiting visible buttons
        // (more images in JSON than buttons in DOM means some are hidden)
        const allImagesJson = this.#galleryData('data-all-gallery-images');
        if (allImagesJson) {
            try {
                const allImages = JSON.parse(allImagesJson);
                const imageControlCount = this.#thumbnailControlsWrapper?.querySelectorAll('[data-fluent-cart-thumb-control-button]:not([data-fct-video-media-id])').length || 0;
                if (allImages.length > imageControlCount) {
                    allImages.forEach((img) => {
                        const variationId = (img.variation_id != null && img.variation_id !== '') ? String(img.variation_id) : '0';
                        if (!lightBoxImages.hasOwnProperty(variationId)) {
                            lightBoxImages[variationId] = [];
                        }
                        lightBoxImages[variationId].push({ alt: img.title || '', link: img.url, title: img.title || '' });
                    });
                    this.#lightBoxImages = lightBoxImages;
                    return;
                }
            } catch (e) {
                // Fall through to DOM-based approach
            }
        }

        // Default: gather images from thumbnail buttons in the DOM
        if (this.#thumbnailControls.length > 0) {
            this.#thumbnailControls.forEach((control, index) => {
                const image = control.querySelector('[data-fluent-cart-single-product-page-product-thumbnail-controls-thumb]');

                if (!image) {
                    return;
                }

                thumbVariantIds(control).forEach(variationId => {
                    if (!lightBoxImages.hasOwnProperty(variationId)) {
                        lightBoxImages[variationId] = [];
                    }

                    if (this.#getImageIndexFromAlbum(lightBoxImages[variationId], image.src) === -1) {
                        lightBoxImages[variationId].push({
                            alt: image.alt,
                            link: image.src,
                            title: image.alt
                        });
                    }
                });
            });
        }

        this.#lightBoxImages = lightBoxImages;
    }

    #setupControlWrapper(controlButtons) {
        // First, remove 'active' class from all thumbnails
        this.#thumbnailControls.forEach(ctrl => ctrl.classList.remove('active'));


        if (controlButtons && controlButtons.length > 0) {
            const control = controlButtons[0];
            control.click();
            control.classList.add('active');
            this.#setThumbImage(control);
        } else {
            this.#showVariantImage(this.#currentlySelectedVariationId);
        }
    }

    // No strip thumb shows the variant's image (no strip, or cut by its limit), so show it from the map.
    #showVariantImage(variantId) {
        const url = this.#variantFirstMediaMap?.[String(variantId)]?.url;
        if (!url || !this.#images.length) return false;

        this.#hideInlineVideo();
        this.#images.forEach(image => image.setAttribute('src', url));
        this.#thumbnailControls.forEach(ctrl => {
            ctrl.classList.remove('active');
            ctrl.setAttribute('aria-pressed', 'false');
        });
        return true;
    }

    // The strip carries the image data; a gallery of inner blocks also has it on the wrapper, for when there is no strip.
    #galleryData(name) {
        return this.#thumbnailControlsWrapper?.getAttribute(name) ?? this.container.getAttribute(name);
    }

    #setupThumbnailControls() {
        // Attach to ALL buttons, not just the currently-visible set. When advanced
        // variation color filtering reveals buttons that were hidden at init time,
        // they must already have click listeners attached.
        this.findInContainer('[data-fluent-cart-thumb-control-button]').forEach(control => {
            control.addEventListener('click', () => {
                this.#handleThumbnailChange(control);
            }, { signal: this.#resizeController.signal });
        });

        this.#strips.forEach(strip => strip.addEventListener('keydown', (event) => {
            this.#handleThumbnailKeydown(event, strip);
        }, { signal: this.#resizeController.signal }));
    }

    #getVisibleThumbnails(strip = null) {
        const selector = '[data-fluent-cart-thumb-control-button]:not(.is-hidden)';
        return strip ? Array.from(strip.querySelectorAll(selector)) : this.findInContainer(selector);
    }

    #handleThumbnailKeydown(event, strip) {
        const isVertical = this.#isVerticalStrip(strip);
        const isRtl = getComputedStyle(this.container).direction === 'rtl';
        const nextKeys = isVertical ? ['ArrowDown'] : [isRtl ? 'ArrowLeft' : 'ArrowRight'];
        const prevKeys = isVertical ? ['ArrowUp'] : [isRtl ? 'ArrowRight' : 'ArrowLeft'];

        // Support both axes regardless of layout for convenience
        const isNext = nextKeys.includes(event.key) || (!isVertical && event.key === 'ArrowDown');
        const isPrev = prevKeys.includes(event.key) || (!isVertical && event.key === 'ArrowUp');

        if (!isNext && !isPrev) return;

        event.preventDefault();
        const visible = this.#getVisibleThumbnails(strip);
        if (visible.length === 0) return;

        const currentIndex = visible.indexOf(document.activeElement);
        let nextIndex;

        if (isNext) {
            nextIndex = currentIndex < visible.length - 1 ? currentIndex + 1 : 0;
        } else {
            nextIndex = currentIndex > 0 ? currentIndex - 1 : visible.length - 1;
        }

        const target = visible[nextIndex];
        target.focus();
        this.#handleThumbnailChange(target);
    }

    #handleThumbnailChange(control) {
        const key = thumbKey(control);
        this.#thumbnailControls.forEach(ctrl => {
            const isActive = thumbKey(ctrl) === key;
            ctrl.classList.toggle('active', isActive);
            ctrl.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            ctrl.setAttribute('tabindex', isActive ? '0' : '-1');
        });
        this.#keepStripsReachable();

        // Update current variation ID based on clicked thumbnail. Video thumbs
        // belong to no variation (data-variation-id="0"), so they leave the
        // lightbox album's variation untouched.
        const variationId = control.dataset.variationId;
        if (variationId !== undefined && control.dataset.fctVideoMediaId === undefined) {
            this.#currentlySelectedVariationId = variationId;
        }

        this.#setThumbImage(control);
    }

    // A strip that lacks the active thumb (cut by its limit, or filtered) keeps one thumb reachable by keyboard.
    #keepStripsReachable() {
        this.#strips.forEach(strip => {
            const visible = this.#getVisibleThumbnails(strip);
            if (visible.length && !visible.some(btn => btn.getAttribute('tabindex') === '0')) {
                visible[0].setAttribute('tabindex', '0');
            }
        });
    }

    #setThumbImage(control) {
        if (!this.#images.length) return;

        if (control.dataset.fctVideoMediaId !== undefined) {
            this.#showInlineVideo(control.dataset.fctVideoMediaId);
            return;
        }

        this.#hideInlineVideo();

        this.#images.forEach(image => image.setAttribute('src', control.dataset.url ?? image.dataset.defaultImageUrl));
    }

    // The image roots that hold inline video players, one per Gallery Content.
    #getVideoRegions() {
        const regions = [...this.findInContainer('[data-fct-product-gallery-video]')]
            .map(video => video.closest('.fct-product-gallery-thumb'));
        return [...new Set(regions)].filter(Boolean);
    }

    #pausePlayer(container) {
        const player = container.querySelector('media-player');
        if (player && typeof player.pause === 'function') {
            try {
                player.pause();
            } catch (e) {}
        }
    }

    #showInlineVideo(mediaId, { play = true } = {}) {
        // Only the first Gallery Content plays, so two copies never play sound at once.
        let shouldPlay = play;
        this.#getVideoRegions().forEach((region) => {
            const containers = [...region.querySelectorAll('[data-fct-product-gallery-video]')];
            const target = containers.find(container => container.dataset.fctVideoMediaId === String(mediaId));
            if (!target) {
                this.#hideVideoIn(region);
                return;
            }

            containers.forEach((container) => {
                const matches = container === target;
                container.classList.toggle('is-active', matches);
                if (!matches) {
                    this.#pausePlayer(container);
                }
            });
            region.classList.add('is-video-active');
            if (shouldPlay) {
                this.#startPlayer(target);
                shouldPlay = false;
            }
        });
    }

    // The thumb promises "Play video": a click is a user gesture, so playback
    // may start; a rejected play() just leaves the poster with its own button.
    #startPlayer(container) {
        const player = container.querySelector('media-player');
        if (!player) return;
        if (player.hasAttribute('data-fp-load-deferred') && typeof player.startLoading === 'function') {
            player.startLoading();
        }
        if (typeof player.play === 'function') {
            try {
                const result = player.play();
                if (result && typeof result.catch === 'function') {
                    result.catch(() => {});
                }
            } catch (e) {}
        }
    }

    #hideInlineVideo() {
        this.#getVideoRegions().forEach(region => this.#hideVideoIn(region));
    }

    #hideVideoIn(region) {
        if (!region.classList.contains('is-video-active')) return;
        region.classList.remove('is-video-active');

        region.querySelectorAll('[data-fct-product-gallery-video]').forEach((container) => {
            container.classList.remove('is-active');
            this.#pausePlayer(container);
        });
    }

    // A vertical Gallery Controls block, or the default layout's left/right strip.
    #isVerticalStrip(strip) {
        return strip.classList.contains('is-vertical')
            || this.container.classList.contains('thumb-pos-left') || this.container.classList.contains('thumb-pos-right');
    }

    #initScrollableThumbs() {
        this.#strips.forEach((strip) => {
            // A Gallery Controls block carries the setting; the default layout has it on the container.
            const scrollable = strip.getAttribute('data-scrollable-thumbs') ?? this.container.getAttribute('data-scrollable-thumbs');
            if (scrollable !== 'yes' || !this.#isVerticalStrip(strip)) return;

            // A vertical strip matches the height of the gallery's first main image.
            const syncHeight = () => {
                const galleryThumb = this.findOneInContainer('.fct-product-gallery-thumb');
                if (galleryThumb) {
                    strip.style.maxHeight = galleryThumb.offsetHeight + 'px';
                }
            };

            // Sync on load and resize
            const mainImg = this.#images[0];
            if (mainImg && mainImg.tagName === 'IMG') {
                if (mainImg.complete) {
                    syncHeight();
                } else {
                    mainImg.addEventListener('load', syncHeight, { once: true, signal: this.#resizeController.signal });
                }
            }

            window.addEventListener('resize', syncHeight, { signal: this.#resizeController.signal });
        });
    }

    #initSeeMoreButton() {
        this.findInContainer('[data-fluent-cart-gallery-see-more]').forEach(seeMoreBtn => seeMoreBtn.addEventListener('click', () => {
            // Open the lightbox on the strip's images, starting from the first hidden one
            const strip = seeMoreBtn.closest('[data-fluent-cart-single-product-page-product-thumbnail-controls]') || this.container;
            const allImages = strip.getAttribute('data-thumbnail-mode') === 'by-variants'
                ? this.#getLightboxAlbumByMode('by-variants')
                : this.#getAllImagesForLightbox();
            if (!allImages || allImages.length === 0) return;

            // Start from the image after the last visible thumbnail (hidden by-variants
            // thumbs and video thumbs are not part of the lightbox album)
            const visibleCount = strip.querySelectorAll('[data-fluent-cart-thumb-control-button]:not(.is-hidden):not([data-fct-video-media-id])').length;
            const startIndex = Math.min(visibleCount, allImages.length - 1);

            this.#lightBox.setAlbum(allImages);
            this.#lightBox.start(startIndex, () => {});
        }, { signal: this.#resizeController.signal }));
    }

}
