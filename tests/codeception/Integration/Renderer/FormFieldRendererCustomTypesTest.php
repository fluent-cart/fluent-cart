<?php

namespace Tests\Integration\Renderer;

use FluentCart\App\Services\Renderer\FormFieldRenderer;
use Tests\Support\DatabaseTestCase;

/**
 * FormFieldRenderer draws the checkout custom field types (phone, radio, dropdown,
 * multi-select, checkbox-group, date, file, hidden, terms-and-conditions).
 */
class FormFieldRendererCustomTypesTest extends DatabaseTestCase
{
    private function render(array $field): string
    {
        ob_start();
        (new FormFieldRenderer())->renderField($field + ['id' => 'f1', 'name' => 'custom_x', 'label' => 'Label']);
        return (string)ob_get_clean();
    }

    public function test_phone_and_dropdown_reuse_tel_and_select(): void
    {
        $this->assertStringContainsString('type="tel"', $this->render(['type' => 'phone']));

        $html = $this->render(['type' => 'dropdown', 'options' => ['A', 'B'], 'value' => 'B']);
        $this->assertStringContainsString('<select', $html);
        $this->assertStringContainsString('name="custom_x"', $html);
        $this->assertMatchesRegularExpression('/<option\s+value="B"\s+selected/', $html);
    }

    public function test_dropdown_has_empty_first_option_but_select_does_not(): void
    {
        $html = $this->render(['type' => 'dropdown', 'options' => ['A'], 'placeholder' => 'Pick one']);
        $this->assertMatchesRegularExpression('/<option value="">\s*Pick one/', $html);
        $this->assertStringContainsString('Select an option', $this->render(['type' => 'dropdown', 'options' => ['A']]));
        $this->assertStringNotContainsString('value=""', $this->render(['type' => 'select', 'options' => [['value' => 'a', 'name' => 'A']]]));
    }

    public function test_value_zero_is_kept_in_input_attributes(): void
    {
        foreach (['radio', 'checkbox-group'] as $type) {
            $this->assertStringContainsString('value="0"', $this->render(['type' => $type, 'options' => ['0', 'A']]), $type);
        }
        $this->assertStringContainsString('value="0"', $this->render(['type' => 'number', 'value' => 0]));
        $this->assertStringNotContainsString('data-max-files', $this->render(['type' => 'file']));
    }

    public function test_number_accepts_decimals(): void
    {
        $this->assertStringContainsString('step="any"', $this->render(['type' => 'number']));
        $this->assertStringNotContainsString('step=', $this->render(['type' => 'text']));
    }

    public function test_required_mark_is_opt_in_and_hidden_from_screen_readers(): void
    {
        $this->assertStringNotContainsString('fct_required_mark', $this->render(['type' => 'text', 'required' => 'yes']));
        $this->assertStringNotContainsString('fct_required_mark', $this->render(['type' => 'text', 'required_mark' => true]));
        foreach (['text', 'radio', 'checkbox-group', 'checkbox', 'dropdown'] as $type) {
            $html = $this->render(['type' => $type, 'options' => ['A'], 'required' => 'yes', 'required_mark' => true]);
            $this->assertStringContainsString('<span class="fct_required_mark" aria-hidden="true">*</span>', $html, $type);
        }
    }

    public function test_multi_select_posts_an_array(): void
    {
        $html = $this->render(['type' => 'multi-select', 'options' => ['A', 'B'], 'value' => ['A', 'B']]);
        $this->assertStringContainsString('name="custom_x[]"', $html);
        $this->assertStringContainsString('multiple', $html);
        $this->assertSame(2, substr_count($html, "selected='selected'"));
        $this->assertStringContainsString('size="2"', $html);
    }

    public function test_searchable_marks_the_select_for_nice_select(): void
    {
        $html = $this->render(['type' => 'dropdown', 'options' => ['A'], 'searchable' => 'yes']);
        $this->assertStringContainsString('data-fct-searchable="yes"', $html);
        $this->assertStringNotContainsString('data-fct-searchable', $this->render(['type' => 'dropdown', 'options' => ['A']]));

        $multi = $this->render(['type' => 'multi-select', 'options' => ['A', 'B'], 'searchable' => 'yes']);
        $this->assertStringContainsString('data-fct-searchable="yes"', $multi);
        $this->assertStringNotContainsString('size=', $multi);
        // NiceSelect matches options by exact text, so the option text has no padding.
        $this->assertStringContainsString('>A</option>', $multi);
    }

    public function test_radio_group_is_labelled(): void
    {
        $html = $this->render(['type' => 'radio', 'options' => ['A', 'B'], 'required' => 'yes', 'value' => 'A']);
        $this->assertStringContainsString('role="radiogroup"', $html);
        $this->assertStringContainsString('aria-labelledby="f1_label"', $html);
        $this->assertStringContainsString('id="f1_label"', $html);
        $this->assertSame(2, substr_count($html, 'type="radio"'));
        $this->assertStringContainsString('name="custom_x"', $html);
        $this->assertSame(1, substr_count($html, 'checked="checked"'));
    }

    public function test_checkbox_group_uses_fieldset_and_array_name(): void
    {
        $html = $this->render(['type' => 'checkbox-group', 'options' => ['A', 'B'], 'value' => ['B']]);
        $this->assertStringContainsString('<fieldset', $html);
        $this->assertStringContainsString('<legend', $html);
        $this->assertSame(2, substr_count($html, 'name="custom_x[]"'));
        $this->assertSame(1, substr_count($html, 'checked="checked"'));
    }

    public function test_date_carries_min_and_max(): void
    {
        $html = $this->render(['type' => 'date', 'min' => '2026-01-01', 'max' => '2026-12-31']);
        $this->assertStringContainsString('type="date"', $html);
        $this->assertStringContainsString('min="2026-01-01"', $html);
        $this->assertStringContainsString('max="2026-12-31"', $html);
    }

    public function test_hidden_has_no_label(): void
    {
        $html = $this->render(['type' => 'hidden', 'value' => 'abc']);
        $this->assertStringContainsString('type="hidden"', $html);
        $this->assertStringContainsString('value="abc"', $html);
        $this->assertStringNotContainsString('<label', $html);
        $this->assertStringNotContainsString('fct_input_wrapper', $html);
    }

    public function test_hidden_carries_id_and_class_and_keeps_zero(): void
    {
        $html = $this->render(['type' => 'hidden', 'name' => 'custom_h', 'id' => 'my_id', 'wrapper_class' => 'a b"', 'value' => '0']);
        $this->assertStringContainsString('id="my_id"', $html);
        $this->assertStringContainsString('class="a b&quot;"', $html);
        $this->assertStringContainsString('value="0"', $html);
    }

    public function test_file_carries_limits(): void
    {
        $html = $this->render(['type' => 'file', 'accept' => ['.pdf', '.png'], 'max_files' => 3, 'max_size' => 5]);
        $this->assertStringContainsString('type="file"', $html);
        $this->assertStringContainsString('accept=".pdf,.png"', $html);
        $this->assertStringContainsString('multiple', $html);
        $this->assertStringContainsString('data-max-files="3"', $html);
        $this->assertStringContainsString('data-max-size="5"', $html);

        $this->assertStringNotContainsString('multiple', $this->render(['type' => 'file', 'max_files' => 1]));
    }

    public function test_file_help_names_only_the_limits_the_field_has(): void
    {
        $help = function (array $field) {
            preg_match('/<p class="fct_file_help"[^>]*>(.*?)<\/p>/', $this->render(['type' => 'file'] + $field), $match);
            return $match[1] ?? '';
        };

        $this->assertSame('Accepted: PDF, JPG, and PNG. Up to 2 MB each. At most 3 files.', $help(['accept' => ['.pdf', '.jpg', '.png'], 'max_size' => '2mb', 'max_files' => 3]));
        $this->assertSame('Accepted: PDF. Up to 500 KB.', $help(['accept' => ['.pdf'], 'max_size' => '500kb', 'max_files' => 1]));
        $this->assertSame('', $help([]), 'No limits, no help line');
    }

    public function test_file_box_counts_files_and_a_full_field_only_turns_its_picker_off(): void
    {
        $file = function ($id) {
            return ['id' => $id, 'name' => $id . '.pdf', 'size' => 1024];
        };

        $html = $this->render(['type' => 'file', 'max_files' => 3, 'files' => [$file('a')]]);
        $this->assertStringContainsString('>Drag more files here or</span>', $html);
        $this->assertStringContainsString('class="fct_file_doc"', $html, 'Each row shows a file icon');
        $this->assertStringNotContainsString('is-full', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="file"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*aria-describedby="f1_hint f1_help f1_files"/', $html);

        $html = $this->render(['type' => 'file', 'max_files' => 2, 'files' => [$file('a'), $file('b')]]);
        $this->assertStringContainsString('2 of 2 files added. Remove one to add another.', $html);
        $this->assertStringContainsString('class="fct_file_control has-files is-full"', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*type="file"[^>]*disabled/', $html);
        $this->assertStringNotContainsString('fct_file_remove" data-fct-file-remove disabled', $html, 'Its files can still be removed');

        $this->assertStringContainsString('File added. Remove it to choose another.', $this->render(['type' => 'file', 'max_files' => 1, 'files' => [$file('a')]]));
        $this->assertStringContainsString('>Drag a file here or</span>', $this->render(['type' => 'file', 'max_files' => 1]));
        $this->assertStringContainsString('>Drag files here or</span>', $this->render(['type' => 'file', 'max_files' => 2]));

        $html = $this->render(['type' => 'file', 'max_files' => 1, 'files' => [$file('a')], 'disabled' => true]);
        $this->assertStringNotContainsString('is-full', $html, 'A disabled field looks disabled, not full');
    }

    public function test_terms_label_is_kses_filtered(): void
    {
        $html = $this->render(['type' => 'terms-and-conditions', 'label' => 'I accept <a href="https://example.com">terms</a><script>alert(1)</script>']);
        $this->assertStringContainsString('type="checkbox"', $html);
        $this->assertStringContainsString('value="Accepted"', $html);
        $this->assertStringContainsString('fct_checkout_agree_terms', $html);
        $this->assertStringContainsString('<a href="https://example.com">terms</a>', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_section_can_skip_the_shared_input_group_and_select_keeps_aria_label(): void
    {
        $section = ['type' => 'section', 'id' => 's1', 'fields' => [['type' => 'dropdown', 'id' => 'f1', 'name' => 'x', 'aria-label' => 'Pick', 'options' => ['A']]]];

        ob_start();
        (new FormFieldRenderer())->renderField($section);
        $joined = (string)ob_get_clean();
        ob_start();
        (new FormFieldRenderer())->renderField($section + ['input_group' => false]);
        $loose = (string)ob_get_clean();

        $this->assertStringContainsString('fct_checkout_input_group', $joined);
        $this->assertStringNotContainsString('fct_checkout_input_group', $loose);
        $this->assertStringContainsString('aria-label="Pick"', $loose);
    }
}

