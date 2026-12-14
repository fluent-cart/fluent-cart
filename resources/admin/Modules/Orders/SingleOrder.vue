<template>
  <NotFound
      v-if="notFound.show"
      :button-text="notFound.buttonText"
      :message="notFound.message"
      :route="notFound.route"
  />

  <div class="fct-single-order-page" v-if="notFound.show === false">
    <SaveBar
        :isActive="changes_made >= 1 && !showRefundModal ? 'is-active' : ''"
        @discard="reloadOrder"
        @save="update"
        :loading="loading"
        :saveButtonText="translate('Update')"
    >
    </SaveBar>

    <SingleOrderLoader v-if="loading"/>
    <div v-if="order" class="fct-single-order-wrapper fct-layout-width">
      <template v-if="!loading && order">
        <div class="single-page-header flex items-start justify-between">
          <div>
            <div class="single-page-header-title-wrap">
              <el-breadcrumb :separator-icon="ArrowRight">
                <el-breadcrumb-item :to="{ name: 'orders' }">
                  {{ translate("Orders") }}
                </el-breadcrumb-item>
                <!-- <el-breadcrumb-item
                    v-if="order?.parent_id && order.parent_id != '0'"
                    :to="{ name: 'view_order', params: {} }"
                >
                  <a @click="getOrderUrl(order?.parent_id)">
                    #{{ order.parent_id }}
                  </a>
                </el-breadcrumb-item> -->
                <el-breadcrumb-item
                    v-if="parentOrderId"
                    :to="{ name: 'view_order', params: {} }"
                >
                  <a @click="getOrderUrl(parentOrderId)">
                    #{{ parentOrderId }}
                  </a>
                </el-breadcrumb-item>

                <el-breadcrumb-item>
                  <fct-tooltip
                      v-if="isOrderUuidTruncated"
                      placement="top"
                      popper-class="fct-tooltip-long"
                      :content="orderUuid"
                  >
                    <span>#{{ orderUuidDisplay }}</span>
                  </fct-tooltip>
                  <span v-else-if="orderUuid">#{{ orderUuidDisplay }}</span>
                  <span v-else>#{{ translateNumber(order_id) }}</span>
                </el-breadcrumb-item>
              </el-breadcrumb>
              <div class="single-page-header-status-wrap">
                <Badge :status="order.status" kind="order"/>
                <Badge v-if="order.is_b2b_order" type="blue" :text="translate('B2B')"/>
                <OrderUpDownIndicator :order="order"/>
              </div>
            </div>
            <div class="single-page-header-text">
              <ConvertedTime :date-time="order.created_at" with-time/>
              <span class="fct_separator"></span>
              <template v-if="order.invoice_no">
                <span>
                    {{ order.invoice_no }}
                </span>
                <span class="fct_separator"></span>
              </template>
              <span class="capitalize">{{ order.type }}</span>
            </div>
          </div>
          <div class="fct-btn-group sm">
            <fct-button
                v-if="shouldShowRefund()"
                @click="handlePaymentActions('refund')"
                class="bulk-action-hide-only-mobile"
            >
              {{ translate("Refund") }}
            </fct-button>
            <fct-button
                v-if="!isEditingItem"
                @click="enableItemEditing"
                :disabled="shouldDisableEditing"
                class="bulk-action-hide-only-mobile"
            >
              <template v-if="shouldDisableEditing">
                <fct-tooltip
                    placement="top"
                    popper-class="fct-disabled-edit-order-tooltip"
                >
                  <template #content>
                    {{ warningMessage }}
                  </template>
                  {{ translate("Edit") }}
                </fct-tooltip>
              </template>
              <template v-else>
                {{ translate("Edit") }}
              </template>
            </fct-button>
            <fct-button v-else @click="disableItemEditing" class="bulk-action-hide-only-mobile">
              {{ translate("Disable Editing") }}
            </fct-button>
            <order-bulk-actions
                @reload="reloadOrder()"
                @refresh="fetch"
                @addItem="fetchBySearch"
                @addProduct="addProduct"
                @enableItemEditing="enableItemEditing"
                @disableItemEditing="disableItemEditing"
                @handlePaymentActions="handlePaymentActions"
                :is-editing-item="isEditingItem"
                :order="order"
                :triggerMode="!isMobile ? 'button' : ''"
                :shouldShowRefund="shouldShowRefund()"
                :warningMessage="warningMessage"
            />
          </div>
        </div>
        <!-- .single-page-header -->

        <div class="single-page-body">
          <Alert
              class="mb-5"
              type="error"
              v-for="activity in actionableActivities"
              :key="activity.id"
              :content="(activity?.content)"
              closable
              @close="clearActivityAction(activity)"
          />

          <div class="fct-single-order">
            <div class="fct-single-order-main">
              <Card.Container class="overflow-hidden fct-order-items-card">
                <Card.Header border_bottom>
                  <template #title>
                    <h2 class="fct-card-header-title is-small">
                      {{ translate("Order items") }}
                      <Badge
                          v-if="order?.fulfillment_type === FULFILLMENT_TYPE_PHYSICAL"
                          :status="order?.shipping_status"
                      >
                        {{ order?.shipping_status }}
                      </Badge>
                    </h2>
                  </template>
                  <!-- Must match POST .../shipments (orders/manage_statuses). -->
                  <template v-if="canCreateShipment" #action>
                    <UserCan permission="orders/manage_statuses">
                      <fct-button size="small" @click="showShipmentForm = true">
                        <DynamicIcon name="Truck" class="w-4 h-4 mr-1"/>
                        {{ translate('Create shipment') }}
                      </fct-button>
                    </UserCan>
                  </template>
                </Card.Header>
                <Card.Body>
                  <div
                      class="fct-browse-product-form-group pb-5"
                      v-if="isEditingItem"
                  >
                    <fct-input
                        :placeholder="translate('Search products...')"
                        @keyup="fetchBySearch()"
                        v-model="searchQuery"
                    >
                      <template #prefix>
                        <DynamicIcon name="Search"/>
                      </template>
                    </fct-input>

                    <fct-button
                        @click="handleBrowseProduct"
                        type="info"
                        soft
                        size="x-small"
                    >
                      {{ translate("Browse") }}
                    </fct-button>
                  </div>
                  <!-- .fct-browse-product-form-group -->

                  <div class="fct-ordered-product-list-container">
                    <div
                        class="fct-ordered-product-list-wrapper"
                        v-if="order.order_items.length > 0"
                    >

                      <table class="fct-media-content-list -mt-4 w-full">
                        <tbody>
                        <template
                            v-for="(product, productIndex) in order.order_items"
                            :key="productIndex"
                        >

                          <template v-if="
                              product.payment_type !== 'signup_fee' &&
                              product.payment_type !== 'fee' &&
                              product?.other_info?.item_status !== 'adjusted' &&
                              shouldSkipAdjustmentItem(product)
                            " >

                            <tr class="align-top">
                              <!--                            product image-->
                              <td class="w-[64px] pe-3 align-top" :rowspan="getProductRowSpan(product)">
                                <div class="product-thumbnail w-[46px] flex-shrink-0">
                                  <!-- External link -->
                                  <a
                                      v-if="product?.is_custom"
                                      :href="product?.other_info?.view_url"
                                      target="_blank"
                                      rel="noopener noreferrer"
                                      class="link"
                                  >
                                    <img
                                        :src="getImageUrl(product)"
                                        :alt="product.title"
                                        :class="getClass(product)"
                                        class="h-full object-contain rounded"
                                    />
                                  </a>
                                  <!-- Internal route -->
                                  <router-link
                                      v-else
                                      class="link"
                                      :to="{
                                    name: 'product_edit',
                                    params: { product_id: product?.post_id },
                                  }"
                                  >
                                    <img
                                        :src="getImageUrl(product)"
                                        :alt="product.title"
                                        :class="getClass(product)"
                                        class="h-full object-contain rounded"
                                    />
                                  </router-link>
                                </div>
                              </td>

                              <!--                            product title-->
                              <td class="">
                                <div class="product-details-content-row">
                                  <div
                                      class="product-details-content-first flex flex-col"
                                  >
                                    <div class="product-title m-0">
                                      <!-- External link -->
                                      <a
                                          v-if="product?.is_custom"
                                          :href="product?.other_info?.view_url"
                                          target="_blank"
                                          rel="noopener noreferrer"
                                          class="link"
                                      >
                                        {{ product?.post_title }}
                                      </a>
                                      <!-- Internal route -->
                                      <router-link
                                          v-else
                                          class="link"
                                          :to="{
                                        name: 'product_edit',
                                        params: {
                                          product_id: product?.post_id
                                        }
                                      }"
                                      >
                                        {{ product?.post_title }}
                                      </router-link>
                                    </div>

                                    <div v-if="(product?.variation_display_title || product?.title) && product?.title !== product?.post_title"
                                         class="product-variation-title m-0">
                                      &#8211; {{ product?.variation_display_title || product?.title }}
                                    </div>

                                    <div
                                        v-if="order.fulfillment_type === FULFILLMENT_TYPE_PHYSICAL && product.fulfillment_type === FULFILLMENT_TYPE_PHYSICAL && itemShippedKept(product) > 0"
                                        class="text-xs text-system-mid dark:text-gray-300 mt-1"
                                    >
                                      {{ fulfilledLabel(product) }}
                                    </div>


                                    <!-- Bundle Products -->
                                    <BundleProducts v-if="product.bundle_items.length > 0" :product="product"/>

                                    <!-- Subscription summary lines — single
                                         render. The earlier template had two
                                         product-subscription-info blocks
                                         (sibling + nested), both gated on the
                                         same condition, so payment_info was
                                         emitted twice for every subscription
                                         row. setup_info now gets its own
                                         <div> so "Fee $2.00" doesn't fuse to
                                         the trailing "...cancel" text. -->
                                    <div
                                        class="product-subscription-info"
                                        v-if="product?.payment_type === 'subscription'"
                                    >
                                      <div v-html="product?.payment_info"></div>
                                      <div
                                          v-html="product?.setup_info"
                                          v-if="product?.other_info?.manage_setup_fee === 'yes'"
                                      ></div>
                                    </div>
                                  </div>

                                  <div
                                      class="product-details-quantity"
                                      v-if="isEditingItem"
                                  >
                                    <span>{{
                                        formatNumber(product.unit_price)
                                      }}</span>
                                    <span>x</span>
                                    <span>{{ translateNumber(product.quantity) }}</span>
                                  </div><!-- .product-details-quantity -->

                                  <div class="product-details-price-mobile" v-if="!isEditingItem">
                                    <div class="product-details-quantity">
                                    <span
                                        class="del"
                                        v-if="product?.variants?.length > 0"
                                    >
                                      {{
                                        formatNumber(
                                            product.variants.compare_price
                                        )
                                      }}
                                    </span>
                                      <span>{{
                                          formatNumber(product.unit_price)
                                        }}</span>
                                      <span>x</span>
                                      <span v-if="itemUnitsRefunded(product)" class="del line-through opacity-60 text-xs mr-0.5">{{ translateNumber(product.quantity) }}</span>
                                      <span>{{ translateNumber(product.quantity - itemUnitsRefunded(product)) }}</span>
                                    </div><!-- .product-details-quantity -->
                                  </div><!-- .product-details-price-mobile -->

                                  <!-- Bundle Products -->
                                  <BundleProducts v-if="product.bundle_items.length > 0" :product="product"/>

                                </div>

                                <div class="product-details-price-mobile">
                                  <span
                                      class="del"
                                      v-if="product?.variants?.length > 0"
                                  >{{ formatNumber(product.variants.compare_price) }}</span>
                                  <span
                                      v-if="product.line_meta && product.line_meta.original_unit_price"
                                      class="del line-through opacity-60 text-xs me-0.5"
                                  >{{ formatNumber(product.line_meta.original_unit_price) }}</span>
                                  <span>{{ formatNumber(product.unit_price) }}</span>
                                  <span>×</span>
                                  <span v-if="itemUnitsRefunded(product)" class="del line-through opacity-60 text-xs mr-0.5">{{ translateNumber(product.quantity) }}</span>
                                  <span>{{ translateNumber(product.quantity - itemUnitsRefunded(product)) }}</span>
                                  <template v-if="product?.other_info?.item_status !== 'adjusted'">
                                    <span class="text-system-mid">·</span>
                                    <span v-if="product.coupon_discount > 0 || itemRefunded(product)" class="del">{{ formatNumber(itemStruckTotal(product)) }}</span>
                                    <span>{{ formatNumber(itemTotalLeft(product)) }}</span>
                                    <fct-tooltip
                                        v-if="itemRefundedWithoutUnits(product)"
                                        :content="translate('Part of the price was refunded. The customer kept the items.')"
                                        placement="top"
                                    >
                                      <el-icon class="text-system-dark dark:text-gray-300 opacity-75 cursor-help"><InfoFilled /></el-icon>
                                    </fct-tooltip>
                                  </template>
                                </div>

                              </td>

                              <!--                            product base price & quantity-->
                              <td class="fct-order-item-qty-col text-end whitespace-nowrap">
                                <div
                                    class="product-details-content-second shrink-0 grow-0 basis-[90px]"
                                    v-if="!isEditingItem"
                                >
                                  <div class="product-details-quantity">
                                    <span
                                        class="del"
                                        v-if="product?.variants?.length > 0"
                                    >
                                      {{
                                        formatNumber(
                                            product.variants.compare_price
                                        )
                                      }}
                                    </span>
                                    <span
                                        v-if="product.line_meta && product.line_meta.original_unit_price"
                                        class="del line-through opacity-60 text-xs me-0.5"
                                    >{{ formatNumber(product.line_meta.original_unit_price) }}</span>
                                    <span>{{
                                        formatNumber(product.unit_price)
                                      }}</span>
                                    <span>x</span>
                                    <span v-if="itemUnitsRefunded(product)" class="del line-through opacity-60 text-xs mr-0.5">{{ translateNumber(product.quantity) }}</span>
                                    <span>{{ translateNumber(product.quantity - itemUnitsRefunded(product)) }}</span>
                                    <fct-tooltip
                                        v-if="shouldShowUnitPriceRoundingTooltip(product)"
                                        :content="translate('Order_Unit_Price')"
                                        placement="top"
                                    >
                                      <el-icon class="fct-unit-price-rounding-icon"><InfoFilled /></el-icon>
                                    </fct-tooltip>
                                  </div>
                                  <!-- .product-details-quantity -->
                                </div>
                              </td>

                              <!--                            product price-->
                              <td class="fct-order-item-price-col text-end whitespace-nowrap">
                                <div
                                    class="product-details-content-third shrink-0 grow-0 flex justify-end gap-1 basis-[100px]"
                                >
                                  <template v-if="product?.other_info?.item_status !== 'adjusted'">
                                    <div
                                        v-if="product.coupon_discount > 0 || itemRefunded(product)"
                                        class=" flex items-center"
                                    >
                                      <span class="del line-through text-xs font-normal opacity-60 leading-tight">
                                      {{ formatNumber(itemStruckTotal(product)) }}
                                    </span></div>
                                    <span>{{ formatNumber(itemTotalLeft(product)) }}</span>
                                    <fct-tooltip
                                        v-if="itemRefundedWithoutUnits(product)"
                                        :content="translate('Part of the price was refunded. The customer kept the items.')"
                                        placement="top"
                                    >
                                      <el-icon class="text-system-dark dark:text-gray-300 opacity-75 cursor-help"><InfoFilled /></el-icon>
                                    </fct-tooltip>
                                  </template>
                                </div>
                              </td>

                            </tr>

                            <template v-if="taxSummary.displayMode !== 'simplified'">
                              <template v-if="getItemTaxRates(product).length">
                                <tr
                                    v-for="(rate, idx) in getItemTaxRates(product)"
                                    :key="'tax-rate-' + idx"
                                    :class="product.line_meta && product.line_meta.tax_config && product.line_meta.tax_config.inclusive ? 'is-inclusive' : 'is-exclusive'"
                                >
                                  <td colspan="2" class="">
                                    <span class="fct-tax-badge">{{ formatTaxRateBadge(rate) }}</span>
                                  </td>
                                  <td class="text-end">
                                    <span class="fct-tax-amount" :class="{'line-through opacity-60': itemFullyRefunded(product), 'fct-tax-amount--reversed': order.is_reverse_charge_tax_order && (!product.line_meta?.tax_config?.inclusive || orderSettings?.reverse_charge_price_mode === 'dynamic')}">
                                      <template v-if="product.line_meta && product.line_meta.tax_config && product.line_meta.tax_config.inclusive">{{ translate('incl.') }} </template>
                                      <template v-else>+</template>
                                      <span v-if="itemPartlyRefunded(product)" class="line-through opacity-60 mr-0.5">{{ formatNumber(rate.tax_amount) }}</span>
                                      {{ formatNumber(itemPartlyRefunded(product) ? itemRateTaxLeft(product, idx) : rate.tax_amount) }}
                                    </span>
                                  </td>
                                </tr>
                              </template>
                              <tr
                                  v-else-if="product.tax_amount > 0"
                                  class="text-xs text-system-mid dark:text-gray-300 opacity-70"
                              >
                                <td class="pb-2" :class="{'line-through': itemFullyRefunded(product)}">
                                  {{ translate('Tax') }}: <span v-if="itemPartlyRefunded(product)" class="line-through mr-0.5">{{ formatNumber(product.tax_amount) }}</span>{{ formatNumber(itemPartlyRefunded(product) ? itemTaxLeft(product, product.tax_amount) : product.tax_amount) }}
                                </td>
                              </tr>
                            </template>



                            <!--                          setup fee row-->
                            <tr v-if="product?.other_info?.manage_setup_fee === 'yes'">
                              <td colspan="2" class="">
                                <span class="text-xs text-system-mid dark:text-gray-300">
                                  {{ product?.other_info.signup_fee_name }}
                                </span>
                              </td>
                              <td class="text-end text-xs text-system-mid dark:text-gray-300 whitespace-nowrap">
                                + {{ formatNumber(product?.other_info?.setup_fee_per_item === 'yes' ? product.other_info.signup_fee * product.quantity : product.other_info.signup_fee) }}
                              </td>
                            </tr>

                            <template v-if="taxSummary.displayMode !== 'simplified'">
                              <template v-if="getSubscriptionSetupFeeTaxRates(product).length">
                                <tr
                                    v-for="(rate, idx) in getSubscriptionSetupFeeTaxRates(product)"
                                    :key="'setup-tax-rate-' + idx"
                                    :class="isSubscriptionSetupFeeInclusive(product) ? 'is-inclusive' : 'is-exclusive'"
                                >
                                  <td colspan="2" class="pb-2">
                                    <span class="fct-tax-badge">{{ translate('Setup fee') }}: {{ formatTaxRateBadge(rate) }}</span>
                                  </td>
                                  <td class="text-end pb-2">
                                    <span class="fct-tax-amount" :class="{'fct-tax-amount--reversed': order.is_reverse_charge_tax_order && (!isSubscriptionSetupFeeInclusive(product) || orderSettings?.reverse_charge_price_mode === 'dynamic')}">
                                      <template v-if="isSubscriptionSetupFeeInclusive(product)">{{ translate('incl.') }} </template>{{ formatNumber(rate.tax_amount) }}
                                    </span>
                                  </td>
                                </tr>
                              </template>
                              <tr
                                  v-else-if="product?.other_info?.signup_fee_tax > 0 && product?.other_info?.manage_setup_fee === 'yes'"
                                  class="text-xs text-system-mid dark:text-gray-300 opacity-70"
                              >
                                <td class="pb-2">
                                  {{ translate('Setup fee tax') }}: <span class="fct-tax-amount" :class="{'fct-tax-amount--reversed': order.is_reverse_charge_tax_order && (!isSubscriptionSetupFeeInclusive(product) || orderSettings?.reverse_charge_price_mode === 'dynamic')}">{{ formatNumber(product.other_info.signup_fee_tax) }}</span>
                                </td>
                              </tr>
                            </template>

                            <tr v-if="isEditingItem">
                              <td colspan="3" >
                                <div class="product-details-action-row">
                                  <a
                                      href="#"
                                      @click.prevent="handleAdjustQuantityModal(product)"
                                  >
                                    {{ translate("Adjust Quantity") }}
                                  </a>
                                  <a
                                      href="#"
                                      @click.prevent="deleteProduct(productIndex, product)"
                                  >
                                    {{ translate("Remove Item") }}
                                  </a>
                                </div>
                              </td>
                            </tr>

                            <tr class="last:hidden">
                              <td colspan="4" class="pt-1 ">
                                <div class="bg-gray-divider dark:bg-dark-400 h-[1px] w-full  mb-1">

                                </div>
                              </td>
                            </tr>

                          </template>

                        </template>

                        </tbody>

                      </table>


                    </div>
                    <!-- .fct-ordered-product-list-wrapper -->
                    <p
                        v-if="order.order_items.length == 0"
                        class="m-0 text-center"
                    >
                      {{ translate("No items found.") }}
                    </p>
                  </div>

                  <!-- The header button stays mounted so the drawer can return focus to it. -->
                  <UserCan permission="orders/manage_statuses">
                    <ShipmentForm
                        v-if="shipmentFormOpen"
                        :order="order"
                        @created="handleShipmentCreated"
                        @unconfirmed="setUnconfirmed($event)"
                        @close="handleShipmentFormClosed"
                    />
                  </UserCan>
                </Card.Body>
              </Card.Container>

              <Shipments
                  v-if="order && order.fulfillment_type === FULFILLMENT_TYPE_PHYSICAL"
                  :order="order"
                  :void-warning="shipmentVoidWarning"
                  @shipment-deleted="handleShipmentChanged"
                  @shipment-updated="handleShipmentChanged"
                  @void-warning="shipmentVoidWarning = $event"
                  @dismiss-void-warning="shipmentVoidWarning = ''"
                  :recheck-notice="shipmentRecheckNotice"
                  @unconfirmed="setUnconfirmed($event)"
                  @label-not-found="shipmentRecheckNotice = $event"
                  @dismiss-recheck-notice="shipmentRecheckNotice = ''"
              />

              <Card.Container class="fct-order-payment-card">
                <Card.Header border_bottom>
                  <template v-slot:title>
                    <h2 class="fct-card-header-title is-small">
                      <span>{{ translate("Payment") }} </span>
                      <Badge :status="order.payment_status" kind="payment" size="small"/>
                    </h2>
                  </template>
                </Card.Header>
                <Card.Body>
                  <table class="fct-table-border fct-table-order-details">
                    <tbody>
                    <tr>
                      <td>{{ translate("Subtotal") }}</td>
                      <td>
                          <span v-if="order.order_items.length > 0"
                          >{{ translateNumber(uniqueItemsCount) }}
                            {{
                              pluralizeTranslate('item', 'items', uniqueItemsCount)
                            }}</span>
                      </td>
                      <td>{{ formatNumber(order.subtotal) }}</td>
                    </tr>
                    <ShippingComponent
                        :order="order"
                        :shippingAttributes="shippingSettings"
                        :shouldEnableEditing="isEditingItem"
                        @update:shipping="updateShipping"
                        :shippingMethodsProps="shippingMethods"
                        :otherShippingMethodsProps="otherShippingMethods"
                    />
                    <template v-if="order.fee_total > 0">
                      <tr v-for="feeItem in feeItems" :key="'fee-' + feeItem.id">
                        <td>{{ feeItem.title }}</td>
                        <td></td>
                        <td>{{ formatNumber(feeItem.subtotal) }}</td>
                      </tr>
                    </template>
                    <Coupon
                        v-if="
                          order.order_items.length > 0 &&
                          (isEditingItem || hasCoupon)
                        "
                        :order="order"
                        :couponsAttributes="coupons"
                        :hasCouponAttributes="hasCoupon"
                        :appliedCouponsAttributes="appliedCoupons"
                        action="edit_order"
                        :shouldManageCoupon="isEditingItem"
                        @update:coupons="updateCoupons"
                        ref="reApplyCouponRef"
                    />
                    <CustomDiscount
                        v-if="!hasCoupon"
                        :order="order"
                        :discountAttributes="discount"
                        :hasCoupon="hasCoupon"
                        :shouldEnableEditing="isEditingItem"
                        @update:custom-discount="updateCustomDiscount"
                    />
                    <tr v-if="!hasCoupon && order.coupon_discount_total > 0">
                      <td>{{ translate("Coupon Discount") }}</td>
                      <td></td>
                      <td>- {{ formatNumber(order.coupon_discount_total) }}</td>
                    </tr>
                    <tr v-if="isEditingItem">
                      <td colspan="3" style="text-align:end; font-style:italic; opacity:0.65; font-size:0.85em;">
                        {{ translate('Tax will be recalculated on save') }}
                      </td>
                    </tr>
                    <tr v-else-if="taxSummary.payableTax > 0 || taxSummary.inclusiveTax > 0 || taxSummary.inclusiveFeeTax > 0 || taxSummary.taxRateLines.length || taxSummary.shippingTax > 0 || (order.is_reverse_charge_tax_order && taxSummary.reversedTaxTotal > 0) || (order.is_reverse_charge_tax_order && taxSummary.reversedShippingTax > 0)">
                      <td colspan="3" class="fct-tax-summary-cell">
                        <template v-if="taxSummary.displayMode === 'simplified' && taxSummary.simpleLine">
                          <div class="fct-tax-simple-line" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                            <span style="display:flex;align-items:center;gap:6px;">
                              <span>{{ taxSummary.simpleLine.label }}</span>
                              <fct-popover v-if="taxSummary.simpleLine.hasDetails" placement="bottom-start" :width="420" trigger="click" :teleported="true" :popper-style="{ padding: '0', maxWidth: '92vw' }">
                                <template #reference>
                                  <a href="javascript:void(0)" class="fct-tax-see-details">{{ translate('See details') }} &#9662;</a>
                                </template>
                                <TaxBreakdownBox
                                    :tax-summary="taxSummary"
                                    :order="order"
                                    :tax-breakdown-should-show="taxBreakdownShouldShow"
                                /><!-- /fct-tax-sum-box (popover) -->
                              </fct-popover>
                            </span>
                            <span>{{ taxSummary.simpleLine.value }}</span>
                          </div>
                        </template>
                        <TaxBreakdownBox
                            v-else
                            :tax-summary="taxSummary"
                            :order="order"
                            :tax-breakdown-should-show="taxBreakdownShouldShow"
                        />
                      </td>
                    </tr>
                    <tr class="total-amount-tr">
                      <td>{{ translate("Total") }}</td>
                      <td></td>
                      <td>
                        {{ formatNumber(order.total_amount - (taxSummary.rcTotalAdjustment || 0)) }}
                      </td>
                    </tr>
                    <tr class="payment-tr">
                      <td>{{ translate("Total Paid") }}</td>
                      <td></td>
                      <td>{{ formatNumber(order?.business_info?.net_total_paid ?? order?.total_paid) }}</td>
                    </tr>
                    <tr class="payment-tr" v-if="order?.total_refund > 0">
                      <td>{{ translate("Total Refund") }}</td>
                      <td></td>
                      <td>- {{ formatNumber(order?.total_refund) }}</td>
                    </tr>
                    <tr
                        class="payment-tr"
                        v-if="(order?.business_info?.net_total_paid ?? order.total_paid) - order?.total_refund != 0"
                    >
                      <td>{{ translate("Net Payment") }}</td>
                      <td></td>
                      <td class="font-semibold">
                        {{ getNetPayment() }}
                      </td>
                    </tr>
                    <tr
                        class="payment-tr"
                        v-if="order.total_amount - order?.total_paid > 0"
                    >
                      <td>{{ translate("Total Due") }}</td>
                      <td></td>
                      <td class="font-semibold">
                        {{ getTotalDue() }}
                      </td>
                    </tr>
                    <tr
                        class="payment-tr total-refund-owed-tr"
                        v-if="order.total_amount - (order?.total_paid  - order?.total_refund)< 0"
                    >
                      <td>
                        <p class="flex flex-end m-0 items-center">
                          <WarnTriangleFilled
                              class="w-6 text-amber-500 me-2"
                          />
                          {{ translate("Total Refund Owed") }}
                        </p>
                      </td>
                      <td></td>
                      <td class="font-semibold">
                        {{ getDueRefund() }}
                      </td>
                    </tr>
                    </tbody>
                  </table>
                </Card.Body>
              </Card.Container>

              <Card.Container
                  v-if="order.transactions && order.transactions.length"
                  class="overflow-hidden"
              >
                <Card.Header
                    :title="translate('Transaction Details')"
                    border_bottom
                    title_size="small"
                >
                  <template #action>
                    <fct-dropdown
                        v-if="order.total_amount - order?.total_paid > 0 && order.status !== 'canceled' && markingOrderAsPaid=== false"
                        trigger="click"
                        class="fct-more-option-wrap"
                        :items="[
                          {command: 'custom-payment-link', label: translate('Custom Payment Link'), tooltip: translate('Due amount is remaining, Get a custom payment link to send to the customer.')},
                          {command: 'mark-order-paid', label: translate('Mark order as paid')},
                          canSendPaymentReminder && {command: 'send-payment-reminder', label: translate('Send Payment Reminder'), disabled: sendingPaymentReminder},
                        ].filter(Boolean)"
                        @command="handleCommand"
                    >
                      <fct-button size="small">
                        {{ translate("Collect Payments") }}
                        <DynamicIcon name="ChevronDown"/>
                      </fct-button>
                      <template #item="{item}">
                        {{ item.label }}
                        <fct-tooltip v-if="item.tooltip" :content="item.tooltip" placement="top">
                          <el-icon>
                            <InfoFilled/>
                          </el-icon>
                        </fct-tooltip>
                      </template>
                    </fct-dropdown>
                  </template>
                </Card.Header>

                <Card.Body class="p-0">
                  <Transaction
                      @reload="reloadOrder()"
                      @triggerRefundModal="triggerRefundModal"
                      :transactions="order.transactions"
                      :order_id="order.id"
                      :order-currency="order.currency"
                  />

                  <TransactionMobile
                      @reload="reloadOrder()"
                      :transactions="order.transactions"
                      :order_id="order.id"
                      :order-currency="order.currency"
                  />
                </Card.Body>
              </Card.Container>

              <!--              mark as paid dialogue-->
              <fct-dialog
                  :title="translate('Mark as paid')"
                  v-model="transactionMedium"
              >
                <div>
                  <fct-select
                      v-if="openCharges.length"
                      v-model="otherData.open_charge"
                      :label="translate('Open payment')"
                      :options="openChargeOptions"
                  />
                  <el-alert
                      v-if="otherData.open_charge === 'separate'"
                      type="warning"
                      :closable="false"
                      :title="translate('The open payment stays. If it is collected later, the order shows overpaid.')"
                  />
                  <template v-if="!confirmCharge">
                    <fct-select
                        v-model="otherData.payment_method"
                        :label="translate('Payment method')"
                        :options="paymentMethodOption.map((method) => ({label: method.name, value: method.value}))"
                    />
                    <fct-input v-model="otherData.vendor_charge_id" :label="translate('Vendor charge id')"/>
                  </template>
                  <fct-input
                      :label="translate('Notes')"
                      :rows="2"
                      type="textarea"
                      :placeholder="
                          translate('Please enter the payment note...')
                        "
                      v-model="otherData.mark_paid_note"
                  />
                </div>

                <template #footer>
                  <fct-button type="primary" @click="markOrderAsPaid" :disabled="markingOrderAsPaid"
                             v-loading="markingOrderAsPaid">
                    {{ translate("Mark Paid") }}
                  </fct-button>
                </template>
              </fct-dialog>

              <Card.Container v-if="order.licenses && canViewLicenses" class="overflow-hidden">
                <Card.Header
                    :title="translate('Licenses')"
                    title_size="small"
                >
                </Card.Header>

                <Card.Body class="px-0 pb-0">
                  <ExtensionComponent
                      v-if="hasLicenseTable"
                      name="license_table"
                      :licenses="order.licenses"
                      :columns="['product']"
                  />
                  <LicensingUnavailable v-else/>
                </Card.Body>
              </Card.Container>

              <DynamicTemplates
                  v-if="order?.id"
                  :key="order.id"
                  filter="single_order_page_main"
                  :widgets-query="{ order_id: order.id }"
                  :data="{ order }"
              />

              <Card.Container class="overflow-hidden mb-0">
                <Card.Header
                    :title="translate('Activity')"
                    border_bottom
                    title_size="small"
                >
                  <!--                  <el-icon-->
                  <!--                      class="cursor-pointer"-->
                  <!--                      @click="showManageActivity = !showManageActivity"-->
                  <!--                  >-->
                  <!--                    <MoreFilled/>-->
                  <!--                  </el-icon>-->
                </Card.Header>

                <Card.Body>
                  <Activity
                      @reload="reloadOrder"
                      :activities="order.activities || []"
                      :showManageActivity="showManageActivity"
                  />
                </Card.Body>
              </Card.Container>
            </div>
            <!-- .fct-single-order-main -->

            <div class="fct-single-order-aside">
              <div class="fct-admin-sidebar">
                <SubscriptionPlan
                    v-for="(subscription, index) in order.subscriptions"
                    :key="subscription.id"
                    :subscription="subscription"
                    :order="order"
                    :index="index"
                    :getOrderUrl="getOrderUrl"
                />

                <OrderCustomerInformation
                    v-if="order.customer"
                    :order="order"
                    :shouldEnableEditing="true"
                    @onOrderUpdated="onBusinessInfoOrderUpdated"
                />

                <CustomFieldAnswers :answers="order.custom_fields" :order-id="order.id"/>

                <notes
                    :orderId="order.id"
                    :note="order.note"
                    :shouldEnableEditing="true"
                />

                <Labels
                    :bind-to-id="order.id"
                    bind-to-type="Order"
                    :selectedLabels="selectedLabels"
                    :shouldEnableEditing="true"
                    @update:update-label="
                    () => {
                      //onChangeLabel
                    }
                  "
                />

                <utm-details
                    v-if="order?.order_operation"
                    :order_operation="order?.order_operation"
                />


              </div>

              <div v-if="order">
                <DynamicTemplates
                    ref="dynamicTemplates"
                    filter="single_order_page"
                    :widgets-query="{
                      'order_uuid': order.uuid,
                      order_id: order.id
                    }"
                    :data="{ order }"
                />
              </div>

              <!-- .fct-admin-sidebar -->
            </div>
            <!-- .fct-single-order-aside -->
          </div>
          <!-- .fct-single-order -->

          <fct-dialog
              v-model="adjustQuantityModal"
              :title="translate('Adjust Quantity')"
              width="35%"
              align-center
              :append-to-body="true"
              class="fct-adjust-quantity-modal"
              @close="
              () => {
                adjustQuantityModal = false;
                adjustItem = {};
                tmpAdjustedItem = {};
              }
            "
          >
            <div class="fct-adjust-quantity-modal-content">
              <div class="title">
                Adjust the quantity for <strong>{{ adjustItem.variation_display_title || adjustItem.title }}</strong>
              </div>
              <div class="fct-form-group">
                <label>{{ translate("Quantity") }}</label>
                <NumberInput
                    :item="adjustItem"
                    @update:value="updateQuantity"
                    v-if="isEditingItem"
                />
              </div>
            </div>

            <template #footer>
              <div class="dialog-footer">
                <fct-button @click="adjustQuantityModal = false" type="info" soft>
                  {{ translate("Cancel") }}
                </fct-button>
                <fct-button
                    type="primary"
                    @click="saveAdjustedProductQuantity(tmpAdjustedItem)"
                >
                  {{ translate("Done") }}
                </fct-button>
              </div>
            </template>
          </fct-dialog>

          <!-- product modal -->
          <AddProductItemModal
              ref="productItemModal"
              :order_id="order_id"
              :searchQueryParent="searchQuery"
              :orderParent="order"
              @update:searchQuery="updateSearchQuery"
          />

          <fct-dialog
              :append-to-body="true"
              width="40%"
              v-model="createProductModal"
              :title="translate('Add New Product')"
          >
            <div v-if="createProductModal">
              <add-product-modal
                  :customModal="'order_modal'"
                  @update:createProductModal="updateProductModal"
                  @process_custom="processCustom"
              />
            </div>
          </fct-dialog>

          <fct-dialog
              :append-to-body="true"
              v-model="showRefundModal"
              :title="translate('Refund Transaction')"
              @close="
              () => {
                changes_made = 0;
                showRefundModal = false;
                fetch();
              }
            "
          >
            <Refund
                v-loading="processing_refund"
                :element-loading-text="translate('Refund initiating on remote...')"
                :order_id="order_id"
                :order="order"
                :showRefundModal="showRefundModal"
                @processing_refund="(state) => (processing_refund = state)"
                :subscription="subscription"
                :is_subscription="isSubscription"
                :subscription_status="subscriptionStatus"
            />
          </fct-dialog>

          <!-- The items never rendered (default slot while loading), so this is the 3-row default. -->
          <fct-skeleton animated v-if="loading"/>

          <fct-dialog
              v-model="nextInvoiceModal"
              :title="translate('Custom payment link')"
          >
            <payment-link
                :order_id="order_id"
                :order="order"
                @reload="fetch"
            ></payment-link>
          </fct-dialog>
        </div>
        <!-- .single-page-body -->
      </template>
    </div>
  </div>
</template>

<script setup>
import {ref} from "vue";
import {FULFILLMENT_TYPE_PHYSICAL, TERMINAL_SHIPPING_STATUSES} from "@/utils/orderConstants";
import AddProductItemModal from "./Modals/AddProductItemModal.vue";
import Refund from "./Modals/Refund.vue";
import {
  ArrowRight,
  InfoFilled,
  MoreFilled,
  WarnTriangleFilled,
} from "@element-plus/icons-vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import AddProductModal from "../Products/AddProductModal.vue";
import SaveBar from "@/Bits/Components/SaveBar.vue";
import * as Card from "@/Bits/Components/Card/Card.js";
import NumberInput from "@/Bits/Components/Inputs/NumberInput.vue";
import PaymentLink from "@/Modules/Orders/Modals/PaymentLink.vue";
import Labels from "@/Modules/Parts/Labels/Label.vue";
import Activity from "@/Modules/Orders/Activity.vue";
import Alert from "@/Bits/Components/Alert.vue";
import DynamicTemplates from "@/Bits/Components/DynamicTemplates/DynamicTemplates.vue";
import ExtensionComponent from "@/Bits/Components/Extension/ExtensionComponent.vue";
import LicensingUnavailable from "@/Modules/Licensing/LicensingUnavailable.vue";
import Permission from "@/utils/permission/Permission";
import {hasExtensionComponent} from "@/utils/extensionComponents";
import SingleOrderLoader from "@/Modules/Orders/Components/SingleOrderLoader.vue";
import NotFound from "@/Pages/NotFound.vue";
import SubscriptionPlan from "@/Modules/Subscriptions/SubscriptionPlan.vue";
import ConvertedTime from "@/Bits/Components/ConvertedTime.vue";
import {pluralizeTranslate} from "@/utils/translator/Translator";

const hasLicenseTable = hasExtensionComponent('license_table');
// License rows are licenses/view data, even on an order the user can open.
const canViewLicenses = Permission.has('licenses/view');
const productItemModal = ref();
const fetchBySearch = () => productItemModal.value.fetchBySearch();

const handleBrowseProduct = () => {
  fetchBySearch();
};
</script>

<script type="text/babel">
import OrderBulkActions from "./_OrderBulkActions.vue";
import Transaction from "./_Transaction.vue";
import Plans from "./_Plans.vue";
import {markRaw, nextTick} from "vue";
import {recalculatePayout, discountLabel} from "@/Bits/cartService";
import {
  getUniqueOrderItemCount
} from "../../Bits/productService";
import Badge from "@/Bits/Components/Badge.vue";
import {Refresh, Promotion} from "@element-plus/icons-vue";
import {ElMessageBox} from "element-plus";
import CopyToClipboard from "@/Bits/Components/CopyToClipboard.vue";
import Notes from "../Parts/Notes/Note.vue";
import Coupon from "./Coupon.vue";
import CustomDiscount from "./CustomDiscount.vue";
import OrderCustomerInformation from "./OrderCustomerInformation.vue";
import ShippingComponent from "./Shipping.vue";
import translate, {translateNumber} from "@/utils/translator/Translator";
import Notify from "@/utils/Notify";
import {restNotFound} from "@/utils/http/restError";
import Asset from "@/utils/support/Asset";
import Alert from "@/Bits/Components/Alert.vue";
import Rest from "@/utils/http/Rest";
import UtmDetails from "@/Modules/Orders/Components/UtmDetails.vue";
import CustomFieldAnswers from "@/Modules/Orders/Components/CustomFieldAnswers.vue";
import TaxBreakdownBox from "@/Modules/Orders/Components/TaxBreakdownBox.vue";
import OrderUpDownIndicator from "@/Bits/Components/OrderUpDownIndicator.vue";
import TransactionMobile from "./_TransactionMobile.vue";
import AppConfig from "@/utils/Config/AppConfig";
import {formatOrderItems, getOrderItemImageUrl} from "@/Bits/common";
import BundleProducts from "@/Bits/Components/BundleProducts.vue";
import CurrencyFormatter from "@/utils/support/CurrencyFormatter";
import Shipments from "@/Modules/Orders/Components/Shipments.vue";
import ShipmentForm from "@/Modules/Orders/Components/ShipmentForm.vue";
import UserCan from "@/Bits/Components/Permission/UserCan.vue";

export default {
  name: "SingleOrder",
  props: ["order_id"],
  components: {
    OrderBulkActions,
    Alert,
    Transaction,
    Plans,
    Badge,
    Refresh,
    ElMessageBox,
    CopyToClipboard,
    Notes,
    Coupon,
    CustomDiscount,
    OrderCustomerInformation,
    ShippingComponent,
    UtmDetails,
    CustomFieldAnswers,
    TaxBreakdownBox,
    OrderUpDownIndicator,
    TransactionMobile,
    BundleProducts,
    Promotion,
    Shipments,
    ShipmentForm,
    UserCan
  },

  provide() {
    return {
      triggerChange: this.triggerChange
    };
  },
  data() {
    return {
      notFound: {
        show: false,
        message: "",
        buttonText: "",
        route: "",
      },
      warningMessage: "",
      shipmentVoidWarning: "",
      shipmentRecheckNotice: "",
      loading: false,
      calculating: false,
      customModal: false,
      processing_refund: false,
      nextInvoiceModal: false,
      cartItems: {},
      discount: {},
      shippingSettings: {},
      customItem: {
        item_name: "",
        item_price: 0,
        quantity: 1,
        is_physical: "yes",
      },
      transactionMedium: false,
      otherData: {
        payment_method: "offline_payment",
        mark_paid_note: "",
        vendor_charge_id: "",
        open_charge: ""
      },
      paymentMethodOption: [
        {name: "Others", value: "others"}
      ],
      timeout: "",
      widgets: [],
      order: false,
      searching: false,
      orderSettings: false,
      orderAddModal: false,
      availableProducts: [],
      selectedProducts: [],
      deletedItems: [],
      searchQuery: "",
      actionableActivities: [],
      isSubscription: false,
      subscriptionStatus: "",
      showManageActivity: false,
      change_order_infos: false,
      change_payment_infos: false,
      changes_made: 0,
      createProductModal: false,
      showRefundModal: false,
      isEditingItem: false,
      shouldDisableEditing: false,
      adjustQuantityModal: false,
      adjustItem: [],
      selectedLabels: [],
      tmpAdjustedItem: {},
      coupons: [],
      appliedCoupons: [],
      hasCoupon: false,
      shippingMethods: [],
      otherShippingMethods: [],
      uniqueItemsCount: 0,
      markingOrderAsPaid: false,
      sendingPaymentReminder: false,
      canSendPaymentReminderFlag: false,
      isMobile: window.innerWidth < 768,
      // Lives in data(), not in <script setup>: the Options-API methods below
      // (enableItemEditing) have to be able to reset it, and a setup ref is not
      // reachable through `this`.
      showShipmentForm: false,
    };
  },
  watch: {
    order: {
      handler(newVal, oldVal) {
        this.changes_made++;
      },
      deep: true,
    },
    order_id: {
      handler(newVal, oldVal) {
        this.changeTitle("Order #" + newVal);
        this.changes_made = 0;
        this.shipmentVoidWarning = "";
        this.fetch();
      },
    },
  },
  computed: {
    openCharges() {
      return (this.order?.transactions || []).filter((transaction) => {
        return transaction.transaction_type === 'charge'
            && ['pending', 'failed'].includes(transaction.status)
            && transaction.vendor_charge_id;
      });
    },
    openChargeOptions() {
      const options = this.openCharges.filter((transaction) => !transaction.subscription_id).map((transaction) => {
        const gateway = this.paymentMethodOption.find((method) => method.value === transaction.payment_method);
        return {
          /* translators: %1$s: payment gateway name, %2$s: gateway payment reference */
          label: translate('Confirm %1$s payment %2$s', gateway?.name || transaction.payment_method, transaction.vendor_charge_id),
          value: String(transaction.id)
        };
      });
      options.push({label: translate('Record a separate payment'), value: 'separate'});
      return options;
    },
    confirmCharge() {
      return this.openCharges.find((transaction) => String(transaction.id) === this.otherData.open_charge) || null;
    },
    parentOrderId() {
      if (!this.order || !this.order.parent_id) {
        return null;
      }

      return this.order.parent_id !== '0'
          ? this.order.parent_id
          : null;
    },
    orderUuid() {
      return (this.order && this.order.uuid) ? this.order.uuid : '';
    },
    orderUuidDisplay() {
      // New uuids are 12 chars; legacy md5 uuids are longer and get
      // truncated to 12 chars with the full value shown on hover.
      return this.orderUuid.length > 12
          ? this.orderUuid.substring(0, 12)
          : this.orderUuid;
    },
    isOrderUuidTruncated() {
      return this.orderUuid.length > 12;
    },
    transactionType() {
      return "charge";
    },
    placeholderImage() {
      return Asset.productPlaceholder();
    },
    canSendPaymentReminder() {
      return this.canSendPaymentReminderFlag;
    },
    feeItems() {
      if (!this.order || !this.order.order_items) return [];
      return this.order.order_items.filter(item => item.payment_type === 'fee');
    },
    hasUnshippedItems() {
      if (!this.order || !Array.isArray(this.order.order_items)) return false;
      return this.order.order_items.some((item) => {
        if (item.fulfillment_type !== FULFILLMENT_TYPE_PHYSICAL) return false;
        return this.itemUnitsLeft(item) - this.itemShippedKept(item) > 0;
      });
    },
    // "delivered" and "unshippable" are statuses the admin set deliberately. The API
    // rejects a shipment against either (ShipmentService::isTerminalShippingStatus),
    // because it would move fulfilled_quantity while the status stayed frozen — so the
    // affordance is not offered for them here.
    canCreateShipment() {
      if (!this.order) return false;
      return this.order.fulfillment_type === FULFILLMENT_TYPE_PHYSICAL
          && !TERMINAL_SHIPPING_STATUSES.includes(this.order.shipping_status)
          && this.hasUnshippedItems
          && !this.isEditingItem;
    },
    // ONE predicate drives both the form and the item list. They used to be
    // separate (`v-show="!showShipmentForm"` vs `v-if="... && !isEditingItem"`),
    // so hitting Edit while the form was open unmounted the form without
    // emitting `close` and left the card body empty.
    shipmentFormOpen() {
      return this.canCreateShipment && this.showShipmentForm;
    },
    taxSummary() {
      const s = this.order.tax_summary || {};
      return {
        inclusiveTax:         s.inclusiveTax || 0,
        exclusiveTax:         s.exclusiveTax || 0,
        taxRateLines:         this.order.display_tax_lines || s.taxRateLines || [],
        feeTaxLines:          s.feeTaxLines || [],
        feeTaxLineRows:       s.feeTaxLineRows || [],
        inclusiveFeeTax:      s.inclusiveFeeTax || 0,
        shippingTax:          s.shippingTax || 0,
        shippingTaxLines:     s.shippingTaxLines || [],
        payableTax:           s.payableTax || 0,
        totalOrderTax:        s.totalOrderTax || 0,
        isShippingInclusive:  s.isShippingInclusive || false,
        reversedTaxTotal:      s.reversedTaxTotal || 0,
        reversedShippingTax:   s.reversedShippingTax || 0,
        rcShippingAdjustment:  s.rcShippingAdjustment || 0,
        rcTotalAdjustment:     s.rcTotalAdjustment || 0,
        showRcShippingRow:     s.showRcShippingRow || false,
        foldedRateLines:       s.foldedRateLines || [],
        includedInPrices:      s.includedInPrices || 0,
        displayMode:           s.displayMode || 'itemized',
        simpleLine:            s.simpleLine || null,
      };
    },
    taxBreakdownShouldShow() {
      const s = this.taxSummary;
      if (s.taxRateLines.length || s.shippingTaxLines.length) {
        return true;
      }
      let count = 0;
      if (s.taxRateLines.length) {
        count += s.taxRateLines.length;
      } else {
        if (s.inclusiveTax > 0) count++;
        if (s.exclusiveTax > 0) count++;
      }
      count += s.feeTaxLineRows.filter(function(r) { return r.tax_amount > 0; }).length;
      if (s.shippingTax > 0) count++;
      if (count >= 2) return true;
      if (count === 0) return false;
      return !(s.payableTax > 0 || s.inclusiveTax > 0 || s.inclusiveFeeTax > 0);
    },
    setupFeeSiblingMap() {
      if (!this.order || !Array.isArray(this.order.order_items)) return {};
      var map = {};
      this.order.order_items.forEach(function(i) {
        if (i.payment_type !== 'signup_fee') return;
        if (i.line_meta && i.line_meta.parent_item_id) {
          map[i.line_meta.parent_item_id] = i;
        }
        if (i.object_id && !map['obj_' + i.object_id]) {
          map['obj_' + i.object_id] = i;
        }
      });
      return map;
    },
  },
  methods: {
    confirmSendPaymentReminder() {
      ElMessageBox.confirm(
          translate('Are you sure you want to send a payment reminder email for this order?'),
          translate('Send Payment Reminder'),
          {
            type: "info",
            icon: markRaw(Promotion),
            cancelButtonText: translate("Cancel"),
            confirmButtonText: translate("Send Now"),
            beforeClose: async (action, instance, done) => {
              if (action === "confirm") {
                try {
                  instance.confirmButtonLoading = true;
                  this.sendingPaymentReminder = true;
                  const response = await this.$post('email-notification/send-manual-reminder', {
                    event: 'renewal_reminder_overdue',
                    entity_id: this.order.id
                  });
                  Notify.success(response.message || translate("Payment reminder sent successfully"));
                } catch (e) {
                  Notify.error(e.data?.message || translate("Failed to send payment reminder"));
                } finally {
                  instance.confirmButtonLoading = false;
                  this.sendingPaymentReminder = false;
                  done();
                }
              } else done();
            }
          }
      );
    },
    triggerChange() {
      this.changes_made = 1;
    },
    handleResize() {
      this.isMobile = window.innerWidth < 768;
    },
    formatNumber(amount, withCurrency = true, hideEmpty = false) {
      return this.formatNumberForOrder(amount, this.order, withCurrency, hideEmpty);
    },
    getDueRefund() {
      return this.formatNumber(
          Math.abs(
              parseFloat(this.order.total_amount - this.order?.total_paid) +
              parseFloat(this.order.total_refund)
          )
      );
    },
    triggerRefundModal() {
      this.showRefundModal = true;
    },
    getNetPayment() {
      const totalPaid = this.order?.business_info?.net_total_paid ?? this.order.total_paid;
      return this.formatNumber(
          totalPaid - this.order?.total_refund
      );
    },
    getTotalDue() {
      return this.formatNumber(
          Math.abs(this.order.total_amount - this.order?.total_paid)
      );
    },
    markOrderAsPaid() {
      if (this.markingOrderAsPaid) {
        return;
      }
      this.markingOrderAsPaid = true;
      const {open_charge, ...payload} = this.otherData;
      if (this.confirmCharge) {
        payload.mark_paid_as = 'confirm';
        payload.transaction_id = this.confirmCharge.id;
        payload.payment_method = this.confirmCharge.payment_method;
        payload.vendor_charge_id = this.confirmCharge.vendor_charge_id;
      } else if (this.openCharges.length && open_charge === 'separate') {
        payload.mark_paid_as = 'separate';
      }

      Rest.post("orders/" + this.order_id + "/mark-as-paid", {
        ...payload,
        transaction_type: this.transactionType,
      })
          .then((response) => {
            this.markingOrderAsPaid = false;
            this.transactionMedium = false;
            this.otherData.open_charge = '';
            Notify.success(response.message);
            this.fetch();
          })
          .catch((errors) => {
            this.markingOrderAsPaid = false;
            if (errors.status_code == '422') {
              Notify.validationErrors(errors);
            } else {
              Notify.error(errors.data?.message);
            }
            this.transactionMedium = false;
            this.otherData.open_charge = '';
            this.fetch();
          });
    },
    handleCommand(command) {
      if (command === "custom-payment-link") {
        this.nextInvoiceModal = true;
      } else if (command === "send-payment-reminder") {
        this.confirmSendPaymentReminder();
      } else {
        this.transactionMedium = true;
      }
    },
    // Check for 'adjustment' item and skip subscription item if 'adjustment' item exists
    shouldSkipAdjustmentItem(item) {

      // Flag to track if an 'adjustment' item exists
      const hasSubscriptionItem = this.order.order_items.some(
          (i) => i.payment_type === "subscription"
      );

      // If the current item is 'subscription' item and 'adjustment' item also exists, then skip it
      if (hasSubscriptionItem && item.payment_type === "adjustment") {
        return false;
      }

      // Otherwise, display the item
      return true;
    },
    handleAdjustQuantityModal(product) {
      this.adjustItem = {};
      this.adjustQuantityModal = true;
      this.adjustItem = product;
    },
    getImageUrl(product) {
      return getOrderItemImageUrl(product, this.placeholderImage);
    },
    fulfilledLabel(product) {
      /* translators: %1$s: quantity already fulfilled, %2$s: total quantity ordered */
      return translate('Fulfilled: %1$s/%2$s', this.itemShippedKept(product), this.itemUnitsLeft(product));
    },
    itemUnitsLeft(product) {
      return Math.max(0, parseInt(product.quantity || 0) - this.itemUnitsRefunded(product));
    },
    // Mirrors OrderItem::shippedUnitsKept().
    itemShippedKept(product) {
      const shippedRefunded = Number(product.line_meta?.refunded_shipped_quantity) || 0;
      return Math.min(Math.max(0, (Number(product.fulfilled_quantity) || 0) - shippedRefunded), this.itemUnitsLeft(product));
    },
    getClass(product) {
      let thumbnail = null;
      if (product.featured_media != null) {
        thumbnail = this.getImageUrl(product);
      }
      return {
        "w-full": true,
        "border border-solid border-gray-divider rounded":
            thumbnail && thumbnail !== null && thumbnail !== undefined,
      };
    },
    shouldShowRefund() {
      if (!this.order) {
        return false;
      }

      if (this.order.config?.upgraded_to) {
        return false;
      }
      // Refundable as long as the order isn't fully refunded/pending and a paid balance remains
      // (e.g. only shipping left after every item was refunded). Compared in cents, no truncation.
      const refundable = parseInt(this.order.total_paid || 0) - parseInt(this.order.total_refund || 0);
      return (
          this.order.payment_status !== "refunded" &&
          this.order.payment_status !== "pending" &&
          refundable > 0
      );
    },
    enableItemEditing() {
      this.isEditingItem = true;
      // Editing and the shipment form can't share the card body — drop the form
      // so re-opening it later starts from a clean state.
      this.showShipmentForm = false;
      this.fetchShippingMethods();
    },
    disableItemEditing() {
      this.isEditingItem = false;
    },

    handlePaymentActions(action) {
      this.changes_made = 0;
      if (action === "refund") {
        this.showRefundModal = true;
      } else if (action === "create_next_invoice") {
        this.nextInvoiceModal = true;
      }
    },

    // `fetch()` replaces `this.order` wholesale (shipments included, they are
    // eager-loaded), so there is nothing to patch in optimistically here.
    handleShipmentCreated() {
      // fetch() swaps the page for its loader, unmounting the drawer before it emits close.
      this.showShipmentForm = false;
      this.fetch();
    },
    // Deleting a shipment, or changing one's status, can both move the order's
    // derived shipping_status — refetch rather than trying to re-derive it here.
    handleShipmentChanged() {
      this.fetch();
    },
    // Server data, not an edit: undo the deep watcher's bump so the Update bar stays put.
    setUnconfirmed(list) {
      const made = this.changes_made;
      this.order.unconfirmed_shipments = list;
      nextTick(() => {
        this.changes_made = made;
      });
    },
    // No refetch while the drawer is open: it would unmount it.
    handleShipmentFormClosed(stale) {
      this.showShipmentForm = false;
      if (stale) {
        this.fetch();
      }
    },

    getOrderUrl(parentId) {
      const url =
          AppConfig.get('dashboard_url') +
          "/orders/" +
          parentId +
          "/view";
      window.location = url;
      // return window.location.reload();
    },
    resetUnsaved() {
      this.changes_made = 0;
      // Queued deletions are unsaved too; a later save must not delete restored items.
      this.deletedItems = [];
      // jQuery('.fct-save-wrap').removeClass('fc_unsaved');
    },
    updateCustomModal(val) {
      this.customModal = val;
    },
    updateProductModal(val) {
      this.createProductModal = val;
    },
    updateSearchQuery(val) {
      this.searchQuery = val;
      this.calculateLine();
    },
    updateQuantity(quantity, updatedStock, item) {
      this.tmpAdjustedItem = {
        quantity: quantity,
        updatedStock: updatedStock,
        item: item,
      };
    },
    saveAdjustedProductQuantity(tmpAdjustedItem) {
      this.adjustQuantityModal = false;
      if (Object.keys(tmpAdjustedItem).length > 0) {
        if (parseInt(tmpAdjustedItem.updatedStock) < 0) {
          /* translators: %s is the available stock */
          Notify.error(translate('You have exceeded the stock limit! Current stock is : %s', tmpAdjustedItem.updatedStock));
        } else {
          tmpAdjustedItem.item.quantity = tmpAdjustedItem.quantity;
        }
        tmpAdjustedItem.item.updated_stock = tmpAdjustedItem.updatedStock;
        this.calculateLine();
      }
    },
    calculateLine() {
      if (this.hasCoupon) {
        return this.$refs.reApplyCouponRef.reApplyCoupon();
      }
      return recalculatePayout(this.order, this.hasCoupon);
    },
    deleteProduct(index, product) {
      /**
       * If product id is not there then its not saved in database, so we do not need to update the database.
       */
      if (product.id) {
        this.deletedItems.push(product.id);
      }

      this.order.order_items.splice(index, 1);
      this.calculateLine();
    },
    processCustom(customItem) {
      customItem.order_id = this.order_id;
      this.order.order_items.unshift(customItem);
      this.customModal = false;
      this.calculateLine();

      //save custom items
      /*this.$post('orders/' + this.order_id + '/create-custom', {
                      product: customItem,
                  })
                      .then(product => {
                          this.order.order_items.unshift(product);
                          this.customModal = false;
                          this.calculateLine();
                      })
                      .catch((errors) => {
                          this.handleError(errors);
                      })
                      .finally(() => {
                          this.loading = false;
                      });*/
    },
    update() {
      this.loading = true;

      const orderData = {...this.order};
      delete orderData["customer"];
      delete orderData["note"];

      orderData['metaValue'] = this.$refs['dynamicTemplates']?.getFormStates() || {};


      const updatePayload = {
        ...orderData,
        deletedItems: this.deletedItems,
        discount: this.discount,
        shipping: this.shippingSettings,
      };

      Rest.post("orders/" + this.order_id, updatePayload)
          .then((response) => {
            Notify.success(response.message);
            this.fetch();
          })
          .catch((errors) => {
            if (errors.status_code == '422') {
              Notify.validationErrors(errors);
            } else {
              Notify.error(errors.data?.message);
            }
          })
          .finally(() => {
            this.loading = false;
          });
    },
    fetch() {
      this.notFound.show = false;
      this.loading = true;
      Rest.get("orders/" + this.order_id, {
        with: ["widgets"], //.....
      })
          .then((response) => {
            this.coupons = response.order.applied_coupons || [];
            this.hasCoupon = this.coupons.length > 0 ? true : false;
            this.appliedCoupons = this.coupons.map((obj) => obj.coupon_id);
            this.order = response.order;
            this.order.order_items = this.formatOrderItems(response.order.order_items);
            if (response.checkout_shipping) {
              this.order.checkout_shipping = response.checkout_shipping;
            }
            this.canSendPaymentReminderFlag = !!response.can_send_payment_reminder;

            this.isSubscription =
                this.order?.subscriptions && this.order.subscriptions.length > 0;
            if (this.isSubscription) {
              this.subscriptionStatus = this.order.subscriptions[0]?.status;
            }
            this.shouldDisableEditing =
                ["completed", "archived", "canceled"].includes(this.order.status) ||
                this.isSubscription || this.order.payment_status === "paid";

            if (
                ["completed", "archived", "canceled"].includes(this.order.status)
            ) {
              /* translators: %s is the order status */
              this.warningMessage = translate(
                  "Order cannot be edited once it is %s",
                  this.order.status
              );
            }
            if (this.order.payment_status === "paid") {
              this.warningMessage = translate(
                  "Order cannot be edited once paid."
              );
            }
            if (this.isSubscription) {
              this.warningMessage = translate(
                  "Subscription Order cannot be edited."
              );
            }

            this.orderSettings = response.order_settings;
            this.widgets = response.widgets;
            this.selectedProducts = this.availableProducts = [];
            this.discount.value = response.discount_meta?.value || 0;
            this.discount.reason = response.discount_meta?.reason || "";
            this.discount.type = response.discount_meta?.type || "amount";
            this.selectedLabels = response.selected_labels || [];
            this.uniqueItemsCount = getUniqueOrderItemCount(response.order);

            if (response.shipping_meta && response.shipping_meta.type) {
              this.shippingSettings = response.shipping_meta;
            } else if (response.checkout_shipping && response.checkout_shipping.method_id) {
              this.shippingSettings = { id: response.checkout_shipping.method_id };
            }


            discountLabel(this.discount);

            // Find the subscription item
            const subscriptionItem = this.order.order_items.find(
                (item) => item.payment_type === "subscription"
            );

            this.order.order_items = this.order.order_items.map((item) => {
              return {
                ...item,
                quantity: Number(item.quantity), // Convert quantity to numbers
                updated_stock:
                    parseInt(item?.available || item?.variants?.available) +
                    parseInt(item.quantity),
              };
            });

            this.resetUnsaved();
            this.renderActionables();
            this.disableItemEditing();

            //This is important
            nextTick(() => {
              this.changes_made = 0;
            });
          })
          .catch((errors) => {
            const notFound = restNotFound(errors);
            if (notFound) {
              this.notFound = {show: true, ...notFound};
            } else {
              if (errors.status_code == '422') {
                Notify.validationErrors(errors);
              } else {
                Notify.error(errors.data?.message);
              }
            }
          })
          .finally(() => {
            this.loading = false;
            if (
                ["completed", "archived", "canceled"].includes(this.order.status) ||
                ["unshippable"].includes(this.order.shipping_status)
            ) {
              this.disableItemEditing();
            }
          });
    },
    updateCustomDiscount(discount) {
      this.discount = discount;
      this.changes_made++;
    },
    updateCoupons(coupons, appliedCoupons, hasCoupon) {
      this.coupons = coupons;
      this.appliedCoupons = appliedCoupons;
      this.hasCoupon = hasCoupon;
    },
    updateShipping(orderItems, shippingTotal, shippingMethod) {
      if (shippingMethod && shippingMethod.id) {
        this.shippingSettings = shippingMethod;
      }
      this.changes_made++;
    },

    reloadOrder() {
      this.changes_made = 0;
      return window.location.reload();
    },
    addProduct() {
      this.createProductModal = !this.createProductModal;
    },
    clearActivityAction(activity) {
      Rest.put("activity/" + activity.id + "/mark-read", {
        id: activity.id,
        status: "read",
      })
          .then((res) => {
            this.actionableActivities = this.actionableActivities.filter(
                (act) => act.id !== activity.id
            );
            this.handleSuccess(res?.message);
          })
          .catch((errors) => {
            if (errors.status_code == '422') {
              Notify.validationErrors(errors);
            } else {
              Notify.error(errors.data?.message);
            }
          });
    },
    renderActionables() {
      let activities = this?.order?.activities;
      const filterableStatus = ["warning", "error"];
      this.actionableActivities = activities?.filter(
          (activity) =>
              activity?.read_status === "unread" &&
              filterableStatus.includes(activity?.status)
      );
    },
    getCustomerTotalOrders(purchase_count) {
      return purchase_count > 0
          ? purchase_count +
          " " +
          (purchase_count == 1 ? this.$t("order") : this.$t("orders"))
          : this.$t("No orders");
    },
    onChangeLabel(selectedLabels) {
      this.selectedLabels = selectedLabels;
      this.changes_made++;
    },
    saveNoteModal(note) {
      this.order.note = note;
    },
    hasSubscriptionProduct(items, payment_type) {
      const subscriptionProducts = items.filter((item) => {
        if (
            item.variants &&
            item.variants.other_info &&
            item.variants.other_info.payment_type === payment_type
        ) {
          return true;
        } else if (item.payment_type && item.payment_type === payment_type) {
          return true;
        }
        return false;
      });

      return subscriptionProducts.length > 0;
    },
    fetchShippingMethods() {
      const filteredOrderItems = [];
      if (this.order.order_items.length > 0) {
        this.order.order_items.forEach((item) => {
          filteredOrderItems.push({
            id: item.object_id,
            quantity: item.quantity,
            unit_price: item.unit_price,
            discount_total: item.discount_total
          });
        });
      }

      Rest.get('orders/shipping_methods', {
        country_code: this.order.customer.country,
        order_items: filteredOrderItems
      }).then(response => {
        this.shippingMethods = response.shipping_methods;
        this.otherShippingMethods = response.other_shipping_methods;
      }).finally(() => {

      });
    },
    formatOrderItems,
    getProductRowSpan(product) {
      var count = 1;

      var itemTaxRates = this.getItemTaxRates(product);
      if (itemTaxRates.length > 0) {
        count += itemTaxRates.length;
      } else if (product.tax_amount > 0) {
        count += 1;
      }

      if (product.other_info && product.other_info.manage_setup_fee === 'yes') {
        count += 1;
      }

      var setupFeeTaxRates = this.getSubscriptionSetupFeeTaxRates(product);
      if (setupFeeTaxRates.length > 0) {
        count += setupFeeTaxRates.length;
      } else if (
          product.other_info &&
          product.other_info.signup_fee_tax > 0 &&
          product.other_info.manage_setup_fee === 'yes'
      ) {
        count += 1;
      }

      if (this.isEditingItem) {
        count += 1;
      }

      return count;
    },
    getItemTaxRates(product) {
      var rates = product.line_meta && product.line_meta.tax_config
          ? product.line_meta.tax_config.rates
          : null;
      if (!Array.isArray(rates)) return [];
      return rates.filter(function (r) {
        return r.tax_amount > 0;
      });
    },
    getSetupFeeSibling(product) {
      return this.setupFeeSiblingMap[product.id] || this.setupFeeSiblingMap['obj_' + product.object_id] || null;
    },
    getSubscriptionSetupFeeTaxRates(product) {
      var sibling = this.getSetupFeeSibling(product);
      if (!sibling) return [];
      var rates = (sibling.line_meta && sibling.line_meta.tax_config && Array.isArray(sibling.line_meta.tax_config.rates))
          ? sibling.line_meta.tax_config.rates
          : (sibling.line_meta && Array.isArray(sibling.line_meta.rates) ? sibling.line_meta.rates : null);
      if (!Array.isArray(rates)) return [];
      return rates.filter(function (r) {
        return r.tax_amount > 0;
      });
    },
    isSubscriptionSetupFeeInclusive(product) {
      var sibling = this.getSetupFeeSibling(product);
      if (!sibling || !sibling.line_meta) return false;
      var meta = (sibling.line_meta.tax_config && typeof sibling.line_meta.tax_config === 'object')
          ? sibling.line_meta.tax_config
          : sibling.line_meta;
      return !!meta.inclusive;
    },
    getItemDisplayLineTotal(product) {
      const lineTotal = parseInt(product.line_total || 0);
      if (this.itemTaxInLineTotal(product) && !this.itemTaxInclusive(product)) {
        return Math.max(0, lineTotal - parseInt(product.tax_amount || 0));
      }
      return Math.max(0, lineTotal);
    },
    itemUnitsRefunded(product) {
      return Math.min(parseInt(product.quantity || 0), parseInt(product.line_meta?.refunded_quantity || 0));
    },
    itemRefunded(product) {
      return parseInt(product.refund_total || 0) > 0;
    },
    itemStruckTotal(product) {
      return product.coupon_discount > 0 ? product.subtotal : this.getItemDisplayLineTotal(product);
    },
    itemTaxInclusive(product) {
      const inclusive = product.line_meta?.tax_config?.inclusive;
      if (inclusive !== undefined && inclusive !== null) {
        return inclusive === true || inclusive === 'true' || inclusive === 1 || inclusive === '1';
      }
      const inclusion = product.other_info?.tax_inclusion;
      if (inclusion === 'included' || inclusion === 'excluded') {
        return inclusion === 'included';
      }
      return parseInt(this.order.tax_behavior) === 2;
    },
    itemTaxInLineTotal(product) {
      const inclusive = product.line_meta?.tax_config?.inclusive;
      const inclusion = product.other_info?.tax_inclusion;
      if (this.order.type !== 'renewal' || (inclusive !== undefined && inclusive !== null) || inclusion === 'included' || inclusion === 'excluded') {
        return false;
      }
      // Renewal lines store line_total with the tax already in it and no tax_config
      const tax = parseInt(product.tax_amount || 0);
      return tax > 0 && parseInt(product.line_total || 0) === parseInt(product.subtotal || 0) - parseInt(product.discount_total || 0) + tax;
    },
    itemFullyRefunded(product) {
      if (!this.itemRefunded(product)) {
        return false;
      }
      return this.itemUnitsRefunded(product) >= parseInt(product.quantity || 0) || this.itemTotalLeft(product) === 0;
    },
    itemPartlyRefunded(product) {
      return this.itemRefunded(product) && !this.itemFullyRefunded(product);
    },
    itemTaxLeft(product, taxAmount) {
      const charged = this.itemCharged(product);
      const refunded = Math.min(parseInt(product.refund_total || 0), charged);
      if (!charged) {
        return parseInt(taxAmount || 0);
      }
      return Math.max(0, Math.round(parseInt(taxAmount || 0) * (charged - refunded) / charged));
    },
    itemRateTaxLeft(product, idx) {
      const rates = this.getItemTaxRates(product);
      if (idx < rates.length - 1) {
        return this.itemTaxLeft(product, rates[idx].tax_amount);
      }
      const others = rates.slice(0, -1).reduce((sum, rate) => sum + this.itemTaxLeft(product, rate.tax_amount), 0);
      return Math.max(0, this.itemTaxLeft(product, product.tax_amount) - others);
    },
    itemCharged(product) {
      return this.getItemDisplayLineTotal(product) + (this.itemTaxInclusive(product) ? 0 : parseInt(product.tax_amount || 0));
    },
    itemTotalLeft(product) {
      const lineTotal = this.getItemDisplayLineTotal(product);
      const charged = this.itemCharged(product);
      const refunded = Math.min(parseInt(product.refund_total || 0), charged);
      if (!refunded || !charged) {
        return lineTotal;
      }
      // refund_total includes tax added on top; take only the line's pre-tax share
      return Math.max(0, Math.round(lineTotal - refunded * lineTotal / charged));
    },
    itemRefundedWithoutUnits(product) {
      const quantity = parseInt(product.quantity || 0);
      const unitsLeft = quantity - this.itemUnitsRefunded(product);
      if (!this.itemRefunded(product) || !quantity || unitsLeft <= 0) {
        return false;
      }
      // item refunds round each unit (to a whole unit in zero-decimal currencies)
      const wholeUnits = AppConfig.get('currency_decimals', {})[String(this.order.currency || '').toUpperCase()] === 0;
      const tolerance = Math.ceil(this.itemUnitsRefunded(product) * (wholeUnits ? 100 : 1) / 2) + 1;
      return this.itemTotalLeft(product) < Math.round(this.getItemDisplayLineTotal(product) * unitsLeft / quantity) - tolerance;
    },
    shouldShowUnitPriceRoundingTooltip(product) {
      var quantity = parseInt(product.quantity || 1);
      var unitPrice = parseInt(product.unit_price || 0);
      var lineTotal = this.getItemDisplayLineTotal(product);
      if (quantity < 2 || unitPrice <= 0 || lineTotal <= 0) {
        return false;
      }
      var diff = Math.abs(unitPrice * quantity - lineTotal);
      return diff > 0 && diff <= quantity;
    },
    formatTaxRateBadge(rate) {
      return (rate.label || translate('Tax')) + ' (' + rate.rate_percent + '%)';
    },
    onBusinessInfoOrderUpdated(updatedOrder) {
      if (!updatedOrder) return;
      // Merge only the fields the server recomputes (business info save + address
      // change → tax recalc). Covers the tax summary box, per-rate item pills, the
      // order totals and the payment/due status (a recalc can flip paid →
      // partially_paid), so the UI updates without a full page reload.
      const merged = {
        business_info: updatedOrder.business_info,
        is_reverse_charge_tax_order: updatedOrder.is_reverse_charge_tax_order,
        customer_tax_number: updatedOrder.customer_tax_number,
        is_b2b_order: updatedOrder.is_b2b_order,
        tax_total: updatedOrder.tax_total,
        shipping_tax: updatedOrder.shipping_tax,
        tax_behavior: updatedOrder.tax_behavior,
        total_amount: updatedOrder.total_amount,
        total_paid: updatedOrder.total_paid,
        payment_status: updatedOrder.payment_status,
        tax_summary: updatedOrder.tax_summary,
        display_tax_lines: updatedOrder.display_tax_lines,
        display_shipping_tax_lines: updatedOrder.display_shipping_tax_lines,
      };
      // Drop keys the server didn't send so we never overwrite live values with undefined.
      Object.keys(merged).forEach((key) => {
        if (merged[key] === undefined) delete merged[key];
      });
      this.order = Object.assign({}, this.order, merged);
    },
  },
  mounted() {
    this.changeTitle("Order #" + this.order_id);
    this.fetch();
    window.onbeforeunload = () => {
      if (this.changes_made > 1) {
        return true;
      }
    };

    const paymentMethods = (AppConfig.get('payment_routes') ?? []).filter(
        method => !method?.upcoming
    );
    paymentMethods.forEach(method => {
      this.paymentMethodOption.unshift({
        name: method?.meta?.title,
        value: method?.path,
      });
    })

    window.addEventListener("resize", this.handleResize);
  },
  beforeUnmount() {
    window.removeEventListener("resize", this.handleResize);
  },
};
</script>
