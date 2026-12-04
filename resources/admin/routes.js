import translate from '@/utils/translator/Translator';
import AllCustomers from './Modules/Customers/AllCustomers.vue';
import AllOrders from './Modules/Orders/AllOrders.vue';
import InvoicePacking from "./Modules/Settings/InvoicePacking.vue";
import PdfTemplateRoute from "./Modules/Settings/PdfTemplate/PdfTemplateRoute.vue";
import PdfTemplateIndex from "./Modules/Settings/PdfTemplate/PdfTemplateIndex.vue";
import PdfTemplateEdit from "./Modules/Settings/PdfTemplate/PdfTemplateEdit.vue";
import PdfTemplateSettings from "./Modules/Settings/PdfTemplate/PdfTemplateSettings.vue";
import CustomersRoute from './Modules/Customers/CustomersRoute.vue';
import Dashboard from './Pages/Dashboard/Dashboard.vue';
import FeedEditor from "./Modules/Integrations/FeedEditor.vue";
import Integrations from "./Modules/Integrations/Integrations.vue";
import GlobalPaymentComponents from './Modules/Settings/GlobalPaymentComponents.vue'
import PaymentDesign from './Modules/Settings/PaymentDesign.vue'
import IntegrationEditor from "./Modules/Integrations/IntegrationEditor.vue";
import Onboarding from "./Modules/Onboarding/Onboarding.vue";
import OrdersRoute from './Modules/Orders/OrdersRoute.vue';
import PaymentSettings from "./Modules/Settings/PaymentSettings.vue";
import RoleSettings from "./Modules/Settings/Roles/RoleSettings.vue";
import SettingsView from "./Modules/Settings/SettingsView.vue";
import SingleCustomer from './Modules/Customers/SingleCustomer.vue';
import SingleOrder from './Modules/Orders/SingleOrder.vue';
import CreateOrder from './Modules/Orders/CreateOrder.vue';
import StoreSettings from "./Modules/Settings/StoreSettings.vue";
import StoreSettingsRoute from "./Modules/Settings/StoreSettingsRoute.vue";
import Licensing from "@/Modules/Settings/Licensing.vue";

import ProductRoute from './Modules/Products/ProductRoute.vue';
import AllProducts from './Modules/Products/AllProducts.vue';
import EditProduct from "./Modules/Products/EditProduct.vue";
import AttrGroups from "./Modules/Attributes/AttrGroups.vue";
import UpgradePaths from "@/Modules/Products/UpgradePaths/UpgradePaths.vue";
import ProductIntegrations from '@/Modules/Products/Integrations/Integrations.vue';
import SingleIntegration from '@/Modules/Products/Integrations/SingleIntegration.vue';
import AdvancedInventory from './Modules/AdvancedInventory/Inventory.vue';


import EmailNotificationSettings from "@/Modules/Settings/EmailNotification/EmailNotificationSettings.vue";
import EditEmailNotification from "@/Modules/Settings/EmailNotification/EditEmailNotification.vue";
import StorageSettings from "./Modules/Settings/StorageSettings.vue";
import GlobalStorageComponents from './Modules/Settings/GlobalStorageComponents.vue'
import AddEmailNotification from "@/Modules/Settings/EmailNotification/AddEmailNotification.vue";
import Logs from "@/Modules/Logs/Logs.vue";
import ReportsView from "./Modules/Reports/ReportsView.vue";
import RevenueReport from "./Modules/Reports/Revenue/RevenueReport.vue";
import OrderReport from "./Modules/Reports/Order/OrderReport.vue";
import RefundReport from "@/Modules/Reports/Refund/RefundReport.vue";
import SubscriptionReport from "@/Modules/Reports/Subscription/SubscriptionReport.vue";
import FutureRenewalsReport from "@/Modules/Reports/Subscription/FutureRenewalsReport.vue";
import RetentionReport from "@/Modules/Reports/Subscription/Retention/RetentionReport.vue";
import CustomerReport from "@/Modules/Reports/Customer/CustomerReport.vue";
import SourcesReport from "@/Modules/Reports/Sources/SourcesReport.vue";
import CouponsReport from "@/Modules/Reports/Coupons/CouponsReport.vue";
import PaymentMethodsReport from "@/Modules/Reports/PaymentMethods/PaymentMethodsReport.vue";
import LocationsReport from "@/Modules/Reports/Locations/LocationsReport.vue";

import ProductReport from './Modules/Reports/Product/ProductReport.vue';
import ProductCompare from './Modules/Reports/Product/ProductCompare.vue';
import OverviewReport from './Modules/Reports/Overview/Overview.vue';
import AddonSettings from "./Modules/Settings/AddonSettings.vue";
import MailingSettings from "@/Modules/Settings/EmailNotification/MailingSettings.vue";
import StoreDigestSettings from "@/Modules/Settings/EmailNotification/StoreDigestSettings.vue";
import TaxSettingsRoute from "@/Modules/Settings/TaxSettingsRoute.vue";
import TaxConfigurations from "@/Modules/Tax/TaxConfigurations.vue";
import TaxRates from "@/Modules/Tax/TaxRates.vue";
import TaxRatesCountrySingle from "@/Modules/Tax/TaxRatesCountrySingle.vue";
import Taxes from '@/Modules/Tax/Taxes.vue';
import EUVatSettings from "@/Modules/Tax/EUVatSettings.vue";

import AllCoupons from "@/Modules/Coupons/AllCoupons.vue";
import AddOrEditCoupon from "@/Modules/Coupons/AddOrEditCoupon.vue";

import ReviewsRoute from "@/Modules/Reviews/ReviewsRoute.vue";
import AllReviews from "@/Modules/Reviews/AllReviews.vue";
import SingleReview from "@/Modules/Reviews/SingleReview.vue";

import ReviewSettings from "@/Modules/Settings/ReviewSettings.vue";

import AllPricingRules from "@/Modules/DynamicPricing/AllPricingRules.vue";
import CreateNewPricingRule from "@/Modules/DynamicPricing/CreateNewPricingRule.vue";
import EditPricingRule from "@/Modules/DynamicPricing/EditPricingRule.vue";

import MultiCurrencyRoute from "@/Modules/Settings/MultiCurrency/MultiCurrencyRoute.vue";
import CheckoutFields from "@/Modules/Settings/CheckoutFields.vue";
import AppConfig from "@/utils/Config/AppConfig";
import BulkInsert from "@/Modules/Products/BulkInsert/BulkInsert.vue";
import BulkEdit from "@/Modules/Products/BulkEdit/BulkEdit.vue";

// Plain copies: the config is reactive, and a component stored on it would be made reactive too
const PaymentChildRoutes = AppConfig.get('payment_routes').map((route) => ({
    ...route,
    props: true,
    component: GlobalPaymentComponents,
}));

const StorageDriverChildRoutes = AppConfig.get('storage_driver_routes');

const genericDriverRoutes = (StorageDriverChildRoutes || []).filter((route) => route.name !== 's3');

for (const route of genericDriverRoutes) {
    route.props = true;
    // The parent picks the driver screen by route name; Vue Router still wants a component.
    route.component = GlobalStorageComponents;
}

export var routes = {
    dashboard: {
        name: 'dashboard',
        path: '/',
        component: Dashboard,
        meta: {
            active_menu: 'dashboard',
            title: translate('Dashboard'),
        }
    },
    orders: {
        path: '/orders',
        component: OrdersRoute,
        meta: {
            active_menu: 'orders',
            title: translate('Orders')
        },
        children: [
            {
                name: 'orders',
                path: '',
                component: AllOrders,
                meta: {
                    active_menu: 'orders',
                    title: translate('Orders'),
                    permission: "orders/view"
                },
            },
            {
                name: 'view_order',
                path: ':order_id(\\d+)/view',
                component: SingleOrder,
                props: true,
                meta: {
                    active_menu: 'orders',
                    title: translate('View Order'),
                    permission: ["orders/view", "orders/manage"],
                }
            },
            {
                name: 'add_order',
                path: 'add',
                component: CreateOrder,
                props: true,
                meta: {
                    active_menu: 'orders',
                    title: translate('Create Order'),
                    permission: "orders/create"
                }
            }
        ]
    },
    products: {
        name: 'products',
        path: '/products',
        component: AllProducts,
        meta: {
            active_menu: 'products',
            title: translate('Products'),
            permission: "products/view"
        },
    },

    product_route: {
        path: '/products/:product_id(\\d+)',
        component: ProductRoute,
        name: 'product_route',
        meta: {
            active_menu: 'products',
            title: translate('Products'),
            permission: ["products/view", "products/edit", "integrations/manage"]
        },
        props: true,
        children: [
            {
                name: 'product_edit',
                path: '',
                props: true,
                component: EditProduct,
                meta: {
                    active_menu: 'products',
                    title: translate('Product Edit'),
                    permission: "products/edit"
                }
            },
            {
                name: 'product_integrations',
                path: 'integrations',
                props: true,
                component: ProductIntegrations,
                meta: {
                    active_menu: 'products',
                    title: translate('Integrations'),
                    permission: "integrations/manage"
                }
            },
            {
                name: 'product_integration_feed_editor',
                path: 'integrations/:integration_id(\\d+)/:integration_name(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)',  // Fixed: removed the leading '/'
                component: FeedEditor,
                meta: {
                    active_menu: 'products',
                    title: translate('Edit Integration'),
                    permission: "integrations/manage"
                },
            },
            {
                name: 'SingleIntegration',
                path: 'integrations/:integration_id(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)',
                props: true,
                component: SingleIntegration,
                meta: {
                    active_menu: 'products',
                    title: translate('Integrations'),
                    permission: "integrations/manage"
                }
            },
            {
                name: 'product_upgrade_paths',
                path: 'upgrade-paths',
                props: true,
                component: UpgradePaths,
                meta: {
                    active_menu: 'products',
                    title: translate('Upgrade Paths'),
                    permission: "integrations/manage"
                }
            },
            {
                name: 'Integrations',
                path: 'integrations',
                props: true,
                component: ProductIntegrations,
                meta: {
                    active_menu: 'integrations',
                    title: translate('Product Integrations'),
                    permission: "integrations/manage"
                }
            }
        ]
    },

    product_bulk_insert: {
        name: 'product_bulk_insert',
        path: '/products/bulk-insert',
        component: BulkInsert,
        meta: {
            active_menu: 'products',
            title: translate('Product Bulk Insert'),
            permission: "products/create"
        },
    },

    product_bulk_edit: {
        name: 'product_bulk_edit',
        path: '/products/bulk-edit',
        component: BulkEdit,
        meta: {
            active_menu: 'products',
            title: translate('Product Bulk Edit'),
            permission: "products/edit"
        },
    },

    product_attributes: {
        name: 'product_attributes',
        path: '/products/attributes',
        component: AttrGroups,
        meta: {
            active_menu: 'products',
            title: translate('Attributes'),
            permission: "products/view"
        },
    },

    product_inventory: {
        name: 'product_inventory',
        path: '/products/inventory',
        component: AdvancedInventory,
        meta: {
            active_menu: 'products',
            title: translate('Inventory'),
            permission: "products/view"
        },
    },

    customers: {
        path: '/customers',
        component: CustomersRoute,
        meta: {
            active_menu: 'customers',
            permission: ["customers/view", "customers/manage"]
        },
        children: [
            {
                name: 'customers',
                path: '/customers',
                component: AllCustomers,
                meta: {
                    active_menu: 'customers',
                    title: translate('Customers'),
                    permission: "customers/view"
                },
            },
            {
                name: 'view_customer',
                path: ':customer_id(\\d+)/view',
                component: SingleCustomer,
                props: true,
                meta: {
                    active_menu: 'customers',
                    title: translate('View Customer'),
                    permission: "customers/view"
                }
            }
        ]
    },

    reports: {
        name: "reports",
        path: "/reports",
        component: ReportsView,
        redirect: {name: "reports_overview"},
        meta: {
            active_menu: "reports",
            permission: "reports/view"
        },
        children: [
            {
                name: "reports_overview",
                path: "overview",
                component: OverviewReport,
                meta: {
                    title: translate("Overview"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_orders",
                path: "orders",
                component: OrderReport,
                meta: {
                    title: translate("Orders"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_revenue",
                path: "revenue",
                component: RevenueReport,
                meta: {
                    title: translate("Revenue"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_refunds",
                path: "refunds",
                component: RefundReport,
                meta: {
                    title: translate("Refunds"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_subscriptions",
                path: "subscriptions",
                component: SubscriptionReport,
                meta: {
                    title: translate("Subscriptions"),
                    permission: "reports/view"
                }
            },
            {
                name: "subscriptions-retention",
                path: "subscriptions/subscriptions-retention",
                component: RetentionReport,
                meta: {
                    title: translate("Retention"),
                    permission: "reports/view"
                }
            },
            {
                name: "subscriptions-cohorts",
                path: "subscriptions/subscriptions-cohorts",
                component: () => import('./Modules/Reports/Subscription/Cohort.vue'),
                meta: {
                    title: translate("Cohorts"),
                    permission: "reports/view"
                }
            },
            {
                name: "future_renewals",
                path: "subscriptions/future-renewals",
                component: FutureRenewalsReport,
                meta: {
                    title: translate("Future Renewals"),
                    permission: "reports/view"
                }
            },
            {
                name: "reports_installments",
                path: "subscriptions/installments",
                component: () => import('./Modules/Reports/Subscription/InstallmentsReport.vue'),
                meta: {
                    title: translate("Installments"),
                    permission: "reports/view"
                }
            },
            {
                name: "reports_products",
                path: "products",
                component: ProductReport,
                meta: {
                    title: translate("Product"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_products_compare",
                path: "products/compare",
                component: ProductCompare,
                meta: {
                    title: translate("Compare"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_customer",
                path: "customer",
                component: CustomerReport,
                meta: {
                    title: translate("Customer"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_sources",
                path: "sources",
                component: SourcesReport,
                meta: {
                    title: translate("Sources"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_coupons",
                path: "coupons",
                component: CouponsReport,
                meta: {
                    title: translate("Coupons"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_payment_methods",
                path: "payment-methods",
                component: PaymentMethodsReport,
                meta: {
                    title: translate("Payment Methods"),
                    permission: "reports/view"
                },
            },
            {
                name: "reports_locations",
                path: "locations",
                component: LocationsReport,
                meta: {
                    title: translate("Locations"),
                    permission: "reports/view"
                },
            },
        ]
    },
    // Remove the old standalone routes


    settings: {
        path: '/settings',
        component: SettingsView,
        meta: {
            active_menu: 'settings',
            title: translate('Settings'),
            permission: ["store/settings", 'store/sensitive']
        },
        children: [
            {
                name: 'store_settings',
                path: 'store-settings',
                component: StoreSettingsRoute,
                meta: {
                    active_menu: 'settings',
                    title: translate('Settings'),
                    permission: "store/settings"
                },
                children: [
                    {
                        name: 'store_setup',
                        path: '', // Full path: /settings/:settingName/store
                        component: StoreSettings,
                        meta: {
                            title: translate('Store Setup'),
                        }
                    },
                    {
                        name: 'pages_setup',
                        path: 'pages_setup', // Full path: /settings/:settingName/pages
                        component: StoreSettings,
                        meta: {
                            title: translate('Pages Setup'),
                        }
                    },
                    {
                        name: 'single_product_setup',
                        path: 'single_product_setup', // Full path: /settings/:settingName/pages
                        component: StoreSettings,
                        meta: {
                            title: translate('Product Page'),
                        }
                    },
                    {
                        name: 'cart_and_checkout',
                        path: 'cart_and_checkout', // Full path: /settings/:settingName/pages
                        component: StoreSettings,
                        meta: {
                            title: translate('Cart & Checkout'),
                        }
                    },
                    {
                        name: 'subscriptions_setup',
                        path: 'subscriptions_setup', // Full path: /settings/:settingName/pages
                        component: StoreSettings,
                        meta: {
                            title: translate('Subscriptions'),
                        }
                    },
                    {
                        name: 'checkout_fields',
                        path: 'checkout_fields', // Full path: /settings/:settingName/pages
                        component: CheckoutFields,
                        meta: {
                            permission: "store/sensitive"
                        }
                    },
                    {
                        name: 'appearance',
                        path: 'appearance', // Full path: /settings/store-settings/appearance
                        component: StoreSettings,
                        meta: {
                            title: translate('Appearance'),
                        }
                    },
                ]
            },
            {
                name: 'compliance',
                path: 'compliance',
                component: StoreSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Compliance'),
                    permission: 'store/settings'
                }
            },
            ...AppConfig.get('addon_settings_routes', []).map(r => ({ component: StoreSettings, ...r })),
            {
                name: 'multi_currency',
                path: 'multi-currency',
                component: MultiCurrencyRoute,
                meta: {
                    active_menu: 'settings',
                    title: translate('Multi Currency'),
                    permission: 'is_super_admin'
                },
            },
            {
                name: 'product_reviews',
                path: 'product-reviews',
                component: ReviewSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Product Reviews'),
                    permission: "reviews/manage"
                },
            },
            {
                name: 'email_notifications',
                path: 'email_notifications',  // Fixed: removed the leading '/'
                component: EmailNotificationSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Notifications'),
                    permission: "store/sensitive"
                },
            },
            {
                name: 'email_mailing_settings',
                path: 'email_mailing_settings',  // Fixed: removed the leading '/'
                component: MailingSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Mailing Settings'),
                    permission: "store/sensitive"
                },
            },
            {
                name: 'reminders',
                path: 'email_mailing_settings/reminders',
                component: StoreSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Reminders'),
                    permission: "store/sensitive"
                }
            },
            {
                name: 'email_digest_settings',
                path: 'email_digest_settings',
                component: StoreDigestSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Store Digest'),
                    permission: "store/sensitive"
                }
            },
            {
                path: 'email_notifications/:name(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)/',  // Fixed: removed the leading '/'
                name: 'email_notifications/edit',
                component: EditEmailNotification,
                meta: {
                    active_menu: 'settings',
                    title: translate('Edit Notification'),
                    permission: "store/sensitive"
                },
                props: true,
            },
            {
                path: 'email_notifications/add',  // Fixed: removed the leading '/'
                name: 'email_notifications/add',
                component: AddEmailNotification,
                meta: {
                    active_menu: 'settings',
                    title: translate('Add Notification'),
                    permission: "store/sensitive"
                },
            },
            {
                name: 'licensing',
                path: 'licensing',
                component: Licensing,
                meta: {
                    active_menu: 'settings',
                    title: translate('Licensing'),
                    permission: "store/sensitive"
                },
            },
            {
                name: 'payments',
                path: 'payments',  // Fixed: removed the leading '/'
                component: PaymentSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Payment Settings'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'gateway',
                path: 'payments',
                children: PaymentChildRoutes,
                props: true,
                meta: {
                    active_menu: 'settings',
                    title: translate('Payment Settings'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'invoice-packing',
                path: 'invoice-packing',
                component: InvoicePacking,
                meta: {
                    active_menu: 'settings',
                    title: translate('Invoice & Packing'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'pdf-template',
                path: 'pdf-template',
                component: PdfTemplateRoute,
                meta: {
                    active_menu: 'settings',
                    title: translate('PDF Templates'),
                    permission: "is_super_admin"
                },
                children: [
                    {
                        name: 'pdf-template-list',
                        path: '',
                        component: PdfTemplateIndex,
                        meta: {
                            active_menu: 'settings',
                            title: translate('PDF Templates'),
                            permission: "is_super_admin"
                        },
                    },
                    {
                        name: 'pdf-template-settings',
                        path: 'settings',
                        component: PdfTemplateSettings,
                        meta: {
                            active_menu: 'settings',
                            title: translate('PDF Template Settings'),
                            permission: "is_super_admin"
                        },
                    },
                    {
                        name: 'edit-pdf-template',
                        path: ':template(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)/edit',
                        component: PdfTemplateEdit,
                        props: true,
                        meta: {
                            active_menu: 'settings',
                            title: translate('Edit PDF Template'),
                            permission: "is_super_admin"
                        },
                    },
                ],
            },

            {
                name: 'roles',
                path: 'roles',  // Fixed: removed the leading '/'
                component: RoleSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Role Settings'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'addons',
                path: 'addons',  // Fixed: removed the leading '/'
                component: AddonSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Features & addon'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'storage',
                path: 'storage',  // Fixed: removed the leading '/'
                component: StorageSettings,
                meta: {
                    active_menu: 'settings',
                    title: translate('Storage Providers'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 's3',
                path: 'storage/s3',
                component: GlobalStorageComponents,
                props: true,
                meta: {
                    active_menu: 'settings',
                    title: translate('S3'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'payment-design',
                path: 'payments/:method(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)/design',
                component: PaymentDesign,
                meta: {
                    active_menu: 'settings',
                    title: translate("Gateway"),
                    permission: "is_super_admin"
                },
                props: true,
            },
            {
                name: 'drivers',
                component: GlobalStorageComponents,
                path: 'storage',  // Fixed: removed the leading '/'
                children: genericDriverRoutes,
                props: true,
                meta: {
                    active_menu: 'settings',
                    title: translate('Storage Settings'),
                    permission: "is_super_admin"
                },
            },
            {
                name: 'tax_settings',
                path: 'tax_settings',
                component: TaxSettingsRoute,
                meta: {
                    active_menu: 'settings',
                    title: translate('Tax Settings'),
                    permission: "store/settings"
                },
                children: [
                    {
                        name: 'tax_configurations',
                        path: '',
                        component: TaxConfigurations,
                        meta: {}
                    },
                    {
                        name: 'tax_rates',
                        path: 'tax_rates',
                        component: TaxRates,
                        meta: {}
                    },
                    {
                        name: 'eu',
                        path: 'eu',
                        component: EUVatSettings,
                        meta: {}
                    },
                    {
                        name: 'eu_country_tax_rates',
                        path: 'eu/:country(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)/:group(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)',
                        component: TaxRatesCountrySingle,
                        props: true,
                        meta: {}
                    },
                    {
                        name: 'tax-rates-country-single',
                        path: 'tax_rates_country_single/:country(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)/:group(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)', // Fixed: removed the leading '/'
                        component: TaxRatesCountrySingle,
                        props: true,
                        meta: {}
                    }
                ]
            },
        ],
    },

    integrations: {
        name: 'integrations',
        path: '/integrations',
        component: Integrations,
        meta: {
            active_menu: 'integrations',
            title: translate('Integrations'),
            permission: 'integrations/view'
        }
    },

    global_feed_editor: {
        name: 'feed_editor',
        path: '/global_integrations/:integration_id(\\d+)/:integration_name(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)',
        component: FeedEditor,
        meta: {
            active_menu: 'integrations',
            title: translate('Global Integrations'),
            permission: "integrations/view"
        }
    },

    integration_editor: {
        name: 'integration_editor',
        path: '/integrations/:integration_name(\\.*[^./?#\\\\%&;][^/?#\\\\%&;]*)',
        component: IntegrationEditor,
        meta: {
            active_menu: 'integrations',
            title: translate('Integrations'),
            permission: 'integrations/manage'
        }
    },
    coupons: {
        name: 'coupons',
        path: '/coupons',
        component: AllCoupons,
        meta: {
            active_menu: 'coupons',
            title: translate('Coupons'),
            permission: "coupons/view"
        }
    },

    reviews: {
        path: '/reviews',
        component: ReviewsRoute,
        meta: {
            active_menu: 'products',
            title: translate('Reviews'),
            permission: 'reviews/manage'
        },
        beforeEnter: (to, from, next) => {
            const reviewsModule = AppConfig.get('modules_settings.reviews');
            if (!reviewsModule || reviewsModule.active !== 'yes') {
                next({ name: 'dashboard' });
                return;
            }
            next();
        },
        children: [
            {
                name: 'reviews',
                path: '',
                component: AllReviews,
                meta: {
                    active_menu: 'products',
                    title: translate('Reviews'),
                    permission: 'reviews/manage'
                },
            },
            {
                name: 'view_review',
                path: ':review_id(\\d+)/view',
                component: SingleReview,
                meta: {
                    active_menu: 'products',
                    title: translate('View Review'),
                    permission: 'reviews/manage'
                }
            }
        ]
    },

    dynamic_pricing: {
        name: 'dynamic_pricing',
        path: '/dynamic_pricing',
        component: AllPricingRules,
        meta: {
            active_menu: 'dynamic_pricing',
            title: translate('Dynamic Pricing'),
            permission: 'dynamic_pricing/view',
        }
    },

    dynamic_pricing_create: {
        name: 'dynamic_pricing_create',
        path: '/dynamic_pricing/create',
        component: CreateNewPricingRule,
        meta: {
            active_menu: 'dynamic_pricing',
            title: translate('New Pricing Rule'),
            permission: 'dynamic_pricing/manage',
        }
    },

    dynamic_pricing_edit: {
        name: 'dynamic_pricing_edit',
        path: '/dynamic_pricing/:id(\\d+)/edit',
        component: EditPricingRule,
        meta: {
            active_menu: 'dynamic_pricing',
            title: translate('Edit Pricing Rule'),
            permission: 'dynamic_pricing/manage',
        }
    },

    logs: {
        name: 'logs',
        path: '/logs',
        component: Logs,
        meta: {
            active_menu: 'logs',
            title: translate('Logs'),
            permission: "is_super_admin"
        }
    },
    taxes: {
        name: 'taxes',
        path: '/taxes',
        component: Taxes,
        meta: {
            active_menu: 'taxes',
            title: translate('Taxes'),
            permission: "is_super_admin"
        }
    },

    add_or_edit_coupon_route: {
        name: "add_or_edit_coupon",
        path: "/coupons/add_or_edit_coupon/:coupon_id(\\d+)?",
        component: AddOrEditCoupon,
        props: true,
        meta: {
            active_menu: 'coupons',
            title: translate('Coupons'),
            permission: 'coupons/manage'
        }
    },
    onboarding: {
        path: "/onboarding",
        component: Onboarding,
        name: "onboarding",
        meta: {
            active_menu: "dashboard",
            title: translate("Onboarding"),
            permission: "is_super_admin"
        },
    },

};
