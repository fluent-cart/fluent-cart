<template>
    <div class="fct-customer-dashboard-single-subcription-wrap fct-customer-dashboard-layout-width" role="main" aria-labelledby="subscription-overview-title">
        <div class="fct-customer-dashboard-single-subscription">
            <div class="fct-customer-dashboard-breadcrumb mb-8">
                <el-breadcrumb :separator-icon="ArrowRight" role="navigation" :aria-label="$t('Breadcrumb') ">
                    <el-breadcrumb-item class="cursor-pointer" :to="{ path: '/subscriptions' }">
                        {{ $t('Subscription Plans') }}
                    </el-breadcrumb-item>
                    <el-breadcrumb-item aria-current="page">{{ $t('Overview') }}</el-breadcrumb-item>
                </el-breadcrumb>
            </div>
            <template v-if="subscription">
                <div v-if="subscription.reactivate_url" class="fct-renew-box mb-4">
                    <el-alert type="error" :closable="false" role="alert">
                        <div class="text-center p-4">
                            <template v-if="subscription.status === 'expired'">
                                <p class="p-0 m-0 mb-3">
                                  <!-- translators: %s is the expiration date -->
                                    {{ $t('Your subscription has expired at %s. Please renew to keep things running smoothly.', dateTimeI18(subscription.expire_at)) }}
                                </p>
                                <a :href="subscription.reactivate_url" class="el-button el-button--primary" :aria-label="$t('Renew Subscription Plan')">
                                    {{ $t('Renew Subscription Plan') }}
                                </a>
                            </template>
                            <template v-else>
                                <p class="p-0 m-0 mb-3">
                                  <!-- translators: %s is the subscription status -->
                                    {{ $t('Your subscription status is now: %s. Please reactivate to keep things running smoothly.', getStatusText(subscription.status)) }}
                                </p>
                                <a :href="subscription.reactivate_url" class="el-button el-button--primary" :aria-label="$t('Reactivate Subscription Plan')">
                                    {{ $t('Reactivate Subscription Plan') }}
                                </a>
                            </template>
                        </div>
                    </el-alert>
                </div>

                <article class="fct-single-order-box mb-11 lg:mb-6" role="region" aria-labelledby="subscription-details-title">
                    <header class="fct-single-order-header">
                        <h1 id="subscription-details-title" class="title">
                            {{ $t('Subscription Plan Details') }}
                        </h1>
                    </header>
                    <div class="fct-single-order-body">
                        <div class="fct-single-order-box-inner">
                            <div class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="fct-product-info-card">
                                        <div class="fct-product-info-card-inner">
                                            <div class="product-info-content">
                                                <div class="title truncate-none">
                                                    {{ subscription.title }}
                                                    <Badge :status="subscriptionStatus()" size="small"/>
                                                </div>
                                                <div class="variation-title">
                                                  {{ subscription.subtitle }}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="right-content !w-auto">
                                    <fct-dropdown v-if="hasSubscriptionActions" trigger="click" :hide-on-click="false" :items="subscriptionActionItems">
                                        <IconButton tag="button" size="x-small" class="simple-icon-btn" :aria-label="$t('Subscription options')">
                                            <DynamicIcon name="More" class="w-[5px]" aria-hidden="true"/>
                                        </IconButton>
                                        <template #item="{item}">
                                                <!-- Pause Subscription -->
                                                <template v-if="item.command === 'pause'">
                                                    <fct-popover
                                                        popper-class="fluent-cart-customer-profile-app"
                                                        trigger="click"
                                                        placement="bottom"
                                                        :width="260"
                                                        ref="pausePopoverRef"
                                                        role="dialog"
                                                    >
                                                        <h3 id="pause-popover-title" class="sr-only">
                                                            {{ $t('Pause Subscription') }}
                                                        </h3>
                                                        <div>
                                                            {{ $t('Pause your subscription? You can resume it anytime.') }}
                                                        </div>
                                                        <div class="flex justify-end gap-2">
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                text
                                                                @click="$refs.pausePopoverRef.hide()"
                                                                :aria-label="$t('Cancel')"
                                                            >
                                                                {{ $t('Cancel') }}
                                                            </fct-button>
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                type="primary"
                                                                :loading="pausing"
                                                                @click="pauseSubscription"
                                                                :aria-label="$t('Pause') "
                                                            >
                                                                {{ $t('Pause') }}
                                                            </fct-button>
                                                        </div>
                                                        <template #reference>
                                                            <span :aria-label="$t('Pause Subscription')">
                                                                {{ $t('Pause Subscription') }}
                                                            </span>
                                                        </template>
                                                    </fct-popover>
                                                </template>

                                                <!-- Resume Subscription -->
                                                <template v-if="item.command === 'resume'">
                                                    <fct-popover
                                                        popper-class="fluent-cart-customer-profile-app"
                                                        trigger="click"
                                                        placement="bottom"
                                                        :width="260"
                                                        ref="resumePopoverRef"
                                                        role="dialog"
                                                    >
                                                        <h3 id="resume-popover-title" class="sr-only">
                                                            {{ $t('Resume Subscription') }}
                                                        </h3>
                                                        <div>
                                                            {{ $t('Resume your subscription to continue service.') }}
                                                        </div>
                                                        <div class="flex justify-end gap-2">
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                text
                                                                @click="$refs.resumePopoverRef.hide()"
                                                                :aria-label="$t('Cancel')"
                                                            >
                                                                {{ $t('Cancel') }}
                                                            </fct-button>
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                type="primary"
                                                                :loading="resuming"
                                                                @click="resumeSubscription"
                                                                :aria-label="$t('Resume')"
                                                            >
                                                                {{ $t('Resume') }}
                                                            </fct-button>
                                                        </div>
                                                        <template #reference>
                                                            <span :aria-label="$t('Resume Subscription')">
                                                                {{ $t('Resume Subscription') }}
                                                            </span>
                                                        </template>
                                                    </fct-popover>
                                                </template>

                                                <!-- Cancel Subscription -->
                                                <template v-if="item.command === 'cancel'">
                                                    <fct-popover
                                                        popper-class="fluent-cart-customer-profile-app"
                                                        trigger="click"
                                                        placement="bottom"
                                                        :width="260"
                                                        ref="popoverRef"
                                                        role="dialog"
                                                    >

                                                    <h3 id="cancel-popover-title" class="sr-only">
                                                        {{ $t('Cancel Subscription') }}
                                                    </h3>

                                                        <div>
                                                            {{
                                                                $t('Confirm cancellation? Your access stays active until current billing cycle ends.')
                                                            }}
                                                        </div>

                                                        <div class="flex justify-end gap-2">
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                text
                                                                @click="$refs.popoverRef.hide()"
                                                                :aria-label="$t('Cancel')"
                                                            >
                                                                {{ $t('Cancel') }}
                                                            </fct-button>
                                                            <fct-button
                                                                class="el-button--x-small"
                                                                type="primary"
                                                                :loading="cancelling"
                                                                @click="cancelSubscription"
                                                                :aria-label="$t('Yes, Proceed')"
                                                            >
                                                                {{ $t('Yes, Proceed') }}
                                                            </fct-button>
                                                        </div>

                                                        <template #reference>
                                                            <span :aria-label="$t('Cancel Subscription')">
                                                                {{ $t('Cancel Subscription') }}
                                                            </span>
                                                        </template>
                                                    </fct-popover>
                                                </template>
                                        </template>
                                    </fct-dropdown>
                                </div>
                            </div>
                            <div class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="title">{{ $t('Billing Terms') }}</div>
                                    <span class="text" :aria-label="$t('Billing Terms')" v-html="subscription.payment_info"></span>
                                </div>
                            </div>

                            <div v-if="subscription.bill_times > 0" class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="title">{{ $t('Installment Progress') }}</div>
                                    <span class="text" :aria-label="$t('Installment Progress')">
                                        <!-- translators: %1$s: installments paid, %2$s: total installments -->
                                        {{ $t('%1$s of %2$s paid', subscription.bill_count, subscription.bill_times) }}
                                        <!-- translators: %s: number of installments remaining -->
                                        ({{ $t('%s remaining', subscription.remaining_installments) }})
                                    </span>
                                </div>
                            </div>

                            <div v-if="subscription.status == 'active' || subscription.status == 'trialing'"
                                 class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <template v-if="subscription.cancel_scheduled">
                                        <div class="title">{{ $t('Cancels on') }}</div>
                                        <span class="text" :aria-label="$t('Cancels on')">{{ dateTimeI18(subscription.canceled_at) }}</span>
                                    </template>
                                    <template v-else>
                                        <div class="title">{{ $t('Next Charge') }}</div>
                                        <span class="text" :aria-label="$t('Next Charge')">{{ dateTimeI18(subscription.next_billing_date) }}</span>
                                    </template>
                                </div>
                            </div>

                            <div v-else-if="subscription.cancel_scheduled"
                                 class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="title">{{ $t('Cancels on') }}</div>
                                    <span class="text" :aria-label="$t('Cancels on')">{{ dateTimeI18(subscription.canceled_at) }}</span>
                                </div>
                            </div>

                            <div v-else-if="subscription.access_valid_until"
                                 class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="title">{{ $t('Access valid until') }}</div>
                                    <span class="text" :aria-label="$t('Access valid until')">{{ dateTimeI18(subscription.access_valid_until, 'date') }}</span>
                                </div>
                            </div>

                            <div class="fct-customer-dashboard-content-table-item border-0 pb-0">
                                <div class="left-content">
                                    <div class="title">{{ $t('Payment Method') }}</div>
                                    <span class="text" :aria-label="$t('Payment Method')">

                                     <span
                                        v-if="subscription.billing_info.details?.last_4"
                                        class="fct-ltr-isolate"
                                        :aria-label="$t('Credit Card ending in') + ' ' + subscription.billing_info.details?.last_4"
                                    >
                                        **** {{ subscription.billing_info.details?.last_4 }}
                                    </span>

                                     <span v-else>{{ subscription.payment_method_title }}</span>
                                </span>
                                    <span
                                        v-if="subscription.is_auto_charged"
                                        class="text"
                                        role="status"
                                    >
                                        {{ $t('Charged automatically on each renewal date.') }}
                                    </span>
                                    <span
                                        v-if="subscription.auto_charge_error"
                                        class="text text-red-600"
                                        role="alert"
                                    >
                                        <!-- translators: %1$s is the reason the payment provider gave for declining the card -->
                                        {{ $t("We couldn't charge this payment method: %1$s Please update it or pay the open renewal below.", subscription.auto_charge_error) }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <footer class="fct-single-order-footer mt-3">
                        <div class="flex items-center gap-3">
                            <UpgradePlan v-if="subscription?.can_upgrade" button-type="primary"
                                         :button-text="$t('Upgrade Plan')" :variation_id="subscription.variation_id"
                                         :order_hash="subscription.order.uuid"/>

                            <EarlyInstallmentPayment
                                v-if="canMakeEarlyPayment"
                                :subscription="subscription"
                            />

                            <UpdatePaymentInfos
                                v-if="subscription.can_update_payment_method"
                                :subscription="subscription" :buttonText="$t('Update Payment Method')"
                                @fetch="fetchSubscription" :updateMethod="true"/>

                            <router-link
                                class="underline-link-button"
                                :to="{ name: 'view_order', params: { order_id: subscription.order.uuid } }"
                                :aria-label="$t('View Order')"
                            >
                                {{ $t('View Order') }}
                            </router-link>

                            <!-- Server-driven actions: addons append {key, label, url, variant}
                                 entries via the fluent_cart/customer_portal/subscription_data
                                 PHP filter; labels arrive already translated. -->
                            <template v-for="action in (subscription.custom_actions || [])" :key="action.key">
                                <a
                                    v-if="action.url"
                                    class="underline-link-button"
                                    :href="action.url"
                                    :aria-label="action.label"
                                >
                                    {{ action.label }}
                                </a>
                                <span v-else class="text">{{ action.label }}</span>
                            </template>
                        </div>
                    </footer>
                </article>

                <!-- Section parts injected by addons via fluent_cart/customer/subscription_details_section_parts -->
                <div v-if="sectionParts.end_of_subscription" v-html="sectionParts.end_of_subscription" class="mb-3"></div>

                <article v-if="subscription.licenses && subscription.licenses.length" class="fct-single-order-box" role="region" aria-labelledby="licenses-title">
                    <header class="fct-single-order-header">
                        <h2 id="licenses-title" class="title">
                            {{ pluralizeTranslate('Connected License', 'Connected Licenses', subscription.licenses.length) }}
                        </h2>
                    </header>
                    <LicenseTable :is_simple="true" :licenses="subscription.licenses" :showTableHeader="false"/>
                </article>

                <article v-if="visibleTransactions.length" class="fct-single-order-box" role="region" aria-labelledby="transactions-title">
                    <header class="fct-single-order-header">
                        <h2 id="transactions-title" class="title">
                            {{ $t('Related Transactions') }}
                        </h2>
                    </header>

                    <div class="fct-customer-dashboard-table">
                      <TransactionsTable :transactions="visibleTransactions" :show-table-header="true"/>
                    </div>

                </article>

            </template>
            <div v-else-if="loading" aria-live="polite">
                <fct-skeleton :rows="5" :animated="true"></fct-skeleton>
            </div>
        </div>
    </div>
</template>

<script type="text/babel">
import {ArrowRight} from "@element-plus/icons-vue";
import Badge from "../parts/Badge.vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import UpgradePlan from "./UpdatePaymentInfos/UpgradePlan.vue";
import UpdatePaymentInfos from "./UpdatePaymentInfos/index.vue";
import EarlyInstallmentPayment from "./UpdatePaymentInfos/EarlyInstallmentPayment.vue";
import LicenseTable from "../parts/LicenseTable.vue";
import IconButton from "@/Bits/Components/Buttons/IconButton.vue";
import TransactionsTable from "../parts/TransactionTable.vue";
import {pluralizeTranslate} from "../../translator/Translator";
import {dateTimeI18} from "../../translator/Translator";
import statusLabel from "../../utils/statusLabels";

export default {
    name: "SingleSubscription",
    components: {
        TransactionsTable,
        IconButton,
        UpdatePaymentInfos,
        UpgradePlan,
        EarlyInstallmentPayment,
        DynamicIcon,
        Badge,
        LicenseTable
    },
    props: {
        subscription_uuid: String
    },
    data() {
        return {
            subscription: null,
            loading: true,
            cancelling: false,
            pausing: false,
            resuming: false,
            sectionParts: {}
        };
    },
  computed: {
    isCancelable() {
      return !(this.subscription?.bill_times > 1 || this.subscription?.status === 'canceled' || this.subscription?.cancel_scheduled);
    },
    canMakeEarlyPayment() {
      const subscription = this.subscription;
      return subscription && subscription.can_early_pay && subscription.remaining_installments > 0;
    },
    subscriptionActionItems() {
      return [
        this.subscription?.can_pause && {command: 'pause'},
        this.subscription?.can_resume && {command: 'resume'},
        this.isCancelable && {command: 'cancel'},
      ].filter(Boolean);
    },
    hasSubscriptionActions() {
      return this.isCancelable || this.subscription?.can_pause || this.subscription?.can_resume;
    },
    ArrowRight () {
      return ArrowRight;
    },
    visibleTransactions() {
      return (this.subscription?.transactions || []).filter(
        t => !(t.order_type === 'renewal' && Number(t.total) === 0)
      );
    },
  },
    mounted() {
        this.fetchSubscription();
    },
    methods: {
        dateTimeI18,
        fetchSubscription() {
            this.loading = true;
            this.$get(`customer-profile/subscriptions/${this.subscription_uuid}`)
                .then((response) => {
                    this.subscription = response.subscription;
                    if (response.section_parts) {
                        this.sectionParts = response.section_parts;
                    }
                })
                .catch((error) => {
                    this.handleError(error);
                })
                .finally(() => {
                    this.loading = false;
                });
        },

        pluralizeTranslate,

        cancelSubscription() {
            this.cancelling = true;
            this.$post(`customer-profile/subscriptions/${this.subscription.uuid}/cancel-auto-renew`, {
                method: this.subscription.current_payment_method
            })
                .then((response) => {
                    this.$notify.success(response.message);
                })
                .catch((error) => {
                    this.handleError(error);
                })
                .finally(() => {
                    this.cancelling = false;
                    this.$refs.popoverRef?.hide();
                    this.fetchSubscription();
                });
        },

        pauseSubscription() {
            this.pausing = true;
            this.$post(`customer-profile/subscriptions/${this.subscription.uuid}/pause`)
                .then((response) => {
                    this.$notify.success(response.message);
                })
                .catch((error) => {
                    this.handleError(error);
                })
                .finally(() => {
                    this.pausing = false;
                    this.$refs.pausePopoverRef?.hide();
                    this.fetchSubscription();
                });
        },

        resumeSubscription() {
            this.resuming = true;
            this.$post(`customer-profile/subscriptions/${this.subscription.uuid}/resume`)
                .then((response) => {
                    this.$notify.success(response.message);
                })
                .catch((error) => {
                    this.handleError(error);
                })
                .finally(() => {
                    this.resuming = false;
                    this.$refs.resumePopoverRef?.hide();
                    this.fetchSubscription();
                });
        },

        subscriptionStatus() {
          return this.subscription?.overridden_status ? this.subscription?.overridden_status : this.subscription?.status;
        },
        getStatusText: statusLabel
    }
};
</script>
