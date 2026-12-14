<?php

namespace FluentCart\App\Services\Renderer;

use FluentCart\Framework\Support\Arr;

class FormFieldRenderer
{
    public function renderField($fieldData = [])
    {

        if (empty($fieldData) || !is_array($fieldData)) {
            return;
        }

        $type = Arr::get($fieldData, 'type');


        switch ($type) {
            case 'section':
                $this->renderSection($fieldData);
                break;
            case 'sub_section':
                $fields = Arr::get($fieldData, 'fields', []);
                $atts = array_filter([
                    'class' => 'fct_form_sub_section_wrapper ' . Arr::get($fieldData, 'wrapper_class', ''),
                    'id'    => Arr::get($fieldData, 'id', '')
                ]);
                if ($fields) {
                    ?>
                    <div <?php RenderHelper::renderAtts($atts); ?>>
                    <?php
                    foreach ($fields as $field) {
                        $this->renderField($field);
                    }
                    echo '</div>';
                }
                break;
            case 'text':
            case 'email':
            case 'tel':
            case 'phone':
            case 'number':
            case 'date':
                $this->renderSingleLineInputField($fieldData);
                break;
            case 'file':
                $this->renderFileField($fieldData);
                break;
            case 'hidden':
                // No wrapper exists, so the developer id and classes go on the input itself.
                $hiddenAttributes = $this->filterAttributes([
                    'type'  => 'hidden',
                    'id'    => Arr::get($fieldData, 'id'),
                    'class' => Arr::get($fieldData, 'wrapper_class'),
                    'name'  => Arr::get($fieldData, 'name', ''),
                    'value' => Arr::get($fieldData, 'value', ''),
                ]);
                if (!empty($fieldData['wrapper_atts'])) {
                    $hiddenAttributes = wp_parse_args($fieldData['wrapper_atts'], $hiddenAttributes);
                }
                echo '<input ';
                RenderHelper::renderAtts($hiddenAttributes);
                echo '/>';
                break;
            case 'radio':
            case 'checkbox-group':
                $this->renderChoiceGroup($fieldData);
                break;
            case 'textarea':
                $this->renderTextareaField($fieldData);
                break;
            case 'checkbox':
            case 'terms-and-conditions':
                $this->renderCheckboxInputField($fieldData);
                break;
            case 'select':
            case 'dropdown':
            case 'multi-select':
                $this->renderSelectField($fieldData);
                break;
            case 'address_select':
                $this->renderAddressSelect($fieldData);
                break;
            case 'cf_slot':
                // Empty place of a custom field the cart hides; a cart change swaps the field in.
                echo '<div ';
                RenderHelper::renderAtts(Arr::get($fieldData, 'wrapper_atts', []));
                echo '></div>';
                break;
            default:
                do_action('fluent_cart/render_custom_form_field', $fieldData);
                break;
        }
    }

    public function renderAddressSelect($fieldData = [])
    {

        (new AddressSelectRenderer(
            Arr::get($fieldData, 'options', []),
            Arr::get($fieldData, 'primary_address'),
            Arr::get($fieldData, 'requirements_fields'),
            Arr::get($fieldData, 'address_type')
        ))
        ->render();
    }

    public function renderSection($sectionData = [])
    {
        if (empty($sectionData) || !is_array($sectionData)) {
            return;
        }

        // Cast so a heading of "0" still shows; empty() would hide it.
        $label = (string) Arr::get($sectionData, 'heading', '');
        // Plain text under the heading, also shown without one.
        $subtitle = (string) Arr::get($sectionData, 'subheading', '');
        $fields = Arr::get($sectionData, 'fields', []);
        $sectionId = Arr::get($sectionData, 'id', '');
        $headingId = $sectionId ? $sectionId . '_heading' : '';
        // false: the fields bring their own input groups (custom fields join only runs of the same group).
        $joinFields = Arr::get($sectionData, 'input_group', true) !== false;

        $wrapperAttributes = array_filter([
            'class' => 'fct_checkout_form_section',
            'id'    => $sectionId
        ]);

        if ($label !== '' && $headingId) {
            $wrapperAttributes['role'] = 'region';
            $wrapperAttributes['aria-labelledby'] = $headingId;
        }
        if ($subtitle !== '' && $sectionId) {
            $wrapperAttributes['aria-describedby'] = $sectionId . '_subtitle';
        }

        if (!empty($sectionData['wrapper_atts'])) {
            $wrapperAttributes = wp_parse_args($sectionData['wrapper_atts'], $wrapperAttributes);
        }
        $wrapperAttributes = $this->withCollapseClass($sectionData, $wrapperAttributes);

         if (empty($fields)) {
             return;
         }
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?> data-fct-checkout-form-section><?php $this->collapseInner($sectionData); ?>
            <?php
                if (!empty($fieldData['before_callback'])) {
                    call_user_func($fieldData['before_callback'], $fieldData);
                }
            ?>
            <?php if ($label !== '' || $subtitle !== '') : ?>
                <div class="fct_form_section_header">
                    <?php if ($label !== '') : ?>
                    <h2 class="fct_form_section_header_label" <?php echo $headingId ? 'id="' . esc_attr($headingId) . '"' : ''; ?>>
                        <?php echo wp_kses_post($label) ?>
                    </h2>
                    <?php endif; ?>
                    <?php if ($subtitle !== '') : ?>
                    <p class="fct_form_section_header_subtitle" <?php echo $sectionId ? 'id="' . esc_attr($sectionId . '_subtitle') . '"' : ''; ?>>
                        <?php echo esc_html($subtitle) ?>
                    </p>
                    <?php endif; ?>
                    <?php if (!empty($sectionData['action_callback'])) {
                        call_user_func($sectionData['action_callback'], $sectionData);
                    } ?>
                </div>
            <?php endif; ?>
            <?php if ($fields): ?>
                <div class="fct_form_section_body">
                    <?php if ($joinFields) : ?><div class="fct_checkout_input_group"><?php endif; ?>
                        <?php
                        foreach ($fields as $field) {
                            $this->renderField($field);
                        }
                        ?>
                    <?php if ($joinFields) : ?></div><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="fct_form_error fct_error_<?php echo esc_attr($sectionId); ?>"></div>
            <?php
            if (!empty($sectionData['after_callback'])) {
                call_user_func($sectionData['after_callback'], $sectionData);
            }
            ?>
        <?php $this->collapseInner($sectionData, true); ?></div>
        <?php
    }

    private function renderSingleLineInputField($fieldData)
    {
        $type = Arr::get($fieldData, 'type', 'text');
        $type = $type === 'phone' ? 'tel' : $type;
        $fieldId = Arr::get($fieldData, 'id', '');

        $inputAttributes = $this->filterAttributes([
            'type'         => $type,
            'class'        => 'fct-input fct-input-' . $type,
            'value'        => Arr::get($fieldData, 'value', ''),
            'placeholder'  => Arr::get($fieldData, 'placeholder', ''),
            'id'           => $fieldId,
            'name'         => Arr::get($fieldData, 'name', ''),
            'autocomplete' => Arr::get($fieldData, 'autocomplete', ''),
            'disabled'     => Arr::get($fieldData, 'disabled', '') === true ? 'disabled' : '',
            'step'         => $type === 'number' ? 'any' : '',
            'min'          => Arr::get($fieldData, 'min', ''),
            'max'          => Arr::get($fieldData, 'max', ''),
        ]);

        $inputAttributes = array_merge($inputAttributes, $this->requiredAtts($fieldData));

        // Only add aria-label if it is not empty
        if (!empty($fieldData['aria-label'])) {
            $inputAttributes['aria-label'] = Arr::get($fieldData, 'aria-label', '');
        }

        if (!empty($fieldData['extra_atts'])) {
            $inputAttributes = wp_parse_args($inputAttributes, $fieldData['extra_atts']);
        }

        $label = Arr::get($fieldData, 'label', '');

        $wrapperAttributes = array_filter([
            'class'          => 'fct_input_wrapper fct_input_wrapper_' . $type,
            'id'             => 'fct_wrapper_' . $fieldId,
            'data-fct-label' => $this->getVisibleLabel($fieldData),
            'data-fct-field' => 'input'
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, $wrapperAttributes);
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php
            if (!empty($fieldData['before_callback'])) {
                call_user_func($fieldData['before_callback'], $fieldData);
            }
            ?>
            <?php if (!empty($label)) : ?>
                <label for="<?php echo esc_attr($fieldId) ?>" class="fct_input_label fct_input_label_<?php echo esc_attr($type) ?>">
                    <?php echo wp_kses_post($label) ?><?php echo $this->getRequiredMark($fieldData); ?>
                </label>
            <?php endif; ?>
            <input <?php RenderHelper::renderAtts($inputAttributes) ?> />
            <?php
            if (!empty($fieldData['after_callback'])) {
                call_user_func($fieldData['after_callback'], $fieldData);
            }
            ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    /**
     * The file input has no name, so the form never posts a raw file: the checkout JS uploads on select and keeps
     * each file's id (never its stored name) in a hidden custom_fields[<name>][] input of the list.
     */
    private function renderFileField($fieldData)
    {
        $fieldId = (string) Arr::get($fieldData, 'id', '');
        $maxFiles = max(1, (int) Arr::get($fieldData, 'max_files', 1));
        $accept = (array) Arr::get($fieldData, 'accept', []);
        $maxSize = (string) Arr::get($fieldData, 'max_size', '');
        $name = (string) Arr::get($fieldData, 'name', '');
        $files = (array) Arr::get($fieldData, 'files', []);
        $count = count($files);
        $full = $count >= $maxFiles;
        $disabled = Arr::get($fieldData, 'disabled', '') === true;
        $listId = $fieldId . '_files';
        $required = Arr::get($fieldData, 'required', '') === 'yes';
        $kept = array_filter((array) Arr::get($fieldData, 'kept_files', []), 'is_string');
        // The picker names a wrapper of list + note: a hidden note inside it is not read, one named directly would be.
        $describedId = $kept ? $fieldId . '_described' : $listId;
        $label = Arr::get($fieldData, 'label', '');
        $help = $this->getFileHelp($accept, $maxSize, $maxFiles);

        $inputAttributes = $this->filterAttributes([
            'type'                => 'file',
            'class'               => 'fct-input fct-input-file',
            'id'                  => $fieldId,
            'accept'              => implode(',', $accept),
            'multiple'            => $maxFiles > 1 ? 'multiple' : '',
            // A full field takes no more files; the box keeps its normal look (is-full), only the button dims.
            'disabled'            => $disabled || $full ? 'disabled' : '',
            // A native required would refuse the form although files are already uploaded; the server checks it.
            'aria-required'       => $required ? 'true' : '',
            // The button is a second <label>; this keeps the field name as the accessible name.
            'aria-labelledby'     => $label ? $fieldId . '_label' : '',
            'aria-describedby'    => implode(' ', array_filter([$fieldId . '_hint', $help ? $fieldId . '_help' : '', $describedId])),
            'data-fct-file-input' => $name,
            'data-upload-url'     => Arr::get($fieldData, 'upload_url', ''),
            'data-max-files'      => Arr::get($fieldData, 'max_files') ? $maxFiles : '',
            'data-max-size'       => $maxSize,
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, [
            'class'          => 'fct_input_wrapper fct_input_wrapper_file',
            'id'             => 'fct_wrapper_' . $fieldId,
            'data-fct-field' => 'file',
        ]);
        $controlClass = 'fct_file_control' . ($count ? ' has-files' : '') . ($full && !$disabled ? ' is-full' : '');
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php if (!empty($label)) : ?>
                <label for="<?php echo esc_attr($fieldId) ?>" id="<?php echo esc_attr($fieldId . '_label') ?>" class="fct_input_label fct_input_label_file">
                    <?php echo wp_kses_post($label) ?><?php echo $this->getRequiredMark($fieldData); ?>
                </label>
            <?php endif; ?>
            <div class="<?php echo esc_attr($controlClass); ?>">
                <input <?php RenderHelper::renderAtts($inputAttributes) ?> />
                <svg class="fct_file_icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M7 18a4.5 4.5 0 0 1-.6-8.96A6 6 0 0 1 18 9.5a4 4 0 0 1-.5 8.5"/><path d="M12 12v8"/><path d="m8.5 15.5 3.5-3.5 3.5 3.5"/></svg>
                <span class="fct_file_hint" id="<?php echo esc_attr($fieldId . '_hint'); ?>" aria-live="polite"><?php echo esc_html($this->getFileHint($count, $maxFiles)); ?></span>
                <label for="<?php echo esc_attr($fieldId) ?>" class="fct_file_button"><?php echo esc_html(_n('Choose file', 'Choose files', $maxFiles, 'fluent-cart')); ?></label>
            </div>
            <?php if ($help) : ?>
                <p class="fct_file_help" id="<?php echo esc_attr($fieldId . '_help'); ?>"><?php echo esc_html($help); ?></p>
            <?php endif; ?>
            <?php if ($kept) : ?><div id="<?php echo esc_attr($describedId); ?>"><?php endif; ?>
            <ul class="fct_file_list" id="<?php echo esc_attr($listId); ?>" data-fct-file-list>
                <?php foreach ($files as $file) : ?>
                    <li class="fct_file_item" data-fct-file="<?php echo esc_attr($file['id']); ?>">
                        <svg class="fct_file_doc" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>
                        <span class="fct_file_name" title="<?php echo esc_attr($file['name']); ?>"><?php echo esc_html($file['name']); ?></span>
                        <span class="fct_file_size"><?php echo esc_html(size_format((int) $file['size'])); ?></span>
                        <button type="button" class="fct_file_remove" data-fct-file-remove <?php disabled($disabled); ?>
                                aria-label="<?php echo esc_attr(sprintf(
                                    /* translators: 1: file name */
                                    __('Remove %1$s', 'fluent-cart'),
                                    $file['name']
                                )); ?>"><?php esc_html_e('Remove', 'fluent-cart'); ?></button>
                        <input type="hidden" name="<?php echo esc_attr($name . '[]'); ?>" value="<?php echo esc_attr($file['id']); ?>" <?php disabled($disabled); ?>/>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($kept) : ?>
                <p class="fct_file_kept"><?php echo esc_html(sprintf(
                    /* translators: 1: file names, comma separated */
                    _n('Current file: %1$s. Uploading a new file replaces it.', 'Current files: %1$s. Uploading a new file replaces them.', count($kept), 'fluent-cart'),
                    implode(', ', $kept)
                )); ?></p>
            </div>
            <?php endif; ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    // Same wording as hintText() in customFieldFiles.js, which updates it as files come and go.
    private function getFileHint($count, $maxFiles)
    {
        if ($count >= $maxFiles) {
            return $maxFiles > 1
                /* translators: 1: files added, 2: most files allowed */
                ? sprintf(__('%1$s of %2$s files added. Remove one to add another.', 'fluent-cart'), $count, $maxFiles)
                : __('File added. Remove it to choose another.', 'fluent-cart');
        }
        if ($count) {
            return __('Drag more files here or', 'fluent-cart');
        }

        return $maxFiles > 1 ? __('Drag files here or', 'fluent-cart') : __('Drag a file here or', 'fluent-cart');
    }

    // "Accepted: PDF and PNG. Up to 1 MB each. At most 3 files." Only the limits the field has.
    private function getFileHelp(array $accept, $maxSize, $maxFiles)
    {
        $parts = [];
        if ($accept) {
            /* translators: 1: file types, e.g. "PDF, JPG and PNG" */
            $parts[] = sprintf(__('Accepted: %1$s.', 'fluent-cart'), wp_sprintf('%l', array_map(function ($ext) {
                return strtoupper(ltrim($ext, '.'));
            }, $accept)));
        }
        if (preg_match('/^(\d+)(kb|mb)$/', $maxSize, $match)) {
            $size = size_format((int) $match[1] * ($match[2] === 'kb' ? KB_IN_BYTES : MB_IN_BYTES));
            $parts[] = $maxFiles > 1
                /* translators: 1: file size, e.g. "2 MB" */
                ? sprintf(__('Up to %1$s each.', 'fluent-cart'), $size)
                /* translators: 1: file size, e.g. "2 MB" */
                : sprintf(__('Up to %1$s.', 'fluent-cart'), $size);
        }
        if ($maxFiles > 1) {
            /* translators: 1: most files allowed */
            $parts[] = sprintf(_n('At most %1$s file.', 'At most %1$s files.', $maxFiles, 'fluent-cart'), $maxFiles);
        }

        return implode(' ', $parts);
    }

    private function renderTextareaField($fieldData)
    {
        $fieldId = Arr::get($fieldData, 'id', '');

        $inputAttributes = $this->filterAttributes([
            'type'         => 'textarea',
            'class'        => 'fct-input fct-input-textarea',
            'placeholder'  => Arr::get($fieldData, 'placeholder', ''),
            'id'           => $fieldId,
            'name'         => Arr::get($fieldData, 'name', ''),
            'autocomplete' => Arr::get($fieldData, 'autocomplete', ''),
            'disabled'     => Arr::get($fieldData, 'disabled', '') === true ? 'disabled' : '',
        ]);

        $inputAttributes = array_merge($inputAttributes, $this->requiredAtts($fieldData));

        // Only add aria-label if it is not empty
        if (!empty($fieldData['aria-label'])) {
            $inputAttributes['aria-label'] = Arr::get($fieldData, 'aria-label', '');
        }

        if (!empty($fieldData['extra_atts'])) {
            $inputAttributes = wp_parse_args($inputAttributes, $fieldData['extra_atts']);
        }

        $label = Arr::get($fieldData, 'label', '');

        $wrapperAttributes = array_filter([
            'class' => 'fct_input_wrapper fct_input_wrapper_textarea',
            'id'    => 'fct_wrapper_' . $fieldId
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, $wrapperAttributes);
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php
            if (!empty($fieldData['before_callback'])) {
                call_user_func($fieldData['before_callback'], $fieldData);
            }
            ?>
            <?php if (!empty($label)) : ?>
                <label for="<?php echo esc_attr($fieldId) ?>"
                       class="fct_input_label fct_input_label_textarea">
                    <?php echo wp_kses_post($label) ?><?php echo $this->getRequiredMark($fieldData); ?>
                </label>
            <?php endif; ?>
            <textarea <?php RenderHelper::renderAtts($inputAttributes) ?>><?php echo esc_textarea(Arr::get($fieldData, 'value', '')); ?></textarea>
            <?php
            if (!empty($fieldData['after_callback'])) {
                call_user_func($fieldData['after_callback'], $fieldData);
            }
            ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    private function renderCheckboxInputField($fieldData)
    {
        $isTerms = Arr::get($fieldData, 'type') === 'terms-and-conditions';
        $checkboxValue = Arr::get($fieldData, 'checkbox_value', $isTerms ? 'Accepted' : 'yes');
        $fieldId = Arr::get($fieldData, 'id', '');

        $inputAttributes = $this->filterAttributes([
            'type'     => 'checkbox',
            'class'    => 'fct-input fct-input-checkbox',
            'id'       => $fieldId,
            'name'     => Arr::get($fieldData, 'name', ''),
            'value'    => $checkboxValue,
            'checked' => Arr::get($fieldData, 'value', '') == $checkboxValue ? 'checked' : '',
            'disabled' => Arr::get($fieldData, 'disabled', '') === true ? 'disabled' : '',
        ]);

        $inputAttributes = array_merge($inputAttributes, $this->requiredAtts($fieldData));

        if (!empty($fieldData['extra_atts'])) {
            $inputAttributes = wp_parse_args($inputAttributes, $fieldData['extra_atts']);
        }

        $label = Arr::get($fieldData, 'label', '');

        $wrapperAttributes = array_filter([
            'class' => 'fct_input_wrapper fct_input_wrapper_textarea' . ($isTerms ? ' fct_checkout_agree_terms' : ''),
            'id'    => 'fct_wrapper_' . $fieldId
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, $wrapperAttributes);
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php
                if (!empty($fieldData['before_callback'])) {
                    call_user_func($fieldData['before_callback'], $fieldData);
                }
            ?>
            <label for="<?php echo esc_attr(Arr::get($fieldData, 'id', '')); ?>" class="fct_input_label fct_input_label_<?php echo $isTerms ? 'checkbox' : 'textarea'; ?>">
                <input <?php RenderHelper::renderAtts($inputAttributes) ?> />
                <?php echo wp_kses_post($label) ?><?php echo $this->getRequiredMark($fieldData); ?>
            </label>
            <?php
            if (!empty($fieldData['after_callback'])) {
                call_user_func($fieldData['after_callback'], $fieldData);
            }
            ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    // `wrapper_class` adds to the default class; `wrapper_atts` replaces whole attributes.
    private function mergeWrapperAtts($fieldData, $wrapperAttributes)
    {
        if (!empty($fieldData['wrapper_class'])) {
            $wrapperAttributes['class'] .= ' ' . $fieldData['wrapper_class'];
        }

        if (!empty($fieldData['wrapper_atts'])) {
            $wrapperAttributes = wp_parse_args($fieldData['wrapper_atts'], $wrapperAttributes);
        }

        return $this->withCollapseClass($fieldData, $wrapperAttributes);
    }

    // `collapse` (open or not) makes the wrapper a .fct-collapse that the checkout opens and closes in place.
    private function withCollapseClass($fieldData, $wrapperAttributes)
    {
        if (isset($fieldData['collapse'])) {
            $wrapperAttributes['class'] = trim(Arr::get($wrapperAttributes, 'class', '') . ' fct-collapse' . ($fieldData['collapse'] ? ' is-open' : ''));
        }

        return $wrapperAttributes;
    }

    // A collapse holds its content in __inner, so padding and borders do not keep a closed one's height.
    private function collapseInner($fieldData, $end = false)
    {
        if (isset($fieldData['collapse'])) {
            echo $end ? '</div>' : '<div class="fct-collapse__inner">';
        }
    }

    // Field name the docked / floating label styles draw from the wrapper; screen readers keep the input's aria-label.
    private function getVisibleLabel($fieldData)
    {
        $text = Arr::get($fieldData, 'placeholder', '');
        if (!$text) {
            $text = Arr::get($fieldData, 'aria-label', '');
        }

        return wp_strip_all_tags(html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8'));
    }

    // Opt-in (`required_mark`) so core fields, which mark required in the placeholder, are unchanged.
    private function getRequiredMark($fieldData)
    {
        if (!Arr::get($fieldData, 'required_mark') || Arr::get($fieldData, 'required', '') !== 'yes') {
            return '';
        }

        return ' <span class="fct_required_mark" aria-hidden="true">*</span>';
    }

    private function renderSelectField($fieldData)
    {
        $fieldId = Arr::get($fieldData, 'id', '');
        $isMulti = Arr::get($fieldData, 'type') === 'multi-select';
        $isSearchable = Arr::get($fieldData, 'searchable') === 'yes';

        $inputAttributes = $this->filterAttributes([
            'class'    => 'fct-input fct-input-select',
            'id'       => $fieldId,
            'name'     => Arr::get($fieldData, 'name', '') . ($isMulti ? '[]' : ''),
            'multiple' => $isMulti ? 'multiple' : '',
            'size'     => $isMulti && !$isSearchable ? min(count((array)Arr::get($fieldData, 'options', [])), 5) : '',
            'data-fct-searchable' => $isSearchable ? 'yes' : '',
            'disabled' => Arr::get($fieldData, 'disabled', '') === true ? 'disabled' : '',
        ]);

        if (!empty($fieldData['aria-label'])) {
            $inputAttributes['aria-label'] = $fieldData['aria-label'];
        }

        $inputAttributes = array_merge($inputAttributes, $this->requiredAtts($fieldData));

        if (!empty($fieldData['extra_atts'])) {
            $inputAttributes = wp_parse_args($inputAttributes, $fieldData['extra_atts']);
        }

        $label = Arr::get($fieldData, 'label', '');
        $options = Arr::get($fieldData, 'options', []);

        $wrapperAttributes = array_filter([
            'class'          => 'fct_input_wrapper fct_input_wrapper_select',
            'id'             => 'fct_wrapper_' . $fieldId,
            'data-fct-label' => $this->getVisibleLabel($fieldData),
            'data-fct-field' => 'select'
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, $wrapperAttributes);
        $selectedValues = array_map('strval', (array)Arr::get($fieldData, 'value', ''));
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php
                if (!empty($fieldData['before_callback'])) {
                    call_user_func($fieldData['before_callback'], $fieldData);
                }
            ?>
            <?php if (!empty($label)) : ?>
                <label for="<?php echo esc_attr($fieldId) ?>"
                       class="fct_input_label fct_input_label_select">
                    <?php echo wp_kses_post($label) ?><?php echo $this->getRequiredMark($fieldData); ?>
                </label>
            <?php endif; ?>
            <select <?php RenderHelper::renderAtts($inputAttributes) ?>>
                <?php if (Arr::get($fieldData, 'type') === 'dropdown') : ?>
                    <option value=""><?php echo esc_html(Arr::get($fieldData, 'placeholder') ?: __('Select an option', 'fluent-cart')); ?></option>
                <?php endif; ?>
                <?php foreach ($options as $option):
                    // Custom fields pass options as plain strings (value = label).
                    $optionValue = is_array($option) ? Arr::get($option, 'value') : $option;
                    $optionName = is_array($option) ? Arr::get($option, 'name') : $option;
                    ?>
                    <?php // One line: NiceSelect matches options by exact text, so no whitespace inside. ?>
                    <option value="<?php echo esc_attr($optionValue); ?>" <?php selected(in_array((string)$optionValue, $selectedValues, true)); ?>><?php echo esc_html($optionName); ?></option>
                <?php endforeach; ?>
            </select>
            <?php
            if (!empty($fieldData['after_callback'])) {
                call_user_func($fieldData['after_callback'], $fieldData);
            }
            ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    // Radio and checkbox-group: options are plain strings (value = label).
    private function renderChoiceGroup($fieldData)
    {
        $isRadio = Arr::get($fieldData, 'type') === 'radio';
        $inputType = $isRadio ? 'radio' : 'checkbox';
        $fieldId = Arr::get($fieldData, 'id', '');
        $name = Arr::get($fieldData, 'name', '') . ($isRadio ? '' : '[]');
        $isRequired = Arr::get($fieldData, 'required', '') === 'yes';
        $label = Arr::get($fieldData, 'label', '');
        $labelId = $fieldId . '_label';
        $selectedValues = array_map('strval', (array)Arr::get($fieldData, 'value', ''));
        $disabled = Arr::get($fieldData, 'disabled', '') === true;

        $wrapperAttributes = array_filter([
            'class' => 'fct_input_wrapper fct_input_wrapper_' . $inputType . '_group',
            'id'    => 'fct_wrapper_' . $fieldId
        ]);

        $wrapperAttributes = $this->mergeWrapperAtts($fieldData, $wrapperAttributes);

        $groupAttributes = $isRadio
            ? ['role' => 'radiogroup', 'aria-labelledby' => $labelId]
            : [];
        if ($isRequired) {
            $groupAttributes['aria-required'] = 'true';
            $groupAttributes['data-required'] = 'yes';
        }
        $tag = $isRadio ? 'div' : 'fieldset';
        ?>
        <div <?php RenderHelper::renderAtts($wrapperAttributes); ?>><?php $this->collapseInner($fieldData); ?>
            <?php
            if (!empty($fieldData['before_callback'])) {
                call_user_func($fieldData['before_callback'], $fieldData);
            }
            ?>
            <<?php echo esc_html($tag); ?> class="fct_input_group" <?php RenderHelper::renderAtts($groupAttributes); ?>>
                <?php if (!empty($label)) : ?>
                    <?php if ($isRadio) : ?>
                        <span id="<?php echo esc_attr($labelId); ?>" class="fct_input_label fct_input_label_radio"><?php echo wp_kses_post($label); ?><?php echo $this->getRequiredMark($fieldData); ?></span>
                    <?php else : ?>
                        <legend id="<?php echo esc_attr($labelId); ?>" class="fct_input_label fct_input_label_checkbox_group"><?php echo wp_kses_post($label); ?><?php echo $this->getRequiredMark($fieldData); ?></legend>
                    <?php endif; ?>
                <?php endif; ?>
                <?php foreach (array_values((array)Arr::get($fieldData, 'options', [])) as $index => $option) :
                    $optionId = $fieldId . '_' . $index;
                    $inputAttributes = $this->filterAttributes([
                        'type'     => $inputType,
                        'class'    => 'fct-input fct-input-' . $inputType,
                        'id'       => $optionId,
                        'name'     => $name,
                        'value'    => $option,
                        'checked'  => in_array((string)$option, $selectedValues, true) ? 'checked' : '',
                        'disabled' => $disabled ? 'disabled' : '',
                    ]);
                    // A native required on every checkbox would demand all of them; the server checks the group.
                    if ($isRadio) {
                        $inputAttributes += array_diff_key($this->requiredAtts($fieldData), ['aria-required' => '']);
                    }
                    ?>
                    <label for="<?php echo esc_attr($optionId); ?>" class="fct_input_label fct_input_label_checkbox">
                        <input <?php RenderHelper::renderAtts($inputAttributes); ?> />
                        <?php echo esc_html($option); ?>
                    </label>
                <?php endforeach; ?>
            </<?php echo esc_html($tag); ?>>
            <?php
            if (!empty($fieldData['after_callback'])) {
                call_user_func($fieldData['after_callback'], $fieldData);
            }
            ?>
        <?php $this->collapseInner($fieldData, true); ?></div>
        <?php
    }

    // Business fields carry `b2b_visible`: `data-b2b-required` lets the B2B toggle set `required` only while the section shows.
    private function requiredAtts($fieldData)
    {
        if (Arr::get($fieldData, 'required', '') !== 'yes') {
            return [];
        }
        $b2bVisible = Arr::get($fieldData, 'b2b_visible');
        $atts = $b2bVisible === null ? [] : ['data-b2b-required' => 'yes'];

        return $b2bVisible === false ? $atts : $atts + ['required' => 'required', 'aria-required' => 'true'];
    }

    // array_filter() would drop the string "0", a valid option or field value.
    private function filterAttributes(array $atts)
    {
        return array_filter($atts, function ($value) {
            return $value !== '' && $value !== null && $value !== false;
        });
    }
}
