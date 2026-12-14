<?php

namespace Tests\Integration\CustomCheckout;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Hooks\Handlers\CustomCheckout\CustomCheckout;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersCheckoutFileField;

/**
 * A page that pays an order (pay link, reactivation, early payment) treats custom field answers like the address:
 * it starts with the earlier answers, Place Order saves what is posted, and hidden and unshown answers are kept.
 */
class CustomCheckoutCustomFieldsTest extends DatabaseTestCase
{
    use RendersCheckoutFileField;

    private $carts = [];

    public function setUp(): void
    {
        parent::setUp();
        add_filter('fluent_cart/checkout/custom_field_upload_url', [$this, 'uploadUrl']);
        $this->useFields($this->allFields());
    }

    public function tearDown(): void
    {
        $top = Service::getUploadDir()['path'];
        foreach ($this->carts as $cart) {
            $folder = $top . wp_hash('fct_checkout_field_files|' . $cart->cart_hash);
            foreach ((array) glob($folder . '/*/*') as $path) {
                wp_delete_file($path);
            }
            array_map('rmdir', array_filter((array) glob($folder . '/*'), 'is_dir'));
            wp_delete_file($folder . '/index.php');
            is_dir($folder) && rmdir($folder);
        }
        remove_filter('fluent_cart/checkout/custom_field_upload_url', [$this, 'uploadUrl']);
        remove_all_filters('fluent_cart/checkout/custom_fields');
        parent::tearDown();
    }

    public function uploadUrl()
    {
        return 'https://example.test/upload';
    }

    private function useFields(array $fields): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        add_filter('fluent_cart/checkout/custom_fields', function () use ($fields) {
            return $fields;
        });
    }

    private function field(string $name, string $type, array $extra = []): array
    {
        return array_merge(['name' => $name, 'type' => $type, 'label' => ucfirst($name), 'enabled' => true], $extra);
    }

    // One field of each of the 14 types; the fixed and the URL hidden field are both kinds of `hidden`.
    private function allFields(array $fileExtra = []): array
    {
        $options = ['options' => ['A', 'B']];

        return [
            $this->field('t', 'text'),
            $this->field('e', 'email'),
            $this->field('ta', 'textarea'),
            $this->field('num', 'number'),
            $this->field('ph', 'phone'),
            $this->field('r', 'radio', $options),
            $this->field('dd', 'dropdown', $options),
            $this->field('ms', 'multi-select', $options),
            $this->field('cb', 'checkbox'),
            $this->field('cg', 'checkbox-group', $options),
            $this->field('d', 'date'),
            $this->field('tc', 'terms-and-conditions'),
            $this->field('h', 'hidden', ['default_value' => '{{get.src}}']),
            $this->field('hf', 'hidden', ['default_value' => 'new-fixed']),
            $this->field('f', 'file', array_merge(['allow_file_types' => ['pdf'], 'max_file_allow' => 1, 'file_size_value' => 1, 'file_size_unit' => 'kb'], $fileExtra)),
        ];
    }

    // Answers as the first checkout saved them, with a real uploaded file.
    private function savedValues(): array
    {
        $cart = $this->carts[] = (new CartFactory())->create();
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $stored = Service::storeUpload($cart, 'f', $tmp, 'brief.pdf', []);
        wp_delete_file($tmp);
        $this->assertIsArray($stored, is_wp_error($stored) ? $stored->get_error_message() : '');

        $values = [
            't' => 'Hello', 'e' => 'a@example.test', 'ta' => "one\ntwo", 'num' => '5', 'ph' => '+1 555 123 4567',
            'r' => 'B', 'dd' => 'A', 'ms' => ['A', 'B'], 'cb' => 'Yes', 'cg' => ['B'], 'd' => '2026-01-15',
            'tc' => 'Accepted', 'h' => 'campaign', 'hf' => 'old-fixed',
        ];
        $values['f'] = Service::validateAnswers(['custom_fields' => ['f' => [$stored['id']]]], $cart)['values']['f'];
        $this->assertCount(1, $values['f']);

        return $values;
    }

    private function unpaidOrder(array $values): Order
    {
        $product = (new ProductFactory())->create();
        $order = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);
        (new OrderItemFactory())->create($order->id, ['post_id' => $product->ID, 'object_id' => $product->variants->first()->id]);
        $order->updateMeta('custom_fields_data', Service::formatAnswers($values));

        return $order;
    }

    // The handler ends in wp_redirect() + exit(); stop it at the redirect and load the cart it saved.
    private function payLinkCart(Order $order): Cart
    {
        $stop = function ($location) {
            throw new \RuntimeException($location);
        };
        add_filter('wp_redirect', $stop, 1);
        $location = '';
        try {
            (new CustomCheckout())->handleCustomCheckoutRedirect(['order_hash' => $order->uuid]);
        } catch (\RuntimeException $e) {
            $location = $e->getMessage();
        } finally {
            remove_filter('wp_redirect', $stop, 1);
        }
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $cart = Cart::query()->where('cart_hash', $query['fct_cart_hash'] ?? '')->first();
        $this->assertNotNull($cart);

        return $this->carts[] = $cart;
    }

    private function savedAnswers(Order $order): array
    {
        return array_map(function ($answer) {
            return $answer['value'];
        }, (array) Order::find($order->id)->getMeta('custom_fields_data'));
    }

    private function renderedValues(Cart $cart): array
    {
        $values = [];
        foreach (Service::getRenderFields((array) $cart->checkout_data['form_data']['custom_fields'], null, [], $cart) as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                $values[substr($field['name'], strlen('custom_fields['), -1)] = $field['value'];
            }
        }

        return $values;
    }

    public function test_a_pay_page_file_field_shows_the_order_file_it_keeps(): void
    {
        $values = $this->savedValues();
        $cart = $this->payLinkCart($this->unpaidOrder($values));

        $html = $this->renderedFileField($cart);
        $this->assertStringContainsString('Current file: brief.pdf. Uploading a new file replaces it.', $html, 'The pay page names the file the order keeps');
        $this->assertStringNotContainsString($values['f'][0]['file'], $html, 'Never the stored name or path');

        $data = $cart->checkout_data;
        $data['is_locked'] = 'no';
        $cart->checkout_data = $data;
        $this->assertStringNotContainsString('brief.pdf', $this->renderedFileField($cart), 'A normal checkout is unchanged');
    }

    public function test_a_pay_page_file_field_keeps_the_note_beside_a_replacement_upload(): void
    {
        $cart = $this->payLinkCart($this->unpaidOrder($this->savedValues()));
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->assertIsArray(Service::storeUpload($cart, 'f', $tmp, 'new.pdf', []));
        wp_delete_file($tmp);

        // The CSS hides the note while the list holds the upload; removing the row must bring it back.
        $html = $this->renderedFileField($cart);
        $this->assertStringContainsString('new.pdf', $html, 'The replacement upload is listed');
        $this->assertStringContainsString('Current file: brief.pdf. Uploading a new file replaces it.', $html, 'The kept-file note stays beside the upload');

        // A hidden element named in aria-describedby is still read; one inside a named wrapper is not.
        $this->assertSame(1, preg_match('/<input[^>]*data-fct-file-input[^>]*>/', $html, $picker), 'The field renders one file picker');
        $this->assertSame(1, preg_match('/aria-describedby="([^"]+)"/', $picker[0], $described), 'The picker names a description element');
        $this->assertStringNotContainsString('_kept', $described[1], 'The picker never names the note itself');
        $wrappers = array_filter(explode(' ', $described[1]), function ($id) use ($html) {
            return preg_match('/id="' . preg_quote($id, '/') . '"[^>]*>\\s*<ul[\\s\\S]*?<\\/ul>\\s*<p class="fct_file_kept"/', $html);
        });
        $this->assertCount(1, $wrappers, 'The note follows the file list inside a described wrapper');
    }

    public function test_a_pay_page_file_field_shows_nothing_for_an_order_file_gone_from_disk(): void
    {
        $values = $this->savedValues();
        $cart = $this->payLinkCart($this->unpaidOrder($values));
        wp_delete_file(Service::getUploadDir()['path'] . $values['f'][0]['file']);

        $html = $this->renderedFileField($cart);
        $this->assertStringContainsString('data-fct-file-input', $html, 'The file picker still renders');
        $this->assertStringNotContainsString('brief.pdf', $html, 'A file missing from disk is not offered as kept');
    }

    public function test_the_pay_link_checkout_starts_with_the_order_answers_except_hidden_defaults_and_files(): void
    {
        $values = $this->savedValues();
        $cart = $this->payLinkCart($this->unpaidOrder($values));

        $expected = $values;
        unset($expected['f'], $expected['hf']);
        $this->assertSame($expected, $cart->checkout_data['form_data']['custom_fields']);

        $rendered = $this->renderedValues($cart);
        $this->assertSame(['A', 'B'], $rendered['ms']);
        $this->assertSame(['B'], $rendered['cg']);
        $this->assertSame('B', $rendered['r']);
        $this->assertSame('Yes', $rendered['cb']);
        $this->assertSame('Accepted', $rendered['tc']);
        $this->assertSame('2026-01-15', $rendered['d']);
        $this->assertSame('campaign', $rendered['h']);
        $this->assertSame('new-fixed', $rendered['hf'], 'A fixed hidden field always renders its default');
        $this->assertSame('', $rendered['f']);
    }

    public function test_a_pay_link_without_answers_adds_no_custom_fields(): void
    {
        $order = $this->unpaidOrder([]);
        $order->deleteMeta('custom_fields_data');

        $this->assertArrayNotHasKey('custom_fields', $this->payLinkCart($order)->checkout_data['form_data']);
    }

    public function test_place_order_saves_the_posted_edits_and_keeps_the_order_hidden_and_file_answers(): void
    {
        $this->useFields($this->allFields(['required' => true]));
        $values = $this->savedValues();
        $order = $this->unpaidOrder($values);
        $cart = $this->payLinkCart($order);

        $posted = $cart->checkout_data['form_data']['custom_fields'];
        $posted['h'] = 'fresh';
        $posted['t'] = 'Edited';
        $posted['ms'] = ['B'];
        $posted['cb'] = '';
        $posted['num'] = '9';
        $posted = ['custom_fields' => $posted];

        $result = Service::validateAnswers($posted, $cart);
        $this->assertSame([], $result['errors'], 'An existing file answers a required file field');
        Service::saveAnswers($order, $posted, $cart, $result['values']);

        $saved = $this->savedAnswers($order);
        $this->assertSame('Edited', $saved['t']);
        $this->assertSame(['B'], $saved['ms']);
        $this->assertSame('No', $saved['cb']);
        $this->assertSame('9', $saved['num']);
        $this->assertSame($values['f'], $saved['f']);
        $this->assertSame('campaign', $saved['h'], 'A posted hidden value is ignored');
        $this->assertSame('old-fixed', $saved['hf']);
    }

    public function test_a_posted_hidden_value_is_ignored_and_a_new_upload_replaces_the_order_files(): void
    {
        $values = $this->savedValues();
        $order = $this->unpaidOrder($values);
        $cart = $this->payLinkCart($order);
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $new = Service::storeUpload($cart, 'f', $tmp, 'new.pdf', []);
        wp_delete_file($tmp);
        $this->assertIsArray($new, is_wp_error($new) ? $new->get_error_message() : '');

        $posted = ['custom_fields' => ['h' => 'fresh', 'f' => [$new['id']]]];
        Service::saveAnswers($order, $posted, $cart, Service::validateAnswers($posted, $cart)['values']);

        $saved = $this->savedAnswers($order);
        $this->assertSame($values['h'], $saved['h']);
        $this->assertSame(['new.pdf'], array_column($saved['f'], 'name'));
    }

    public function test_a_pay_page_never_takes_a_posted_hidden_value(): void
    {
        $values = $this->savedValues();
        $order = $this->unpaidOrder($values);
        $cart = $this->payLinkCart($order);
        $posted = ['custom_fields' => ['h' => 'fresh', 'hf' => 'fresh']];

        // An earlier empty answer stays empty.
        $order->updateMeta('custom_fields_data', Service::formatAnswers(['h' => '']));
        $this->assertSame('', Service::validateAnswers($posted, $cart)['values']['h']);

        // No earlier answer: a URL-code default saves '', a fixed default saves the default.
        $order->deleteMeta('custom_fields_data');
        $result = Service::validateAnswers($posted, $cart);
        $this->assertSame('', $result['values']['h']);
        $this->assertSame('new-fixed', $result['values']['hf']);
        Service::saveAnswers($order, $posted, $cart, $result['values']);
        $this->assertSame('', $this->savedAnswers($order)['h']);
    }

    // Reactivation and early payment: the cart has no order yet, its answers come from the parent order.
    public function test_a_cart_started_from_an_earlier_order_saves_to_the_new_order_only(): void
    {
        $values = $this->savedValues();
        $parent = $this->unpaidOrder($values);
        $parent->updateMeta('custom_fields_data', Service::formatAnswers($values) + [
            'gone' => ['label' => 'Gone', 'type' => 'text', 'value' => 'old field'],
        ]);
        $cart = $this->carts[] = (new CartFactory())->create();
        $cart->checkout_data = ['is_locked' => 'yes'];
        Service::startFromOrder($cart, $parent);
        $cart->save();

        $expected = $values;
        unset($expected['f'], $expected['hf']);
        $this->assertSame($expected, $cart->checkout_data['form_data']['custom_fields']);

        $posted = ['custom_fields' => ['t' => 'Edited', 'h' => 'fresh'] + $cart->checkout_data['form_data']['custom_fields']];
        $result = Service::validateAnswers($posted, $cart);
        $this->assertSame([], $result['errors']);
        $new = $this->unpaidOrder([]);
        $new->deleteMeta('custom_fields_data');
        Service::saveAnswers($new, $posted, $cart, $result['values']);

        $saved = $this->savedAnswers($new);
        $this->assertSame('Edited', $saved['t']);
        $this->assertSame('campaign', $saved['h']);
        $this->assertSame('old-fixed', $saved['hf']);
        $this->assertSame($values['f'], $saved['f']);
        $this->assertSame('old field', $saved['gone']);
        $this->assertSame('Hello', $this->savedAnswers($parent)['t'], 'The parent order is never changed');
    }

    public function test_a_new_upload_replaces_order_files_that_are_gone_from_disk(): void
    {
        $values = $this->savedValues();
        $order = $this->unpaidOrder($values);
        $cart = $this->payLinkCart($order);
        wp_delete_file(Service::getUploadDir()['path'] . $values['f'][0]['file']);
        $tmp = wp_tempnam('fct-cf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $new = Service::storeUpload($cart, 'f', $tmp, 'new.pdf', []);
        wp_delete_file($tmp);
        $this->assertIsArray($new, is_wp_error($new) ? $new->get_error_message() : '');

        $posted = ['custom_fields' => ['f' => [$new['id']]]];
        $result = Service::validateAnswers($posted, $cart);
        Service::saveAnswers($order, $posted, $cart, $result['values']);

        $saved = $this->savedAnswers($order)['f'];
        $this->assertSame($result['values']['f'], $saved);
        $this->assertNotSame($values['f'][0]['file'], $saved[0]['file']);
    }

    public function test_an_order_keeps_only_the_files_that_are_left_on_disk(): void
    {
        $values = $this->savedValues();
        $stale = ['file' => 'gone/missing.pdf'] + $values['f'][0];
        $order = $this->unpaidOrder(['f' => array_merge($values['f'], [$stale])] + $values);
        $cart = $this->payLinkCart($order);

        $result = Service::validateAnswers(['custom_fields' => []], $cart);
        Service::saveAnswers($order, ['custom_fields' => []], $cart, $result['values']);

        $this->assertSame($values['f'], $this->savedAnswers($order)['f']);
    }

    public function test_a_required_file_still_blocks_when_the_order_has_no_file_left(): void
    {
        $this->useFields($this->allFields(['required' => true]));
        $values = $this->savedValues();
        $noFile = $values;
        unset($noFile['f']);

        foreach ([$noFile, $values] as $answers) {
            $order = $this->unpaidOrder($answers);
            $cart = $this->payLinkCart($order);
            if (isset($answers['f'])) {
                wp_delete_file(Service::getUploadDir()['path'] . $answers['f'][0]['file']);
            }

            $result = Service::validateAnswers(['custom_fields' => []], $cart);

            $this->assertArrayHasKey('required', $result['errors']['custom_fields[f]']);
        }
    }

    public function test_an_answer_of_a_field_hidden_on_the_pay_link_is_kept(): void
    {
        $this->useFields([
            $this->field('n', 'text'),
            $this->field('x', 'text', ['required' => true, 'show_when' => [[['key' => 'field.n', 'operator' => 'is', 'value' => 'go']]]]),
        ]);
        $order = $this->unpaidOrder(['n' => 'go', 'x' => 'kept']);
        $order->updateMeta('custom_fields_data', Service::formatAnswers(['n' => 'go', 'x' => 'kept']) + [
            'gone' => ['label' => 'Gone', 'type' => 'text', 'value' => 'old field'],
        ]);
        $cart = $this->payLinkCart($order);

        $posted = ['custom_fields' => ['n' => 'stop']];
        $result = Service::validateAnswers($posted, $cart);
        $this->assertSame([], $result['errors'], 'A hidden field is not validated');
        Service::saveAnswers($order, $posted, $cart, $result['values']);

        $this->assertSame(['n' => 'stop', 'x' => 'kept', 'gone' => 'old field'], $this->savedAnswers($order));
    }
}
