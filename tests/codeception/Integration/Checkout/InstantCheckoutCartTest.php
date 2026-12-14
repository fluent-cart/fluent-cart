<?php

namespace Tests\Integration\Checkout;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Models\Cart;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CouponFactory;
use Tests\Support\Factory\ProductFactory;

/**
 * An instant checkout link is public, so a guest cart must never be shared with the next visitor.
 */
class InstantCheckoutCartTest extends DatabaseTestCase
{
    public function tearDown(): void
    {
        wp_set_current_user(0);
        unset($_COOKIE['fct_instant_cart_hash']);
        CartResource::resetCartCache();
        parent::tearDown();
    }

    public function test_each_guest_gets_a_fresh_cart_without_the_previous_guests_data(): void
    {
        wp_set_current_user(0);
        $variationId = $this->variationId();

        $first = CartResource::generateCartForInstantCheckout($variationId, 1);
        $first->checkout_data = ['form_data' => ['billing_email' => 'a@example.com', 'custom_fields' => ['ref' => 'A']]];
        $first->save();
        $firstHash = $first->cart_hash;

        $second = CartResource::generateCartForInstantCheckout($variationId, 1);

        $this->assertNotSame($firstHash, $second->cart_hash);
        $this->assertEmpty(Cart::query()->where('cart_hash', $second->cart_hash)->first()->checkout_data, 'No answers from the first guest');
        $this->assertNotNull(Cart::query()->where('cart_hash', $firstHash)->first(), 'The first guest keeps their cart');
    }

    public function test_the_same_guest_reloading_the_link_reuses_their_own_cart(): void
    {
        wp_set_current_user(0);
        $variationId = $this->variationId();

        $first = CartResource::generateCartForInstantCheckout($variationId, 1);
        $first->checkout_data = ['form_data' => ['custom_fields' => ['ref' => 'A']]];
        $items = $first->cart_data;
        $items[0]['title'] = 'stale';
        $first->cart_data = $items;
        $first->save();
        $_COOKIE['fct_instant_cart_hash'] = $first->cart_hash;

        $again = CartResource::generateCartForInstantCheckout($variationId, 1);

        $this->assertSame($first->cart_hash, $again->cart_hash, 'Same hash, so an open tab keeps working');
        $this->assertSame(1, Cart::query()->where('cart_hash', $first->cart_hash)->count());
        $stored = Cart::query()->where('cart_hash', $first->cart_hash)->first();
        $this->assertSame(['ref' => 'A'], $stored->checkout_data['form_data']['custom_fields'], 'The guest keeps their own answers');
        $this->assertNotSame('stale', $stored->cart_data[0]['title'], 'cart_data is refreshed from the variation');
    }

    public function test_a_guest_cookie_never_reaches_a_users_cart_or_another_item(): void
    {
        $variationId = $this->variationId();
        wp_set_current_user($this->user());
        $owned = CartResource::generateCartForInstantCheckout($variationId, 1);

        wp_set_current_user(0);
        $_COOKIE['fct_instant_cart_hash'] = $owned->cart_hash;
        $this->assertNotSame($owned->cart_hash, CartResource::generateCartForInstantCheckout($variationId, 1)->cart_hash);

        $guest = CartResource::generateCartForInstantCheckout($variationId, 1);
        $_COOKIE['fct_instant_cart_hash'] = $guest->cart_hash;
        $this->assertNotSame($guest->cart_hash, CartResource::generateCartForInstantCheckout($variationId, 2)->cart_hash, 'Other quantity');
        $this->assertNotSame($guest->cart_hash, CartResource::generateCartForInstantCheckout($this->variationId(), 1)->cart_hash, 'Other variation');
    }

    public function test_a_user_reuses_only_their_own_cart(): void
    {
        $variationId = $this->variationId();
        wp_set_current_user($this->user());
        $mine = CartResource::generateCartForInstantCheckout($variationId, 1);
        $this->assertSame($mine->cart_hash, CartResource::generateCartForInstantCheckout($variationId, 1)->cart_hash);

        wp_set_current_user($this->user());
        $this->assertNotSame($mine->cart_hash, CartResource::generateCartForInstantCheckout($variationId, 1)->cart_hash);
    }

    public function test_a_reload_keeps_the_discount_of_the_applied_coupon(): void
    {
        wp_set_current_user(0);
        $variationId = $this->variationId();
        $coupon = (new CouponFactory())->createPercentage(['amount' => 50]);

        $first = CartResource::generateCartForInstantCheckout($variationId, 1);
        $first->applyCoupon([$coupon->code]);
        $_COOKIE['fct_instant_cart_hash'] = $first->cart_hash;
        $this->assertSame(500, (int) Arr::get($first->cart_data, '0.discount_total'), 'The coupon takes 50% off');

        $again = CartResource::generateCartForInstantCheckout($variationId, 1);

        $this->assertSame($first->cart_hash, $again->cart_hash, 'The same cart is reused');
        $this->assertSame([$coupon->code], array_values((array) $again->coupons), 'The coupon stays applied');
        $this->assertSame(500, (int) Arr::get($again->cart_data, '0.discount_total'), 'The reload keeps the discount');
    }

    public function test_a_completed_cart_is_not_reused(): void
    {
        wp_set_current_user(0);
        $variationId = $this->variationId();
        $done = CartResource::generateCartForInstantCheckout($variationId, 1);
        $done->stage = 'completed';
        $done->save();
        $_COOKIE['fct_instant_cart_hash'] = $done->cart_hash;

        $fresh = CartResource::generateCartForInstantCheckout($variationId, 1);

        $this->assertNotSame($done->cart_hash, $fresh->cart_hash);
        $this->assertSame('completed', Cart::query()->where('cart_hash', $done->cart_hash)->first()->stage, 'The completed cart is untouched');
    }

    public function test_a_guest_cookie_is_ignored_when_logged_in(): void
    {
        wp_set_current_user(0);
        $variationId = $this->variationId();
        $guest = CartResource::generateCartForInstantCheckout($variationId, 1);
        $guest->checkout_data = ['form_data' => ['custom_fields' => ['ref' => 'G']]];
        $guest->save();
        $_COOKIE['fct_instant_cart_hash'] = $guest->cart_hash;

        $userId = $this->user();
        wp_set_current_user($userId);
        $mine = CartResource::generateCartForInstantCheckout($variationId, 1);

        $this->assertNotSame($guest->cart_hash, $mine->cart_hash);
        $this->assertSame($userId, (int) Cart::query()->where('cart_hash', $mine->cart_hash)->first()->user_id);
        $stored = Cart::query()->where('cart_hash', $guest->cart_hash)->first();
        $this->assertNull($stored->user_id, 'The guest cart is not claimed');
        $this->assertSame(['ref' => 'G'], $stored->checkout_data['form_data']['custom_fields']);
    }

    private function user(): int
    {
        return (int) wp_insert_user(['user_login' => 'ic_' . wp_generate_password(8, false), 'user_pass' => wp_generate_password(), 'user_email' => wp_generate_password(8, false) . '@example.com']);
    }

    private function variationId(): int
    {
        return (int) (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create()->variants->first()->id;
    }
}
