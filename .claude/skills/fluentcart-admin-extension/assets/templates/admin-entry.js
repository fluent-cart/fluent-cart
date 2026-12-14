// Bootstrap only: no exports, so this file has one URL and runs once.
// Built by vite.admin-modules.config.mjs against core's @fluent-cart/* import map.
import {defineAsyncComponent} from "vue";
import {translate} from "@fluent-cart/ui";
import './style.css';

const hooks = window.fluent_cart_admin && window.fluent_cart_admin.hooks;

if (hooks) {
    // Same slug as the menu item and the read endpoints.
    const PERMISSION = 'orders/view';

    hooks.addFilter('fluent_cart_routes', 'my_plugin/my_feature', function (routes) {
        routes.my_feature_list = {
            name: 'my_feature_list',
            path: '/my-feature',
            component: () => import('./screens/List.vue'),
            meta: {active_menu: 'my_feature', title: translate('My Feature'), permission: PERMISSION},
        };

        routes.my_feature_view = {
            name: 'my_feature_view',
            path: '/my-feature/:item_id/view',
            props: true,
            component: () => import('./screens/View.vue'),
            meta: {active_menu: 'my_feature', title: translate('My Feature'), permission: PERMISSION},
        };

        return routes;
    });

    // Only when a core screen should render something from this plugin by name.
    hooks.addFilter('fluent_cart_admin_components', 'my_plugin/my_feature', function (components) {
        return {
            ...components,
            my_feature_card: defineAsyncComponent(() => import('./components/OrderCard.vue')),
        };
    });
}
