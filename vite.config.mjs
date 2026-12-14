import {defineConfig} from "vite";
import {viteStaticCopy} from "vite-plugin-static-copy";
import vue from "@vitejs/plugin-vue";
import react from "@vitejs/plugin-react";
import path from "path";
//import AutoImport from "unplugin-auto-import/vite";
import {moveManifestPlugin} from "./build/vite/plugins/moveManifestPlugin.mjs";
import {staticCopyManifestPlugin} from "./build/vite/plugins/staticCopyManifestPlugin.mjs";
import {manifestPhpConfigPlugin} from "./build/vite/plugins/manifestPhpConfigPlugin.mjs";
import {minifyStaticLibPlugin} from "./build/vite/plugins/minifyStaticLibPlugin.mjs";
import {sharedModuleGuardPlugin} from "./build/vite/plugins/sharedModuleGuardPlugin.mjs";
import fs from "fs"; // Add this dependency for file operations

// Keep `port` out of vite.local.json: resources/dev/portfinder.js writes the free port into vite.json, and a local value would shadow it.
const localServerConfigPath = path.resolve(__dirname, 'config/vite.local.json');
const serverConfig = {
    ...require('./config/vite.json'),
    ...(fs.existsSync(localServerConfigPath) ? JSON.parse(fs.readFileSync(localServerConfigPath, 'utf8')) : {}),
};

// Read plugin version from fluent-cart.php
function getPluginVersion() {
    const pluginFile = fs.readFileSync(path.resolve(__dirname, 'fluent-cart.php'), 'utf8');
    const match = pluginFile.match(/define\s*\(\s*['"]FLUENTCART_VERSION['"]\s*,\s*['"]([^'"]+)['"]\s*\)/);
    return match ? match[1] : '1.0.0';
}

const PLUGIN_VERSION = getPluginVersion();
console.log(`📦 Building FluentCart v${PLUGIN_VERSION}`);

// Plugin to add cache busting query string to all chunk imports
const chunkCacheBustPlugin = {
    name: 'chunk-cache-bust',
    renderDynamicImport() {
        return {
            left: 'import(',
            right: ' + "?ver=' + PLUGIN_VERSION + '")'
        };
    },
    // generateBundle, not renderChunk: Vite strips `import"./x.js"` of the CSS-only
    // chunks it deletes in its own generateBundle, and a `?ver=` added earlier hides
    // the import from it, leaving a dangling import of a file that is never emitted.
    generateBundle(options, bundle) {
        // Add version to static imports between chunks (from "./file.js" and import "./file.js")
        const ver = '?ver=' + PLUGIN_VERSION;
        for (const file of Object.values(bundle)) {
            if (file.type !== 'chunk') {
                continue;
            }
            file.code = file.code.replace(/(from\s*["'])(\.\/[^"']+\.js)(["'])/g, `$1$2${ver}$3`)
                                 .replace(/(import\s*["'])(\.\/[^"']+\.js)(["'])/g, `$1$2${ver}$3`);
        }
    }
};

const VENDOR_CHUNKS = [
    ['vendor-vue', /[\\/]node_modules[\\/](vue|@vue)[\\/]/],
    ['vendor-dayjs', /[\\/]node_modules[\\/]dayjs[\\/]/],
    ['vendor-echarts', /[\\/]node_modules[\\/](echarts|zrender)[\\/]/],
];

function vendorChunk(id) {
    const match = VENDOR_CHUNKS.find(([, pattern]) => pattern.test(id));
    return match ? match[0] : undefined;
}

// https://vitejs.dev/config/

const staticCopyTargets = [
                {src: "resources/images", dest: ""},
                {src: "resources/public/lib", dest: "public/"},
                {src: "resources/world.geo.json", dest: ""},
            ];

//Add All CSS and js here
const inputs = [
    "resources/admin/bootstrap/app.js",
    "resources/styles/tailwind/style.css",
    // Block Editor assets
    "resources/admin/BlockEditor/ReactSupport.js",
    "resources/admin/BlockEditor/ShopApp/ShopAppBlockEditor.jsx",
    "resources/admin/BlockEditor/ShopApp/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/ProductReviewList/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/ProductReviewList/style/product-review-list-block-editor.css",
    "resources/admin/BlockEditor/ShopApp/style/shop-app-block-editor.css",
    "resources/admin/BlockEditor/PricingTable/PricingTableBlockEditor.jsx",
    "resources/admin/BlockEditor/PricingTable/style/pricing-table-block-editor.scss",
    "resources/admin/BlockEditor/SearchBar/SearchBarBlockEditor.jsx",
    "resources/admin/BlockEditor/CurrencySwitcher/CurrencySwitcherBlockEditor.jsx",
    "resources/admin/BlockEditor/CustomerProfile/CustomerProfileBlockEditor.jsx",
    "resources/admin/BlockEditor/CustomerProfile/style/customer-profile-block-editor.scss",
    "resources/admin/BlockEditor/Checkout/CheckoutBlockEditor.jsx",
    "resources/admin/BlockEditor/Checkout/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/Checkout/style/checkout-block-editor.scss",

    "resources/admin/BlockEditor/ProductCard/ProductCardBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductCard/style/product-card-block-editor.scss",
    "resources/public/buttons/direct-checkout/style/style.scss",

    "resources/admin/BlockEditor/ProductCarousel/ProductCarouselBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductCarousel/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/ProductCarousel/style/product-carousel-block-editor.scss",
    "resources/public/carousel/products/style/product-carousel.scss",
    "resources/public/carousel/products/product-carousel.js",

    "resources/admin/BlockEditor/MediaCarousel/MediaCarouselBlockEditor.jsx",
    "resources/admin/BlockEditor/MediaCarousel/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/MediaCarousel/style/media-carousel-block-editor.scss",
    "resources/public/carousel/media/style/media-carousel.scss",
    "resources/public/carousel/media/media-carousel.js",

    "resources/public/buttons/add-to-cart/style/style.scss",
    "resources/public/buttons/product-details/style/style.scss",

    "resources/public/search-bar-app/style/style.scss",

    'resources/admin/BlockEditor/BuySection/BuySectionBlockEditor.jsx',
    'resources/admin/BlockEditor/BuySection/style/buy-section-block-editor.scss',
    'resources/admin/BlockEditor/VariationPrice/VariationPriceBlockEditor.jsx',
    'resources/admin/BlockEditor/BundleItems/BundleItemsBlockEditor.jsx',
    'resources/admin/BlockEditor/Variations/VariationsBlockEditor.jsx',
    'resources/admin/BlockEditor/Quantity/QuantityBlockEditor.jsx',
    'resources/admin/BlockEditor/Excerpt/ExcerptBlockEditor.jsx',
    'resources/admin/BlockEditor/Excerpt/style/excerpt-block-editor.scss',
    'resources/admin/BlockEditor/ProductDescription/ProductDescriptionBlockEditor.jsx',
    'resources/admin/BlockEditor/ProductDescription/style/product-description-block-editor.scss',
    'resources/admin/BlockEditor/PriceRange/PriceRangeBlockEditor.jsx',
    'resources/admin/BlockEditor/PriceRange/style/price-range-block-editor.scss',
    // Sale Badge
    'resources/admin/BlockEditor/SaleBadge/SaleBadgeBlockEditor.jsx',
    'resources/admin/BlockEditor/SaleBadge/style/sale-badge-block-editor.scss',
    // Sold Out Badge
    'resources/admin/BlockEditor/SoldOutBadge/SoldOutBadgeBlockEditor.jsx',
    'resources/admin/BlockEditor/SoldOutBadge/style/sold-out-badge-block-editor.scss',
    'resources/admin/BlockEditor/ProductInfo/ProductInfoBlockEditor.jsx',
    'resources/admin/BlockEditor/ProductInfo/style/product-info-block-editor.scss',
    'resources/admin/BlockEditor/ProductGallery/ProductGalleryBlockEditor.jsx',
    'resources/admin/BlockEditor/ProductGallery/style/product-gallery-block-editor.scss',
    'resources/admin/BlockEditor/GalleryContent/GalleryContentBlockEditor.jsx',
    'resources/admin/BlockEditor/GalleryControls/GalleryControlsBlockEditor.jsx',
    'resources/admin/BlockEditor/Stock/StockBlock.jsx',

    // Buttons
    'resources/admin/BlockEditor/Buttons/AddToCartButtonBlockEditor.jsx',
    'resources/admin/BlockEditor/Buttons/BuyNowButtonBlockEditor.jsx',
    'resources/admin/BlockEditor/Buttons/style/button-block-editor.scss',

    'resources/admin/BlockEditor/Components/style/fct-global-block-editor.scss',
    'resources/admin/BlockEditor/Components/style/fct-pro-feature.scss',

    // Product Categories List
    'resources/admin/BlockEditor/ProductCategoriesList/ProductCategoriesListBlockEditor.jsx',
    'resources/admin/BlockEditor/ProductCategoriesList/style/product-categories-list-block-editor.scss',
    'resources/public/product-categories-list/product-categories-list.scss',
    'resources/public/product-categories-list/product-categories-list.js',

    // Customer Dashboard Button
    'resources/admin/BlockEditor/CustomerDashboardButton/CustomerDashboardButtonBlockEditor.jsx',
    'resources/admin/BlockEditor/CustomerDashboardButton/style/customer-dashboard-button-block-editor.scss',
    'resources/public/customer-dashboard-button/customer-dashboard-button.scss',

    // Store Logo
    'resources/admin/BlockEditor/StoreLogo/StoreLogoBlockEditor.jsx',

    // Tabs
    'resources/admin/BlockEditor/Tabs/TabsBlockEditor.jsx',
    'resources/admin/BlockEditor/Tabs/style/tabs-block-editor.scss',
    'resources/public/tabs/style/tabs.scss',
    'resources/public/tabs/tabs.js',

    // Related products
    'resources/admin/BlockEditor/RelatedProduct/RelatedProductBlockEditor.jsx',
    'resources/admin/BlockEditor/RelatedProduct/style/related-product-block-editor.scss',

    // product card
    //"resources/public/product-card/product-card.js",
    "resources/public/product-card/style/product-card.scss",
    "resources/public/product-card/style/card-layouts.scss",
    "resources/public/product-card/style/card-layout-picker.scss",
    'resources/public/product-card/product-card.js',
    // Shop App/Product Page
    "resources/public/product-page/ShopApp.js",
    "resources/public/product-page/style/shop-app.scss",
    // Order-Receipt
    "resources/public/print/Print.js",
    // SearchBar App
    "resources/public/search-bar-app/SearchBarApp.js",
    // Cart Js
    //"resources/public/cart/Cart.js",

    // Cart Drawer
    //"resources/public/cart-drawer/CartDrawer.js",
    "resources/public/cart-drawer/cart-drawer.scss",
    "resources/public/cart-drawer/mini-cart.scss",
    "resources/admin/BlockEditor/Cart/style/mini-cart-block-editor.scss",
    "resources/admin/BlockEditor/Cart/MiniCartBlockEditor.jsx",
    "resources/admin/BlockEditor/Cart/style/cart-block-editor.scss",
    "resources/admin/BlockEditor/Cart/CartBlockEditor.jsx",
    "resources/admin/BlockEditor/Cart/InnerBlocks/InnerBlocks.jsx",
    "resources/admin/BlockEditor/ProductTitle/ProductTitleBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductTitle/style/product-title-block-editor.scss",
    "resources/admin/BlockEditor/ProductSwatches/ProductSwatchesBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductSwatches/style/product-swatches-block-editor.scss",
    "resources/admin/BlockEditor/ProductQuickView/ProductQuickViewBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductQuickView/style/product-quick-view-block-editor.scss",
    "resources/admin/BlockEditor/ProductImage/ProductImageBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductImage/style/product-image-block-editor.scss",

    // Product SKU
    'resources/admin/BlockEditor/ProductSku/ProductSkuBlockEditor.jsx',
    'resources/admin/BlockEditor/ProductSku/style/product-sku-block-editor.scss',

    // Product Package Description
    'resources/admin/BlockEditor/ProductPackageDescription/ProductPackageDescriptionBlockEditor.jsx',

    "resources/admin/global.js",
    "resources/admin/admin_hooks.js",
    "resources/admin/utils/edit-wp-user-global.js",
    "resources/admin/dark-mode-toggle.js",
    "resources/admin/term-products.js",

    // Globals
    "resources/public/globals/FluentCartApp.js",
    "resources/public/globals/style.scss",

    // Checkout
    "resources/public/checkout/FluentCartCheckout.js",
    "resources/public/checkout/style/checkout.scss",
    "resources/public/checkout/style/confirmation.scss",
    "resources/public/checkout/registration.js",
    "resources/public/checkout/login.js",
    "resources/public/customer-profile/Start.js",
    "resources/public/customer-profile/style/customer-profile-global.scss",
    "resources/public/customer-profile/style/customer-profile.scss",
    "resources/public/checkout/style/registration.scss",
    "resources/public/checkout/style/login.scss",
    // Gutenberg
    "resources/public/gutenberg/gutenberg.js",
    // CustomPayment
    "resources/public/payments/custom-payment-page.js",
    "resources/public/payments/custom-payment-page.scss",
    // Single Product Page
    "resources/public/single-product/SingleProduct.js",
    "resources/public/single-product/single-product.scss",
    'resources/public/single-product/xzoom/xzoom.js',
    'resources/public/single-product/xzoom/xzoom.css',
    // Reviews
    "resources/public/single-product/Reviews.js",
    "resources/public/single-product/ReviewForm.js",
    "resources/public/single-product/reviews.scss",
    // Public order-review page (?fluent-cart=order-review)
    "resources/public/order-review/order-review.scss",
    "resources/public/order-review/order-review.js",
    // Product Reviews Block
    "resources/admin/BlockEditor/ProductReviews/ProductReviewsBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductReviews/style/product-reviews-block-editor.scss",
    // Product Rating Block
    "resources/admin/BlockEditor/ProductRating/ProductRatingBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductRating/style/product-rating-block-editor.scss",
    // Product Review Form Block (the trigger) and the standalone form itself
    "resources/admin/BlockEditor/WriteAReviewButton/WriteAReviewButtonBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductReviewForm/ProductReviewFormBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductReviewForm/style/product-review-form-block-editor.scss",
    // Review child blocks (Rating Summary / Review List)
    "resources/admin/BlockEditor/ProductReviewSummary/ProductReviewSummaryBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductReviewList/ProductReviewListBlockEditor.jsx",
    "resources/admin/BlockEditor/ProductReviewSummaryGroup/ProductReviewSummaryGroupBlockEditor.jsx",
    "resources/admin/BlockEditor/WriteAReviewButton/style/write-a-review-button-block-editor.scss",
    // Similar product
    "resources/public/single-product/similar-product.scss",
    // Advanced Variation — storefront selector (styles + interactive JS)
    "resources/public/single-product/advanced-variations.scss",
    "resources/public/single-product/advanced-variation-public.js",
    "resources/public/payment-methods/paypal-checkout.js",
    "resources/public/payment-methods/stripe-checkout.js",
    "resources/public/payment-methods/stripe-hosted-checkout.js",
    "resources/public/payment-methods/cod-checkout.js",
    "resources/public/receipt/style/thank_you.scss",
    // Order Bump
    "resources/order-bump/order-bump.js",
    // Attributes
    "resources/attributes/attributes.js",
    // Import-map targets for add-on admin bundles (ModuleImportMap.php)
    "resources/admin/shared/module-vue.js",
    "resources/admin/shared/module-dayjs.js",
    "resources/admin/shared/module-echarts.js",
    "resources/admin/shared/module-ui.js",
    // Addon Assets
    "resources/addon-assets/addon-assets.js",
    // Reviews PRO
    "resources/reviews-pro/reviews-pro.js",
    // Accounting export PRO (Reports → Export)
    "resources/accounting-export/accounting-export.js",
    // Subscriptions
    "resources/admin/Modules/Subscriptions/subscription.js",
    "resources/admin/Modules/Shipping/shipping.js",
    // FluentPlayer gallery tab
    "resources/admin/Modules/Products/FluentPlayer/fluent-player-gallery.js",
    // Pricing Table
    "resources/public/pricing-table/PricingTable.js",
    "resources/public/pricing-table/pricing-table.scss",
    // Pricing Table Tab Js
    "resources/public/pricing-table/tab/Tab.js",

    //Elementor
    "resources/admin/elementor/ShopAppWidget.js",

    "resources/admin/elementor/DirectCheckout/Start.js",
    "resources/admin/elementor/AddToCart/Start.js",

    "resources/admin/elementor/PricingTable/Start.js",

    "resources/admin/elementor/ProductSearchBar/Start.js",
    "resources/admin/elementor/ProductDetailsButton/Start.js",
    "resources/admin/elementor/CustomerProfile/Start.js",

    "resources/public/components/select/style/style.scss",

    "resources/public/orderbump/orderbump.js",
    "resources/styles/tailwind/taxonomy.scss",
    "resources/public/checkout/style/modal-checkout.scss",
    "resources/public/checkout/style/checkout-iframe.scss",
    "resources/public/checkout/ModalCheckoutForm.js",
];

export default defineConfig({
    base: '',
    css: {
        preprocessorOptions: {
            scss: {
                api: "modern",
            }
        }
    },
    plugins: [

        vue(),
        react({
            fastRefresh: false
        }),
        //liveReload([`${__dirname}/**/*\.php`]),
        viteStaticCopy({
            targets: staticCopyTargets,
        }),
        // AutoImport({
        //     resolvers: [],
        // }),
        moveManifestPlugin({
            rootDir: __dirname,
            manifestPath: serverConfig.manifest_path,
        }),
        staticCopyManifestPlugin({
            rootDir: __dirname,
            manifestPath: serverConfig.manifest_path,
            staticCopyTargets,
        }),
        minifyStaticLibPlugin({
            libDir: "public/lib",
        }),
        sharedModuleGuardPlugin(),
        manifestPhpConfigPlugin({
            rootDir: __dirname,
            manifestPath: serverConfig.manifest_path,
            phpConfigPath: "config/vite_config.php",
        })
    ],

    build: {
        sourcemap: false,
        manifest: true,
        outDir: "assets",
        //assetsDir: '',
        publicDir: "assets",
        //root: '/',
        emptyOutDir: true, // delete the contents of the output directory before each build

        // https://rollupjs.org/guide/en/#big-list-of-options
        rollupOptions: {
            input: inputs,
            // Keep shared module-* entries as thin facades: never merge other
            // code into an entry that exports (see sharedModuleGuardPlugin).
            preserveEntrySignatures: 'strict',
            // Form and Icons are loaded both ways on purpose; hide only their
            // "dynamic import will not move module" notes.
            onwarn(warning, warn) {
                if (/\(!\) \S*[\\/]resources[\\/]admin[\\/]Bits[\\/]Components[\\/](Form|Icons)[\\/]\S* is dynamically imported/.test(warning.message)) {
                    return;
                }
                warn(warning);
            },
            output: {
                // Libraries behind the add-on import map get their own chunks, so
                // core never imports a module-* entry (sharedModuleGuardPlugin).
                manualChunks: vendorChunk,
                chunkFileNames: "chunks/[name].js",
                entryFileNames: "[name].js",
                assetFileNames: "assets/[name][extname]",
            },
            plugins: [chunkCacheBustPlugin],
        },
    },

    resolve: {
        alias: {
            vue: "vue/dist/vue.esm-bundler.js",
            "@": path.resolve(__dirname, "resources/admin"),
        },
    },

    server: {
        port: serverConfig.port,
        strictPort: serverConfig.strict_port,
        host: serverConfig.listen_host,
        hmr: {
            port: serverConfig.port,
            host: serverConfig.host,
            protocol: serverConfig.vite_protocol,
            clientPort: serverConfig.public_port,
            path: serverConfig.hmr_path,
        },
        cors: {
            origin: "*",
            methods: ["GET"],
            allowedHeaders: ["Content-Type", "Authorization"],
        },
    },
    esbuild: {
        loader: "jsx",
    },
    optimizeDeps: {
        include: ["vue", "vue-draggable-next", "element-plus"]
    },
});
