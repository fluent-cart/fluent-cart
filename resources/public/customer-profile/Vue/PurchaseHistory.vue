<template>
    <div 
        class="fct-customer-purchase-history"
        role="region"
        :aria-labelledby="purchaseHistoryTitleId"
        :aria-busy="loading"
    >
        <div class="fct-customer-purchase-history-inner">
            <div>
                <div class="fct-customer-dashboard-header">
                    <h4 :id="purchaseHistoryTitleId" class="fct-customer-dashboard-title">
                        {{ $t('Purchase History') }}
                    </h4>
                </div>

                <div class="fct-customer-purchase-history-card">
                    <div class="fct-customer-purchase-history-toolbar">
                        <FilterTabs
                            v-model="activeStatus"
                            :tabs="statusTabs"
                            :ariaLabel="$t('Filter orders by status')"
                        />

                        <div class="actions">
                            <div class="fct-collapsible-search-wrap">
                                <label for="purchase-search-input" class="sr-only">
                                  {{ $t('Search orders') }}
                                </label>

                                <transition name="fade-slide">
                                  <fct-input
                                      id="purchase-search-input"
                                      v-if="showSearch"
                                      v-model="search"
                                      @keyup.enter="applyFilters"
                                      @clear="applyFilters"
                                      :placeholder="$t('Search and hit enter...')"
                                      clearable
                                      aria-describedby="search-help"
                                  />
                                </transition>

                                <small id="search-help" class="sr-only">
                                  {{ $t('Press Enter to search') }}
                                </small>

                                <IconButton
                                    tag="button"
                                    size="small"
                                    @click="toggleSearch"
                                    :aria-expanded="showSearch"
                                    :aria-label="showSearch ? $t('Close search') : $t('Open search')"
                                    aria-controls="purchase-search-input"
                                >
                                    <DynamicIcon v-if="showSearch" name="Cross" aria-hidden="true"/>
                                    <DynamicIcon v-else name="Search" aria-hidden="true"/>
                                </IconButton>
                            </div>

                            <SortDropdown
                                v-model:sortBy="sortBy"
                                v-model:sortType="sortType"
                                :fields="sortFields"
                                :buttonLabel="$t('Sort orders')"
                            />
                        </div>
                    </div>
                
                    <div v-if="loading && !app_loaded" aria-live="polite">
                        <OrderTableLoader :rowsRange="[1, 2, 3, 4, 5]"/>
                    </div>


                    <div v-else-if="app_loaded" v-loading="loading" aria-live="polite">
                        <OrderTable v-if="orders.length > 0" :orders="orders" :showTableHeader="true"/>

                        <EmptyState v-else-if="activeStatus !== 'all' || appliedSearch" :title="$t('No orders found')" :text="$t('No orders match this status or search.')">
                            <template #icon>
                                <svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="M14.5833 14.5833L18.3333 18.3333" stroke="#758195" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M16.6667 9.16666C16.6667 5.02452 13.3089 1.66666 9.16675 1.66666C5.02461 1.66666 1.66675 5.02452 1.66675 9.16666C1.66675 13.3088 5.02461 16.6667 9.16675 16.6667C13.3089 16.6667 16.6667 13.3088 16.6667 9.16666Z" stroke="#758195" stroke-width="1.5" stroke-linejoin="round"/>
                                </svg>
                            </template>
                        </EmptyState>
                        <EmptyState v-else :title="$t('No purchases yet')" :text="$t('Your purchases will be shown here!')">
                            <template #icon>
                                <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40" fill="none" aria-hidden="true">
                                <path opacity="0.4" d="M35 28.6021C35 30.9063 31.7573 32.2761 25.2718 35.0158C22.6663 36.1163 21.3637 36.6666 20 36.6666C18.6363 36.6666 17.3337 36.1163 14.7282 35.0158C8.24273 32.2761 5 30.9063 5 28.6021V11.6666L20 18.9246L35 11.6666V28.6021Z" fill="#758195"/>
                                <path d="M20 36.6666C18.6363 36.6666 17.3337 36.1163 14.7282 35.0158C8.24273 32.2761 5 30.9063 5 28.6021C5 27.957 5 16.7741 5 11.6666M20 36.6666C21.3637 36.6666 22.6663 36.1163 25.2718 35.0158C31.7573 32.2761 35 30.9063 35 28.6021V11.6666M20 36.6666V18.9246" stroke="#758195" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M13.8765 16.1523L9.00787 13.7965C6.33595 12.5035 5 11.8571 5 10.8334C5 9.80966 6.33595 9.16321 9.00787 7.87029L13.8765 5.51441C16.8813 4.06039 18.3838 3.33337 20 3.33337C21.6162 3.33337 23.1187 4.06037 26.1235 5.51441L30.9922 7.87029C33.664 9.16321 35 9.80966 35 10.8334C35 11.8571 33.664 12.5035 30.9922 13.7965L26.1235 16.1523C23.1187 17.6064 21.6162 18.3334 20 18.3334C18.3838 18.3334 16.8813 17.6064 13.8765 16.1523Z" stroke="#758195" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M10 20L13.3333 21.6667" stroke="#758195" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M28.3327 6.66663L11.666 15" stroke="#758195" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </template>
                        </EmptyState>
                    </div>
                </div>

            </div>

            <Pagination
                v-if="paginate && paginate.total !== 0"
                :hide_on_single="true"
                :pagination="paginate"
                @fetch="fetchOrders"
            />
        </div>
    </div>
</template>

<script type="text/babel">
import OrderTable from "./parts/OrderTable.vue";
import IconButton from "@/Bits/Components/Buttons/IconButton.vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import OrderTableLoader from "./parts/OrderTableLoader.vue";
import EmptyState from './EmptyState.vue';
import Pagination from "./parts/Pagination.vue";
import SortDropdown from "./parts/SortDropdown.vue";
import FilterTabs from "./parts/FilterTabs.vue";
import { formatOrderItems } from "@/Bits/common";
import getStatusText from "../utils/statusLabels";
import {_x} from "../translator/Translator";

export default {
    name: 'PurchaseHistory',
    components: {
        OrderTable,
        Pagination,
        IconButton,
        DynamicIcon,
        OrderTableLoader,
        EmptyState,
        SortDropdown,
        FilterTabs
    },
    data() {
        return {
            purchaseHistoryTitleId: 'purchase-history-title',
            search: '',
            showSearch: false,
            activeStatus: 'all',
            sortBy: 'date',
            sortType: 'DESC',
            orders: [],
            paginate: {
                current_page: 1,
                per_page: 10,
                total: 0
            },
            loading: true,
            app_loaded: false,
            fetchToken: 0,
            // The search last sent, so typing alone does not change the empty message.
            appliedSearch: '',
        }
    },
    watch: {
        activeStatus() {
            this.applyFilters();
        },
        sortBy() {
            this.applyFilters();
        },
        sortType() {
            this.applyFilters();
        }
    },
    computed: {
        statusTabs() {
            // Order statuses labelled like the status badge. No Failed tab: only Mollie and
            // Authorize.Net set it, so on most stores it would be empty; failed orders stay under All.
            return [
                {key: 'all', label: _x('All', 'Order status filter')},
                ...['completed', 'processing', 'on-hold', 'canceled'].map(key => ({key, label: getStatusText(key)}))
            ];
        },
        // Status is left out: the tabs already split orders by status.
        sortFields() {
            return [
                {value: 'date', label: this.$t('Date')},
                {value: 'amount', label: this.$t('Amount')}
            ];
        }
    },
    mounted() {
        this.fetchOrders();
    },
    methods: {
      formatOrderItems,
        applyFilters() {
            this.paginate.current_page = 1;
            this.fetchOrders();
        },
        // A hidden search must not keep filtering: clear it when it is typed, applied, or
        // still on its way, even if the input is already empty.
        toggleSearch() {
            this.showSearch = !this.showSearch;
            if (!this.showSearch && (this.search || this.appliedSearch || this.loading)) {
                this.search = '';
                this.applyFilters();
            }
        },
        fetchOrders() {
            this.loading = true;
            // Quick tab clicks overlap: only the latest reply may fill the table.
            const token = ++this.fetchToken;
            const search = this.search;
            this.$get("customer-profile/orders", {
                per_page: this.paginate.per_page,
                page: this.paginate.current_page,
                search,
                status: this.activeStatus,
                sort_by: this.sortBy,
                sort_type: this.sortType
            })
                .then((response) => {
                    if (token !== this.fetchToken) {
                        return;
                    }
                    this.appliedSearch = search;
                    this.orders = response.orders.data;
                    this.paginate.total = response.orders.total;
                    this.orders.forEach((order) => {
                      order.order_items = this.formatOrderItems(order.order_items);
                    });
                })
                .catch((error) => {
                    if (token === this.fetchToken) {
                        this.handleError(error);
                    }
                })
                .finally(() => {
                    if (token !== this.fetchToken) {
                        return;
                    }
                    this.loading = false;
                    this.app_loaded = true;
                });
        }
    }
}
</script>


