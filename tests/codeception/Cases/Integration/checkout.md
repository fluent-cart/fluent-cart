# Checkout

## Model: Cart

### Schema & Attributes
- [x] 1. Primary key is `cart_hash` (non-incrementing string), table is `fct_carts`
- [x] 2. Auto-generates `cart_hash` as MD5 hash on creating event when none is set
- [x] 3. Has fillable attributes: customer_id, user_id, order_id, cart_hash, checkout_data, cart_data, utm_data, coupons, first_name, last_name, email, stage, cart_group, user_agent, ip_address, completed_at, deleted_at
- [x] 4. Hidden attributes: order_id, customer_id, user_id — not included in JSON serialization

### JSON Accessors
- [x] 5. `cart_data` attribute round-trips through JSON — setting an array encodes to JSON string, getting decodes back to array (with bundle children loaded via Helper::loadBundleChild)
- [x] 6. `checkout_data` attribute round-trips through JSON — returns empty array when null or invalid JSON
- [x] 7. `coupons` attribute round-trips through JSON — returns empty array when null, non-array, or invalid JSON
- [x] 8. `utm_data` attribute round-trips through JSON — returns empty array when null

### Relationships
- [x] 9. Cart belongsTo Customer via `customer_id` — returns Customer instance
- [x] 10. Cart belongsTo Order via `order_id` — returns Order instance

### Scope
- [x] 11. `scopeStageNotCompleted()` filters out carts where stage='completed'

### Cart Item Operations
- [x] 12. `addItem()` appends item to cart_data array, saves, fires `fluent_cart/cart/item_added` and `fluent_cart/cart/cart_data_items_updated` actions
- [x] 13. `addItem()` with `$replacingIndex` replaces the item at that index instead of appending
- [x] 14. `addItem()` re-validates coupons after adding
- [x] 15. `addItem()` returns WP_Error when cart is locked
- [x] 16. `removeItem()` removes item matching `$variationId` from cart_data, re-indexes array, saves
- [x] 17. `removeItem()` fires `fluent_cart/cart/item_removed` action when `$triggerEvent=true`
- [x] 18. `removeItem()` returns WP_Error when cart is locked
- [x] 19. `removeItem()` returns cart unchanged if item not found in cart_data

### addByVariation
- [x] 20. `addByVariation()` with valid ProductVariation and quantity=1 generates cart item via CartHelper::generateCartItemFromVariation and adds to cart
- [x] 21. `addByVariation()` with quantity=0 removes the item from cart instead of adding
- [x] 22. `addByVariation()` with existing item in cart increments quantity (when not `by_input`)
- [x] 23. `addByVariation()` with existing item and `by_input=true` replaces quantity instead of incrementing
- [x] 24. `addByVariation()` with `will_validate=true` calls `$variation->canPurchase($quantity)` — returns WP_Error if stock insufficient
- [x] 25. `addByVariation()` with `will_validate=true` returns WP_Error if cart is locked
- [ ] 26. `addByVariation()` with negative quantity after adjustment removes the item
- [ ] 27. `addByVariation()` preserves promotional price (`other_info.promotion_id` or `other_info.is_price_locked=yes`) from previous cart item

### addByCustom
- [x] 28. `addByCustom()` normalizes fields via CartHelper::normalizeCustomFields and adds item to cart
- [x] 29. `addByCustom()` with quantity=0 removes the item
- [x] 30. `addByCustom()` with missing required fields (id, object_id, post_id, post_title, price, unit_price, payment_type) silently removes the item
- [x] 31. `addByCustom()` with `payment_type=subscription` returns WP_Error — subscriptions must use direct checkout
- [ ] 32. `addByCustom()` with existing item replaces it at the same index

### Coupon Operations
- [x] 33. `applyCoupon()` with valid coupon code applies discount to cart items, stores per-coupon discounts in checkout_data, saves, fires `fluent_cart/cart/cart_data_items_updated`
- [x] 34. `applyCoupon()` returns WP_Error when cart is locked
- [x] 35. `applyCoupon()` with invalid coupon code returns WP_Error from DiscountService
- [ ] 36. `removeCoupon()` removes specified coupon codes from cart, revalidates remaining coupons, saves
- [x] 37. `removeCoupon()` returns WP_Error when cart is locked
- [x] 38. `reValidateCoupons()` recalculates all coupon discounts, fires `fluent_cart/checkout/cart_amount_updated`
- [ ] 39. `reValidateCoupons()` fires `fluent_cart/cart/cart_data_items_updated` when discount total changes
- [x] 40. `reValidateCoupons()` with no coupons on cart returns cart unchanged

### Fee System
- [x] 41. `addFee()` with valid fee (key, label, amount>0) persists fee to checkout_data.fees and saves
- [x] 42. `addFee()` with same source:key composite replaces existing fee instead of duplicating
- [x] 43. `addFee()` returns false when key, label, or amount is missing
- [x] 44. `addFee()` returns false when amount is <= 0
- [ ] 45. `addFee()` sanitizes key and label (sanitize_key, sanitize_text_field)
- [x] 46. `removeFee()` by key removes all fees with that key, returns true
- [x] 47. `removeFee()` by key + source removes only the matching fee
- [x] 48. `removeFee()` returns false when no matching fee found
- [x] 49. `removeFeesBySource()` removes all fees from specified source
- [x] 50. `getFeeTotal()` returns sum of all fee amounts in cents
- [x] 51. `getFees()` returns validated fees from checkout_data.fees merged with `fluent_cart/cart/fees` filter
- [x] 52. `getFees()` skips filter for locked carts — returns only stored fees
- [x] 53. `getFees()` skips filter for renewal carts (checkout_data.renew_data.is_renewal=yes)
- [x] 54. `getFees()` caches result per request — second call returns same array without re-evaluating
- [x] 55. `clearFeeCache()` resets cached fees so next getFees() re-evaluates
- [x] 56. `buildFeeCartItem()` static method returns cart-data-compatible line item with payment_type=fee, is_fee=true, fulfillment_type=digital

### Totals
- [x] 57. `getEstimatedTotal()` sums onetime + subscription item totals (via OrderService::getItemsAmountTotal), adds shipping and fees
- [x] 58. `getEstimatedTotal()` clamps result to minimum 0 (no negative totals)
- [x] 59. `getEstimatedTotal()` fires `fluent_cart/cart/before_totals_calculation` and `fluent_cart/cart/after_totals_calculation` actions
- [ ] 60. `getEstimatedTotal()` applies `fluent_cart/cart/item_dynamic_discount` filter on cart_data before calculation
- [ ] 61. `getEstimatedTotal()` has recursion guard — hooks calling getEstimatedTotal() get raw calculation without hooks
- [x] 62. `getEstimatedRecurringTotal()` sums only subscription items' (subtotal - recurring_discounts.amount)
- [x] 63. `getEstimatedRecurringTotal()` returns 0 when cart has no subscription items
- [x] 64. `getItemsSubtotal()` returns sum of item subtotals (before discounts) for both onetime and subscription items

### State Checks
- [x] 65. `isLocked()` returns true only when checkout_data.is_locked='yes' AND order_id is set
- [x] 66. `isLocked()` returns false when is_locked='yes' but order_id is null
- [x] 67. `hasSubscription()` returns true when any cart item has other_info.payment_type=subscription
- [x] 68. `hasSubscription()` returns false when cart has only onetime items
- [x] 69. `requireShipping()` returns true when any cart item has fulfillment_type=physical
- [x] 70. `requireShipping()` returns false when all items are digital
- [x] 71. `isZeroPayment()` returns true when estimated total is 0 and cart has no subscriptions
- [x] 72. `isZeroPayment()` returns false when estimated total is 0 but cart has subscriptions

### Address Methods
- [x] 73. `getBillingAddress()` extracts billing fields from checkout_data.form_data (full_name, company, address_1, address_2, city, state, postcode, country)
- [x] 74. `getShippingAddress()` returns shipping fields when `isShipToDifferent()` is true
- [x] 75. `getShippingAddress()` falls back to billing address when `isShipToDifferent()` is false
- [x] 76. `isShipToDifferent()` returns true when checkout_data.form_data.ship_to_different='yes'

### Cart Lookup
- [x] 77. `guessCustomer()` resolves customer by customer_id first, then user_id, then email
- [x] 78. `guessCustomer()` returns null when no matching customer found
- [x] 79. `findExistingItemAndIndex()` finds item by object_id and returns [index, item] tuple
- [x] 80. `findExistingItemAndIndex()` with extraArgs matches additional item properties
- [x] 81. `findExistingItemAndIndex()` returns null when no match found

### Discount Lines
- [x] 82. `getDiscountLines()` with single coupon returns map with code, type, discount amount from sum of cart item coupon_discount values
- [ ] 83. `getDiscountLines()` with multiple coupons returns per-coupon amounts from checkout_data.__per_coupon_discounts
- [x] 84. `getDiscountLines()` returns empty array when no coupons applied
- [x] 85. `getDiscountLines()` with percentage coupon includes formatted_title with percentage suffix (e.g. "CODE10 (10%)")

## Service: CheckoutService

- [x] 86. Constructor with mixed items categorizes into `onetime` and `subscriptions` arrays by other_info.payment_type
- [x] 87. Constructor with mixed items categorizes into `physicalItems` and `digitalItems` arrays by fulfillment_type
- [x] 88. Constructor sets `count` to total number of items
- [x] 89. Constructor accepts both plain arrays and Collection instances
- [x] 90. `isAllPhysical()` returns true when all items are physical
- [x] 91. `isAllPhysical()` returns false when any item is digital
- [x] 92. `isAllDigital()` returns true when all items are digital
- [x] 93. `isAllDigital()` returns false when any item is physical
- [x] 94. `hasDigitalProduct()` returns true when at least one item is digital
- [x] 95. `hasPhysicalProduct()` returns true when at least one item is physical
- [x] 96. Constructor with empty array sets all categories to empty and count=0

## Helper: CartHelper

- [x] 97. `generateCartItemFromVariation()` returns array with keys: id, object_id, post_id, quantity, post_title, title, price, unit_price, line_total, subtotal, fulfillment_type, other_info, variation_type
- [x] 98. `generateCartItemFromVariation()` calculates subtotal as item_price * quantity, line_total as item_price * quantity
- [x] 99. `generateCartItemFromVariation()` applies `fluent_cart/cart/item_price` filter on price, clamps filtered result to non-negative integer
- [x] 100. `generateCartItemCustomItem()` returns array with custom item fields including manual_discount and coupon_discount
- [x] 101. `generateCartItemCustomItem()` calculates line_total as subtotal - discount_total (where discount_total = manual_discount + coupon_discount)
- [x] 102. `calculateShippingCharge()` returns 0 for non-physical (digital) variations
- [x] 103. `calculateShippingCharge()` returns 0 when variation has no shipping class
- [ ] 104. `calculateShippingCharge()` with percentage shipping class calculates as (cost/100) * item_price * factor
- [ ] 105. `calculateShippingCharge()` with fixed shipping class calculates as (cost * 100) * factor
- [ ] 106. `calculateShippingCharge()` multiplies by quantity when shipping class has per_item=true
- [x] 107. `shouldAddItemToCart()` returns true when manage_stock=0 (stock not managed)
- [x] 108. `shouldAddItemToCart()` returns true when requested quantity <= available stock
- [x] 109. `shouldAddItemToCart()` returns false when requested quantity > available stock
- [x] 110. `normalizeCustomFields()` sets id from item_id fallback, item_price from unit_price/price fallbacks, defaults payment_type to 'onetime', fulfillment_type to 'digital'
- [x] 111. `generateCartFromVariation()` creates unsaved Cart model with cart_data containing one item from the variation

## Helper: CheckoutProcessor

### Order Item Preparation
- [ ] 112. `prepareOrderItems()` formats each cart item into order item with: payment_type, post_id, object_id, quantity, unit_price, subtotal (unit_price * quantity), discount_total (manual + coupon), fulfillment_type
- [ ] 113. `prepareOrderItems()` creates separate signup_fee order item when subscription has signup_fee > 0
- [ ] 114. `prepareOrderItems()` distributes discount between subscription item and signup_fee item proportionally when no trial days
- [ ] 115. `prepareOrderItems()` applies full discount to signup_fee when subscription has trial_days > 0
- [ ] 116. `prepareOrderItems()` creates bundle child items with payment_type='bundle' and bundle_parent references in other_info
- [x] 117. `prepareOrderItems()` creates fee order items with payment_type='fee', quantity=1, and fee metadata in other_info

### Order Data Preparation
- [x] 118. `prepareOrderData()` sets order status to 'on-hold' and payment_status to 'pending'
- [x] 119. `prepareOrderData()` sets type to 'subscription' when any item has payment_type=subscription, otherwise 'payment'
- [x] 120. `prepareOrderData()` sets fulfillment_type to 'physical' when any item is physical, otherwise 'digital'
- [x] 121. `prepareOrderData()` calculates subtotal as sum of all non-fee, non-trial item subtotals
- [x] 122. `prepareOrderData()` calculates total_amount as: subtotal - coupon_discount - manual_discount + fee_total + shipping_total + (tax_total if exclusive) + (shipping_tax if exclusive)
- [x] 123. `prepareOrderData()` clamps total_amount to minimum 0

### Subscription Data Preparation
- [ ] 124. `prepareSubscriptionData()` extracts subscription config (billing_interval, bill_times, trial_days, recurring_amount, signup_fee) from the single subscription item
- [x] 125. `prepareSubscriptionData()` does nothing when no subscription items exist
- [ ] 126. `prepareSubscriptionData()` does nothing when more than one subscription item exists (only single subscription per order)
- [ ] 127. `prepareSubscriptionData()` adds shipping charge to recurring_total for physical subscription items

### Draft Order Creation
- [x] 128. `createDraftOrder()` returns WP_Error when customer_id is missing from args
- [x] 129. `createDraftOrder()` creates Order record with prepared order data and customer_id
- [x] 130. `createDraftOrder()` creates OrderItem records for each formatted item (excluding signup_fee items which become additional_items)
- [x] 131. `createDraftOrder()` calculates OrderItem line_total as subtotal - discount_total
- [x] 132. `createDraftOrder()` creates Subscription record when subscriptionData exists, linked to order via parent_order_id
- [x] 133. `createDraftOrder()` creates OrderTransaction with type='charge', status='pending', total matching order total_amount
- [x] 134. `createDraftOrder()` inserts applied coupons and increments Coupon.use_count for each
- [x] 135. `createDraftOrder()` links Cart to Order (sets cart.order_id, cart.stage='intended', cart.customer_id)
- [ ] 136. `createDraftOrder()` executes `__after_draft_created_actions__` from cart checkout_data if present

### Bundle & Additional Items
- [ ] 137. `createDraftOrder()` creates bundle child OrderItems with payment_type='bundle' and line_meta.bundle_parent_item_id referencing parent
- [ ] 138. `createDraftOrder()` stores bundle_item_ids in parent item's line_meta
- [ ] 139. `createDraftOrder()` creates signup_fee additional OrderItems with line_meta.parent_item_id referencing subscription item
- [ ] 140. `createDraftOrder()` stores additional_item_ids in subscription item's line_meta

### Adjusted Order (Re-checkout)
- [x] 141. `createDraftOrder($prevOrder)` delegates to getAdjustedOrder — updates existing order instead of creating new one
- [x] 142. `getAdjustedOrder()` for locked carts only updates: note, payment_method, ip_address, customer_id, shipping_total, total_amount, tax_total, fee_total, shipping_tax
- [x] 143. `getAdjustedOrder()` for non-locked carts replaces all order items, deleting items not in new set
- [ ] 144. `getAdjustedOrder()` for renewal orders finds existing subscription by parent_order_id instead of creating new one
- [x] 145. `getAdjustedOrder()` preserves applied coupon records for locked carts (no re-insert to avoid double use_count increment)

### Accessors
- [x] 146. `getOrder()` returns the created Order model
- [x] 147. `getTransaction()` returns the created OrderTransaction model
- [x] 148. `getSubscription()` returns the created Subscription model (or null if no subscription)

## Helper: CartCheckoutHelper

- [ ] 149. `make()` returns singleton instance — second call returns same object
  > Note: Skipped — singleton uses static variable, not testable across isolated tests without reset seam
- [x] 150. `getItems()` returns cart_data array from cart, empty array when cart is null
- [x] 151. `hasSubscription()` returns 'yes' when any cart item has other_info.payment_type=subscription, otherwise 'no'
- [x] 152. `isZeroPayment()` returns true when items total <= 0 and no subscriptions
- [x] 153. `requireShippingAddress()` returns true when any item has fulfillment_type=physical
- [x] 154. `getItemsAmountTotal()` returns total of onetime + subscription items via OrderService (formatted or raw cents)
- [x] 155. `getItemsAmountSubtotal()` returns subtotal before discounts (formatted or raw cents)
- [ ] 156. `getEmail()` resolves from: logged-in WP user -> customer -> cart.email (priority order)
  > Note: Skipped — depends on CustomerResource::getCurrentCustomer() static cache
- [x] 157. `getFirstName()` resolves from: cart.first_name -> WP user -> customer (priority order)
- [x] 158. `getLastName()` resolves from: cart.last_name -> WP user -> customer (priority order)
- [ ] 159. `getBillingAddress()` merges checkout_data billing with customer's stored billing address
  > Note: Skipped — depends on CustomerResource::getCurrentCustomer() static cache
- [x] 160. `getUtmData()` extracts utm_campaign, utm_content, utm_term, utm_source, utm_medium, utm_id, refer_url, fbclid, gclid from input, merged with cart's utm_data

## Helper: CartHelper (Shipping Method Charge)

- [ ] 161. `calculateShippingMethodCharge()` returns 0 for free_shipping method type
  > Note: Deferred — depends on static state caching in calculateShippingMethodCharge
- [ ] 162. `calculateShippingMethodCharge()` returns 0 when all items are digital (isAllDigital)
- [ ] 163. `calculateShippingMethodCharge()` with configure_rate=per_order calculates as method.amount * 100
- [ ] 164. `calculateShippingMethodCharge()` with configure_rate=per_price calculates as totalItemPrice * (method.amount / 100)
- [ ] 165. `calculateShippingMethodCharge()` with configure_rate=per_item calculates as method.amount * totalQuantity * 100
- [ ] 166. `calculateShippingMethodCharge()` with class_aggregation=highest_class adds only the highest per-item shipping charge
- [ ] 167. `calculateShippingMethodCharge()` with class_aggregation=sum_all adds sum of all per-item shipping charges

## REST: POST /fluent-cart/v2/checkout/place-order

- [x] 168. `CheckoutController::placeOrder()` no longer counts a limiter hit itself; `CheckoutApi::placeOrder()` applies the single limit of 5 per 60 seconds, so the REST route does not count each request twice _(SCAN-08, RateLimitedEntryPointsTest + PlaceOrderRateLimitCest)_
- [ ] 169. Delegates to CheckoutApi::placeOrder() with request data

## REST: GET /fluent-cart/v2/checkout/get-checkout-summary-view

- [ ] 170. Returns response with subtotal, total, shipping_charge, has_subscriptions, shipping_method_id
- [ ] 171. Calculates shipping charge from provided shipping_method_id
- [ ] 172. Returns shipping_charge=0 when no shipping method provided

## REST: Cart Endpoints

- [ ] 173. CartController::getStatus() returns cart status via CartResource::getStatus()
- [ ] 174. CartController::addToCart() with valid item_id and quantity adds item to cart via CartResource::create()
- [ ] 175. CartController::addToCart() returns WP_Error for invalid item
- [ ] 176. CartController::updateCart() updates cart data via CartResource::update()
- [ ] 177. CartController::updateCart() returns error response when CartResource::update() returns WP_Error
- [x] 177a. CartResource::update() creates the device cart only after the item is valid; a missing or unknown item_id from a cookie-less client is rejected and persists no cart row, while a valid item still creates the cart _(SCAN-07, CartUpdateRejectedItemTest)_
- [x] 177b. Place-order re-prices a cart line whose catalog price changed since it was added (same `fluent_cart/cart/item_price` filter), refuses that attempt with 423 + reload and creates no order; the next attempt charges the current price. Skips every cart with `checkout_data.is_locked = yes` (also early-installment carts with no order yet), renewals, custom items, order-bump (promotion) and price-locked lines. A line counts as stale when its unit price, base signup fee, `manage_setup_fee`, `trial_days`, `repeat_interval` or `times` differs from the line built now; the stale line is replaced at its own index and keeps its own `other_info` extras but never the old billing terms (a subscription turned one-time loses `repeat_interval`, `times`, etc.), so a second line for the same variation is fixed and checkout cannot loop on 423 _(SCAN-05, PlaceOrderCurrentPriceTest)_

## Service: RateLimiter

- [x] 178. `isSpamming()` counts hits in a transient when no external object cache is active, and in the object cache when one is (`isActive()` still reports which) _(SCAN-08)_
- [x] 179. `isSpamming()` allows up to $limit requests within $seconds window for same IP + user
- [x] 180. `isSpamming()` with $sendJson=true sends 429 JSON response when limit exceeded
- [x] 180a. Without an external object cache, the request over $limit inside $seconds is refused _(SCAN-08)_
- [x] 180b. Hits from one visitor update the window under a per-visitor MySQL lock (2 s wait); a hit that cannot get the lock counts as over the limit _(SCAN-08)_
- [x] 180c. With an external object cache the window lives in the object cache and the request over $limit is refused the same way _(SCAN-08)_
- [x] 180d. Entry points: `CartResource::generateCartForInstantCheckout()` refuses the 11th call in a minute with 429 and creates only 10 carts; `CheckoutApi::placeOrder()` refuses the 6th attempt in a minute with 429 and creates no order _(SCAN-08, RateLimitedEntryPointsTest)_

## Handler: CartCookieHandler

- [ ] 181. Sets cart hash cookie on WordPress `init` action when no cart cookie exists
- [ ] 182. Sets cart hash cookie via `rest_request_before_callbacks` filter for REST requests when no cart cookie exists
- [ ] 183. Does not overwrite existing cart cookie

## Edge Cases

- [x] 184. Cart with empty cart_data (null/invalid JSON) returns empty array from getCartDataAttribute
- [ ] 185. Cart soft deletes — deleted_at column used, records not physically removed
- [x] 186. Cart with locked state blocks ALL modification methods: addItem, removeItem, addByVariation (with validate), applyCoupon, removeCoupon
- [ ] 187. CheckoutProcessor with subscription + signup_fee + trial_days correctly distributes discount only to signup_fee (not subscription item)
- [ ] 188. CheckoutProcessor with subscription but no trial_days and discount distributes discount proportionally between subscription and signup_fee based on subtotal ratio
- [ ] 189. Cart getEstimatedTotal with custom_checkout=yes and no shipping method uses custom_checkout_data.shipping_total
- [x] 190. Cart static $cache is keyed by cart_hash — setting cart_data invalidates cache for that hash
- [x] 191. Multiple addFee() calls with different source:key pairs accumulate fees; same source:key updates in place
- [x] 192. CheckoutProcessor fee items have fulfillment_type='digital' and quantity=1 regardless of input
- [ ] 193. CheckoutProcessor with subscription validates only single subscription per order — multiple subscription items are silently skipped
- [x] 194. Cart addByCustom enforces that custom subscription items must go through direct checkout flow, not cart
- [x] 195. getAdjustedOrder deletes orphaned OrderItems not in the new formatted set (cleanup of stale items)
- [x] 196. getAdjustedOrder for locked carts syncs fee items even when skipping product item rebuild

## Service: CheckoutCustomFieldService (custom field and card conditions)

`tests/codeception/Integration/Services/CheckoutCustomFieldConditionsTest.php`. Free only asks `fluent_cart/checkout/custom_field_conditions_match`; the engine is Pro's, so the tests answer the filter.

- [x] 197. A field whose `show_when` does not match is not rendered, validated or saved; a hidden-type field's default value is not saved either. `test_a_hidden_field_is_not_rendered_validated_or_saved`
- [x] 198. A shown field and a shown hidden-type field behave as without conditions. `test_a_shown_field_and_hidden_type_field_behave_as_today`
- [x] 199. A hidden card hides all its fields without asking their rules, and prints an empty placeholder for its fragment. `test_a_hidden_card_hides_all_its_fields_without_asking_for_them`
- [x] 200. A field in a custom card is judged card first, then its own `show_when`; a field condition alone makes its card refresh with the cart. `test_a_field_condition_needs_its_card`
- [x] 201. `required_when` decides if a required field is required; an optional field never asks it. `test_required_when_decides_if_a_required_field_is_required`
- [x] 202. Hidden wins over required: a hidden field never asks its required rule. `test_hidden_wins_over_required`
- [x] 203. Empty groups never ask; with no listener every field shows as before. `test_empty_groups_never_ask_and_no_listener_shows_everything`
- [x] 204. The filter context carries the cart and the judged form data (cart data at render, posted data at validate). `test_context_carries_the_cart_and_the_judged_form_data`
- [x] 205. Autosave keeps a hidden field's cart value and saves the visible ones; shown again, the kept value prefills the field. `test_autosave_keeps_a_hidden_field_cart_value_and_saves_visible_ones`
- [x] 206. A checkout patch keeps the hidden cart value and refreshes only conditional cards; typing in a custom field swaps no card. `test_patch_keeps_the_hidden_cart_value_and_refreshes_conditional_cards`
- [x] 207. The summary view (item changes) and coupon apply/remove send the conditional card fragments. `test_item_and_coupon_responses_refresh_conditional_cards`
- [x] 208. Field rules apply in every section: Basic Info, Business Details and no-card fields hide and turn optional by their rules (rewritten from `test_field_rules_apply_only_in_custom_cards`); business fields are still never required while not buying as a business. `test_field_rules_apply_in_every_section`
- [x] 209. A card fragment carries the key of its shown fields, the same as the page wrapper. `test_a_card_fragment_carries_the_key_of_its_shown_fields`
- [x] 210. A card is judged once per cart state in a request. `test_a_card_is_judged_once_per_cart_state_in_a_request`
- [x] 211. Saving answers keeps the values place-order validated, without judging again. `test_save_answers_keeps_the_values_place_order_validated`
- [x] 212. A card's key marks a required field with `*` exactly when Place Order requires it (shown and required, shown and optional, field hidden, card hidden), and leaves hidden-type fields out, so their flip never swaps the card. `test_the_card_key_marks_required_fields_as_place_order_does_and_skips_hidden_type_fields`
- [x] 213. A card that a form post reveals keeps its cart answers (its inputs were not on the page). `test_a_card_a_post_reveals_keeps_its_cart_answers`
- [x] 214. A shown field posted without its input is cleared in the cart. `test_a_shown_field_posted_without_its_input_is_cleared`
- [x] 215. A signed-in shopper's conditions see the saved address the page shows when the form holds only its id. `test_conditions_see_the_saved_address_the_page_shows`
- [x] 216. Autosave judges on the same saved address. `test_autosave_sees_the_saved_address_the_page_shows`
- [x] 217. A guest never gets a saved address. `test_a_guest_never_gets_a_saved_address`

## Service: CheckoutCustomFieldService (conditions on another custom field's value)

`tests/codeception/Integration/Services/CheckoutCustomFieldValueConditionsTest.php`. `field.<name>` rows are judged in free; the page judges them live (`resources/public/checkout/customFieldConditions.js`, `tests/js/checkout-field-conditions.test.js`). Both run the table in `tests/js/fixtures/checkout-field-conditions.json`.

- [x] 218. The shared table gives the same visible and required fields on the page (render) and at Place Order: chains, loops (both hidden), a field or card reading itself, deleted target ignored, disabled target, target in a hidden card, Business Details target, Basic Info target, Basic Info / no-card / Business Details fields judged by their own field rows and by cart rows (the case's `cart` answer: hidden reads as empty, a failed cart group leaves the other group, required by a cart row), checkbox, terms, multi-select and checkbox-group includes, numeric equality, trimmed case-sensitive text, whitespace-only, dropdown/radio, OR/AND groups, required_when on a value, hidden never required, a row with an unknown operator ignored, an answer no longer among the options counts as not given, options / answers / `is` values compared after the same cleaning (`A%20B`, `a<b`, `x&y`, surrounding spaces, a kept no-break space), a field name with a dash, a hidden-type target's default cleaned before it is compared (custom card, no card, Basic Info, Business Details on and off, closed and open card). `test_the_shared_table_agrees_on_the_page_and_at_place_order`
- [x] 219. Field rows never reach the conditions filter; the other rows are asked one group at a time. `test_field_rows_never_reach_the_conditions_filter`
- [x] 220. A live field renders `data-fct-cf`, its reduced `data-fct-show-when` / `data-fct-required-when` JSON (failed groups and deleted targets dropped, `[[]]` = always), `data-fct-cf-label`, and starts `hidden` with disabled inputs and no `required` when hidden now. `test_a_live_field_renders_with_its_reduced_conditions`
- [x] 221. A live card carries `data-fct-cf-card` and its condition, and starts hidden with its kept values disabled. `test_a_live_card_carries_its_condition_and_starts_hidden`
- [x] 222. The card key changes only with the server-side part, never with a field-row result. `test_the_card_key_changes_only_with_the_server_side_part`
- [x] 223. Autosave saves a live field the post shows (typed before the first save lands) and keeps a hidden one's cart value. `test_autosave_saves_a_live_field_the_post_shows_and_keeps_a_hidden_one`
- [x] 224. Place Order validates a field shown live and drops it when hidden. `test_place_order_validates_a_field_shown_live`
- [x] 225. A card fragment (coupon / item change) renders the live attributes from the cart. `test_a_card_fragment_swap_renders_the_live_attributes`
- [x] 226. The shared `clean` table (percent sequences, a lone `<`, script contents, PHP trim with a kept no-break space, entities) matches what Place Order keeps; the checkout JS cleans the same table. `test_the_shared_clean_table_matches_what_place_order_keeps`
- [x] 227. A stored `a&lt;b` condition value round-trips through `esc_attr` and the browser: the page key equals the fragment key and the JSON attributes decode to the stored rows. `test_an_entity_in_a_condition_value_survives_the_attribute_round_trip`
- [x] 228. A card render (key, card attributes, fields) and its fragment ask the conditions filter once per rule; new form data asks again. `test_a_card_render_judges_each_rule_once`
- [x] 229. Autosave posted from a page that does not have a card yet (its address save already stored) keeps the card's text answers; an emptied input still clears. `test_autosave_from_a_page_without_the_card_keeps_its_answers`
- [x] 230. A picked option is valid at Place Order after cleaning (`A%20B` kept as `AB`), and the cleaned cart answer re-selects the option it came from on render. `test_an_option_answer_is_checked_and_reselected_on_its_cleaned_form`
- [x] 231. A hidden-type target is on the page in every section, even with nothing else there: alone in a custom card or with no card (no empty heading), alone in a live card (with its `data-fct-cf-card` condition), after the Basic Info fields, and in B2B Only Mode inside the business section; with no business card to tick it is left out, as the server counts it empty. `test_a_hidden_target_renders_in_every_section_even_with_nothing_else_there`
- [x] 232. A card's key follows a hidden-type field another field reads, so a cart change that shows or hides it swaps the card. `test_the_card_key_follows_a_hidden_field_another_field_reads`
- [x] 233. (vitest `checkout-shipping-destination.test.js`, `checkout-custom-card-fragment.test.js`) A coupon or summary answer that lands before a save in flight never makes that save stale: only the custom cards it already replaced are dropped from the save; a save that timed out in the queue is aborted, so its button hold is released and its late answer is ignored.
- [x] 234. (`tests/codeception/Integration/Checkout/CheckoutCustomFieldCheckoutTest.php`) Every checkout save posts `fct_save_page` + `fct_save_seq`; the save skips (no change) one older than the stamp stored from the same page, checked again just before it writes, and a no-change save still records its stamp; a save from another page id is applied. `test_an_older_save_from_the_same_page_is_skipped`, `test_a_save_from_another_page_is_applied_whatever_its_number`, `test_a_newer_save_with_no_changes_still_turns_away_an_older_one`, `test_an_older_save_still_running_when_a_newer_one_lands_does_not_overwrite_it`
- [x] 235. (vitest `checkout-save-order.test.js`) The save queue numbers saves in start order under one page id, posted by DataWatcher, AddressField and AddressService; an answer finished while its field was shown, then hidden by another answer before its save started (debounced or queued), is posted first as it was, then the current form.
- [x] 236. A Basic Info / no-card / Business Details field whose rules read the cart is its own refresh slot: the wrapper carries `data-fct-cf-slot` + `data-fct-cf-key`; a cart-hidden one leaves an empty `hidden` placeholder (a disabled nameless input for a hidden-type field); field-row-only rules get no slot; the summary view sends one `outer` fragment per slot whose key equals the page key, changes when a cart rule flips and stays when nothing changed. `test_a_built_in_card_field_with_a_cart_rule_refreshes_in_its_own_slot`
- [x] 237. A slot key never changes with a field-row result. `test_a_slot_key_ignores_field_row_results`
- [x] 238. A slot placeholder keeps the field's place in the joined Basic Info input group. `test_a_slot_placeholder_keeps_the_field_place_in_the_joined_group`
- [x] 241. The business toggle stays while its only fields are cart-hidden, for every field type, and prints their placeholders. `test_the_business_toggle_stays_while_its_only_fields_are_cart_hidden_whatever_their_type`
- [x] 239. (vitest `checkout-custom-card-fragment.test.js`, `checkout-shipping-destination.test.js`) A slot fragment is kept while its key matches, else the element itself is swapped keeping typed answers and dropping its old error; an unfinished answer survives a placeholder round trip; slots follow the card freshness rule.
- [x] 240. (vitest `checkout-field-conditions.test.js`, `checkout-b2b-required.test.js`) A Business Details field with a live required rule is never required while not buying as a business, and the B2B toggle leaves its `required` to that rule.
