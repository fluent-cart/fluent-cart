<?php

namespace Tests\Integration\Checkout;

use FluentCart\Api\Checkout\CheckoutApi;
use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\App;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\Framework\Http\Request\Request as FluentRequest;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Doubles\CheckoutGateway;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\WpDieCapture;

/**
 * Custom field answers through a real place-order and the checkout autosave.
 */
class CheckoutCustomFieldCheckoutTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        GatewayManager::getInstance()->register('wp_browser_stub', new CheckoutGateway());
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();

        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [
                ['name' => 'gift_note', 'type' => 'text', 'label' => 'Gift note', 'required' => true, 'enabled' => true],
                ['name' => 'days', 'type' => 'checkbox-group', 'label' => 'Days', 'enabled' => true, 'options' => ['Mon', 'Tue']],
            ]);
        });
    }

    public function tearDown(): void
    {
        $gateway = GatewayManager::getInstance('wp_browser_stub');
        if ($gateway) {
            remove_filter('fluent_cart/transaction/url_wp_browser_stub', [$gateway, 'getTransactionUrl'], 10);
            remove_filter('fluent_cart/subscription/url_wp_browser_stub', [$gateway, 'getSubscriptionUrl'], 10);
        }
        GatewayManager::getInstance()->remove('wp_browser_stub');
        CheckoutGateway::$forcedPaymentResult = null;
        remove_all_filters('fluent_cart/checkout/custom_fields');
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();
        $this->bindRequest([]);
        parent::tearDown();
    }

    private function makeCart(): Cart
    {
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $item = CartHelper::generateCartItemFromVariation($product->variants->first(), 1);

        return (new CartFactory())->withCartItems([$item])->create(['cart_group' => 'instant']);
    }

    private function placeOrder(Cart $cart, array $answers): array
    {
        $data = array_merge([
            'fct_cart_hash'      => $cart->cart_hash,
            '_fct_pay_method'    => 'wp_browser_stub',
            'billing_full_name'  => 'Field Buyer',
            'billing_first_name' => 'Field',
            'billing_last_name'  => 'Buyer',
            'billing_email'      => 'field-buyer@example.test',
            'billing_address_1'  => '10 Checkout Way',
            'billing_city'       => 'New York',
            'billing_state'      => 'NY',
            'billing_postcode'   => '10001',
            'billing_country'    => 'US',
            'ship_to_different'  => 'no',
            'agree_terms'        => 'yes',
        ], $answers);
        $this->bindRequest($data);
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();

        return WpDieCapture::capture(function () use ($data) {
            CheckoutApi::placeOrder($data, true);
        });
    }

    public function test_a_missing_required_answer_is_a_field_error_and_no_order(): void
    {
        $cart = $this->makeCart();
        $ordersBefore = Order::query()->count();

        $result = $this->placeOrder($cart, ['custom_fields' => ['days' => ['Wed']]]);
        $body = json_decode($result['body'], true);

        $this->assertSame('failed', $body['status'] ?? null, $result['body']);
        $this->assertArrayHasKey('required', $body['errors']['custom_fields[gift_note]']);
        $this->assertArrayHasKey('invalid', $body['errors']['custom_fields[days]']);
        $this->assertSame($ordersBefore, Order::query()->count());
    }

    public function test_cleaned_answers_are_saved_on_the_order_and_a_retry_replaces_them(): void
    {
        $cart = $this->makeCart();
        // A declined payment keeps the cart open, so the next submit is a retry of the same order.
        CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');

        $result = $this->placeOrder($cart, ['custom_fields' => ['gift_note' => '<b>Happy</b> birthday', 'days' => ['Mon']]]);
        $order = Order::query()->orderBy('id', 'DESC')->first();
        $this->assertNotNull($order, 'place-order must create the order. Body: ' . $result['body']);

        $this->assertSame([
            'gift_note' => ['label' => 'Gift note', 'type' => 'text', 'value' => 'Happy birthday'],
            'days'      => ['label' => 'Days', 'type' => 'checkbox-group', 'value' => ['Mon']],
        ], $order->getMeta('custom_fields_data'));

        $this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'Second try']]);

        $this->assertSame(1, Order::query()->where('id', '>=', $order->id)->count(), 'The retry reuses the draft order');
        $this->assertSame(1, $order->orderMeta()->where('meta_key', 'custom_fields_data')->count());
        $this->assertSame(
            ['gift_note' => ['label' => 'Gift note', 'type' => 'text', 'value' => 'Second try'], 'days' => ['label' => 'Days', 'type' => 'checkbox-group', 'value' => []]],
            $order->fresh()->getMeta('custom_fields_data')
        );
    }

    public function test_a_posted_judged_answers_key_is_ignored_and_never_reaches_hooks(): void
    {
        $validated = null;
        $capture = function ($args) use (&$validated) {
            $validated = $args['validated_data'];
        };
        add_action('fluent_cart/checkout/prepare_other_data', $capture);

        $result = $this->placeOrder($this->makeCart(), [
            'custom_fields'       => ['gift_note' => 'Real'],
            'custom_field_values' => ['gift_note' => 'Forged', 'days' => ['Wed']],
        ]);
        remove_action('fluent_cart/checkout/prepare_other_data', $capture);

        $order = Order::query()->orderBy('id', 'DESC')->first();
        $this->assertNotNull($order, $result['body']);
        $this->assertSame([
            'gift_note' => ['label' => 'Gift note', 'type' => 'text', 'value' => 'Real'],
            'days'      => ['label' => 'Days', 'type' => 'checkbox-group', 'value' => []],
        ], $order->getMeta('custom_fields_data'));
        $this->assertIsArray($validated);
        $this->assertArrayNotHasKey('custom_field_values', $validated);
    }

    public function test_a_field_named_like_a_core_key_keeps_its_own_value_and_error(): void
    {
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [['name' => 'billing_email', 'type' => 'email', 'label' => 'Gift email', 'enabled' => true]]);
        });

        $result = $this->placeOrder($this->makeCart(), ['custom_fields' => ['billing_email' => 'not-an-email']]);
        $body = json_decode($result['body'], true);
        $this->assertArrayHasKey('invalid', $body['errors']['custom_fields[billing_email]'], $result['body']);
        $this->assertArrayNotHasKey('billing_email', $body['errors']);

        CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');
        $result = $this->placeOrder($this->makeCart(), ['custom_fields' => ['gift_note' => 'Hi', 'billing_email' => 'gift@example.test']]);
        $order = Order::query()->orderBy('id', 'DESC')->first();

        $this->assertSame('field-buyer@example.test', $order->customer->email, $result['body']);
        $this->assertSame('gift@example.test', $order->getMeta('custom_fields_data')['billing_email']['value']);
    }

    public function test_an_uploaded_file_of_this_cart_is_saved_with_the_order_and_another_cart_file_is_dropped(): void
    {
        $uploadUrl = function () {
            return 'https://example.test/upload';
        };
        add_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [['name' => 'brief', 'type' => 'file', 'label' => 'Brief', 'enabled' => true, 'required' => true, 'allow_file_types' => ['pdf'], 'max_file_allow' => 2]]);
        });
        $cart = $this->makeCart();
        $other = $this->makeCart();
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $mine = Service::storeUpload($cart, 'brief', $tmp, 'brief.pdf', []);
        $theirs = Service::storeUpload($other, 'brief', $tmp, 'theirs.pdf', []);
        wp_delete_file($tmp);

        try {
            CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');
            $result = $this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'Hi', 'brief' => [$theirs['id'], $mine['id']]]]);
            $order = Order::query()->orderBy('id', 'DESC')->first();
            $saved = $order->getMeta('custom_fields_data')['brief'] ?? [];

            $this->assertSame(['label' => 'Brief', 'type' => 'file'], array_slice($saved, 0, 2), $result['body']);
            $this->assertCount(1, $saved['value']);
            $this->assertSame(['name' => 'brief.pdf', 'size' => $mine['size']], array_slice($saved['value'][0], 1));
            // The stored path, kept for the admin download only.
            $this->assertMatchesRegularExpression('#^[a-f0-9]{32}/brief/' . $mine['id'] . '-[A-Za-z0-9]{32}-brief\.pdf$#', $saved['value'][0]['file']);
            $this->assertSame(['path' => Service::getUploadDir()['path'] . $saved['value'][0]['file'], 'name' => 'brief.pdf'], Service::getOrderFile($order, 'brief', 0));

            // Only the other cart's file posted: the required field is empty.
            $body = json_decode($this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'Hi', 'brief' => [$theirs['id']]]])['body'], true);
            $this->assertArrayHasKey('required', $body['errors']['custom_fields[brief]'] ?? []);
        } finally {
            remove_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
            foreach ([$cart, $other] as $owner) {
                $folder = Service::getUploadDir()['path'] . wp_hash('fct_checkout_field_files|' . $owner->cart_hash);
                array_map('wp_delete_file', array_merge((array) glob($folder . '/brief/*'), [$folder . '/index.php']));
                rmdir($folder . '/brief');
                rmdir($folder);
            }
        }
    }

    public function test_a_pay_link_place_order_saves_the_edits_and_keeps_the_file(): void
    {
        $uploadUrl = function () {
            return 'https://example.test/upload';
        };
        add_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [['name' => 'brief', 'type' => 'file', 'label' => 'Brief', 'enabled' => true, 'required' => true, 'allow_file_types' => ['pdf']]]);
        });
        $cart = $this->makeCart();
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $file = Service::storeUpload($cart, 'brief', $tmp, 'brief.pdf', []);
        wp_delete_file($tmp);
        $payCart = null;

        try {
            CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');
            $result = $this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'First', 'days' => ['Mon'], 'brief' => [$file['id']]]]);
            $order = Order::query()->orderBy('id', 'DESC')->first();
            $this->assertSame('First', $order->getMeta('custom_fields_data')['gift_note']['value'] ?? null, $result['body']);

            $stop = function ($location) {
                throw new \RuntimeException($location);
            };
            add_filter('wp_redirect', $stop, 1);
            try {
                (new \FluentCart\App\Hooks\Handlers\CustomCheckout\CustomCheckout())->handleCustomCheckoutRedirect(['order_hash' => $order->uuid]);
            } catch (\RuntimeException $e) {
                parse_str((string) parse_url($e->getMessage(), PHP_URL_QUERY), $query);
            } finally {
                remove_filter('wp_redirect', $stop, 1);
            }
            $payCart = Cart::query()->where('cart_hash', $query['fct_cart_hash'] ?? '')->first();
            $this->assertSame(['gift_note' => 'First', 'days' => ['Mon']], $payCart->checkout_data['form_data']['custom_fields']);

            // The page shows no file of the new cart, so the brief posts nothing.
            $result = $this->placeOrder($payCart, ['custom_fields' => ['gift_note' => 'Second', 'days' => ['Tue']]]);
            $saved = Order::find($order->id)->getMeta('custom_fields_data');

            $this->assertSame('Second', $saved['gift_note']['value'] ?? null, $result['body']);
            $this->assertSame(['Tue'], $saved['days']['value']);
            $this->assertSame(['brief.pdf'], array_column($saved['brief']['value'], 'name'));
        } finally {
            remove_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
            $folder = Service::getUploadDir()['path'] . wp_hash('fct_checkout_field_files|' . $cart->cart_hash);
            array_map('wp_delete_file', array_merge((array) glob($folder . '/brief/*'), [$folder . '/index.php']));
            is_dir($folder . '/brief') && rmdir($folder . '/brief');
            is_dir($folder) && rmdir($folder);
        }
    }

    // Early payment and reactivation: a locked cart with no order yet, started from the subscription's parent order.
    public function test_a_retry_of_a_cart_started_from_a_parent_order_saves_the_corrections_to_the_new_order(): void
    {
        $uploadUrl = function () {
            return 'https://example.test/upload';
        };
        add_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [['name' => 'brief', 'type' => 'file', 'label' => 'Brief', 'enabled' => true, 'required' => true, 'allow_file_types' => ['pdf']]]);
        });
        $cart = $this->makeCart();
        $payCart = $this->makeCart();
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $file = Service::storeUpload($cart, 'brief', $tmp, 'brief.pdf', []);

        try {
            CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');
            $result = $this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'First', 'days' => ['Mon'], 'brief' => [$file['id']]]]);
            $parent = Order::query()->orderBy('id', 'DESC')->first();
            $this->assertSame('First', $parent->getMeta('custom_fields_data')['gift_note']['value'] ?? null, $result['body']);

            $payCart->checkout_data = ['is_locked' => 'yes'];
            Service::startFromOrder($payCart, $parent);
            $payCart->save();

            $result = $this->placeOrder($payCart, ['custom_fields' => ['gift_note' => 'Typo', 'days' => ['Mon']]]);
            $order = Order::query()->orderBy('id', 'DESC')->first();
            $this->assertNotSame($parent->id, $order->id, $result['body']);
            $saved = $order->getMeta('custom_fields_data');
            $this->assertSame('Typo', $saved['gift_note']['value'] ?? null, $result['body']);
            $this->assertSame(['brief.pdf'], array_column($saved['brief']['value'], 'name'), 'The parent file answers the required field');

            // The saved file is gone; the retry uploads a new one and fixes the answer.
            wp_delete_file(Service::getUploadDir()['path'] . $saved['brief']['value'][0]['file']);
            $new = Service::storeUpload($payCart, 'brief', $tmp, 'new.pdf', []);
            $result = $this->placeOrder($payCart, ['custom_fields' => ['gift_note' => 'Fixed', 'days' => ['Tue'], 'brief' => [$new['id']]]]);

            $this->assertSame($order->id, Order::query()->orderBy('id', 'DESC')->first()->id, 'The retry reuses the new order');
            $saved = Order::find($order->id)->getMeta('custom_fields_data');
            $this->assertSame('Fixed', $saved['gift_note']['value'] ?? null, $result['body']);
            $this->assertSame(['Tue'], $saved['days']['value']);
            $this->assertSame(['new.pdf'], array_column($saved['brief']['value'], 'name'));
            $this->assertSame('First', Order::find($parent->id)->getMeta('custom_fields_data')['gift_note']['value'], 'The parent order is never changed');
        } finally {
            wp_delete_file($tmp);
            remove_filter('fluent_cart/checkout/custom_field_upload_url', $uploadUrl);
            foreach ([$cart, $payCart] as $owner) {
                $folder = Service::getUploadDir()['path'] . wp_hash('fct_checkout_field_files|' . $owner->cart_hash);
                array_map('wp_delete_file', array_merge((array) glob($folder . '/brief/*'), [$folder . '/index.php']));
                is_dir($folder . '/brief') && rmdir($folder . '/brief');
                is_dir($folder) && rmdir($folder);
            }
        }
    }

    public function test_a_retry_with_no_fields_left_removes_the_saved_answers(): void
    {
        $cart = $this->makeCart();
        CheckoutGateway::$forcedPaymentResult = new \WP_Error('declined', 'Declined');
        $this->placeOrder($cart, ['custom_fields' => ['gift_note' => 'Hello']]);
        $order = Order::query()->orderBy('id', 'DESC')->first();
        $this->assertNotEmpty($order->getMeta('custom_fields_data'));

        remove_all_filters('fluent_cart/checkout/custom_fields');
        $this->placeOrder($cart, []);

        $this->assertEmpty($order->fresh()->getMeta('custom_fields_data'));
    }

    public function test_autosave_drops_answers_of_fields_that_no_longer_exist(): void
    {
        $cart = $this->makeCart();
        $cart->checkout_data = array_merge($cart->checkout_data ?: [], ['form_data' => ['custom_fields' => ['old' => 'stale']]]);
        $cart->save();

        $this->bindRequest(['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'custom_fields[gift_note]', 'data_value' => '', 'custom_fields' => ['gift_note' => 'Hi']]);
        CartResource::resetCartCache();
        (new WebCheckoutHandler())->patchCheckoutData();

        $formData = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data'];
        $this->assertArrayNotHasKey('old', $formData['custom_fields']);
        $this->assertSame('Hi', $formData['custom_fields']['gift_note']);
    }

    public function test_autosave_drops_a_removed_field_answer_when_nothing_else_changed(): void
    {
        $cart = $this->makeCart();
        $this->bindRequest(['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'custom_fields[gift_note]', 'data_value' => '', 'custom_fields' => ['gift_note' => 'Hi']]);
        CartResource::resetCartCache();
        (new WebCheckoutHandler())->patchCheckoutData();

        $cart = Cart::query()->where('cart_hash', $cart->cart_hash)->first();
        $cart->checkout_data = array_merge($cart->checkout_data, ['form_data' => array_merge($cart->checkout_data['form_data'], ['custom_fields' => ['gift_note' => 'Hi', 'old' => 'stale']])]);
        $cart->save();

        CartResource::resetCartCache();
        (new WebCheckoutHandler())->patchCheckoutData();

        $formData = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data'];
        $this->assertArrayNotHasKey('old', $formData['custom_fields']);
        $this->assertSame('Hi', $formData['custom_fields']['gift_note']);
    }

    public function test_autosave_with_unchanged_answers_detects_no_changes(): void
    {
        $cart = $this->makeCart();
        $params = ['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'custom_fields[gift_note]', 'data_value' => '', 'custom_fields' => ['gift_note' => 'Hi']];

        $this->bindRequest($params);
        CartResource::resetCartCache();
        (new WebCheckoutHandler())->patchCheckoutData();

        $this->bindRequest($params);
        CartResource::resetCartCache();
        $result = (new WebCheckoutHandler())->patchCheckoutData();

        $this->assertSame('No changes detected', $result['message']);
    }

    public function test_autosave_keeps_cleaned_custom_answers_and_drops_unknown_keys(): void
    {
        $cart = $this->makeCart();

        $this->bindRequest([
            'fct_cart_hash'    => $cart->cart_hash,
            'data_key'      => 'custom_fields[days]',
            'data_value'    => '',
            'custom_fields' => [
                'gift_note' => '<script>x</script>Hello',
                'days'      => ['Tue'],
                'unknown'   => 'nope',
            ],
        ]);
        CartResource::resetCartCache();
        (new WebCheckoutHandler())->patchCheckoutData();

        $formData = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data'];
        $this->assertSame(['gift_note' => 'Hello', 'days' => ['Tue']], $formData['custom_fields']);

        $render = Service::getRenderFields($formData['custom_fields']);
        $this->assertSame('Hello', $render[0]['fields'][0]['value']);
        $this->assertSame(['Tue'], $render[1]['value']);
    }

    private function autosave(Cart $cart, string $note, string $page, int $seq): array
    {
        $this->bindRequest(['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'custom_fields[gift_note]', 'data_value' => '', 'custom_fields' => ['gift_note' => $note], 'fct_save_page' => $page, 'fct_save_seq' => (string) $seq]);
        CartResource::resetCartCache();

        return (new WebCheckoutHandler())->patchCheckoutData();
    }

    private function storedNote(Cart $cart): string
    {
        return Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields']['gift_note'];
    }

    public function test_an_older_save_from_the_same_page_is_skipped(): void
    {
        $cart = $this->makeCart();
        $this->autosave($cart, 'New', 'pagea', 2);

        $result = $this->autosave($cart, 'Old', 'pagea', 1);

        $this->assertSame('No changes detected', $result['message']);
        $this->assertSame('New', $this->storedNote($cart));
    }

    public function test_a_save_from_another_page_is_applied_whatever_its_number(): void
    {
        $cart = $this->makeCart();
        $this->autosave($cart, 'Tab one', 'pagea', 5);

        $this->autosave($cart, 'Tab two', 'pageb', 1);

        $this->assertSame('Tab two', $this->storedNote($cart));
    }

    public function test_a_newer_save_with_no_changes_still_turns_away_an_older_one(): void
    {
        $cart = $this->makeCart();
        $this->autosave($cart, 'Same', 'pagea', 1);
        $this->autosave($cart, 'Same', 'pagea', 3);

        $this->autosave($cart, 'Old', 'pagea', 2);

        $this->assertSame('Same', $this->storedNote($cart));
    }

    public function test_an_older_save_still_running_when_a_newer_one_lands_does_not_overwrite_it(): void
    {
        $cart = $this->makeCart();
        $newer = function ($fillData) use ($cart) {
            // The newer save commits while the older one is still working.
            $stored = Cart::query()->where('cart_hash', $cart->cart_hash)->first();
            $data = $stored->checkout_data;
            $data['form_data']['custom_fields'] = ['gift_note' => 'New'];
            $data['save_stamp'] = ['page' => 'pagea', 'seq' => 2];
            $stored->checkout_data = $data;
            $stored->save();

            return $fillData;
        };
        add_filter('fluent_cart/checkout/before_patch_checkout_data', $newer, 99);

        try {
            $this->autosave($cart, 'Old', 'pagea', 1);
        } finally {
            remove_filter('fluent_cart/checkout/before_patch_checkout_data', $newer, 99);
        }

        $this->assertSame('New', $this->storedNote($cart));
    }

    private function bindRequest(array $params): void
    {
        $app = App::getInstance();
        $request = new FluentRequest($app, $params, []);
        $app->instance(FluentRequest::class, $request);
        $app->instance('request', $request);
    }
}
