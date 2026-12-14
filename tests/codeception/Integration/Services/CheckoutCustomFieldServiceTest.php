<?php

namespace Tests\Integration\Services;

use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use Tests\Support\DatabaseTestCase;

class CheckoutCustomFieldServiceTest extends DatabaseTestCase
{
    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('fluent_cart/checkout/custom_sections');
        parent::tearDown();
    }

    // Fields reach the engine only through the filter; this suite runs without Pro.
    private function useFields(array $fields): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        add_filter('fluent_cart/checkout/custom_fields', function () use ($fields) {
            return $fields;
        });
    }

    private function field(string $type, array $extra = []): array
    {
        return array_merge([
            'name'    => str_replace('-', '_', $type),
            'type'    => $type,
            'label'   => ucfirst($type),
            'enabled' => true,
        ], $extra);
    }

    private function callPrivate(string $method, array $args)
    {
        $reflection = new \ReflectionMethod(Service::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(null, $args);
    }

    public function test_file_fields_stay_off_the_checkout_without_an_upload_handler(): void
    {
        $this->useFields([$this->field('file', ['required' => true]), $this->field('text')]);

        $this->assertSame(['text'], array_column(Service::getEnabledFields(), 'name'));
        $this->assertSame([], Service::validateAnswers([])['errors']);
        $this->assertArrayNotHasKey('file', Service::getFormValues(['custom_fields' => ['file' => ['x']]]));
    }

    public function test_without_a_filter_nothing_renders_validates_or_autosaves(): void
    {
        $this->assertSame([], Service::getFields());
        $this->assertSame([], Service::getEnabledFields());
        $this->assertSame([], Service::getRenderFields(['note' => 'x']));
        $this->assertSame(['values' => [], 'errors' => []], Service::validateAnswers(['custom_fields' => ['note' => 'x']]));
        $this->assertSame([], Service::getFormValues(['custom_fields' => ['note' => 'x']]));

        add_filter('fluent_cart/checkout/custom_fields', function () {
            return 'garbage';
        });
        $this->assertSame([], Service::getFields());
    }

    public function test_image_accept_lists_extensions(): void
    {
        $render = $this->callPrivate('toRenderField', [$this->field('file', ['allow_file_types' => ['image', 'pdf']]), []]);
        $accept = $render['accept'];
        $this->assertSame(['.pdf', '.jpg', '.jpeg', '.gif', '.png', '.bmp', '.webp'], $accept);
        $this->assertNotContains('.image', $accept);

        // Types outside core's safe list never reach the page, whatever the field allows.
        $unsafe = $this->callPrivate('toRenderField', [$this->field('file', ['allow_file_types' => ['pdf', 'svg', 'php', 'html', 'exe']]), []]);
        $this->assertSame(['.pdf'], $unsafe['accept']);
    }

    public function test_required_per_type(): void
    {
        $types = ['text', 'email', 'textarea', 'number', 'phone', 'radio', 'dropdown', 'multi-select', 'checkbox', 'checkbox-group', 'date', 'terms-and-conditions'];
        $this->useFields(array_map(function ($type) {
            return $this->field($type, ['required' => true, 'options' => ['A']]);
        }, $types));

        $result = Service::validateAnswers(['custom_fields' => ['checkbox' => 'No', 'terms_and_conditions' => 'Not Accepted']]);

        $this->assertSame([], $result['values']);
        $this->assertCount(12, $result['errors']);
        $this->assertSame('Checkbox is required.', $result['errors']['custom_fields[checkbox]']['required']);

        $result = Service::validateAnswers(['custom_fields' => ['checkbox' => 'Yes', 'terms_and_conditions' => 'Accepted']]);
        $this->assertSame('Yes', $result['values']['checkbox']);
        $this->assertSame('Accepted', $result['values']['terms_and_conditions']);

        // The renderer's native checkbox posts lowercase 'yes'.
        $result = Service::validateAnswers(['custom_fields' => ['checkbox' => 'yes', 'terms_and_conditions' => 'Accepted']]);
        $this->assertSame('Yes', $result['values']['checkbox']);
        $this->assertArrayNotHasKey('custom_fields[checkbox]', $result['errors']);
    }

    public function test_option_membership_and_type_checks(): void
    {
        $this->useFields([
            $this->field('radio', ['options' => ['Red', 'Blue']]),
            $this->field('dropdown', ['options' => ['S', 'M']]),
            $this->field('multi-select', ['options' => ['A', 'B']]),
            $this->field('checkbox-group', ['options' => ['X', 'Y']]),
            $this->field('email'),
            $this->field('number'),
            $this->field('phone'),
        ]);

        $bad = Service::validateAnswers(['custom_fields' => [
            'radio'          => 'Green',
            'dropdown'       => 'XL',
            'multi_select'   => ['A', 'Z'],
            'checkbox_group' => ['X', 'Q'],
            'email'          => 'nope',
            'number'         => '12a',
            'phone'          => '12',
        ]]);
        $this->assertSame([], $bad['values']);
        $this->assertCount(7, $bad['errors']);
        $this->assertSame('Radio is invalid.', $bad['errors']['custom_fields[radio]']['invalid']);

        $good = Service::validateAnswers(['custom_fields' => [
            'radio'          => 'Blue',
            'dropdown'       => 'M',
            'multi_select'   => ['A', 'B'],
            'checkbox_group' => ['Y'],
            'email'          => 'a@example.com',
            'number'         => '4.5',
            'phone'          => '+1 (555) 010-9999',
        ]]);
        $this->assertSame([], $good['errors']);
        $this->assertSame(['A', 'B'], $good['values']['multi_select']);
    }

    public function test_option_filter_changes_render_validation_and_prefill_but_not_the_typed_list(): void
    {
        $this->useFields([
            $this->field('dropdown', ['options' => ['S', 'M'], 'default_value' => '{{get.size}}']),
            $this->field('checkbox-group', ['options' => ['X', 'Y']]),
        ]);
        $seen = [];
        $filter = function ($options, $context) use (&$seen) {
            $seen[$context['field']['name']] = $options;
            if ($context['field']['name'] === 'checkbox_group') {
                return 'garbage';
            }
            // Drop the typed "S" and add "XL"; blank, duplicate and non-scalar entries are dropped.
            return ['M', 'XL', ' ', 'M', ['nested']];
        };
        add_filter('fluent_cart/checkout/custom_field_options', $filter, 10, 2);

        try {
            $items = Service::getRenderFields();
            $this->assertSame(['M', 'XL'], $items[0]['fields'][0]['options'], 'The checkout renders the filtered options');
            $this->assertSame(['X', 'Y'], $items[1]['options'], 'A non-array result keeps the typed list');
            $this->assertSame(['dropdown' => ['S', 'M'], 'checkbox_group' => ['X', 'Y']], $seen, 'The filter receives the typed list');

            $added = Service::validateAnswers(['custom_fields' => ['dropdown' => 'XL', 'checkbox_group' => ['Y']]]);
            $this->assertSame([], $added['errors'], 'An option the filter added is accepted');
            $this->assertSame('XL', $added['values']['dropdown'], 'The added option is saved');

            $removed = Service::validateAnswers(['custom_fields' => ['dropdown' => 'S']]);
            $this->assertArrayHasKey('custom_fields[dropdown]', $removed['errors'], 'A typed option the filter removed is rejected');

            $this->assertSame('XL', Service::getDefaultValue(Service::getFields()[0], ['size' => 'XL']), 'Prefill takes an added option');
            $this->assertSame('', Service::getDefaultValue(Service::getFields()[0], ['size' => 'S']), 'Prefill drops a removed option');
        } finally {
            remove_filter('fluent_cart/checkout/custom_field_options', $filter, 10);
        }

        $this->assertSame(['S', 'M'], Service::getFields()[0]['options'], 'Nothing the filter returned is kept');
    }

    public function test_date_range_and_format(): void
    {
        $this->useFields([$this->field('date', ['min_date' => '2026-01-10', 'max_date' => '2026-01-20'])]);

        $this->assertArrayHasKey('min_date', Service::validateAnswers(['custom_fields' => ['date' => '2026-01-09']])['errors']['custom_fields[date]']);
        $this->assertArrayHasKey('max_date', Service::validateAnswers(['custom_fields' => ['date' => '2026-01-21']])['errors']['custom_fields[date]']);
        $this->assertArrayHasKey('invalid', Service::validateAnswers(['custom_fields' => ['date' => '15/01/2026']])['errors']['custom_fields[date]']);
        $this->assertSame(['date' => '2026-01-15'], Service::validateAnswers(['custom_fields' => ['date' => '2026-01-15']])['values']);
    }

    public function test_hidden_ignores_posted_and_unknown_and_disabled_keys_drop(): void
    {
        $this->useFields([
            $this->field('hidden', ['default_value' => 'utm-x']),
            $this->field('text', ['name' => 'off', 'enabled' => false]),
        ]);

        $result = Service::validateAnswers(['custom_fields' => ['hidden' => 'tampered', 'off' => 'x', 'unknown' => 'y', 'billing_email' => 'z']]);

        $this->assertSame(['hidden' => 'utm-x'], $result['values']);
        $this->assertSame([], $result['errors']);
    }

    public function test_filter_field_names_are_normalised_for_render_and_validation(): void
    {
        $filter = function () {
            return [
                ['type' => 'text', 'name' => 'Company', 'label' => 'Company', 'enabled' => true, 'required' => true],
                'junk',
                ['type' => 'text', 'name' => '', 'enabled' => true],
            ];
        };
        add_filter('fluent_cart/checkout/custom_fields', $filter);
        try {
            $items = Service::getRenderFields();
            $result = Service::validateAnswers(['custom_fields' => ['company' => 'Acme']]);
        } finally {
            remove_filter('fluent_cart/checkout/custom_fields', $filter);
        }

        $this->assertSame('custom_fields[company]', $items[0]['fields'][0]['name']);
        $this->assertSame(['company' => 'Acme'], $result['values']);
        $this->assertSame([], $result['errors']);
    }

    public function test_filter_field_names_stay_bare_and_post_nested(): void
    {
        $this->useFields([
            ['type' => 'text', 'name' => 'gift_note', 'label' => 'Gift note', 'enabled' => true, 'required' => true],
            ['type' => 'text', 'name' => 'billing_email', 'label' => 'Email', 'enabled' => true],
            ['type' => 'text', 'name' => 'Gift_Note', 'label' => 'Duplicate', 'enabled' => true],
        ]);

        $this->assertSame(['gift_note', 'billing_email'], array_column(Service::getEnabledFields(), 'name'));
        $this->assertSame('custom_fields[gift_note]', Service::getRenderFields()[0]['fields'][0]['name']);
        // A core key posted flat is not the custom answer of the same name.
        $result = Service::validateAnswers(['billing_email' => 'core@example.test', 'custom_fields' => ['gift_note' => 'Hi']]);
        $this->assertSame('', $result['values']['billing_email']);
        $this->assertSame('Hi', Service::validateAnswers(['custom_fields' => ['gift_note' => 'Hi']])['values']['gift_note']);
    }

    public function test_format_answers_snapshots_and_public_display_skips_hidden(): void
    {
        $this->useFields([
            $this->field('text', ['label' => 'Gift note']),
            $this->field('hidden', ['default_value' => 'src']),
        ]);

        $answers = Service::formatAnswers(['text' => 'Hi', 'hidden' => 'src', 'gone' => 'x']);

        $this->assertSame([
            'text'   => ['label' => 'Gift note', 'type' => 'text', 'value' => 'Hi'],
            'hidden' => ['label' => 'Hidden', 'type' => 'hidden', 'value' => 'src'],
        ], $answers);

        // The snapshot still reads after the field list is wiped.
        $this->useFields([]);
        $this->assertSame(['text'], array_keys(Service::getDisplayAnswers($answers, true)));
        $this->assertCount(2, Service::getDisplayAnswers($answers));
    }

    public function test_render_fields_put_input_labels_in_the_placeholder_and_keep_choice_labels(): void
    {
        $this->useFields([
            $this->field('text', ['label' => 'Company', 'required' => true, 'placeholder' => 'e.g. Acme']),
            $this->field('radio', ['label' => 'Colour', 'required' => true, 'options' => ['Red']]),
        ]);

        $items = Service::getRenderFields(['text' => 'Acme']);
        $text = $items[0]['fields'][0];

        $this->assertSame(['', 'Company *', 'Company', 'Acme', 'yes'], [$text['label'], $text['placeholder'], $text['aria-label'], $text['value'], $text['required']]);
        $this->assertSame('fct_custom_field_text', $text['id']);
        $this->assertArrayNotHasKey('required_mark', $text);
        $this->assertSame(['radio', 'Colour', true], [$items[1]['type'], $items[1]['label'], $items[1]['required_mark']]);
    }

    public function test_textarea_carries_the_label_marker_for_docked_and_floating_styles(): void
    {
        $this->useFields([$this->field('textarea', ['label' => 'Notes', 'required' => true])]);

        $textarea = Service::getRenderFields([])[0]['fields'][0];

        $this->assertSame(['data-fct-label' => 'Notes *', 'data-fct-field' => 'textarea', 'data-fct-cf' => 'textarea'], $textarea['wrapper_atts']);
    }

    public function test_render_fields_join_consecutive_input_fields_and_a_non_input_field_ends_the_run(): void
    {
        // The `group` key no longer decides joining; Pro may still send it.
        $this->useFields([
            $this->field('text', ['name' => 'a', 'group' => 'x']),
            $this->field('hidden', ['name' => 'h', 'default_value' => 'x']),
            $this->field('email', ['name' => 'b', 'group' => 'y']),
            $this->field('radio', ['name' => 'r', 'options' => ['A']]),
            $this->field('phone', ['name' => 'c']),
            $this->field('date', ['name' => 'i']),
            $this->field('textarea', ['name' => 'g']),
            $this->field('dropdown', ['name' => 'e', 'options' => ['A']]),
        ]);

        $runs = array_map(function ($item) {
            return isset($item['fields']) ? array_column($item['fields'], 'name') : $item['name'];
        }, Service::getRenderFields());

        // Hidden never breaks a run and goes last; a choice field or a labelled date stands alone and ends the run.
        $this->assertSame([['custom_fields[a]', 'custom_fields[b]'], 'custom_fields[r]', ['custom_fields[c]'], ['custom_fields[i]'], ['custom_fields[g]', 'custom_fields[e]'], 'custom_fields[h]'], $runs);
    }

    public function test_group_title_no_longer_renders_a_heading(): void
    {
        // Card titles replace group titles; Pro may still send the key until its card builder ships.
        $this->useFields([
            $this->field('text', ['name' => 'a', 'group' => 'company', 'group_title' => 'Company']),
            $this->field('email', ['name' => 'b', 'group' => 'company']),
        ]);

        $items = Service::getRenderFields();
        $this->assertSame(['sub_section'], array_column($items, 'type'));
        $this->assertSame(['custom_fields[a]', 'custom_fields[b]'], array_column($items[0]['fields'], 'name'));
    }

    public function test_fields_keep_a_known_section_and_lose_an_unknown_one(): void
    {
        add_filter('fluent_cart/checkout/custom_sections', function () {
            return [['id' => 'gift', 'title' => 'Gift']];
        });
        $this->useFields([
            $this->field('text', ['name' => 'a', 'section' => 'basic_info']),
            $this->field('text', ['name' => 'b', 'section' => 'business_details']),
            $this->field('text', ['name' => 'c', 'section' => 'Gift']),
            $this->field('text', ['name' => 'd', 'section' => 'address']),
            $this->field('text', ['name' => 'e', 'section' => 'removed_card']),
            $this->field('text', ['name' => 'f', 'section' => ['basic_info']]),
            $this->field('text', ['name' => 'g']),
        ]);

        $this->assertSame(['basic_info', 'business_details', 'gift', '', '', '', ''], array_column(Service::getFields(), 'section'));
        $this->assertSame(['custom_fields[c]'], array_column(Service::getRenderFields([], 'gift')[0]['fields'], 'name'));
        $this->assertSame(['custom_fields[d]', 'custom_fields[e]', 'custom_fields[f]', 'custom_fields[g]'], array_column(Service::getRenderFields([], '')[0]['fields'], 'name'));
        $this->assertCount(7, Service::getRenderFields()[0]['fields']);
    }

    public function test_business_fields_are_required_and_saved_only_for_a_business_purchase(): void
    {
        $this->useFields([
            $this->field('text', ['name' => 'po', 'required' => true, 'section' => 'business_details']),
            ['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'default_value' => 'x', 'section' => 'business_details'],
            $this->field('text', ['name' => 'note', 'section' => 'basic_info']),
        ]);
        $posted = ['custom_fields' => ['po' => 'PO-1', 'note' => 'Hi']];

        $this->assertSame(['values' => ['note' => ''], 'errors' => []], Service::validateAnswers([]));
        $this->assertSame(['note' => 'Hi'], Service::validateAnswers($posted)['values']);
        $this->assertSame(['note' => 'Hi'], Service::validateAnswers($posted + ['is_business' => 'no'])['values']);

        $this->assertArrayHasKey('custom_fields[po]', Service::validateAnswers(['is_business' => 'yes'])['errors']);
        $this->assertSame(['po' => 'PO-1', 'src' => 'x', 'note' => 'Hi'], Service::validateAnswers($posted + ['is_business' => 'yes'])['values']);

        $original = fluent_cart_get_option('_fc_checkout_fields', [], false);
        $settings = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['b2b_only_mode']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::resetFieldsCache();
        try {
            $this->assertArrayHasKey('custom_fields[po]', Service::validateAnswers([])['errors']);
            $this->assertSame(['po' => 'PO-1', 'src' => 'x', 'note' => 'Hi'], Service::validateAnswers($posted)['values']);
        } finally {
            fluent_cart_update_option('_fc_checkout_fields', $original);
            \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::resetFieldsCache();
        }
    }

    public function test_searchable_reaches_render_data_for_dropdown_and_multi_select(): void
    {
        $this->useFields([
            $this->field('dropdown', ['name' => 'd', 'searchable' => true, 'options' => ['A']]),
            $this->field('multi-select', ['name' => 'm', 'searchable' => true, 'options' => ['A']]),
            $this->field('radio', ['name' => 'r', 'searchable' => true, 'options' => ['A']]),
            $this->field('text', ['name' => 't', 'searchable' => true]),
            $this->field('dropdown', ['name' => 'plain', 'options' => ['A']]),
        ]);

        $items = Service::getRenderFields();
        // A searchable multi-select joins a group like a dropdown; a plain one stands alone.
        $this->assertSame(['yes', 'yes'], [$items[0]['fields'][0]['searchable'], $items[0]['fields'][1]['searchable']]);
        $this->assertArrayNotHasKey('searchable', $items[2]['fields'][1]);

        $this->useFields([
            $this->field('dropdown', ['name' => 'd', 'searchable' => true, 'options' => ['A']]),
            $this->field('multi-select', ['name' => 'm', 'searchable' => true, 'options' => ['A']]),
            $this->field('multi-select', ['name' => 'plain', 'options' => ['A']]),
        ]);
        $this->assertSame([['custom_fields[d]', 'custom_fields[m]'], ['custom_fields[plain]']], array_map(function ($item) {
            return array_column($item['fields'], 'name');
        }, Service::getRenderFields()));
    }

    public function test_render_fields_merge_filter_id_and_class_and_skip_unknown_types(): void
    {
        $filter = function () {
            return [
                ['type' => 'text', 'name' => 'dev', 'label' => 'Dev', 'enabled' => true, 'id' => 'my id"', 'class' => ['dev-a', 'b"<x>']],
                ['type' => 'evil', 'name' => 'evil', 'enabled' => true],
                ['type' => 'text', 'name' => '', 'enabled' => true],
            ];
        };
        add_filter('fluent_cart/checkout/custom_fields', $filter);
        try {
            $items = Service::getRenderFields();
            ob_start();
            (new \FluentCart\App\Services\Renderer\FormFieldRenderer())->renderField($items[0]);
            $html = (string) ob_get_clean();
        } finally {
            remove_filter('fluent_cart/checkout/custom_fields', $filter);
        }

        $this->assertCount(1, $items);
        $this->assertSame('myid', $items[0]['fields'][0]['id']);
        $this->assertStringContainsString('id="myid"', $html);
        $this->assertStringContainsString('class="fct_input_wrapper fct_input_wrapper_text fct_custom_field fct_custom_field_type_text fct_custom_field_name_dev dev-a bx"', $html);
    }

    public function test_a_lone_less_than_sign_is_kept_as_typed_but_never_opens_a_tag(): void
    {
        add_filter('fluent_cart/checkout/custom_sections', function () {
            return [['id' => 'sizes', 'title' => 'Size <10> kg', 'subtitle' => 'Typed &lt; 5']];
        });
        $this->assertSame(['id' => 'sizes', 'title' => 'Size <10> kg', 'subtitle' => 'Typed &lt; 5'], \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getCustomSections()[0]);

        $this->useFields([
            $this->field('text', ['label' => 'Size < 10', 'default_value' => 'Max {{get.max}}']),
            $this->field('textarea'),
            $this->field('dropdown', ['options' => ['< 10', '10+']]),
            $this->field('checkbox-group', ['options' => ['<10>', 'Typed &lt; 5']]),
        ]);

        $result = Service::validateAnswers(['custom_fields' => [
            'text'           => 'Size <10> kg',
            'textarea'       => "a < b\n<img src=x onerror=alert(1) <b>c</b>",
            'dropdown'       => '< 10',
            'checkbox_group' => ['<10>', 'Typed &lt; 5'],
        ]]);
        $this->assertSame([], $result['errors'], 'An option with "<" matches its answer');
        // A "<" that could start a tag stays encoded, so no output can turn it into markup.
        $this->assertSame([
            'text'           => 'Size <10> kg',
            'textarea'       => "a < b\n&lt;img src=x onerror=alert(1) c",
            'dropdown'       => '< 10',
            'checkbox_group' => ['<10>', 'Typed &lt; 5'],
        ], $result['values']);

        $rendered = array_column(Service::getRenderFields($result['values'])[0]['fields'], null, 'name');
        $this->assertSame('< 10', $rendered['custom_fields[dropdown]']['value'], 'The picked option is selected again');
        $this->assertSame('Max < 5', Service::getDefaultValue(Service::getFields()[0], ['max' => '< 5']));
    }
}
