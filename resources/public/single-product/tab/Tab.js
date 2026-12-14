import {tabForKey} from "../../globals/utils/tabKeys.js";

// A pane's id is unique per copy on the page; data-tab-content holds its tab key (older markup: the id).
const paneKey = pane => pane.getAttribute('data-tab-content') || pane.getAttribute('id');

export default class FluentCartSingleProductPriceTab {
    #tabButtons;
    #container;
    // Hidden on a tab switch; every copy, as a section can hold several of each block.
    #hiddenOnSwitch;

    constructor(container) {
        this.#container = container;
        this.#tabButtons = this.#container.querySelectorAll('[data-tab]');
        this.#hiddenOnSwitch = this.#container.querySelectorAll(
            '[data-fluent-cart-product-item-price], [data-fluent-cart-product-payment-type], [data-fluent-cart-product-quantity-container], [data-fluent-cart-add-to-cart-button]'
        );
    }

    init() {
        this.#bindActions();
        this.#initializeActiveBar();
    }

    #bindActions() {
        this.#tabButtons.forEach(button => {
            button.addEventListener('click', () => {
                this.#changeTab(button);
            });

            button.addEventListener('keydown', (event) => {
                const target = tabForKey(event, button);
                if (target) {
                    target.focus();
                    this.#changeTab(target);
                }
            });
        });
    }

    /** Show the tab that holds variationButton, without picking that tab's default variant. */
    handleVariationChange(variationButton) {
        const pane = variationButton.closest('[data-tab-content]');
        const tab = pane && Array.from(this.#tabButtons).find(button => button.dataset.tab === paneKey(pane));
        if (tab && !tab.classList.contains('active')) {
            this.#changeTab(tab, true);
        }
    }

    #initializeActiveBar() {
        this.#tabButtons.forEach(button => {
            if (button.classList.contains('active')) this.#updateActiveBar(button);
        });
    }

    #changeTab(button, quite = false) {
        this.#hiddenOnSwitch.forEach(element => element.classList.add('is-hidden'));

        // Every Variation Selector in the section prints these tabs; switch them all.
        const activeTabId = button.dataset.tab;
        this.#tabButtons.forEach(tab => {
            const isActive = tab.dataset.tab === activeTabId;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.setAttribute('tabindex', isActive ? '0' : '-1');
            if (isActive) this.#updateActiveBar(tab);
        });

        let activeTab = null;
        this.#container.querySelectorAll('[data-tab-content]').forEach(content => {
            content.classList.remove('active');
            content.style.display = 'none';
            if (paneKey(content) === activeTabId) {
                activeTab = activeTab || content;
                content.classList.add('active');
                this.#fadeIn(content, 400);
            }
        });

        let variationButton = activeTab?.querySelector(
            '[data-fluent-cart-product-variant][data-item-stock="in-stock"]'
        );

        if (!variationButton) {
            variationButton = activeTab?.querySelector(
                '[data-fluent-cart-product-variant]'
            );
        }

        if (variationButton && !quite) {
            variationButton.click();
        }
    }

    #fadeIn(element, duration) {
        element.style.opacity = '0';
        element.style.display = 'block';

        const start = performance.now();

        const animate = (currentTime) => {
            const elapsed = currentTime - start;
            const progress = Math.min(elapsed / duration, 1);

            element.style.opacity = progress;

            if (progress < 1) {
                requestAnimationFrame(animate);
            }
        };

        requestAnimationFrame(animate);
    }

    #updateActiveBar(button) {
        // The bar of this tab's own tab list.
        const activeBorder = button.parentElement.querySelector('[data-tab-active-bar]');

        if (!activeBorder) return;

        // Get the dimensions and position of the clicked tab
        const tabRect = button.getBoundingClientRect();
        const parentRect = button.parentElement.getBoundingClientRect();

        // Calculate the position of the active border relative to the parent element
        // and set its left offset to align with the clicked tab
        activeBorder.style.left = `${tabRect.left - parentRect.left}px`;

        // Set the width of the active border to match the width of the clicked tab
        activeBorder.style.width = `${tabRect.width}px`;
    }
}