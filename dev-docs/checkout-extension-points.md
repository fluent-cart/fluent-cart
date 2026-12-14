# Checkout extension points

Everything an add-on needs to put its own cart behind the existing checkout —
the `fluent-cart/checkout` block and the `[fluent_cart_checkout]` shortcode —
without forking either.

With no listener registered, every hook here is inert: the checkout resolves,
renders and answers exactly as it did before these were added. That is the
contract, and it is worth keeping true.

---

## PHP

### `fluent_cart/checkout/render_cart` (filter)

Supply the cart a checkout renders from.

```php
add_filter('fluent_cart/checkout/render_cart', function ($cart, $context) {
    if ($context['surface'] !== 'checkout-block') {
        return $cart;
    }
    return MyOfferCart::forAttributes($context['attributes']);
}, 10, 2);
```

| | |
|---|---|
| Value | `\FluentCart\App\Models\Cart|null` — return `null` to keep core's |
| Context | `surface` (`checkout-block` \| `checkout-shortcode`), `attributes`, `block` (`\WP_Block|null`) |
| Fired in | `CheckoutBlockEditor::render()`, `CheckoutPageHandler::render()` |

Fires **before** `AssetLoader::loadCheckoutAssets()`, which is the point: the
asset loader localizes `cart_hash` and the totals against whatever cart it is
handed, and `localizeCheckoutData()` runs once per request. A cart supplied here
is therefore the cart the front end talks about.

Returning a cart also skips the empty-cart view, since the cart you returned is
by definition the one to draw.

Two related things you get for free once you return a cart:

- **Localized vars** — the existing `fluent_cart/checkout/localize_data` filter
  fires with your cart, so add your own keys there. There is no separate hook.
- **Assets** — enqueue yours inside this callback. Core's checkout bundle is
  already registered by then, so `['fluent-cart-app', 'fct-checkout']` are valid
  dependencies.

### `fluent_cart/checkout/cart_summary_html` (filter)

Draw the order summary, or just the line-item list, yourself.

```php
add_filter('fluent_cart/checkout/cart_summary_html', function ($html, $args) {
    if (!MyOfferCart::owns($args['cart'])) {
        return $html;
    }
    return MySelectorRenderer::make($args['cart'])->html($args['with_wrapper']);
}, 10, 2);
```

| | |
|---|---|
| Value | `string|null` — a string takes over, `null` keeps core's |
| Context | `cart`, `with_wrapper` (bool), `context` (`summary` \| `items`) |
| Fired in | `CartSummaryRender::render()` and `::renderItemsLists()` |

One filter covers every summary surface there is: first paint on the block and
on the shortcode, the five AJAX fragment round-trips (coupon apply and remove,
address change, checkout-data patch, summary refresh), and the inner blocks.
They all funnel through `CartSummaryRender`.

Two fire points because `InnerBlocks` calls `renderItemsLists()` directly
without going through `render()`. They cannot both fire for one render: taking
over `render()` returns before `renderItemsLists()` is reached. Use `context` to
tell them apart.

**You own escaping what you return.** Core cannot escape arbitrary markup
without destroying it.

**Guard against re-entry.** If your renderer composes a `CartSummaryRender` of
its own — for core's heading or footer — it will re-enter this filter. Keep a
static flag in your listener; core deliberately does not keep one for you.

### `fluent_cart/cart/hash_resolvable_cart_groups` (filter)

Let a client-supplied `fct_cart_hash` resolve your cart group.

```php
add_filter('fluent_cart/cart/hash_resolvable_cart_groups', function ($groups) {
    $groups[] = 'my_group';
    return $groups;
});
```

| | |
|---|---|
| Value | `array` of `cart_group` values. Default `['instant']` |
| Fired in | `CartResource::get()` |

`apply_coupon`, `save_checkout_data` and `place_order` all resolve the cart
through this one lookup, so a group that is not listed here cannot complete a
checkout.

It is a whitelist on purpose: a group named here is reachable by anyone holding
the hash. That is right for a checkout someone was handed a link to, and wrong
for the device's own `global` basket. Returning an empty array falls back to the
default rather than opening every group.

### `fluent_cart/checkout/route_response` (filter)

Serve your own `fc_checkout_action` verb on core's checkout AJAX route.

```php
add_filter('fluent_cart/checkout/route_response', function ($result, $args) {
    if ($args['action'] !== 'my_verb') {
        return $result;
    }
    return ['ok' => true];
}, 10, 2);
```

| | |
|---|---|
| Value | `array` \| `\WP_Error` \| `null` — `null` means "not mine" |
| Context | `action` — the requested `fc_checkout_action` |
| Fired in | `WebCheckoutHandler::globalCheckoutRouteHandler()`, the switch default |

You inherit core's nonce policy (`X-WP-Nonce` against `fluentcart` or
`wp_rest`), its `WP_Error` → 422 mapping, and its response envelope. An unknown
verb still answers with an empty 200, as before.

### `CheckoutRenderContext`

Not a hook — `FluentCart\App\Services\Renderer\CheckoutRenderContext` is how the
cart a checkout resolved reaches everything rendering inside it.

```php
CheckoutRenderContext::cart();   // Cart|null
CheckoutRenderContext::meta();   // ['surface' => …, 'attributes' => …]
```

The block and the shortcode both publish it around their render. `InnerBlocks`
reads it instead of re-resolving the device's cart for each of its nineteen
blocks. Read it from a `cart_summary_html` listener when you need the block
attributes during a page render — they are not in that filter's own context.

Scoped to one render pass and restored in a `finally`. Do not memoize what you
read from it.

---

## JavaScript

Both registries are plain `window` arrays because core's checkout bundle and an
add-on's bundle are separate modules with no import path between them.

### `window.fluentCartCheckoutParams`

Attach extra query params to every checkout request.

```js
(window.fluentCartCheckoutParams ||= []).push(() => {
    const params = {my_flag: 'yes'};
    if (myCartHash) {
        params.fct_cart_hash = myCartHash;
    }
    return params;
});
```

Called on every request build, not once — so a value that only becomes known
later (a cart hash minted on first interaction) is picked up without
re-registering. Contributors run last and win, including over
`CheckoutHelper.excludeKeys`, which strips `fct_cart_hash` from the inherited
page query string. Honoured by both `CheckoutHelper.getParams()` and
`CheckoutHelper._build()`. A throwing contributor is skipped.

### `window.fluentCartPaymentLoadGates`

Hold a gateway back until your precondition is met.

```js
(window.fluentCartPaymentLoadGates ||= []).push(({loader, paymentMethod, ui, submitButton}) => {
    if (myCartExists) {
        return false;
    }
    ui?.disableCheckoutButton(submitButton?.text);
    window.addEventListener('myCartReady', () => loader.load(paymentMethod), {once: true});
    return true;   // defer
});
```

Return truthy to defer; you are then responsible for calling
`loader.load(paymentMethod)` again. Runs before core marks the gateway ready, so
a deferred gateway cannot be submitted into.

`ui` and `submitButton` are passed in because both are private fields on the
loader, and a gate that defers normally wants to disable the submit button while
the shopper waits. A throwing gate is skipped rather than allowed to make
checkout unpayable.

### `window.fluentCartBlockEditor`

Shared block-editor components, for an add-on extending the checkout block's
inspector through WordPress's own `editor.BlockEdit` filter.

```js
const {SelectVariationModal, EditorPanelRow, Input, Empty, Icons, blocktranslate}
    = window.fluentCartBlockEditor || {};
```

Published because the product picker alone is eight files and about a thousand
lines, and two pickers that look different in the same inspector is the outcome
worth avoiding. Null-check it — a version skew should degrade to a disabled
panel, not a broken editor.

`SelectVariationModal` calls `onModalClosed(selection)` only when the author
confirms. Cancel, the close button, an overlay click and Escape discard the picks
and call the optional `onModalDismissed()` instead. When `preSelectedVariations`
is not empty, the author can confirm with nothing ticked, so `onModalClosed` can
receive `{}`; treat it as "clear the selection". Older cores also called
`onModalClosed` on Cancel; only a core that sets
`SelectVariationModal.discardsOnDismiss === true` has the behaviour above.

Note that the checkout block declares no attributes of its own. WordPress passes
unknown attributes through to `render()` verbatim, so a PHP render callback sees
whatever an add-on stored. The editor is the exception: with the add-on
deactivated, its attributes are no longer declared, and **re-saving the page in
the editor drops them**. Warn authors in your own UI if that matters to you.
