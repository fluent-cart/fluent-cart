<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\EditorShortCodeHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\ShortCodeParser\ShortcodeTemplateBuilder;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * {{order.custom_fields}} and {{order.custom_field.<name>}} in email and PDF templates.
 */
class CustomFieldSmartcodeTest extends DatabaseTestCase
{
    private function makeOrder(?array $answers = null): Order
    {
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        if ($answers !== null) {
            $order->updateMeta('custom_fields_data', $answers);
        }

        return Order::find($order->id);
    }

    private function answers(): array
    {
        return [
            'company' => ['label' => 'Company', 'type' => 'text', 'value' => '<script>alert(1)</script>'],
            'note'    => ['label' => 'Note', 'type' => 'textarea', 'value' => "Line one\nLine two"],
            'phone'   => ['label' => 'Phone', 'type' => 'phone', 'value' => ''],
            'source'  => ['label' => 'Source', 'type' => 'hidden', 'value' => 'secret-ads'],
        ];
    }

    private function render(string $template, Order $order): string
    {
        return (string) ShortcodeTemplateBuilder::makeHtml($template, ['order' => $order]);
    }

    public function test_all_answers_code_renders_escaped_public_answers(): void
    {
        $html = $this->render('{{order.custom_fields}}', $this->makeOrder($this->answers()));

        $this->assertStringContainsString('Company', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('Line one<br />', $html, 'long text keeps line breaks');
        $this->assertStringContainsString('—', $html, 'an empty answer shows a dash');
        $this->assertStringNotContainsString('Source', $html, 'hidden answers never show in the block');
        $this->assertStringNotContainsString('secret-ads', $html);
    }

    public function test_per_field_code_renders_that_answer(): void
    {
        $order = $this->makeOrder($this->answers());

        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $this->render('{{order.custom_field.company}}', $order));
        $this->assertSame('—', $this->render('{{order.custom_field.phone}}', $order));
        $this->assertSame('secret-ads', $this->render('{{order.custom_field.source}}', $order), 'a placed per-field code reads hidden answers');
        $this->assertSame("Line one<br />\nLine two", $this->render('{{order.custom_field.note}}', $order), 'a single long answer keeps its line breaks');
    }

    public function test_missing_answers_render_nothing(): void
    {
        $this->assertSame('', $this->render('{{order.custom_field.unknown}}', $this->makeOrder($this->answers())));

        $order = $this->makeOrder();
        $this->assertSame('', $this->render('{{order.custom_fields}}', $order));
        $this->assertSame('', $this->render('{{order.custom_field.company}}', $order));
    }

    public function test_editor_lists_a_custom_fields_group(): void
    {
        $fields = function () {
            return [
                ['name' => 'company', 'label' => 'Company', 'type' => 'text', 'enabled' => 'yes'],
                ['name' => 'source', 'label' => 'Source', 'type' => 'hidden', 'enabled' => 'yes'],
                ['name' => 'upload', 'label' => 'Upload', 'type' => 'file', 'enabled' => 'yes'],
            ];
        };
        add_filter('fluent_cart/checkout/custom_fields', $fields);

        try {
            $groups = EditorShortCodeHelper::getEmailNotificationShortcodes();
        } finally {
            remove_filter('fluent_cart/checkout/custom_fields', $fields);
        }

        $codes = $groups['custom_fields']['shortcodes'];
        $this->assertArrayHasKey('{{order.custom_fields}}', $codes);
        $this->assertSame('Company', $codes['{{order.custom_field.company}}']);
        $this->assertSame('Source', $codes['{{order.custom_field.source}}']);
        $this->assertArrayNotHasKey('{{order.custom_field.upload}}', $codes, 'file fields wait for uploads');

        $this->assertArrayNotHasKey('custom_fields', EditorShortCodeHelper::getEmailNotificationShortcodes(), 'no fields, no group');
    }
}
