<?php if (!defined('ABSPATH')) exit; ?>
<?php

/**
 * @var $router Router
 */

use FluentCart\App\Http\Controllers\AddonsController;
use FluentCart\App\Http\Controllers\AddressInfoController;
use FluentCart\App\Http\Controllers\AttributesController;
use FluentCart\App\Http\Controllers\AppControllers\AppController;
use FluentCart\App\Http\Controllers\CheckoutFieldsController;
use FluentCart\App\Http\Controllers\CustomerController;
use FluentCart\App\Http\Controllers\DashboardController;
use FluentCart\App\Http\Controllers\DataBackfillController;
use FluentCart\App\Http\Controllers\EmailNotificationController;
use FluentCart\App\Http\Controllers\FileUploadController;
use FluentCart\App\Http\Controllers\IntegrationController;
use FluentCart\App\Http\Controllers\RenewalController;
use FluentCart\App\Http\Controllers\LabelController;
use FluentCart\App\Http\Controllers\McpSettingsController;
use FluentCart\App\Http\Controllers\ModuleSettingsController;
use FluentCart\App\Http\Controllers\NotesController;
use FluentCart\App\Http\Controllers\OnboardingController;
use FluentCart\App\Http\Controllers\OrderController;
use FluentCart\App\Http\Controllers\ProductController;
use FluentCart\App\Http\Controllers\ProductDownloadablesController;
use FluentCart\App\Http\Controllers\ProductIntegrationsController;
use FluentCart\App\Http\Controllers\ProductVariationController;
use FluentCart\App\Http\Controllers\StorageController;
use FluentCart\App\Http\Controllers\SettingsController;
use FluentCart\App\Http\Controllers\CouponsController;
use FluentCart\App\Http\Controllers\TaxConfigurationController;
use FluentCart\App\Http\Controllers\TaxRateController;
use FluentCart\App\Http\Controllers\TemplateController;
use FluentCart\App\Http\Controllers\VariantController;
use FluentCart\App\Http\Controllers\WidgetsController;
use FluentCart\App\Http\Controllers\ProductReviewController;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\ConnectConfig;
use FluentCart\Framework\Http\Router;
use \FluentCart\App\Http\Controllers\PaymentMethodController;
use \FluentCart\App\Http\Controllers\ActivityController;
use \FluentCart\App\Http\Controllers\TaxController;
use \FluentCart\App\Http\Controllers\TaxEUController;


$router->get('widgets', [WidgetsController::class, '__invoke'])->withPolicy('OrderPolicy')->meta([
    'permissions'      => ['customers/view', 'orders/view'],
    'permissions_type' => 'any'
]);

$router->prefix('dashboard')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('/', [DashboardController::class, 'getOnboardingData']);
});

$router->prefix('data-backfills')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->post('/run', [DataBackfillController::class, 'run']);
});

$router->prefix('dashboard')->withPolicy('DashboardPolicy')->group(function (Router $router) {
    $router->get('/stats', [DashboardController::class, 'getDashboardStats'])->meta([
        'permissions' => 'dashboard_stats/view'
    ]);
});
$router->prefix('products')->withPolicy('ProductPolicy')->group(function (Router $router) {

    $router->get('/variants', [ProductVariationController::class, 'index'])->meta([
        'permissions' => [
            'products/view',
            'products/view'
        ]
    ]);

    $router->get('/', [ProductController::class, 'index'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/get-bundle-info/{productId}', [ProductController::class, 'getBundleInfo'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->post('/save-bundle-info/{variationId}', [ProductController::class, 'saveBundleInfo'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->get('/fetch-term', [ProductController::class, 'getProductTermsList'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('/searchProductByName', [ProductController::class, 'searchProductByName'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/suggest-sku', [ProductController::class, 'suggestSku'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/searchVariantByName', [ProductController::class, 'searchVariantByName'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/search-product-variant-options', [ProductController::class, 'searchProductVariantOptions'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/findSubscriptionVariants', [ProductController::class, 'findSubscriptionVariants'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->get('/fetchProductsByIds', [ProductController::class, 'fetchProductsByIds'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('/fetchVariationsByIds', [ProductController::class, 'fetchVariationsByIds'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/fetch-term-by-parent', [ProductController::class, 'getProductTermListByParent'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/', [ProductController::class, 'create'])->meta([
        'permissions' => 'products/create'
    ]);
    $router->post('/bulk-insert', [ProductController::class, 'bulkInsert'])->meta([
        'permissions' => 'products/create'
    ]);
    $router->get('/bulk-edit-data', [ProductController::class, 'bulkEditFetch'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/bulk-update', [ProductController::class, 'bulkUpdate'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->get('/get-max-excerpt-word-count', [ProductController::class, 'getMaxExcerptWordCount'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('/{product}', [ProductController::class, 'find'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('/{productId}/related-products', [ProductController::class, 'getRelatedProducts'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('/{productId}/pricing', [ProductController::class, 'get'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/{productId}/duplicate', [ProductController::class, 'duplicate'])->meta([
        'permissions' => 'products/create'
    ]);

    $router->get('/{id}/upgrade-paths', [ProductController::class, 'getUpgradeSettings'])->int('id')->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/{id}/upgrade-path', [ProductController::class, 'saveUpgradeSetting'])->int('id')->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/upgrade-path/{id}/update', [ProductController::class, 'updateUpgradePath'])->int('id')->meta([
        'permissions' => 'products/edit'
    ]);
    $router->delete('/upgrade-path/{id}/delete', [ProductController::class, 'deleteUpgradePath'])->int('id')->meta([
        'permissions' => 'products/delete'
    ]);

    $router->get('/variation/{variantId}/upgrade-paths', [ProductController::class, 'getUpgradePaths'])->int('id')->meta([
        'permissions' => 'products/view'
    ]);

    $router->post('/{postId}/pricing', [ProductController::class, 'update'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/{postId}/update-long-desc-editor-mode', [ProductController::class, 'updateLongDescEditorMode'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/{postId}/tax-class', [ProductController::class, 'updateTaxClass'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/{postId}/tax-class/remove', [ProductController::class, 'removeTaxClass'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/{postId}/tax-exempt', [ProductController::class, 'toggleTaxExempt'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/{postId}/shipping-class', [ProductController::class, 'updateShippingClass'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/{postId}/shipping-class/remove', [ProductController::class, 'removeShippingClass'])->meta([
        'permissions' => 'products/edit'
    ]);

    // Stock Management
    $router->put('/{postId}/update-inventory/{variantId}', [ProductController::class, 'updateInventory'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->put('/{postId}/update-manage-stock', [ProductController::class, 'updateManageStock'])->meta([
        'permissions' => 'products/edit'
    ]);



    $router->post('/{postId}/sync-downloadable-files', [ProductDownloadablesController::class, 'syncDownloadableFiles'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->put('/{downloadableId}/update', [ProductDownloadablesController::class, 'update'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->delete('/{downloadableId}/delete', [ProductDownloadablesController::class, 'delete'])->meta([
        'permissions' => 'products/delete'
    ]);
    $router->get('getDownloadableUrl/{downloadableId}', [ProductDownloadablesController::class, 'getDownloadableUrl'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->get('/{productId}/pricing-widgets', [ProductController::class, 'getPricingWidgets'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('/{postId}/update-variant-option', [ProductController::class, 'updateVariantOption'])->int('id')->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/add-product-terms', [ProductController::class, 'addProductTerms'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->delete('/{product}', [ProductController::class, 'delete'])->meta([
        'permissions' => 'products/delete'
    ]);

    $router->post('/do-bulk-action', [ProductController::class, 'handleBulkActions'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/create-dummy', [ProductController::class, 'createDummyProducts'])->meta([
        'permissions' => 'products/create'
    ]);

    $router->post('/sync-taxonomy-term/{postId}', [ProductController::class, 'syncTaxonomyTerms'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/delete-taxonomy-term/{postId}', [ProductController::class, 'deleteTaxonomyTerms'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/detail/{detailId}', [ProductController::class, 'updateProductDetail'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/variants', [ProductVariationController::class, 'create'])->meta([
        'permissions' => 'products/create'
    ]);

    // Advanced Variation — bulk price/stock/status edit for variant combinations.
    // Registered BEFORE the /variants/{variantId} routes so the first-match
    // router doesn't capture 'bulk-update' as a {variantId}.
    $router->post('/variants/bulk-update', [ProductVariationController::class, 'bulkUpdate'])->meta([
        'permissions' => 'products/edit'
    ]);

    // Group bulk update — PATCH semantics: only non-null fields are written.
    // Registered BEFORE /variants/{variantId} to avoid the param capturing 'group-bulk-update'.
    $router->post('/variants/group-bulk-update', [ProductVariationController::class, 'groupBulkUpdate'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->post('/variants/{variantId}', [ProductVariationController::class, 'update'])->int('variantId')->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('/variants/{variantId}/tax-exempt', [ProductVariationController::class, 'updateTaxSettings'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->delete('/variants/{variantId}', [ProductVariationController::class, 'delete'])->meta([
        'permissions' => 'products/delete'
    ]);

    $router->post('/variants/{variantId}/setMedia', [ProductVariationController::class, 'setMedia'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->put('/variants/{variantId}/pricing-table', [ProductVariationController::class, 'updatePricingTable'])->meta([
        'permissions' => 'products/edit'
    ]);
});


$router->prefix('variants')->withPolicy('ProductPolicy')->group(function (Router $router) {
    $router->get('/', [VariantController::class, 'index'])->meta([
        'permissions' => 'products/view'
    ]);
});

// Advanced Variation — attribute library (groups + terms)
$router->prefix('options')->withPolicy('ProductPolicy')->group(function (Router $router) {
    // Library endpoint — single payload powering the Advanced Variation library
    // picker (full group list with terms + the frequently-used IDs for chips).
    // Registered BEFORE 'attr/groups' to ensure the more-specific path wins.
    $router->get('attr/groups/library', [AttributesController::class, 'getLibrary'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->get('attr/groups', [AttributesController::class, 'getGroups'])->meta([
        'permissions' => 'products/view'
    ]);
    // Plural 'attr/groups/reorder' doesn't collide with the singular
    // 'attr/group/{group_id}' routes below; kept here next to its list sibling.
    $router->post('attr/groups/reorder', [AttributesController::class, 'reorderGroups'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->post('attr/group/', [AttributesController::class, 'createGroup'])->meta([
        'permissions' => 'products/create'
    ]);
    $router->get('attr/group/{group_id}', [AttributesController::class, 'getGroup'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->put('attr/group/{group_id}', [AttributesController::class, 'updateGroup'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->delete('attr/group/{group_id}', [AttributesController::class, 'deleteGroup'])->meta([
        'permissions' => 'products/delete'
    ]);
    $router->get('attr/group/{group_id}/terms', [AttributesController::class, 'getTerms'])->meta([
        'permissions' => 'products/view'
    ]);
    $router->post('attr/group/{group_id}/terms', [AttributesController::class, 'createTerms'])->meta([
        'permissions' => 'products/create'
    ]);
    $router->post('attr/group/{group_id}/term/{term_id}', [AttributesController::class, 'updateTerm'])->meta([
        'permissions' => 'products/edit'
    ]);
    $router->delete('attr/group/{group_id}/term/{term_id}', [AttributesController::class, 'deleteTerm'])->meta([
        'permissions' => 'products/delete'
    ]);
    $router->post('attr/group/{group_id}/terms/reorder', [AttributesController::class, 'reorderTerms'])->meta([
        'permissions' => 'products/edit'
    ]);
});

//Integration route declaration
$router->prefix('integration')->withPolicy('IntegrationPolicy')->group(function (Router $router) {

    $router->get('addons', [AddonsController::class, 'getAddons'])->meta([
        'permissions' => 'integrations/view'
    ]);

    $router->get('global-settings', [IntegrationController::class, 'getGlobalSettings'])->meta([
        'permissions' => 'integrations/view'
    ]);

    $router->post('global-settings', [IntegrationController::class, 'setGlobalSettings'])->meta([
        'permissions' => 'integrations/manage'
    ]);

    $router->get('global-feeds', [IntegrationController::class, 'getFeeds'])->meta([
        'permissions' => 'integrations/view'
    ]);

    $router->post('global-feeds/change-status/{integration_id}', [IntegrationController::class, 'changeStatus'])->int('integration_id')->meta([
        'permissions' => 'integrations/manage'
    ]);

    $router->delete('global-feeds/{integration_id}', [IntegrationController::class, 'deleteSettings'])->int('integration_id')->meta([
        'permissions' => 'integrations/delete'
    ]);

    // For product specific integration feed editor. New or existing integration
    $router->get('global-feeds/settings', [IntegrationController::class, 'getSettings'])->meta([
        'permissions' => 'integrations/view'
    ]);

    // For integration feed editor. For new or existing integration
    $router->post('global-feeds/settings', [IntegrationController::class, 'saveSettings'])->meta([
        'permissions' => 'integrations/manage'
    ]);

    $router->get('feed/lists', [IntegrationController::class, 'lists'])->meta([
        'permissions' => 'integrations/view'
    ]);


    $router->get('feed/dynamic_options', [IntegrationController::class, 'getDynamicOptions'])->meta([
        'permissions' => 'integrations/view'
    ]);

    $router->post('feed/chained', [IntegrationController::class, 'chained'])->meta([
        'permissions' => 'integrations/manage'
    ]);

    $router->post('feed/install-plugin', [AddonsController::class, 'installAndActivate'])->meta([
        'permissions' => 'integrations/manage'
    ]);

});

//End integration route declaration

$router->post('settings/payment-methods/paypal/seller-auth-token', [ConnectConfig::class, 'getSellerAuthToken'])->withPolicy('AdminPolicy')->meta([
    'permissions' => 'super_admin'
]);

$router->post('settings/payment-methods/paypal/webhook/setup', [PaymentMethodController::class, 'setPayPalWebhook'])->withPolicy('AdminPolicy')->meta([
    'permissions' => 'super_admin'
]);
$router->get('settings/payment-methods/paypal/webhook/check', [PaymentMethodController::class, 'checkPayPalWebhook'])->withPolicy('AdminPolicy')->meta([
    'permissions' => 'super_admin'
]);


$router->prefix('settings/')
    ->withPolicy('StoreSettingsPolicy')
    ->group(function (Router $router) {

        $router->get('payment-methods', [PaymentMethodController::class, 'getSettings'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('payment-methods', [PaymentMethodController::class, 'store'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->get('payment-methods/all', [PaymentMethodController::class, 'index'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        $router->post('payment-methods/reorder', [PaymentMethodController::class, 'reorder'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        $router->get('payment-methods/connect/info', [PaymentMethodController::class, 'connectInfo'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('payment-methods/disconnect', [PaymentMethodController::class, 'disconnect'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('payment-methods/test-connection', [PaymentMethodController::class, 'testConnection'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        $router->post('payment-methods/design', [PaymentMethodController::class, 'saveDesign'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        $router->post('payment-methods/install-addon', [PaymentMethodController::class, 'installAddon'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        $router->post('payment-methods/activate-addon', [PaymentMethodController::class, 'activateAddon'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        // permissions get and store

        $router->get('/permissions', [SettingsController::class, 'getPermissions'])
            ->meta([
                'permissions' => 'is_super_admin'
            ]);

        $router->post('/permissions', 'SettingsController@savePermissions')->meta([
            'permissions' => 'is_super_admin'
        ]);;


        $router->get('/store', [SettingsController::class, 'getStore'])
            ->meta([
                'permissions' => 'store/settings'
            ]);
        $router->post('/store', [SettingsController::class, 'saveStore'])
            ->meta([
                'permissions' => 'store/settings'
            ]);


        // Plugin addon management routes (must be before generic modules/ routes)
        // PDF Template routes are registered by FluentCart Pro plugin

        $router->get('modules/plugin-addons', [ModuleSettingsController::class, 'getPluginAddons'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('modules/plugin-addons/install', [ModuleSettingsController::class, 'installPluginAddon'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('modules/plugin-addons/activate', [ModuleSettingsController::class, 'activatePluginAddon'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('modules/turnstile/verify', [ModuleSettingsController::class, 'verifyTurnstileKeys'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->get('modules', [ModuleSettingsController::class, 'getSettings'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('modules', [ModuleSettingsController::class, 'saveSettings'])->meta([
            'permissions' => 'is_super_admin'
        ]);

        // MCP (Features & addon → MCP card): status, on/off toggle, connection snippet.
        $router->get('mcp', [McpSettingsController::class, 'status'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('mcp/toggle', [McpSettingsController::class, 'toggle'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('mcp/install-adapter', [McpSettingsController::class, 'installAdapter'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->get('mcp/config-snippets', [McpSettingsController::class, 'getConfigSnippets'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('mcp/enable-hub', [McpSettingsController::class, 'enableHub'])->meta(['permissions' => 'is_super_admin']);

        $router->post('confirmation', [SettingsController::class, 'saveConfirmation'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        //shortcode get
        $router->get('confirmation/shortcode', [SettingsController::class, 'getShortcode'])->meta([
            'permissions' => 'is_super_admin'
        ]);


        $router->get('storage-drivers', [StorageController::class, 'index'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers', [StorageController::class, 'store'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->get('storage-drivers/active-drivers', [StorageController::class, 'getActiveDrivers'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->get('storage-drivers/{driver}', [StorageController::class, 'getSettings'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers/verify-info', [StorageController::class, 'verifyConnectInfo'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers/create-bucket', [StorageController::class, 'createBucket'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers/bucket-list', [StorageController::class, 'listBuckets'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers/reset', [StorageController::class, 'resetSettings'])->meta([
            'permissions' => 'is_super_admin'
        ]);
        $router->post('storage-drivers/change-status', [StorageController::class, 'changeStatus'])->meta([
            'permissions' => 'is_super_admin'
        ]);


    });

$router->prefix('orders')->withPolicy('OrderPolicy')->group(function (Router $router) {
    $router->get('/', [OrderController::class, 'index'])->meta([
        'permissions' => 'orders/view'
    ]);

    $router->post('/calculate-shipping', [OrderController::class, 'updateShipping'])->meta([
        'permissions' => ['orders/create', 'orders/manage']
    ]);

    // Public utility: pure tax calculation, no DB writes. No longer called by the admin Vue
    // (tax is now auto-applied server-side on save). Available for third-party integrations.
    $router->post('/calculate-tax', [OrderController::class, 'calculateTax'])->meta([
        'permissions'      => ['orders/create', 'orders/manage'],
        'permissions_type' => 'any',
    ]);

    $router->post('/', [OrderController::class, 'store'])->meta([
        'permissions' => 'orders/create'
    ]);

    $router->post('/price', [OrderController::class, 'price'])->meta([
        'permissions' => 'orders/create'
    ]);

    $router->get('/currencies', [OrderController::class, 'currencies'])->meta([
        'permissions' => 'orders/create'
    ]);

    $router->post('/do-bulk-action', [OrderController::class, 'handleBulkActions'])->meta([
        'permissions' => 'orders/delete' // every accepted action deletes orders — same gate as DELETE /{order_id}
    ]);

    $router->post('/{order}/mark-as-paid', [OrderController::class, 'markAsPaid'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order}/generate-missing-licenses', [OrderController::class, 'generateMissingLicenses'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order}/resend-receipt', [OrderController::class, 'resendReceipt'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->get('/{order_id}', [OrderController::class, 'getDetails'])->int('order_id')->meta([
        'permissions' => 'orders/view'
    ]);

    $router->post('/{order_id}', [OrderController::class, 'updateOrder'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage'
        ]);

    $router->post('/{order_id}/update-address-id', [OrderController::class, 'updateOrderAddressId'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage'
        ]);

    $router->post('/{order_id}/refund', [OrderController::class, 'refundOrder'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/can_refund'
        ]);

    $router->post('/{order_id}/refund/{transaction_id}/resync', [OrderController::class, 'resyncRefund'])
        ->int('order_id')
        ->int('transaction_id')
        ->meta([
            'permissions' => 'orders/can_refund'
        ]);

    $router->post('/{order_id}/change-customer', [OrderController::class, 'changeCustomer'])->int('order_id')->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order_id}/create-and-change-customer', [OrderController::class, 'createAndChangeCustomer'])->meta([
        'permissions' => 'orders/manage'
    ])->int('order_id');

    $router->delete('/{order_id}', [OrderController::class, 'deleteOrder'])->meta([
        'permissions' => 'orders/delete'
    ])->int('order_id');

    $router->put('/{order}/statuses', [OrderController::class, 'updateStatuses'])->meta([
        'permissions' => 'orders/manage_statuses'
    ]);

    $router->get('/{order}/transactions', [OrderController::class, 'getDetails'])->meta([
        'permissions' => 'orders/view'
    ]);

    $router->post('/{order}/transactions/{transaction_id}/accept-dispute/', [OrderController::class, 'acceptDispute'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->get('/{id}/transactions/{transaction_id}', [OrderController::class, 'getTransactionDetails'])
        ->int('id', 'transaction_id')
        ->meta([
            'permissions' => 'orders/view'
        ]);

    $router->put('/{order}/address/{id}', [OrderController::class, 'updateOrderAddress'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->put('/{order}/transactions/{transaction}/status', [OrderController::class, 'updateTransactionStatus'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order}/transactions/{transaction}/sync', [OrderController::class, 'syncPendingTransaction'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order}/create-custom', [OrderController::class, 'createCustom'])->int('id')->meta([
        'permissions' => 'orders/create'
    ]);

    $router->get('/shipping_methods', [OrderController::class, 'getShippingMethods'])->meta([
        'permissions' => ['orders/create', 'orders/manage']
    ]);

    $router->put('/{order}/sync-statuses', [OrderController::class, 'syncOrderStatuses'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->get('/{order_id}/shipments', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'index'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/view'
        ]);

    // Writes nothing, but spends the store's carrier quota and only feeds the
    // create route, so it carries the same gate.
    $router->post('/{order_id}/shipments/quote', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'quote'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Creating a shipment moves the order's shipping_status (unshipped ->
    // partially_shipped/shipped via deriveFulfillmentStatus), so it is gated
    // on orders/manage_statuses like update/delete below. Gating it on the broader
    // orders/manage would let that permission move shipping status through create,
    // bypassing the stricter gate the status routes enforce.
    $router->post('/{order_id}/shipments', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'store'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Can record a shipment like create, so it shares create's gate.
    $router->post('/{order_id}/shipments/recheck-unconfirmed', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'recheckUnconfirmed'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    $router->post('/{order_id}/shipments/dismiss-unconfirmed', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'dismissUnconfirmed'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Status-management, not order-management: this route's only effect is a
    // status transition, and marking the last shipment delivered derives and
    // persists the order's own shipping_status. It is therefore gated by the same
    // permission as PUT /{order}/statuses rather than the broader `orders/manage`,
    // so `orders/manage` alone cannot be used to move an order's shipping status.
    $router->put('/{order_id}/shipments/{shipment_id}', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'update'])
        ->int('order_id')
        ->int('shipment_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Deleting a shipment re-derives the order's shipping_status back down, the same
    // privileged status move as create/update — gated on orders/manage_statuses so
    // it can't be used to sidestep that gate.
    $router->delete('/{order_id}/shipments/{shipment_id}', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'destroy'])
        ->int('order_id')
        ->int('shipment_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Pulls tracking from the carrier and re-derives shipping_status; spends the
    // carrier's quota, so it shares the status gate.
    $router->post('/{order_id}/shipments/{shipment_id}/refresh-tracking', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'refreshTracking'])
        ->int('order_id')
        ->int('shipment_id')
        ->meta([
            'permissions' => 'orders/manage_statuses'
        ]);

    // Read-only, so it shares the shipment list's gate.
    $router->get('/{order_id}/shipments/{shipment_id}/label', [\FluentCart\App\Http\Controllers\ShipmentController::class, 'label'])
        ->int('order_id')
        ->int('shipment_id')
        ->meta([
            'permissions' => 'orders/view'
        ]);

});

$router->prefix('renewals')->withPolicy('OrderPolicy')->group(function (Router $router) {
    $router->get('/', [RenewalController::class, 'index'])->meta([
        'permissions' => 'orders/view'
    ]);

    $router->get('/{id}', [RenewalController::class, 'show'])->int('id')->meta([
        'permissions' => 'orders/view'
    ]);

    $router->post('/{order}/void', [RenewalController::class, 'void'])->meta([
        'permissions' => 'orders/manage'
    ]);

    $router->post('/{order}/resend', [RenewalController::class, 'resend'])->meta([
        'permissions' => 'orders/manage'
    ]);
});

$router->prefix('labels')->withPolicy('LabelPolicy')->group(function (Router $router) {
    $router->get('/', [LabelController::class, 'index'])->meta([
        'permissions' => 'labels/view'
    ]);
    $router->post('/', [LabelController::class, 'create'])->meta([
        'permissions' => 'labels/manage'
    ]);
    $router->post('/update-label-selections', [LabelController::class, 'updateSelections'])->meta([
        'permissions' => 'labels/manage'
    ]);
});

$router->prefix('customers')->withPolicy('CustomerPolicy')->group(function (Router $router) {
    $router->get('/', [CustomerController::class, 'index'])->meta([
        'permissions' => 'customers/view'
    ]);

    $router->post('/', [CustomerController::class, 'store'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->get('/get-stats/{customer}', [CustomerController::class, 'getStats'])->meta([
        'permissions' => 'customers/view'
    ]);

    $router->get('/attachable-user', [CustomerController::class, 'getAttachableUser'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/{customerId}/attachable-user', [CustomerController::class, 'setAttachableUser'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/{customerId}/detach-user', [CustomerController::class, 'detachCustomer'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->get('/{customerId}', [CustomerController::class, 'find'])->int('customerId')->meta([
        'permissions' => 'customers/view'
    ]);

    $router->get('/{customerId}/order', [CustomerController::class, 'findOrder'])->int('customerId')->meta([
        'permissions' => 'customers/view'
    ]);

    $router->put('/{customerId}', [CustomerController::class, 'update'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->put('/{customerId}/additional-info', [CustomerController::class, 'updateAdditionalInfo'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/do-bulk-action', [CustomerController::class, 'handleBulkActions'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->get('/{customerId}/orders', [CustomerController::class, 'getCustomerOrders'])->meta([
        'permissions' => 'customers/view'
    ]);

    $router->get('/{customerId}/address', [CustomerController::class, 'getAddress'])->meta([
        'permissions' => 'customers/view'
    ]);

    $router->put('/{customerId}/address', [CustomerController::class, 'updateAddress'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/{customerId}/address', [CustomerController::class, 'createAddress'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->delete('/{customerId}/address', [CustomerController::class, 'removeAddress'])->meta([
        'permissions' => 'customers/delete'
    ]);

    $router->post('/{customerId}/address/make-primary', [CustomerController::class, 'setAddressPrimary'])->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/{customerId}/recalculate-ltv', [CustomerController::class, 'recalculateLtv'])->int('customerId')->meta([
        'permissions' => 'customers/manage'
    ]);

    $router->post('/{customerId}/mark-email-verified', [CustomerController::class, 'markEmailVerified'])->int('customerId')->meta([
        'permissions' => 'customers/manage'
    ]);

});



$router->prefix('onboarding')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('/', [OnboardingController::class, 'index']);
    $router->post('/', [OnboardingController::class, 'saveSettings']);
    $router->post('/create-pages', [OnboardingController::class, 'createPages']);
    $router->post('/create-page', [OnboardingController::class, 'createPage']);
    $router->post('/save-tax', [OnboardingController::class, 'saveTaxSettings']);
});
$router->prefix('email-notification')->withPolicy('StoreSensitivePolicy')->group(function (Router $router) {
    $router->get('/', [EmailNotificationController::class, 'index']);
    $router->get('/get-short-codes', [EmailNotificationController::class, 'getShortCodes']);
    $router->get('/get-settings', [EmailNotificationController::class, 'getSettings']);
    $router->post('/save-settings', [EmailNotificationController::class, 'saveSettings']);
    $router->get('/reminders', [EmailNotificationController::class, 'getSchedulingSettings']);
    $router->post('/reminders', [EmailNotificationController::class, 'saveSchedulingSettings']);
    $router->get('/digest-settings', [EmailNotificationController::class, 'getDigestSettings']);
    $router->post('/digest-settings', [EmailNotificationController::class, 'saveDigestSettings']);
    $router->post('/digest-settings/send-test', [EmailNotificationController::class, 'sendDigestTest']);
    $router->post('/enable-notification/{name}', [EmailNotificationController::class, 'enableNotification']);
    $router->post('/send-manual-reminder', [EmailNotificationController::class, 'sendManualReminder']);
    $router->post('/preview-default-template', [EmailNotificationController::class, 'previewDefaultTemplate']);
    $router->get('/{notification}', [EmailNotificationController::class, 'find']);
    $router->put('/{notification}', [EmailNotificationController::class, 'update']);

});

$router->prefix('templates')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('/print-templates', [TemplateController::class, 'getPrintTemplates']);
    $router->put('/print-templates', [TemplateController::class, 'savePrintTemplates']);
});


$router->prefix('coupons')->withPolicy('CouponPolicy')->group(function ($router) {
    $router->get('/listCoupons', [CouponsController::class, 'listCoupons'])->meta([
        'permissions' => ['orders/create', 'orders/manage', 'coupons/view']
    ]);

    $router->get('/', [CouponsController::class, 'index'])->meta([
        'permissions' => 'coupons/view'
    ]);
    $router->get('/getSettings', [CouponsController::class, 'getSettings'])->meta([
        'permissions' => 'coupons/view'
    ]);
    $router->get('/{id}', [CouponsController::class, 'viewDetails'])->meta([
        'permissions' => 'coupons/view'
    ]);
    $router->post('/', [CouponsController::class, 'create'])->meta([
        'permissions' => 'coupons/manage'
    ]);
    $router->put('/{id}', [CouponsController::class, 'update'])->meta([
        'permissions' => 'coupons/manage'
    ]);
    $router->delete('/{id}', [CouponsController::class, 'delete'])->meta([
        'permissions' => 'coupons/delete'
    ]);
    $router->post('/apply', [CouponsController::class, 'applyCoupon'])->meta([
        'permissions' => ['orders/create', 'orders/manage'],
    ]);
    // $router->post('/apply', [CouponsController::class, 'calculateFinalAmount']);
    $router->post('/cancel', [CouponsController::class, 'cancelCoupon'])->meta([
        'permissions' => ['orders/create', 'orders/manage'],
    ]);

    $router->post('/re-apply', [CouponsController::class, 'reapplyCoupon'])->meta([
        'permissions' => ['orders/create', 'orders/manage'],
    ]);

    $router->post('/checkProductEligibility', [CouponsController::class, 'isProductEligible'])->meta([
        'permissions' => ['orders/create', 'orders/manage'],
    ]);

    $router->post('/storeCouponSettings', [CouponsController::class, 'storeCouponSettings'])->meta([
        'permissions' => 'coupons/manage'
    ]);
});

$router->prefix('files')->withPolicy('StoreSensitivePolicy')->group(function (Router $router) {
    $router->get('/', [FileUploadController::class, 'index']);
    $router->post('/upload', [FileUploadController::class, 'upload']);
    $router->get('/bucket-list', [FileUploadController::class, 'getBucketList']);
    $router->delete('/delete', [FileUploadController::class, 'deleteFile']);
});

$router->post('/upload-editor-file', [FileUploadController::class, 'uploadEditorFile'])->withPolicy('AdminPolicy');

$router->prefix('notes')->withPolicy('OrderPolicy')->group(function (Router $router) {
    $router->post('/attach', [NotesController::class, 'attach'])->meta(['permissions' => 'orders/manage']);
});

$router->prefix('app')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('init', [AppController::class, 'init']);
    $router->get('attachments', [AppController::class, 'attachments']);
    $router->post('upload-attachments', [AppController::class, 'uploadAttachments']);
});

$router->prefix('activity')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('/', [ActivityController::class, 'index']);
    $router->delete('/{id}', [ActivityController::class, 'delete']);
    $router->put('/{id}/mark-read', [ActivityController::class, 'markReadUnread']);
});

$router->prefix('taxes')->withPolicy('AdminPolicy')->group(function (Router $router) {
    $router->get('/', [TaxController::class, 'index']);
    $router->post('/', [TaxController::class, 'markAsFiled']);
});

$router->prefix('address-info')->withPolicy('UserPolicy')->group(function ($router) {
    $router->get('/countries', [AddressInfoController::class, 'countriesOption']);
    $router->get('/get-country-info', [AddressInfoController::class, 'getCountryInfo']);
});

// Add these new routes for product-specific integration settings
$router->prefix('products')->withPolicy('ProductPolicy')->group(function (Router $router) {
    // New routes for product integrations
    $router->get('/{product_id}/integrations/{integration_name}/settings', [ProductIntegrationsController::class, 'getProductIntegrationSettings'])->meta([
        'permissions' => 'products/view'
    ]);

    $router->post('/{product_id}/integrations', [ProductIntegrationsController::class, 'saveProductIntegration'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->delete('/{product_id}/integrations/{integration_id}', [ProductIntegrationsController::class, 'deleteProductIntegration'])->meta([
        'permissions' => 'products/delete'
    ]);

    $router->post('/{product_id}/integrations/feed/change-status', [ProductIntegrationsController::class, 'changeStatus'])->meta([
        'permissions' => 'products/edit'
    ]);

    $router->get('/{productId}/integrations', [ProductIntegrationsController::class, 'getFeeds'])->meta([
        'permissions' => 'products/view'
    ]);

});


// Tax Routes
$router->prefix('tax')->withPolicy('StoreSettingsPolicy')->group(function (Router $router) {
    // TaxClass routes
    $router->get('classes', [TaxRateController::class, 'getClasses'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('classes', [TaxRateController::class, 'createClass'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->delete('classes/{id}', [TaxRateController::class, 'deleteClass'])->int('id')->meta([
        'permissions' => 'store/sensitive'
    ]);

    // TaxRates routes
    $router->get('rates', [TaxRateController::class, 'index'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->get('rates/country/rates/{country_code}', [TaxRateController::class, 'show'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('rates/country/override', [TaxRateController::class, 'saveShippingOverride'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->delete('rates/country/override/{id}', [TaxRateController::class, 'deleteShippingOverride'])->int('id')->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->put('country/rate/{id}', [TaxRateController::class, 'update'])->int('id')->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->post('country/rate', [TaxRateController::class, 'store'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->delete('country/rate/{id}', [TaxRateController::class, 'delete'])->int('id')->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->post('country-status/{country_code}', [TaxRateController::class, 'updateCountryStatus'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->get('country-tax-id/{country_code}', [TaxRateController::class, 'getCountryTaxId'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('country-tax-id/{country_code}', [TaxRateController::class, 'saveCountryTaxId'])->meta([
        'permissions' => 'store/sensitive'
    ]);

    // Product category tax overrides
    $router->get('product-overrides/{country_code}', [TaxRateController::class, 'getProductOverrides'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('product-overrides', [TaxRateController::class, 'saveProductOverride'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->delete('product-overrides/{id}', [TaxRateController::class, 'deleteProductOverride'])->int('id')->meta([
        'permissions' => 'store/sensitive'
    ]);

//    $router->post('rates/country', [TaxRateController::class, 'addCountry']);

    // TaxConfiguration routes
    $router->get('configuration/rates', [TaxConfigurationController::class, 'getTaxRates'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('configuration/countries', [TaxConfigurationController::class, 'saveConfiguredCountries'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->get('configuration/settings', [TaxConfigurationController::class, 'getSettings'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('configuration/settings', [TaxConfigurationController::class, 'saveSettings'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->post('configuration/settings/eu-vat', [TaxEUController::class, 'saveEuVatSettings'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->post('configuration/settings/eu-vat/reset-rates', [TaxEUController::class, 'resetEuRatesToDefaults'])->meta([
        'permissions' => 'store/sensitive'
    ]);
    $router->get('configuration/settings/eu-vat/product-overrides', [TaxEUController::class, 'getEuProductOverrides'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->get('configuration/settings/eu-vat/oss-rates', [TaxEUController::class, 'getOssCountryRates'])->meta([
        'permissions' => 'store/settings'
    ]);
    $router->post('configuration/settings/eu-vat/oss-rates', [TaxEUController::class, 'saveOssCountryRates'])->meta([
        'permissions' => 'store/sensitive'
    ]);
});

$router->prefix('checkout-fields')->withPolicy('StoreSensitivePolicy')->group(function (Router $router) {
    $router->get('get-fields', [CheckoutFieldsController::class, 'getFields']);
    $router->post('save-fields', [CheckoutFieldsController::class, 'saveFields']);
    $router->post('save-field-order', [CheckoutFieldsController::class, 'saveFieldOrder']);
});

// Product Reviews routes
$router->prefix('reviews')->withPolicy('ReviewPolicy')->group(function (Router $router) {
    $router->get('/', [ProductReviewController::class, 'index'])->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->get('/stats', [ProductReviewController::class, 'stats'])->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->get('/{id}', [ProductReviewController::class, 'find'])->int('id')->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->put('/{id}', [ProductReviewController::class, 'update'])->int('id')->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->delete('/{id}', [ProductReviewController::class, 'delete'])->int('id')->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->post('/bulk-action', [ProductReviewController::class, 'bulkAction'])->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->post('/{id}/reply', [ProductReviewController::class, 'reply'])->int('id')->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->delete('/{reviewId}/replies/{replyId}', [ProductReviewController::class, 'deleteReply'])->int('reviewId')->int('replyId')->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->post('/bulk-reply', [ProductReviewController::class, 'bulkReply'])->meta([
        'permissions' => 'reviews/manage'
    ]);
    $router->post('/', [ProductReviewController::class, 'create'])->meta([
        'permissions' => 'reviews/manage'
    ]);
});

// A shopper's checkout custom field upload; read-only, so it shares the order view gate.
$router->prefix('orders')->withPolicy('OrderPolicy')->group(function (Router $router) {
    $router->get('/{order_id}/custom-field-file', [OrderController::class, 'customFieldFile'])
        ->int('order_id')
        ->meta([
            'permissions' => 'orders/view'
        ]);
});
