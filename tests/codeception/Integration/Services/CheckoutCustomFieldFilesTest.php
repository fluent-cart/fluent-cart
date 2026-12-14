<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * File fields: uploads are checked, stored per cart and field in the private folder, and only this cart's files
 * become an answer.
 */
class CheckoutCustomFieldFilesTest extends DatabaseTestCase
{
    // A 1x1 PNG.
    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private $tmpFiles = [];

    private $carts = [];

    public function setUp(): void
    {
        parent::setUp();
        add_filter('fluent_cart/checkout/custom_field_upload_url', [$this, 'uploadUrl']);
        $this->useFields([$this->fileField()]);
    }

    public function tearDown(): void
    {
        $top = Service::getUploadDir()['path'];
        foreach ($this->carts as $cart) {
            $folder = $top . $this->folder($cart);
            foreach ((array) glob($folder . '/*/*') as $path) {
                wp_delete_file($path);
            }
            array_map('rmdir', array_filter((array) glob($folder . '/*'), 'is_dir'));
            wp_delete_file($folder . '/index.php');
            is_dir($folder) && rmdir($folder);
        }
        foreach ($this->tmpFiles as $path) {
            wp_delete_file($path);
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

    private function fileField(array $extra = []): array
    {
        return array_merge([
            'name'             => 'upload',
            'type'             => 'file',
            'label'            => 'Upload',
            'enabled'          => true,
            'allow_file_types' => ['image', 'pdf'],
            'max_file_allow'   => 2,
            'file_size_value'  => 1,
            'file_size_unit'   => 'kb',
        ], $extra);
    }

    private function folder(Cart $cart): string
    {
        return wp_hash('fct_checkout_field_files|' . $cart->cart_hash);
    }

    // The stored files of a cart's field, as relative paths; only the server knows them.
    private function storedPaths(Cart $cart, string $name = 'upload'): array
    {
        $top = Service::getUploadDir()['path'];

        return array_map(function ($path) use ($top) {
            return substr($path, strlen($top));
        }, array_values(array_filter((array) glob($top . $this->folder($cart) . '/' . $name . '/*'), function ($path) {
            return basename($path) !== 'index.php';
        })));
    }

    private function cart(): Cart
    {
        return $this->carts[] = (new CartFactory())->create();
    }

    private function tmp(string $body): string
    {
        $path = wp_tempnam('fct-cf');
        file_put_contents($path, $body);

        return $this->tmpFiles[] = $path;
    }

    private function png(): string
    {
        return $this->tmp(base64_decode(self::PNG));
    }

    private function pdf(int $padding = 0): string
    {
        return $this->tmp("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n" . str_repeat(' ', $padding));
    }

    public function test_a_valid_upload_is_stored_in_a_guarded_folder_of_its_cart_and_field(): void
    {
        $cart = $this->cart();

        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'My Brief.pdf', []);

        $this->assertIsArray($stored, is_wp_error($stored) ? $stored->get_error_message() : '');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $stored['id']);
        $this->assertSame(['id' => $stored['id'], 'name' => 'My-Brief.pdf', 'size' => filesize(end($this->tmpFiles))], $stored);
        $this->assertSame([$stored], Service::getCartFiles($cart, 'upload'));

        $paths = $this->storedPaths($cart);
        $this->assertCount(1, $paths);
        $this->assertMatchesRegularExpression('#^[a-f0-9]{32}/upload/' . $stored['id'] . '-[A-Za-z0-9]{32}-My-Brief\.pdf$#', $paths[0]);
        $this->assertStringNotContainsString($cart->cart_hash, $paths[0], 'the cart hash opens the cart, so it stays out of paths');

        $top = Service::getUploadDir()['path'];
        $this->assertStringContainsString('Require all denied', (string) file_get_contents($top . '.htaccess'));
        $this->assertFileExists($top . 'index.php');
        $this->assertFileExists($top . $this->folder($cart) . '/index.php');
        $this->assertFileExists($top . $this->folder($cart) . '/upload/index.php');
    }

    public function test_disallowed_types_and_renamed_scripts_are_refused(): void
    {
        $cart = $this->cart();
        $script = $this->tmp("<?php echo 'x';\n");

        foreach (['shell.php' => $script, 'logo.svg' => $this->tmp('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'photo.jpg' => $script, 'brief.pdf' => $script, 'page.html' => $this->tmp('<html></html>'), 'photo.png' => $this->pdf()] as $name => $path) {
            $result = Service::storeUpload($cart, 'upload', $path, $name, []);
            $this->assertWPError($result, $name);
            $this->assertSame('invalid_type', $result->get_error_code(), $name);
        }

        // finfo calls an odd binary "octet-stream" and plain text with PHP in it "text/plain"; WordPress lets both through.
        $this->useFields([$this->fileField(['allow_file_types' => ['pdf', 'doc', 'docx', 'xlsx', 'rtf', 'odt', 'zip', 'txt', 'csv']])]);
        $binary = $this->tmp("\x00\x00\x00\x00<?php echo 1;");
        $textScript = $this->tmp("notes\n<?php system(\$_GET['c']); ?>\n");
        foreach (['brief.pdf' => $binary, 'brief.doc' => $binary, 'brief.docx' => $binary, 'sheet.xlsx' => $binary, 'brief.rtf' => $binary, 'brief.odt' => $binary, 'files.zip' => $binary, 'notes.txt' => $textScript, 'list.csv' => $textScript, 'notes.txt ' => $this->tmp("hi <?= 1 ?>"), 'page.txt' => $this->tmp("a\n<script>alert(1)</script>"), 'page.csv' => $this->tmp("a,b\n<html>")] as $name => $path) {
            $result = Service::storeUpload($cart, 'upload', $path, trim($name), []);
            $this->assertWPError($result, $name);
            $this->assertSame('invalid_type', $result->get_error_code(), $name);
        }
        foreach (['notes.txt' => "Plain notes.\n", 'list.csv' => "a,b\n1,2\n", 'files.zip' => "PK\x03\x04" . str_repeat("\x00", 26)] as $name => $body) {
            $this->assertIsArray(Service::storeUpload($this->cart(), 'upload', $this->tmp($body), $name, []), $name . ' is a real ' . $name);
        }

        // The field allows svg, but core's safe list never does.
        $this->useFields([$this->fileField(['allow_file_types' => ['svg', 'pdf']])]);
        $this->assertSame('invalid_type', Service::storeUpload($cart, 'upload', $this->tmp('<svg xmlns="http://www.w3.org/2000/svg"/>'), 'a.svg', [])->get_error_code());

        $this->assertSame([], Service::getCartFiles($cart, 'upload'));
    }

    public function test_an_oversize_file_is_refused(): void
    {
        $result = Service::storeUpload($this->cart(), 'upload', $this->pdf(2048), 'big.pdf', []);

        $this->assertWPError($result);
        $this->assertSame('too_large', $result->get_error_code());
    }

    public function test_the_count_limit_counts_files_already_on_the_cart(): void
    {
        $cart = $this->cart();

        $this->assertIsArray(Service::storeUpload($cart, 'upload', $this->png(), 'a.png', []));
        $this->assertIsArray(Service::storeUpload($cart, 'upload', $this->pdf(), 'b.pdf', []));
        $third = Service::storeUpload($cart, 'upload', $this->pdf(), 'c.pdf', []);

        $this->assertWPError($third);
        $this->assertSame('too_many', $third->get_error_code());
        $this->assertCount(2, Service::getCartFiles($cart, 'upload'));
    }

    public function test_of_two_uploads_at_once_only_the_one_holding_the_slot_reports_success(): void
    {
        $this->useFields([$this->fileField(['max_file_allow' => 1])]);
        $cart = $this->cart();
        $lock = 'fct_cf_file_' . md5($this->folder($cart) . '/upload');
        // A second connection stands in for the rival upload's request.
        $rival = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        // While the rival holds the slot, this upload stores nothing and does not report success.
        $this->assertSame('1', (string) $rival->get_var($rival->prepare('SELECT GET_LOCK(%s, 0)', $lock)));
        $blocked = Service::storeUpload($cart, 'upload', $this->pdf(), 'mine.pdf', []);
        $rival->get_var($rival->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        $this->assertWPError($blocked);
        $this->assertSame([], $this->storedPaths($cart));

        // The count and the write happen inside the slot, so no rival can slip in between.
        $heldDuringWrite = [];
        $probe = function ($password) use ($rival, $lock, &$heldDuringWrite) {
            $heldDuringWrite[] = (string) $rival->get_var($rival->prepare('SELECT IS_FREE_LOCK(%s)', $lock));
            return $password;
        };
        add_filter('random_password', $probe);
        $first = Service::storeUpload($cart, 'upload', $this->pdf(), 'mine.pdf', []);
        remove_filter('random_password', $probe);
        $this->assertIsArray($first, is_wp_error($first) ? $first->get_error_message() : '');
        // The last two passwords are the stored name's id and secret; earlier ones may be salts.
        $this->assertSame(['0', '0'], array_slice($heldDuringWrite, -2), 'the slot is held while the file is written');
        $this->assertSame('1', (string) $rival->get_var($rival->prepare('SELECT IS_FREE_LOCK(%s)', $lock)), 'the slot is let go');

        $second = Service::storeUpload($cart, 'upload', $this->pdf(), 'other.pdf', []);
        $this->assertWPError($second);
        $this->assertSame('too_many', $second->get_error_code());
        $this->assertSame([$first['id']], array_column(Service::getCartFiles($cart, 'upload'), 'id'));
        $rival->close();
    }

    public function test_a_remove_that_leaves_the_file_reports_an_error(): void
    {
        $cart = $this->cart();
        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'a.pdf', []);

        add_filter('wp_delete_file', '__return_empty_string');
        $result = Service::removeUpload($cart, 'upload', $stored['id']);
        remove_filter('wp_delete_file', '__return_empty_string');

        $this->assertWPError($result);
        $this->assertSame([$stored['id']], array_column(Service::getCartFiles($cart, 'upload'), 'id'));
        $this->assertTrue(Service::removeUpload($cart, 'upload', $stored['id']));
        $this->assertSame([], Service::getCartFiles($cart, 'upload'));
    }

    public function test_a_long_multibyte_name_is_cut_on_a_character_boundary(): void
    {
        // The 3-byte "日" sits across byte 80, where the name is cut.
        $stored = Service::storeUpload($this->cart(), 'upload', $this->pdf(), str_repeat('a', 78) . '日本.pdf', []);

        $this->assertIsArray($stored, is_wp_error($stored) ? $stored->get_error_message() : '');
        $this->assertSame(1, preg_match('//u', $stored['name']));
        $this->assertSame(str_repeat('a', 78) . '.pdf', $stored['name']);
    }

    public function test_only_an_enabled_file_field_shown_on_the_cart_takes_uploads(): void
    {
        $cart = $this->cart();
        $this->useFields([
            ['name' => 'wants', 'type' => 'checkbox', 'label' => 'Wants', 'enabled' => true],
            $this->fileField(['show_when' => [[['key' => 'field.wants', 'operator' => 'is_checked']]]]),
            ['name' => 'note', 'type' => 'text', 'label' => 'Note', 'enabled' => true],
            $this->fileField(['name' => 'off', 'enabled' => false]),
        ]);

        $this->assertSame('invalid_field', Service::storeUpload($cart, 'upload', $this->pdf(), 'a.pdf', [])->get_error_code(), 'hidden by its condition');
        $this->assertSame('invalid_field', Service::storeUpload($cart, 'note', $this->pdf(), 'a.pdf', [])->get_error_code(), 'not a file field');
        $this->assertSame('invalid_field', Service::storeUpload($cart, 'off', $this->pdf(), 'a.pdf', [])->get_error_code(), 'disabled');
        $this->assertSame('invalid_field', Service::storeUpload(null, 'upload', $this->pdf(), 'a.pdf', ['custom_fields' => ['wants' => 'yes']])->get_error_code(), 'no cart');

        $this->assertIsArray(Service::storeUpload($cart, 'upload', $this->pdf(), 'a.pdf', ['custom_fields' => ['wants' => 'yes']]));
    }

    public function test_an_answer_keeps_only_files_this_cart_uploaded_for_this_field(): void
    {
        $cart = $this->cart();
        $other = $this->cart();
        $this->useFields([$this->fileField(), $this->fileField(['name' => 'other'])]);
        $mine = Service::storeUpload($cart, 'upload', $this->pdf(), 'mine.pdf', []);
        $theirs = Service::storeUpload($other, 'upload', $this->pdf(), 'theirs.pdf', []);
        $otherField = Service::storeUpload($cart, 'other', $this->pdf(), 'field.pdf', []);
        $myPath = $this->storedPaths($cart)[0];

        $posted = ['custom_fields' => ['upload' => [
            $theirs['id'],
            $otherField['id'],
            'index.php',
            $myPath,
            basename($myPath),
            '../' . $mine['id'],
            str_repeat('a', 32),
            $mine['id'],
            $mine['id'],
        ]]];
        $result = Service::validateAnswers($posted, $cart);

        $this->assertSame([['file' => $myPath, 'name' => 'mine.pdf', 'size' => $mine['size']]], $result['values']['upload'], 'the order keeps the stored path; the page never sees it');
        $this->assertSame([], $result['errors']);

        // Another cart cannot remove it either, nor can a path.
        $this->assertWPError(Service::removeUpload($other, 'upload', $mine['id']));
        $this->assertWPError(Service::removeUpload($cart, 'other', $mine['id']));
        $this->assertWPError(Service::removeUpload($cart, 'upload', $myPath));
        $this->assertTrue(Service::removeUpload($cart, 'upload', $mine['id']));
        $this->assertSame([], Service::getCartFiles($cart, 'upload'));
        $this->assertCount(1, Service::getCartFiles($other, 'upload'));
    }

    public function test_a_required_file_field_needs_a_file_of_this_cart(): void
    {
        $cart = $this->cart();
        $this->useFields([$this->fileField(['required' => true])]);
        $theirs = Service::storeUpload($this->cart(), 'upload', $this->pdf(), 'theirs.pdf', []);

        $result = Service::validateAnswers(['custom_fields' => ['upload' => [$theirs['id']]]], $cart);

        $this->assertArrayHasKey('required', $result['errors']['custom_fields[upload]']);
    }

    public function test_the_checkout_sees_file_ids_never_stored_names_or_urls(): void
    {
        $cart = $this->cart();
        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'brief.pdf', []);
        $path = $this->storedPaths($cart)[0];

        $items = Service::getRenderFields([], null, [], $cart);
        $field = $items[0]['fields'][0];
        ob_start();
        (new \FluentCart\App\Services\Renderer\FormFieldRenderer())->renderField($field);
        $html = (string) ob_get_clean();

        $this->assertSame('https://example.test/upload', $field['upload_url']);
        $this->assertSame([$stored], $field['files']);
        $this->assertMatchesRegularExpression('/<input[^>]*type="file"[^>]*data-fct-file-input="custom_fields\[upload\]"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="file"[^>]*\sname=/', $html, 'a raw file must never be posted');
        $this->assertStringContainsString('<input type="hidden" name="custom_fields[upload][]" value="' . $stored['id'] . '"', $html);
        $this->assertStringContainsString('aria-label="Remove brief.pdf"', $html);

        $uploadsUrl = wp_upload_dir(null, false)['baseurl'] . '/' . FLUENTCART_UPLOAD_DIR . '/checkout-fields';
        foreach (['upload response' => wp_json_encode($stored), 'checkout html' => $html, 'render data' => wp_json_encode($field)] as $where => $output) {
            $this->assertStringNotContainsString(basename($path), $output, $where);
            $this->assertStringNotContainsString($this->folder($cart), $output, $where);
            $this->assertStringNotContainsString(substr(basename($path), 33, 32), $output, $where . ': the secret part');
            $this->assertStringNotContainsString($uploadsUrl, str_replace('\\/', '/', $output), $where);
        }
    }

    public function test_file_answers_stay_out_of_customer_views_and_smartcodes(): void
    {
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        $order->updateMeta('custom_fields_data', [
            'upload'  => ['label' => 'Upload', 'type' => 'file', 'value' => [['file' => 'a/upload/x.pdf', 'name' => 'x.pdf']]],
            'company' => ['label' => 'Company', 'type' => 'text', 'value' => 'Acme'],
        ]);
        $answers = Order::find($order->id)->getMeta('custom_fields_data');

        $this->assertSame(['Company'], array_column(Service::getCustomerAnswers($answers), 'label'));
        $this->assertSame(['upload', 'company'], array_keys(Service::getDisplayAnswers($answers)), 'the admin view keeps them');
        $this->assertSame('', (string) \FluentCart\App\Services\ShortCodeParser\ShortcodeTemplateBuilder::makeHtml('{{order.custom_field.upload}}', ['order' => Order::find($order->id)]));
    }

    public function test_an_order_file_resolves_only_inside_the_upload_folder(): void
    {
        $cart = $this->cart();
        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'brief.pdf', []);
        $kept = Service::validateAnswers(['custom_fields' => ['upload' => [$stored['id']]]], $cart)['values']['upload'][0];
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        $order->updateMeta('custom_fields_data', [
            'upload' => ['label' => 'Upload', 'type' => 'file', 'value' => [$kept, ['file' => '../../../wp-config.php', 'name' => 'x'], ['file' => dirname($kept['file']) . '/index.php', 'name' => 'x']]],
            'note'   => ['label' => 'Note', 'type' => 'text', 'value' => $kept['file']],
        ]);
        $order = Order::find($order->id);

        $file = Service::getOrderFile($order, 'upload', 0);
        $this->assertSame(['path' => Service::getUploadDir()['path'] . $kept['file'], 'name' => 'brief.pdf'], $file);
        foreach ([['upload', 1], ['upload', 2], ['upload', 3], ['note', 0], ['missing', 0]] as [$name, $index]) {
            $this->assertWPError(Service::getOrderFile($order, $name, $index), $name . ':' . $index);
        }
    }

    public function test_a_signed_file_link_serves_only_its_file_until_it_expires(): void
    {
        $cart = $this->cart();
        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'brief.pdf', []);
        $kept = Service::validateAnswers(['custom_fields' => ['upload' => [$stored['id']]]], $cart)['values']['upload'][0];
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        $order->updateMeta('custom_fields_data', ['upload' => ['label' => 'Upload', 'type' => 'file', 'value' => [$kept]]]);
        $order = Order::find($order->id);

        $link = Service::getSignedFileUrl($order, 'upload', 0);
        $this->assertStringContainsString('fluent-cart=custom-field-file', $link['url']);
        $this->assertStringNotContainsString(basename($kept['file']), $link['url']);
        $this->assertEqualsWithDelta(time() + 7 * DAY_IN_SECONDS, $link['valid_till'], 5);
        $this->assertSame(Service::getOrderFile($order, 'upload', 0), Service::resolveSignedFile($link['url']));

        $tampered = preg_replace('/_signature=[^&]+/', '_signature=' . str_repeat('0', 64), $link['url']);
        $this->assertSame('invalid_link', Service::resolveSignedFile($tampered)->get_error_code());

        $this->assertSame('not_found', Service::resolveSignedFile(Service::getSignedFileUrl($order, 'upload', 1)['url'])->get_error_code());
        $this->assertSame('not_found', Service::resolveSignedFile(Service::getSignedFileUrl($order, 'other', 0)['url'])->get_error_code());

        $expire = function () {
            return -1;
        };
        add_filter('fluent_cart/checkout/custom_field_file_link_validity_in_minutes', $expire);
        $expired = Service::getSignedFileUrl($order, 'upload', 0)['url'];
        remove_filter('fluent_cart/checkout/custom_field_file_link_validity_in_minutes', $expire);
        $this->assertSame('invalid_link', Service::resolveSignedFile($expired)->get_error_code());
    }

    // A failed payment leaves a draft order that lists file X; X is then deleted, by Remove or by the sweep.
    private function draftWithGoneFile(Cart $cart, bool $viaRemove): array
    {
        $stored = Service::storeUpload($cart, 'upload', $this->pdf(), 'old.pdf', []);
        $kept = Service::validateAnswers(['custom_fields' => ['upload' => [$stored['id']]]], $cart)['values'];
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        Service::saveAnswers($order, [], $cart, $kept);
        $this->assertSame($stored['name'], Order::find($order->id)->getMeta('custom_fields_data')['upload']['value'][0]['name']);

        if ($viaRemove) {
            $this->assertTrue(Service::removeUpload($cart, 'upload', $stored['id']));
        } else {
            wp_delete_file(Service::getUploadDir()['path'] . $this->storedPaths($cart)[0]);
        }

        return [$order, $stored];
    }

    public function test_a_file_deleted_after_a_failed_payment_is_gone_from_the_checkout(): void
    {
        foreach ([true, false] as $viaRemove) {
            $cart = $this->cart();
            $this->draftWithGoneFile($cart, $viaRemove);

            $field = Service::getRenderFields([], null, [], $cart)[0]['fields'][0];
            ob_start();
            (new \FluentCart\App\Services\Renderer\FormFieldRenderer())->renderField($field);
            $html = (string) ob_get_clean();

            $this->assertSame([], Service::getCartFiles($cart, 'upload'));
            $this->assertSame([], $field['files']);
            $this->assertStringNotContainsString('old.pdf', $html);
            $this->assertStringNotContainsString('name="custom_fields[upload][]"', $html);
        }
    }

    public function test_a_deleted_file_posted_again_fails_a_required_field(): void
    {
        $this->useFields([$this->fileField(['required' => true])]);
        foreach ([true, false] as $viaRemove) {
            $cart = $this->cart();
            [, $stored] = $this->draftWithGoneFile($cart, $viaRemove);

            $result = Service::validateAnswers(['custom_fields' => ['upload' => [$stored['id']]]], $cart);

            $this->assertArrayHasKey('required', $result['errors']['custom_fields[upload]']);
        }
    }

    public function test_a_deleted_file_posted_again_leaves_the_order_meta_when_not_required(): void
    {
        foreach ([true, false] as $viaRemove) {
            $cart = $this->cart();
            [$order, $stored] = $this->draftWithGoneFile($cart, $viaRemove);

            Service::saveAnswers($order, ['custom_fields' => ['upload' => [$stored['id']]]], $cart);

            $answers = (array) Order::find($order->id)->getMeta('custom_fields_data');
            $this->assertSame([], (array) \FluentCart\Framework\Support\Arr::get($answers, 'upload.value', []));
            $this->assertStringNotContainsString('old.pdf', wp_json_encode($answers));
        }
    }

    public function test_a_new_file_replaces_the_deleted_one_in_the_order_meta(): void
    {
        $cart = $this->cart();
        [$order, $old] = $this->draftWithGoneFile($cart, true);
        $new = Service::storeUpload($cart, 'upload', $this->png(), 'new.png', []);
        $this->assertIsArray($new, is_wp_error($new) ? $new->get_error_message() : '');

        Service::saveAnswers($order, ['custom_fields' => ['upload' => [$old['id'], $new['id']]]], $cart);

        $value = Order::find($order->id)->getMeta('custom_fields_data')['upload']['value'];
        $this->assertSame(['new.png'], array_column($value, 'name'));
        $this->assertStringNotContainsString('old.pdf', wp_json_encode($value));
    }
}
