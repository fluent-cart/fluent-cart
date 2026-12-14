<?php

namespace FluentCart\App\Services;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\DateTime\DateFormatter;
use FluentCart\App\Services\FileSystem\StoragePath;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\Framework\Http\URL as BaseUrl;
use FluentCart\Framework\Support\Arr;

class CheckoutCustomFieldService
{
    const TYPES = [
        'text', 'email', 'textarea', 'number', 'phone', 'radio', 'dropdown', 'multi-select',
        'checkbox', 'checkbox-group', 'date', 'file', 'hidden', 'terms-and-conditions'
    ];

    const OPTION_TYPES = ['radio', 'dropdown', 'multi-select', 'checkbox-group'];

    const ARRAY_TYPES = ['multi-select', 'checkbox-group', 'file'];

    // Label goes in the placeholder, as on core fields, and the field can join a group.
    const INPUT_TYPES = ['text', 'email', 'phone', 'number', 'textarea', 'dropdown'];

    const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'gif', 'png', 'bmp', 'webp'];

    // The only extensions a file field ever stores, whatever the field allows. No svg, html or scripts.
    const SAFE_FILE_EXTENSIONS = [
        'jpg', 'jpeg', 'gif', 'png', 'bmp', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'zip'
    ];

    // A stored file: its id (the only handle the checkout sees), a random secret, then the shopper's cleaned file name.
    const STORED_FILE = '/^([A-Za-z0-9]{32})-[A-Za-z0-9]{32}-([^\/\\\\]+\.[a-z0-9]+)$/';

    const SEARCHABLE_TYPES = ['dropdown', 'multi-select'];

    // Visible label and no input border; rendered bare, like core's checkbox rows.
    const CHOICE_TYPES = ['radio', 'checkbox-group', 'checkbox', 'terms-and-conditions'];

    // A condition row on another custom field's value: `field.<name>`.
    const FIELD_ROW = 'field.';

    const FIELD_OPERATORS = ['is_filled', 'is_empty', 'is_checked', 'is'];

    // A default value fills these on the checkout page; `{{get.x}}` in it reads the page URL.
    const PREFILL_TYPES = [
        'text', 'email', 'number', 'phone', 'date', 'textarea', 'hidden', 'dropdown', 'radio', 'multi-select', 'checkbox-group'
    ];

    const URL_CODE = '/\{\{get\.([A-Za-z0-9_\-]+)\}\}/';

    public static function getFields(): array
    {
        // Empty unless code adds fields here (FluentCart Pro adds its stored list).
        $fields = apply_filters('fluent_cart/checkout/custom_fields', []);

        // Filter fields arrive uncleaned; one name for the renderer, validator and snapshot. A repeated name keeps the first.
        $clean = [];
        // A missing or unknown card leaves '': the field renders after the cards, as before cards existed.
        $sections = array_merge(['basic_info', 'business_details'], array_column(CheckoutFieldsSchema::getCustomSections(), 'id'));
        foreach ((array) $fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $field['name'] = sanitize_key((string) Arr::get($field, 'name', ''));
            if ($field['name'] === '') {
                continue;
            }
            $section = is_scalar(Arr::get($field, 'section')) ? sanitize_key((string) $field['section']) : '';
            $field['section'] = in_array($section, $sections, true) ? $section : '';
            if (isset($clean[$field['name']])) {
                continue;
            }
            if (in_array(Arr::get($field, 'type'), self::OPTION_TYPES, true)) {
                $typed = array_values(array_filter((array) Arr::get($field, 'options', []), 'is_scalar'));
                /**
                 * Changes the options of a multi-choice custom field (radio, dropdown, multi-select, checkbox-group).
                 * Receives the typed list; the result is used for render, validation, prefill and conditions, but
                 * never saved to the builder. A posted answer not in the returned list is rejected. A non-array
                 * keeps the typed list. Runs on every getFields() call, several times per request: keep it cheap.
                 *
                 * @param string[] $typed
                 * @param array    $context ['field' => array] the field, name and section cleaned
                 */
                $options = apply_filters('fluent_cart/checkout/custom_field_options', $typed, ['field' => $field]);
                $options = is_array($options) ? $options : $typed;
                // Kept as given, like a typed option; one that cleans to empty or to an earlier option is dropped.
                $kept = [];
                foreach (array_filter($options, 'is_scalar') as $option) {
                    $cleaned = self::sanitizeText((string) $option);
                    if ($cleaned !== '' && !isset($kept[$cleaned])) {
                        $kept[$cleaned] = (string) $option;
                    }
                }
                $field['options'] = array_values($kept);
            }
            $clean[$field['name']] = $field;
        }

        return array_values($clean);
    }

    // Render, validation, saving and autosave all read this list.
    public static function getEnabledFields(): array
    {
        // A file field needs an upload handler (FluentCart Pro adds one); without it the field is off everywhere.
        $canUpload = self::getUploadUrl() !== '';

        return array_values(array_filter(self::getFields(), function ($field) use ($canUpload) {
            return is_array($field) && Arr::isTrue($field, 'enabled') && ($canUpload || Arr::get($field, 'type') !== 'file');
        }));
    }

    /**
     * Where the checkout posts a file field's uploads; '' (the default) turns file fields off.
     */
    public static function getUploadUrl(): string
    {
        $url = apply_filters('fluent_cart/checkout/custom_field_upload_url', '');

        return is_string($url) ? esc_url_raw($url) : '';
    }

    // Enabled fields shown on this form data, `required` resolved. The Business Details rule stays with the callers.
    private static function getVisibleFields($cart, array $formData): array
    {
        return array_column(array_filter(self::getFieldStates($cart, $formData), function ($state) {
            return $state['visible'];
        }), 'field');
    }

    /**
     * Each enabled field by name: `rendered` (no cart-side rule hides it), `visible` (shown now, field rows judged on
     * this form's values), `live` (the page judges field rows), the reduced `card`, `show` and `required_when`
     * (true, false, or field-row groups), and `slot`: the refresh key of a field outside custom cards whose rules read
     * the cart (null otherwise). `field.required` comes back resolved for now.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    private static function getFieldStates($cart, array $formData): array
    {
        // A render reads the same states for the card key, its attributes and its fields; judge them once.
        static $memo = [];
        $formData = self::withSavedAddress($formData, $cart);
        $fields = self::getFields();
        $cards = CheckoutFieldsSchema::getCustomSections();
        $key = $cart && $cart->cart_hash ? $cart->cart_hash . '|' . md5(serialize([$formData, $cart->cart_data, $cart->coupons, $fields, $cards])) : null;
        if ($key && isset($memo[$key])) {
            return $memo[$key];
        }

        $judge = [
            'context'  => ['cart' => $cart, 'form_data' => $formData],
            'fields'   => array_column($fields, null, 'name'),
            'cards'    => array_column($cards, null, 'id'),
            'posted'   => self::getPosted($formData),
            'business' => Arr::get($formData, 'is_business') === 'yes' || CheckoutFieldsSchema::isB2BOnlyMode(),
            'reduced'  => [],
            'memo'     => [],
            'visiting' => [],
            'cut'      => false,
        ];

        $states = [];
        foreach (self::getEnabledFields() as $field) {
            $name = $field['name'];
            // A hidden input cannot be typed in, so a stale `required` never blocks Place Order.
            $required = Arr::isTrue($field, 'required') && Arr::get($field, 'type') !== 'hidden';
            $inCard = isset($judge['cards'][$field['section']]);
            $card = $inCard ? self::reduceCard($field['section'], $judge) : true;
            $show = $card === false ? false : self::reduceField($name, 'show', $judge);
            $visible = $show !== false && self::fieldShown($name, $judge);
            $requiredWhen = $show !== false && $required ? self::reduceField($name, 'required', $judge) : false;
            $field['required'] = $visible && self::matchesNow($requiredWhen, $judge);
            $states[$name] = [
                'field'         => $field,
                'rendered'      => $show !== false,
                'visible'       => $visible,
                'live'          => is_array($card) || is_array($show) || is_array($requiredWhen),
                'card'          => $card,
                'show'          => $show,
                'required_when' => $requiredWhen,
                // Built-in cards are rendered once, so such a field is re-sent on its own when the cart changes.
                'slot'          => !$inCard && (self::hasOtherRows(Arr::get($field, 'show_when')) || ($required && self::hasOtherRows(Arr::get($field, 'required_when'))))
                    ? ($show === false ? '' : self::toPageJson([$show, $requiredWhen]))
                    : null,
            ];
        }
        if ($key) {
            $memo[$key] = $states;
        }

        return $states;
    }

    /**
     * A signed-in shopper's form data holds only the picked address id (or nothing, with the primary address
     * preselected), so conditions on address attributes fill its empty billing_* / shipping_* keys from the saved
     * address the page shows, picked as the renderer picks it. Typed values win.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    private static function withSavedAddress(array $formData, $cart): array
    {
        $customer = is_user_logged_in() ? CustomerResource::getCurrentCustomer() : null;
        if (!$customer) {
            return $formData;
        }

        static $filled = [];
        $requireShipping = $cart && $cart->requireShipping();
        $memo = md5(serialize([$formData, $customer->id, $requireShipping, $cart ? $cart->order_id : null]));
        if (isset($filled[$memo])) {
            return $filled[$memo];
        }

        $configs = ['billing' => [
            'product_type'  => $requireShipping ? 'physical' : 'digital',
            'with_shipping' => $requireShipping && Arr::get($formData, 'ship_to_different') !== 'yes',
        ]];
        if (Arr::get($formData, 'ship_to_different') === 'yes') {
            $configs['shipping'] = ['product_type' => 'physical'];
        }

        foreach ($configs as $type => $config) {
            $config += ['type' => $type, $type . '_address_id' => Arr::get($formData, $type . '_address_id', ''), 'order_id' => $cart ? $cart->order_id : null];
            // Only this customer's addresses (or the order being retried) are offered, as on the page.
            $addresses = AddressHelper::getCustomerValidatedAddresses($config, $customer);
            $address = $addresses ? (array) AddressHelper::getPrimaryAddress($addresses, $config, $customer, $type) : [];
            foreach (['country', 'state', 'city', 'postcode', 'address_1', 'address_2', 'phone'] as $key) {
                if ((string) Arr::get($formData, $type . '_' . $key, '') === '' && (string) Arr::get($address, $key, '') !== '') {
                    $formData[$type . '_' . $key] = $address[$key];
                }
            }
        }

        return $filled[$memo] = $formData;
    }

    // One answer per card and cart state in a request; a checkout render asks for every card once per section.
    private static function reduceCard($id, array &$judge)
    {
        static $reduced = [];
        if (array_key_exists('card:' . $id, $judge['reduced'])) {
            return $judge['reduced']['card:' . $id];
        }
        $card = $judge['cards'][$id];
        $cart = $judge['context']['cart'];
        if (!$cart || !$cart->cart_hash) {
            return $judge['reduced']['card:' . $id] = self::reduce(Arr::get($card, 'show_when'), $judge, 'card', 'show', $id);
        }
        $key = $id . '|' . $cart->cart_hash . '|' . md5(serialize([$judge['context']['form_data'], $cart->cart_data, $cart->coupons, Arr::get($card, 'show_when')]));
        if (!array_key_exists($key, $reduced)) {
            $reduced[$key] = self::reduce(Arr::get($card, 'show_when'), $judge, 'card', 'show', $id);
        }

        return $judge['reduced']['card:' . $id] = $reduced[$key];
    }

    private static function reduceField($name, $rule, array &$judge)
    {
        $key = $name . ':' . $rule;
        if (!array_key_exists($key, $judge['reduced'])) {
            $groups = Arr::get($judge['fields'][$name], $rule === 'show' ? 'show_when' : 'required_when');
            $judge['reduced'][$key] = self::reduce($groups, $judge, 'field', $rule, $name);
        }

        return $judge['reduced'][$key];
    }

    /**
     * true, false, or the groups whose other rows pass, each cut to its field rows: the page judges those live.
     * Other rows go to the filter one group at a time; field rows never do.
     */
    private static function reduce($groups, array $judge, $target, $rule, $name)
    {
        if (!is_array($groups) || !$groups || !self::hasFieldRows($groups)) {
            return self::conditionsMatch($groups, $judge['context'], $target, $rule, $name);
        }

        $live = [];
        foreach ($groups as $group) {
            $rows = [];
            $other = [];
            foreach ((array) $group as $row) {
                if (!self::isFieldRow($row)) {
                    $other[] = $row;
                    continue;
                }
                // A row on a deleted field or with an unknown operator is ignored, as the editor shows it.
                $operator = Arr::get($row, 'operator');
                $targetField = Arr::get($judge['fields'], substr($row['key'], strlen(self::FIELD_ROW)));
                if ($targetField && in_array($operator, self::FIELD_OPERATORS, true)) {
                    $value = Arr::get($row, 'value', '');
                    // Cleaned as the target's answer is, so "a<b" meets the stored "a&lt;b".
                    $value = is_scalar($value) ? self::cleanText($targetField, (string) $value) : '';
                    $rows[] = ['key' => $row['key'], 'operator' => $operator, 'value' => $value];
                }
            }
            if ($other && !self::conditionsMatch([$other], $judge['context'], $target, $rule, $name)) {
                continue;
            }
            if (!$rows) {
                return true;
            }
            $live[] = $rows;
        }

        return $live ?: false;
    }

    private static function isFieldRow($row): bool
    {
        return is_array($row) && is_string(Arr::get($row, 'key')) && strpos($row['key'], self::FIELD_ROW) === 0;
    }

    // Names some field or card rule reads through a field row.
    private static function getTargetNames(): array
    {
        $rules = array_merge(
            array_column(self::getFields(), 'show_when'),
            array_column(self::getFields(), 'required_when'),
            array_column(CheckoutFieldsSchema::getCustomSections(), 'show_when')
        );
        $names = [];
        foreach ($rules as $groups) {
            foreach ((array) $groups as $rows) {
                foreach ((array) $rows as $row) {
                    if (self::isFieldRow($row)) {
                        $names[] = substr($row['key'], strlen(self::FIELD_ROW));
                    }
                }
            }
        }

        return $names;
    }

    private static function hasOtherRows($groups): bool
    {
        foreach ((array) $groups as $group) {
            foreach ((array) $group as $row) {
                if (!self::isFieldRow($row)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function hasFieldRows(array $groups): bool
    {
        foreach ($groups as $group) {
            foreach ((array) $group as $row) {
                if (self::isFieldRow($row)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function matchesNow($reduced, array &$judge): bool
    {
        if (!is_array($reduced)) {
            return (bool) $reduced;
        }
        foreach ($reduced as $rows) {
            foreach ($rows as $row) {
                if (!self::rowMatches($row, $judge)) {
                    continue 2;
                }
            }
            return true;
        }

        return false;
    }

    // Mirrored in resources/public/checkout/customFieldConditions.js; the page and Place Order must agree.
    private static function rowMatches(array $row, array &$judge): bool
    {
        $field = $judge['fields'][substr($row['key'], strlen(self::FIELD_ROW))];
        $type = Arr::get($field, 'type');
        $value = self::targetValue($field['name'], $judge);

        switch ($row['operator']) {
            case 'is_filled':
            case 'is_checked':
                return self::isFilled($type, $value);
            case 'is_empty':
                return !self::isFilled($type, $value);
            case 'is':
                if (is_array($value)) {
                    return in_array($row['value'], $value, true);
                }
                if ($type === 'number') {
                    return is_numeric($value) && is_numeric($row['value']) && (float) $value == (float) $row['value'];
                }
                return (string) $value === $row['value'];
        }

        return false;
    }

    // A target the shopper cannot see counts as empty.
    private static function targetValue($name, array &$judge)
    {
        $field = $judge['fields'][$name];
        $type = Arr::get($field, 'type');
        if (!Arr::isTrue($field, 'enabled') || $type === 'file' || !in_array($type, self::TYPES, true)
            || ($field['section'] === 'business_details' && !$judge['business'])
            || !self::fieldShown($name, $judge)) {
            return '';
        }

        // A hidden field's input carries its default; cleaned as the page cleans it.
        $value = self::cleanValue($field, self::isFixedHidden($field) ? Arr::get($field, 'default_value', '') : Arr::get($judge['posted'], $name));
        if (!in_array($type, self::OPTION_TYPES, true)) {
            return $value;
        }
        // The page cannot show an answer that is no longer an option, so it counts as not given.
        $options = self::getCleanOptions($field);
        if (is_array($value)) {
            return array_values(array_intersect($value, $options));
        }

        return in_array($value, $options, true) ? $value : '';
    }

    private static function fieldShown($name, array &$judge): bool
    {
        return self::guarded('field:' . $name, function () use ($name, &$judge) {
            $section = $judge['fields'][$name]['section'];
            $cardShown = !isset($judge['cards'][$section]) || self::guarded('card:' . $section, function () use ($section, &$judge) {
                return self::matchesNow(self::reduceCard($section, $judge), $judge);
            }, $judge);

            return $cardShown && self::matchesNow(self::reduceField($name, 'show', $judge), $judge);
        }, $judge);
    }

    /**
     * Loop guard: an item reached again while it is judged counts as hidden. A result that met such a cut depends
     * on the path, so it is not memoised; the checkout JS does the same, so both agree on loops.
     */
    private static function guarded($key, callable $judgeIt, array &$judge): bool
    {
        if (array_key_exists($key, $judge['memo'])) {
            return $judge['memo'][$key];
        }
        if (isset($judge['visiting'][$key])) {
            $judge['cut'] = true;
            return false;
        }

        $outerCut = $judge['cut'];
        $judge['cut'] = false;
        $judge['visiting'][$key] = true;
        $result = (bool) $judgeIt();
        unset($judge['visiting'][$key]);
        if (!$judge['cut']) {
            $judge['memo'][$key] = $result;
        }
        $judge['cut'] = $judge['cut'] || $outerCut;

        return $result;
    }

    private static function isFilled($type, $value): bool
    {
        if ($type === 'checkbox') {
            return $value === 'Yes';
        }
        if ($type === 'terms-and-conditions') {
            return $value === 'Accepted';
        }

        return $value !== '' && $value !== [];
    }

    /**
     * Key of a card's rendered fields; the checkout keeps a card whose key matches, so typing survives. Field-row
     * results (judged live) and hidden-type fields (never shown) stay out of it, unless a field row reads that hidden
     * field: the page needs its input then.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    public static function getVisibleKey($cart, $section): string
    {
        $names = [];
        $card = null;
        $targets = self::getTargetNames();
        foreach (self::getSectionStates($cart, $section) as $name => $state) {
            $card = $state['card'];
            if (Arr::get($state['field'], 'type') === 'hidden' && !in_array($name, $targets, true)) {
                continue;
            }
            $names[] = $state['live']
                ? $name . '?' . self::toPageJson([is_array($state['show']) ? $state['show'] : null, self::getPageRequired($state)])
                : $name . ($state['field']['required'] ? '*' : '');
        }
        if (is_array($card)) {
            $names[] = '?' . self::toPageJson($card);
        }
        sort($names);

        return implode(',', $names);
    }

    /**
     * Wrapper attributes of a custom card holding live conditions: the page closes it when its own condition fails or
     * none of its fields shows. `collapse` (open now or not) is for the renderer, not an attribute.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    public static function getCardAtts($cart, $section): array
    {
        $atts = [];
        $shown = false;
        foreach (self::getSectionStates($cart, $section) as $state) {
            if (is_array($state['card']) || is_array($state['show'])) {
                $atts['data-fct-cf-card'] = $section;
            }
            if (is_array($state['card'])) {
                $atts['data-fct-show-when'] = self::toPageJson($state['card']);
            }
            $shown = $shown || ($state['visible'] && Arr::get($state['field'], 'type') !== 'hidden');
        }
        if ($atts) {
            $atts['collapse'] = $shown;
        }

        return $atts;
    }

    // Rendered field states of one card, judged on the cart's form data.
    private static function getSectionStates($cart, $section): array
    {
        $formData = $cart ? (array) Arr::get($cart->checkout_data, 'form_data', []) : [];

        return array_filter(self::getFieldStates($cart, $formData), function ($state) use ($section) {
            return $state['rendered'] && $state['field']['section'] === $section;
        });
    }

    // esc_attr() keeps an entity such as "&lt;" as is, so the browser would decode it; a hex-escaped & survives.
    private static function toPageJson($value): string
    {
        return (string) wp_json_encode($value, JSON_HEX_AMP);
    }

    // The page's required rule for a live field: field-row groups, `[[]]` when always, null when never.
    private static function getPageRequired(array $state)
    {
        if ($state['required_when'] === false) {
            return null;
        }

        return $state['required_when'] === true ? [[]] : $state['required_when'];
    }

    // The conditions engine is FluentCart Pro's; free only asks. Empty groups mean no condition and never ask.
    private static function conditionsMatch($groups, array $context, $target, $rule, $name): bool
    {
        if (!is_array($groups) || !$groups) {
            return true;
        }

        return (bool) apply_filters('fluent_cart/checkout/custom_field_conditions_match', true, $groups, $context + [
            'target' => $target,
            'rule'   => $rule,
            'name'   => $name,
        ]);
    }

    // Custom cards that hold any condition, so the checkout can refresh them when the cart changes.
    public static function getConditionalSections(): array
    {
        $cards = CheckoutFieldsSchema::getCustomSections();
        $ids = array_column(array_filter($cards, function ($card) {
            return !empty($card['show_when']);
        }), 'id');
        foreach (self::getEnabledFields() as $field) {
            if (Arr::get($field, 'show_when') || Arr::get($field, 'required_when')) {
                $ids[] = $field['section'];
            }
        }

        // Fields outside custom cards refresh one by one (getSlots()).
        return array_values(array_intersect(array_column($cards, 'id'), $ids));
    }

    /**
     * Slot keys by field name, for the fields outside custom cards whose rules read the cart: each is re-sent as its
     * own fragment, swapped only when its key changes. '' = not rendered (an empty placeholder holds its place).
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    public static function getSlots($cart): array
    {
        $formData = $cart ? (array) Arr::get($cart->checkout_data, 'form_data', []) : [];

        return array_filter(array_map(function ($state) {
            return $state['slot'];
        }, self::getFieldStates($cart, $formData)), 'is_string');
    }

    /**
     * Renderer items for the enabled fields. Render them in a section with `input_group => false`:
     * consecutive input fields share one joined input group (`joinable` item), any other field ends it:
     * a labelled bordered field gets its own group, a choice field stands alone. Hidden fields go last.
     * A slot field (getSlots()) a cart rule hides leaves an empty placeholder in its place.
     *
     * Inputs post nested as custom_fields[<name>], so a name never collides with a core key.
     *
     * @param array $values name => value to prefill.
     * @param string|null $section Only this card's fields ('' = no card); null = all.
     * @param array $builtIns A field card's built-in inputs: key => [renderer field or callable, ...], default order.
     *                        They join input runs like custom inputs; a group holding one gets `built_in`.
     * @param \FluentCart\App\Models\Cart|null $cart Conditions are judged on its form data.
     */
    public static function getRenderFields(array $values = [], $section = null, array $builtIns = [], $cart = null): array
    {
        $custom = [];
        $formData = $cart ? (array) Arr::get($cart->checkout_data, 'form_data', []) : [];
        foreach (self::getFieldStates($cart, $formData) as $name => $state) {
            if (($state['rendered'] || $state['slot'] !== null) && ($section === null || $state['field']['section'] === $section)) {
                $custom['custom:' . $name] = $state;
            }
        }

        // The card's saved order first; what it leaves out follows: built-ins, then custom fields.
        $entries = $builtIns + $custom;
        $saved = $section ? array_intersect(CheckoutFieldsSchema::getFieldOrder($section), array_keys($entries)) : [];
        $keys = array_unique(array_merge($saved, array_keys($entries)));

        $items = [];
        $hidden = [];
        $joinable = false;

        foreach ($keys as $key) {
            if (isset($builtIns[$key])) {
                foreach ((array) $builtIns[$key] as $data) {
                    if ($joinable) {
                        $items[count($items) - 1]['fields'][] = $data;
                        $items[count($items) - 1]['built_in'] = true;
                        continue;
                    }
                    $items[] = [
                        'type'          => 'sub_section',
                        'wrapper_class' => 'fct_checkout_input_group',
                        'fields'        => [$data],
                        'joinable'      => true,
                        'built_in'      => true,
                    ];
                    $joinable = true;
                }
                continue;
            }

            $field = $custom[$key]['field'];
            $data = self::toRenderField($field, $values);
            if (!$data) {
                continue;
            }
            if ($field['type'] === 'file') {
                $data['files'] = self::getCartFiles($cart, $field['name']);
                // Names of the pay page's order files that validateAnswers() keeps; the CSS hides the note while an upload replaces them.
                $data['kept_files'] = array_column((array) self::getKeptAnswer((array) self::getPayPageAnswers($cart), $field), 'name');
            }
            // Laid out as the field would be, so a cart change swaps it in place.
            $data = $custom[$key]['rendered'] ? self::withLiveAtts($data, $custom[$key]) : self::toPlaceholder($field, $custom[$key]['slot']);

            $type = $field['type'];
            if ($type === 'hidden') {
                $hidden[] = $data;
                continue;
            }

            if (in_array($type, self::CHOICE_TYPES, true)) {
                $items[] = $data;
                $joinable = false;
                continue;
            }

            $isInput = self::isInputField($field);
            if ($isInput && $joinable) {
                $items[count($items) - 1]['fields'][] = $data;
                continue;
            }

            $items[] = [
                'type'          => 'sub_section',
                'wrapper_class' => 'fct_checkout_input_group fct_custom_field_group',
                'fields'        => [$data],
                'joinable'      => $isInput,
            ];
            $joinable = $isInput;
        }

        return array_merge($items, $hidden);
    }

    // A searchable multi-select looks like a bordered dropdown, so it takes the input-field treatment.
    private static function isInputField(array $field): bool
    {
        $type = Arr::get($field, 'type');

        return in_array($type, self::INPUT_TYPES, true)
            || ($type === 'multi-select' && Arr::isTrue($field, 'searchable'));
    }

    /**
     * `data-fct-cf` on every field; a live one also gets its reduced conditions as JSON for the checkout JS. One with a
     * show rule renders as a collapse, closed (inputs disabled, so they post nothing) when the server judges it hidden now.
     */
    private static function withLiveAtts(array $data, array $state): array
    {
        $atts = ['data-fct-cf' => $state['field']['name']];
        if ($state['slot'] !== null) {
            $atts += ['data-fct-cf-slot' => $state['field']['name'], 'data-fct-cf-key' => $state['slot']];
        }
        if ($state['live']) {
            if (is_array($state['show'])) {
                $atts['data-fct-show-when'] = self::toPageJson($state['show']);
                $data['collapse'] = $state['visible'];
            }
            $required = self::getPageRequired($state);
            if ($required !== null) {
                $atts['data-fct-required-when'] = self::toPageJson($required);
                if (isset($data['aria-label'])) {
                    // The page rebuilds "Label *" placeholders from it.
                    $atts['data-fct-cf-label'] = $data['aria-label'];
                }
            }
            if (!$state['visible']) {
                $data['disabled'] = true;
            }
        }
        $data['wrapper_atts'] = (array) Arr::get($data, 'wrapper_atts', []) + $atts;

        return $data;
    }

    // No name and no data-fct-cf: posts nothing and reads as no field. A hidden-type one stays an input, kept with the hidden ones.
    private static function toPlaceholder(array $field, string $slot): array
    {
        $atts = ['data-fct-cf-slot' => $field['name'], 'data-fct-cf-key' => $slot];
        if ($field['type'] === 'hidden') {
            return ['type' => 'hidden', 'wrapper_atts' => $atts + ['disabled' => '']];
        }

        return ['type' => 'cf_slot', 'wrapper_atts' => ['class' => 'fct_custom_field', 'hidden' => ''] + $atts];
    }

    /**
     * Filter fields arrive uncleaned, so every key but the name (normalised in getFields()) is read defensively here.
     */
    private static function toRenderField(array $field, array $values): array
    {
        $type = Arr::get($field, 'type');
        $name = (string) $field['name'];
        if (!in_array($type, self::TYPES, true)) {
            return [];
        }

        $text = function ($key) use ($field) {
            $value = Arr::get($field, $key, '');
            return is_scalar($value) ? (string) $value : '';
        };

        $label = $text('label');
        $isRequired = Arr::isTrue($field, 'required');
        $id = sanitize_html_class($text('id')) ?: 'fct_custom_field_' . $name;

        // `name_` keeps a field named "group" or "type_text" off the shared classes.
        $classes = ['fct_custom_field', 'fct_custom_field_type_' . $type, 'fct_custom_field_name_' . $name];
        $ownClass = Arr::get($field, 'class', '');
        $ownClass = is_array($ownClass) ? $ownClass : explode(' ', is_string($ownClass) ? $ownClass : '');
        foreach ($ownClass as $class) {
            $classes[] = is_string($class) ? sanitize_html_class($class) : '';
        }

        $value = Arr::get($values, $name, '');
        // File inputs can't be prefilled; a non-scalar value would print "Array" in a text input.
        if ($type === 'file' || (!in_array($type, self::ARRAY_TYPES, true) && !is_scalar($value))) {
            $value = '';
        }

        $data = [
            'type'          => $type,
            'id'            => $id,
            'name'          => 'custom_fields[' . $name . ']',
            'label'         => $label,
            'required'      => $isRequired ? 'yes' : 'no',
            'value'         => $value,
            'wrapper_class' => implode(' ', array_unique(array_filter($classes))),
        ];

        if (in_array($type, self::OPTION_TYPES, true)) {
            $data['options'] = array_values(array_filter((array) Arr::get($field, 'options', []), 'is_scalar'));
            // The cart keeps the cleaned answer: select the options it was picked from.
            $picked = array_filter((array) self::cleanValue($field, $value), 'strlen');
            $selected = array_values(array_filter($data['options'], function ($option) use ($picked) {
                return in_array(self::sanitizeText((string) $option), $picked, true);
            }));
            $data['value'] = in_array($type, self::ARRAY_TYPES, true) ? $selected : (string) Arr::get($selected, 0, '');
        }

        if (in_array($type, self::SEARCHABLE_TYPES, true) && Arr::isTrue($field, 'searchable')) {
            $data['searchable'] = 'yes';
        }

        if (self::isInputField($field)) {
            // The admin placeholder is dropped: core fields use the placeholder as the label.
            $data['label'] = '';
            $data['aria-label'] = $label;
            $data['placeholder'] = $label . ($isRequired ? ' *' : '');
            if ($type === 'textarea') {
                // renderTextareaField() draws no label marker of its own; order notes share it and stay unmarked.
                $data['wrapper_atts'] = ['data-fct-label' => $data['placeholder'], 'data-fct-field' => 'textarea'];
            }
            return $data;
        }

        $data['required_mark'] = true;

        if ($type === 'checkbox') {
            $data['checkbox_value'] = 'Yes';
        } elseif ($type === 'terms-and-conditions') {
            $data['label'] = $text('terms_and_conditions') ?: $label;
        } elseif (self::isFixedHidden($field)) {
            $data['value'] = $text('default_value');
        } elseif ($type === 'date') {
            $data['min'] = $text('min_date');
            $data['max'] = $text('max_date');
        } elseif ($type === 'file') {
            $data['accept'] = array_map(function ($ext) {
                return '.' . sanitize_key($ext);
            }, self::getFileTypes($field));
            $data['max_files'] = max(1, intval(Arr::get($field, 'max_file_allow', 1)));
            $data['max_size'] = self::getFileSizeLimit($field);
            $data['upload_url'] = self::getUploadUrl();
        }

        return $data;
    }

    /**
     * Expects unslashed data, as WPFluent's Request::all() gives.
     *
     * A hidden field is neither validated nor returned, so it is not saved with the order. On a page that pays an
     * order, a hidden field keeps its earlier answer whatever is posted, and a file field that posts nothing keeps its
     * earlier files: that page cannot refill those.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @return array ['values' => [name => value], 'errors' => ['custom_fields[name]' => [rule => message]]]; errors merge into CheckoutApi::validateData()'s $errors.
     */
    public static function validateAnswers(array $postedData, $cart = null): array
    {
        $values = [];
        $errors = [];
        $posted = self::getPosted($postedData);
        $isBusiness = Arr::get($postedData, 'is_business') === 'yes' || CheckoutFieldsSchema::isB2BOnlyMode();
        $kept = (array) self::getPayPageAnswers($cart);

        foreach (self::getVisibleFields($cart, $postedData) as $field) {
            // The shopper never saw the business card, so it is neither required nor saved.
            if ($field['section'] === 'business_details' && !$isBusiness) {
                continue;
            }
            $name = (string) Arr::get($field, 'name');
            $type = Arr::get($field, 'type');
            $label = Arr::get($field, 'label') ?: $name;

            if ($name === '' || !in_array($type, self::TYPES, true)) {
                continue;
            }

            if ($type === 'hidden' && $cart && Arr::get($cart->checkout_data, 'is_locked') === 'yes') {
                // A pay page never trusts a posted hidden value: the earlier answer (even empty), else a fixed default, else ''.
                $earlier = Arr::get($kept, $name . '.type') === 'hidden' ? Arr::get($kept, $name . '.value') : null;
                $values[$name] = is_string($earlier) ? $earlier : (self::isFixedHidden($field) ? (string) Arr::get($field, 'default_value', '') : '');
                continue;
            }
            $old = $type === 'file' ? self::getKeptAnswer($kept, $field) : null;
            if (self::isFixedHidden($field)) {
                $values[$name] = (string) Arr::get($field, 'default_value', '');
                continue;
            }

            $value = $type === 'file' ? self::getPostedFiles($field, Arr::get($posted, $name), $cart) : self::cleanValue($field, Arr::get($posted, $name));
            if ($old !== null && ($value === '' || $value === [])) {
                $value = $old;
            }
            // The input's name, so the checkout JS finds the field and a core key's error is never overwritten.
            $errorKey = 'custom_fields[' . $name . ']';

            if (Arr::isTrue($field, 'required') && !self::isFilled($type, $value)) {
                $errors[$errorKey]['required'] = sprintf(
                    /* translators: 1: field label */
                    __('%1$s is required.', 'fluent-cart'),
                    $label
                );
                continue;
            }

            $error = ($value === '' || $value === []) ? null : self::checkValue($field, $value);
            if ($error) {
                $errors[$errorKey][$error[0]] = $error[1];
                continue;
            }

            $values[$name] = $value;
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * An order's file or hidden answer, if it is still usable: only files that still exist.
     *
     * @return string|array|null
     */
    private static function getKeptAnswer(array $kept, array $field)
    {
        $answer = isset($kept[$field['name']]) ? $kept[$field['name']] : null;
        if (!is_array($answer) || Arr::get($answer, 'type') !== $field['type']) {
            return null;
        }
        $value = Arr::get($answer, 'value');
        if ($field['type'] !== 'file') {
            return is_string($value) && $value !== '' ? $value : null;
        }
        $top = self::getUploadDir()['path'];
        $files = array_values(array_filter((array) $value, function ($entry) use ($top) {
            $path = is_array($entry) ? StoragePath::contain($top, Arr::get($entry, 'file')) : '';
            return $path !== '' && is_file($path);
        }));

        return $files ?: null;
    }

    /**
     * The earlier answers on a page that pays an order (a locked cart), null elsewhere: the order being paid, then the
     * order the cart was started from (startFromOrder()) for a field the first has no answer for.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @param Order|null $order The order being paid, when the caller holds it.
     */
    private static function getPayPageAnswers($cart, $order = null)
    {
        if (!$cart || Arr::get($cart->checkout_data, 'is_locked') !== 'yes') {
            return null;
        }
        $order = $order ?: ($cart->order_id ? $cart->order : null);
        $answers = $order ? (array) $order->getMeta('custom_fields_data', []) : [];
        $start = Order::find((int) Arr::get($cart->checkout_data, 'custom_fields_order_id'));

        return $start ? $answers + (array) $start->getMeta('custom_fields_data', []) : $answers;
    }

    /**
     * Starts a locked cart that has no order yet (reactivation, early payment) from an earlier order: the page shows
     * its answers, and Place Order keeps its hidden and file answers and those of fields the page does not show.
     *
     * @param \FluentCart\App\Models\Cart $cart Not saved here.
     */
    public static function startFromOrder($cart, Order $order)
    {
        $data = (array) $cart->checkout_data;
        $data['custom_fields_order_id'] = $order->id;
        $values = self::getOrderFormValues($order);
        if ($values) {
            $data['form_data']['custom_fields'] = $values;
        }
        $cart->checkout_data = $data;
    }

    /**
     * An order's answers as a cart keeps them, to start a checkout that pays that order. File and fixed hidden
     * answers are never kept in a cart; validateAnswers() keeps them from the order.
     */
    public static function getOrderFormValues(Order $order): array
    {
        $answers = (array) $order->getMeta('custom_fields_data', []);
        $values = [];
        foreach (self::getEnabledFields() as $field) {
            $answer = isset($answers[$field['name']]) ? $answers[$field['name']] : null;
            if (is_array($answer) && Arr::get($answer, 'type') === $field['type'] && $field['type'] !== 'file' && !self::isFixedHidden($field)) {
                $values[$field['name']] = self::cleanValue($field, Arr::get($answer, 'value'));
            }
        }

        return $values;
    }

    /**
     * Snapshot for order meta, so old orders still read after a field is renamed or deleted.
     */
    public static function formatAnswers(array $values): array
    {
        $answers = [];
        foreach (self::getFields() as $field) {
            $name = Arr::get($field, 'name');
            if ($name === null || !array_key_exists($name, $values)) {
                continue;
            }

            $answers[$name] = [
                'label' => Arr::get($field, 'label') ?: $name,
                'type'  => Arr::get($field, 'type'),
                'value' => $values[$name],
            ];
        }

        return $answers;
    }

    /**
     * Expects the data validateAnswers() passed. A retry reuses the order, so the meta is replaced; on a page that pays
     * an order, a field that posted no answer (not shown, or removed) keeps its earlier one.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @param array|null $values validateAnswers()'s values from the same place-order, so the cart is not judged twice.
     */
    public static function saveAnswers(Order $order, array $postedData, $cart = null, $values = null)
    {
        $answers = self::formatAnswers(is_array($values) ? $values : self::validateAnswers($postedData, $cart)['values']);
        $existing = self::getPayPageAnswers($cart, $order);
        if ($existing) {
            foreach ($existing as $name => $answer) {
                // A file answer counts only for the files still on disk, as validateAnswers() judges it.
                if (is_array($answer) && Arr::get($answer, 'type') === 'file') {
                    $existing[$name]['value'] = self::getKeptAnswer($existing, ['name' => $name, 'type' => 'file']) ?: [];
                }
            }
            $existing = array_filter($existing, function ($answer) {
                return is_array($answer) && Arr::get($answer, 'value') !== '' && Arr::get($answer, 'value') !== [];
            });
            $answers += $existing;
        }

        if ($answers) {
            $order->updateMeta('custom_fields_data', $answers);
        } else {
            $order->deleteMeta('custom_fields_data');
        }
    }

    /**
     * Cleaned answers to keep in the cart's form_data, one per enabled field. File and hidden fields are never kept.
     * A field hidden by its conditions, or shown only by this post, keeps the cart's earlier answer untouched, so it
     * comes back when shown again.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    public static function getFormValues(array $postedData, $cart = null): array
    {
        $values = [];
        $posted = self::getPosted($postedData);
        $kept = $cart ? (array) Arr::get($cart->checkout_data, 'form_data.custom_fields', []) : [];
        $visible = array_column(self::getVisibleFields($cart, $postedData), 'name');
        // Only a field the page rendered (judged on the stored form) posted its input; one this post reveals keeps its cart value.
        $shownBefore = $cart ? array_keys(array_filter(self::getFieldStates($cart, (array) Arr::get($cart->checkout_data, 'form_data', [])), function ($state) {
            return $state['rendered'];
        })) : $visible;
        foreach (self::getEnabledFields() as $field) {
            $type = Arr::get($field, 'type');
            $name = $field['name'];
            if (!in_array($type, self::TYPES, true) || $type === 'file' || self::isFixedHidden($field)) {
                continue;
            }
            // A rendered input of these types always posts; none posted means the page did not have it yet.
            $missing = !array_key_exists($name, $posted) && array_key_exists($name, $kept)
                && !in_array($type, ['checkbox', 'terms-and-conditions', 'radio', 'multi-select', 'checkbox-group'], true);
            if (!$missing && in_array($name, $visible, true) && in_array($name, $shownBefore, true)) {
                $values[$name] = self::cleanValue($field, Arr::get($posted, $name));
            } elseif (array_key_exists($name, $kept)) {
                $values[$name] = $kept[$name];
            }
        }

        return $values;
    }

    /**
     * Fills each empty answer once from its field's default value and stores it in the cart, so a reload without the
     * URL parameter keeps it and conditions see it. AssetLoader::loadCheckoutAssets() calls it on every full checkout
     * render; a fragment request must not, or it would refill an answer the shopper cleared.
     *
     * @param \FluentCart\App\Models\Cart $cart
     */
    public static function prefillCart($cart, array $query)
    {
        $answers = (array) Arr::get($cart->checkout_data, 'form_data.custom_fields', []);
        // Autosave stores every rendered input, so an empty answer cannot tell "cleared" from "never answered".
        $prefilled = (array) Arr::get($cart->checkout_data, 'custom_fields_prefilled', []);
        $filled = [];
        foreach (self::getEnabledFields() as $field) {
            $type = Arr::get($field, 'type');
            // A page cache would serve this visitor's URL value to the next one.
            $default = Arr::get($field, 'default_value', '');
            if (is_string($default) && strpos($default, '{{get.') !== false && !defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            // A plain hidden default is read from the field, never stored.
            if (!in_array($type, self::PREFILL_TYPES, true) || self::isFixedHidden($field) || (in_array($field['name'], $prefilled, true) && array_key_exists($field['name'], $answers)) || self::isFilled($type, Arr::get($answers, $field['name'], ''))) {
                continue;
            }
            $value = self::getDefaultValue($field, $query);
            // Codes that found nothing leave the bare template ("Hi !"); stored, it would block a later link.
            $fromUrl = !preg_match(self::URL_CODE, $default) || $value !== self::getDefaultValue($field, []);
            if ($value !== '' && $value !== [] && $fromUrl && !self::checkValue($field, $value)) {
                $filled[$field['name']] = $value;
            }
        }
        if (!$filled) {
            return;
        }

        // A hidden field is not written. A filled answer can show another field, so judge with them until none drops.
        $formData = (array) Arr::get($cart->checkout_data, 'form_data', []);
        $isBusiness = Arr::get($formData, 'is_business') === 'yes' || CheckoutFieldsSchema::isB2BOnlyMode();
        do {
            $count = count($filled);
            $formData['custom_fields'] = array_replace($answers, $filled);
            $visible = array_column(self::getVisibleFields($cart, $formData), 'section', 'name');
            $filled = array_filter($filled, function ($name) use ($visible, $isBusiness) {
                return isset($visible[$name]) && ($isBusiness || $visible[$name] !== 'business_details');
            }, ARRAY_FILTER_USE_KEY);
        } while ($filled && count($filled) < $count);
        if (!$filled) {
            return;
        }

        $data = $cart->checkout_data;
        $data['form_data']['custom_fields'] = array_replace($answers, $filled);
        // A name whose answer autosave dropped (field filtered out) is forgotten, so its default can fill it again.
        $data['custom_fields_prefilled'] = array_values(array_intersect(array_unique(array_merge($prefilled, array_keys($filled))), array_keys($data['form_data']['custom_fields'])));
        $cart->checkout_data = $data;
        if ($cart->exists) {
            $cart->save();
        }
    }

    /**
     * The default value with `{{get.x}}` resolved in one pass, so a URL value cannot form a new code. A choice field
     * takes it only when the whole value, or every comma-separated part (or `x[]` item) of a list, is one of its options.
     *
     * @return string|array
     */
    public static function getDefaultValue(array $field, array $query)
    {
        $type = Arr::get($field, 'type');
        $default = Arr::get($field, 'default_value', '');
        $value = is_string($default) ? preg_replace_callback(self::URL_CODE, function ($match) use ($query, $type) {
            return self::cleanUrlValue(isset($query[$match[1]]) ? $query[$match[1]] : '', $type === 'textarea');
        }, $default) : '';
        $value = self::cleanText($field, (string) $value);

        if (!in_array($type, self::OPTION_TYPES, true)) {
            return $value;
        }
        $options = self::getCleanOptions($field);
        $isList = in_array($type, self::ARRAY_TYPES, true);
        $raw = is_string($default) && preg_match('/^\{\{get\.([A-Za-z0-9_\-]+)\}\}$/', trim($default), $code) && isset($query[$code[1]]) ? $query[$code[1]] : null;
        // `x[]` items stay whole; a list splits a plain string on commas only when it is not itself an option.
        if ($isList && is_array($raw)) {
            $parts = array_map(function ($item) {
                return trim(self::cleanUrlValue($item, false));
            }, array_values(array_filter($raw, 'is_scalar')));
        } elseif ($value === '' || in_array($value, $options, true) || !$isList) {
            $parts = $value === '' ? [] : [$value];
        } else {
            $parts = array_map('trim', explode(',', $value));
        }
        if (array_diff($parts, $options)) {
            $parts = [];
        }

        return $isList ? $parts : (string) Arr::get($parts, 0, '');
    }

    private static function cleanUrlValue($raw, bool $keepLines): string
    {
        $raw = is_array($raw) ? implode(',', array_filter($raw, 'is_scalar')) : (is_scalar($raw) ? (string) $raw : '');
        // Both sanitizers return '' for invalid UTF-8.
        $value = self::sanitizeText($raw, $keepLines);
        if (preg_match('/\b(javascript|vbscript|data):/i', preg_replace('/\s+/', '', $value))) {
            return '';
        }

        return mb_substr(str_replace(['{', '}'], '', $value), 0, 255);
    }

    // A hidden field without `{{get.x}}` saves its default as is; one with it holds a cleaned, untrusted answer.
    private static function isFixedHidden(array $field): bool
    {
        $default = Arr::get($field, 'default_value', '');

        return Arr::get($field, 'type') === 'hidden' && !(is_string($default) && preg_match(self::URL_CODE, $default));
    }

    public static function getDisplayAnswers($answers, bool $isPublic = false): array
    {
        if (!is_array($answers)) {
            return [];
        }

        // Uploaded files are for the store only.
        return array_filter($answers, function ($answer) use ($isPublic) {
            return is_array($answer) && !($isPublic && in_array(Arr::get($answer, 'type'), ['hidden', 'file'], true));
        });
    }

    /**
     * Customer-facing list with hidden answers dropped and each value as display text. Not escaped.
     */
    public static function getCustomerAnswers($answers): array
    {
        return array_values(array_map(function ($answer) {
            return [
                'label' => (string) Arr::get($answer, 'label', ''),
                'type'  => (string) Arr::get($answer, 'type', ''),
                'value' => self::getAnswerText($answer),
            ];
        }, self::getDisplayAnswers($answers, true)));
    }

    /**
     * One saved answer as display text: lists joined, dates in the store format, empty as "—". Not escaped.
     */
    public static function getAnswerText(array $answer): string
    {
        $value = Arr::get($answer, 'value');
        $text = is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : trim((string) (is_scalar($value) ? $value : ''));

        if ($text !== '' && Arr::get($answer, 'type') === 'date' && self::cleanDate($text) !== '') {
            // A calendar date has no time: format midnight UTC in UTC, never the store timezone,
            // which DateFormatter::format() applies when the store uses the WordPress timezone.
            $utc = new \DateTimeZone('UTC');
            $text = wp_date(DateFormatter::dateFormat(), (new \DateTime($text, $utc))->getTimestamp(), $utc);
        }

        return $text === '' ? '—' : $text;
    }

    /**
     * Private folder of the uploaded files; never linked, the admin downloads them through the order route.
     *
     * @return array ['path' => absolute dir with a trailing slash]
     */
    public static function getUploadDir(): array
    {
        return ['path' => wp_upload_dir(null, false)['basedir'] . '/' . FLUENTCART_UPLOAD_DIR . '/checkout-fields/'];
    }

    /**
     * A cart's files of one field as the checkout may see them, oldest first: never a stored name, path or URL.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @return array [['id' => file id, 'name' => shown file name, 'size' => bytes], ...]
     */
    public static function getCartFiles($cart, $name): array
    {
        return array_values(array_map(function ($file) {
            return Arr::only($file, ['id', 'name', 'size']);
        }, self::getStoredFiles($cart, $name)));
    }

    /**
     * The cart's record of a field's files: a folder of that cart and field, so an id from another cart or field
     * is not found. Server side only.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @return array id => ['id', 'name', 'size', 'file' => path inside the upload folder]
     */
    private static function getStoredFiles($cart, $name): array
    {
        $folder = self::getCartFolder($cart, $name);
        $path = self::getUploadDir()['path'] . $folder . '/';
        $names = $folder !== '' && is_dir($path) ? (array) scandir($path) : [];

        $files = [];
        foreach ($names as $file) {
            if (is_string($file) && preg_match(self::STORED_FILE, $file, $match) && is_file($path . $file)) {
                $files[filemtime($path . $file) . '|' . $file] = [
                    'id'   => $match[1],
                    'name' => $match[2],
                    'size' => filesize($path . $file),
                    'file' => $folder . '/' . $file,
                ];
            }
        }
        ksort($files);

        return array_column($files, null, 'id');
    }

    /**
     * Checks and stores one upload of a file field shown on this cart. The caller vouches that $tmpPath is the
     * uploaded file (is_uploaded_file()).
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @param array $formData The checkout form as posted with the upload, to judge the field's conditions.
     * @return array|\WP_Error ['id' => file id, 'name' => shown file name, 'size' => bytes]
     */
    public static function storeUpload($cart, $name, string $tmpPath, string $originalName, array $formData)
    {
        $isBusiness = Arr::get($formData, 'is_business') === 'yes' || CheckoutFieldsSchema::isB2BOnlyMode();
        $field = $cart ? Arr::get(array_column(self::getVisibleFields($cart, $formData), null, 'name'), (string) $name) : null;
        if (!$field || $field['type'] !== 'file' || ($field['section'] === 'business_details' && !$isBusiness)) {
            return new \WP_Error('invalid_field', __('This field does not take files.', 'fluent-cart'));
        }

        $original = sanitize_file_name(wp_basename($originalName));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $mimes = array_filter(wp_get_mime_types(), function ($exts) use ($ext) {
            return in_array($ext, explode('|', $exts), true);
        }, ARRAY_FILTER_USE_KEY);
        // The content must match the extension (images are read, other files sniffed), so a renamed script fails.
        $checked = $mimes && in_array($ext, self::getFileTypes($field), true) ? wp_check_filetype_and_ext($tmpPath, $original, $mimes) : [];
        if (Arr::get($checked, 'ext') !== $ext || !Arr::get($checked, 'type') || Arr::get($checked, 'proper_filename')) {
            return new \WP_Error('invalid_type', __('This file type is not allowed.', 'fluent-cart'));
        }

        if (!is_file($tmpPath) || filesize($tmpPath) > self::getFileSizeBytes($field)) {
            return new \WP_Error('too_large', sprintf(
                /* translators: 1: largest file size, e.g. 2mb */
                __('The file is larger than %1$s.', 'fluent-cart'),
                self::getFileSizeLimit($field)
            ));
        }

        if (!self::hasExpectedContent($tmpPath, $ext)) {
            return new \WP_Error('invalid_type', __('This file type is not allowed.', 'fluent-cart'));
        }

        $folder = self::getCartFolder($cart, $field['name']);
        $dir = self::getUploadDir()['path'] . $folder . '/';
        // Count and write under one lock per cart and field, so two uploads at once can't both take the last slot.
        global $wpdb;
        $lock = 'fct_cf_file_' . md5($folder);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 3)) !== '1') {
            return new \WP_Error('upload_failed', __('The file could not be saved.', 'fluent-cart'));
        }
        $stored = self::writeUpload($cart, $field, $tmpPath, $original, $ext, $dir);
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));

        return $stored;
    }

    // Caller holds the cart field's lock.
    private static function writeUpload($cart, array $field, string $tmpPath, string $original, string $ext, string $dir)
    {
        $maxFiles = max(1, intval(Arr::get($field, 'max_file_allow', 1)));
        if (count(self::getCartFiles($cart, $field['name'])) >= $maxFiles) {
            return new \WP_Error('too_many', sprintf(
                /* translators: 1: number of files */
                _n('You can add %1$s file.', 'You can add up to %1$s files.', $maxFiles, 'fluent-cart'),
                $maxFiles
            ));
        }

        if (!self::guardFolders($dir)) {
            return new \WP_Error('upload_failed', __('The file could not be saved.', 'fluent-cart'));
        }
        $base = pathinfo($original, PATHINFO_FILENAME);
        if (function_exists('mb_strcut')) {
            $base = mb_strcut($base, 0, 80, 'UTF-8');
        } else {
            // A byte cut can split a character; drop its leftover bytes.
            for ($base = substr($base, 0, 80); $base !== '' && !preg_match('//u', $base);) {
                $base = substr($base, 0, -1);
            }
        }
        $id = wp_generate_password(32, false, false);
        // The secret part keeps the path unguessable from what the checkout knows (id and name).
        $stored = $id . '-' . wp_generate_password(32, false, false) . '-' . ($base === '' ? 'file' : $base) . '.' . $ext;
        if (!copy($tmpPath, $dir . $stored)) {
            return new \WP_Error('upload_failed', __('The file could not be saved.', 'fluent-cart'));
        }

        return Arr::get(array_column(self::getCartFiles($cart, $field['name']), null, 'id'), $id);
    }

    /**
     * WordPress passes any "octet-stream" as a document and PHP inside plain text, so documents must start with
     * their format's bytes and text files hold no script or markup. A zip is a container and is not looked into.
     */
    private static function hasExpectedContent(string $path, string $ext): bool
    {
        if (in_array($ext, ['txt', 'csv'], true)) {
            return !preg_match('/<\?(php|=)|<script|<html/i', (string) file_get_contents($path));
        }

        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
        $magic = Arr::get([
            'pdf' => '%PDF-', 'rtf' => '{\\rtf', 'doc' => $ole, 'xls' => $ole, 'ppt' => $ole, 'zip' => "PK\x03\x04",
            'docx' => "PK\x03\x04", 'xlsx' => "PK\x03\x04", 'pptx' => "PK\x03\x04", 'odt' => "PK\x03\x04", 'ods' => "PK\x03\x04", 'odp' => "PK\x03\x04",
        ], $ext);

        return $magic === null || (string) file_get_contents($path, false, null, 0, strlen($magic)) === $magic;
    }

    /**
     * Deletes one of this cart's files of a field, by its id.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     * @return true|\WP_Error
     */
    public static function removeUpload($cart, $name, $id)
    {
        $file = is_string($id) ? Arr::get(self::getStoredFiles($cart, $name), $id) : null;
        if (!$file) {
            return new \WP_Error('not_found', __('File not found.', 'fluent-cart'));
        }

        $path = self::getUploadDir()['path'] . $file['file'];
        wp_delete_file($path);
        if (file_exists($path)) {
            return new \WP_Error('delete_failed', __('The file could not be removed.', 'fluent-cart'));
        }

        return true;
    }

    /**
     * A file saved with an order, for the admin download.
     *
     * @return array|\WP_Error ['path' => absolute path, 'name' => shown file name]
     */
    public static function getOrderFile(Order $order, $name, $index)
    {
        $answer = Arr::get((array) $order->getMeta('custom_fields_data'), (string) $name);
        $entry = is_array($answer) && Arr::get($answer, 'type') === 'file' ? Arr::get((array) Arr::get($answer, 'value'), (int) $index) : null;
        $path = is_array($entry) ? StoragePath::contain(self::getUploadDir()['path'], Arr::get($entry, 'file')) : '';
        if ($path === '' || !preg_match(self::STORED_FILE, basename($path)) || !is_file($path)) {
            return new \WP_Error('not_found', __('File not found.', 'fluent-cart'));
        }

        return ['path' => $path, 'name' => (string) Arr::get($entry, 'name', basename($path))];
    }

    /**
     * A signed, expiring download link for an order file, built like product download links.
     * Anyone holding it can download the file until it expires.
     *
     * @return array ['url' => string, 'valid_till' => int UTC timestamp]
     */
    public static function getSignedFileUrl(Order $order, string $name, $index): array
    {
        /**
         * Minutes a checkout custom field file link stays valid.
         *
         * @since X.Y.Z
         *
         * @param int   $minutes default 7 days
         * @param array $context { order: Order, field: string, index: int|string }
         */
        $minutes = apply_filters('fluent_cart/checkout/custom_field_file_link_validity_in_minutes', 60 * 24 * 7, [
            'order' => $order,
            'field' => $name,
            'index' => $index,
        ]);

        $validTill = time() + (int) $minutes * 60;
        $url = (new BaseUrl())->sign(site_url('/'), [
            'order_id'   => (int) $order->id,
            'field'      => $name,
            'index'      => $index,
            'valid_till' => $validTill,
        ]);

        return [
            'url'        => URL::appendQueryParams($url, ['fluent-cart' => 'custom-field-file']),
            'valid_till' => $validTill,
        ];
    }

    /**
     * The order file a signed link points at.
     *
     * @return array|\WP_Error as getOrderFile(); 'invalid_link' when the signature fails or the link expired
     */
    public static function resolveSignedFile(string $url)
    {
        $params = (new BaseUrl())->validate($url);
        if (!is_array($params) || (int) Arr::get($params, 'valid_till') < time()) {
            return new \WP_Error('invalid_link', __('Invalid download Url', 'fluent-cart'));
        }

        $order = Order::query()->find((int) Arr::get($params, 'order_id'));
        if (!$order) {
            return new \WP_Error('not_found', __('File not found.', 'fluent-cart'));
        }

        return self::getOrderFile($order, (string) Arr::get($params, 'field'), Arr::get($params, 'index'));
    }

    // Keyed by a hash of the cart hash: the hash itself opens the cart, so it stays out of paths and order meta.
    private static function getCartFolder($cart, $name): string
    {
        if (!$cart || !$cart->cart_hash || !is_string($name) || $name === '' || sanitize_key($name) !== $name) {
            return '';
        }

        return wp_hash('fct_checkout_field_files|' . $cart->cart_hash) . '/' . $name;
    }

    /**
     * Creates the folders down to $dir, each with an empty index.php; the top one also gets a deny-all .htaccess.
     * shortcut: Nginx ignores .htaccess, so there the random names are the only guard; add a server rule for more.
     */
    private static function guardFolders(string $dir): bool
    {
        $top = self::getUploadDir()['path'];
        if (!wp_mkdir_p($dir)) {
            return false;
        }
        if (!is_file($top . '.htaccess')) {
            file_put_contents($top . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        for ($path = rtrim($dir, '/'); strpos($path . '/', $top) === 0; $path = dirname($path)) {
            if (!is_file($path . '/index.php')) {
                file_put_contents($path . '/index.php', "<?php\n// Silence is golden.\n");
            }
        }

        return is_file($top . '.htaccess');
    }

    /**
     * The posted file ids of a field that this cart uploaded for it, in posted order, as the order keeps them
     * (['file', 'name', 'size']). Anything else is dropped.
     *
     * @param \FluentCart\App\Models\Cart|null $cart
     */
    private static function getPostedFiles(array $field, $value, $cart): array
    {
        // Capped first: a crafted array can't force a long loop. The cart's folder holds no more than the field allows.
        $posted = array_slice(array_values(array_filter((array) $value, 'is_string')), 0, 100);
        $files = self::getStoredFiles($cart, $field['name']);

        $picked = [];
        foreach ($posted as $id) {
            if (isset($files[$id])) {
                $picked[$id] = ['file' => $files[$id]['file'], 'name' => $files[$id]['name'], 'size' => $files[$id]['size']];
            }
        }

        return array_slice(array_values($picked), 0, max(1, intval(Arr::get($field, 'max_file_allow', 1))));
    }

    private static function getFileSizeBytes(array $field): int
    {
        return max(1, intval(Arr::get($field, 'file_size_value', 1))) * (Arr::get($field, 'file_size_unit') === 'kb' ? 1024 : 1024 * 1024);
    }

    // As shown to the shopper, e.g. "2mb".
    private static function getFileSizeLimit(array $field): string
    {
        return max(1, intval(Arr::get($field, 'file_size_value', 1))) . (Arr::get($field, 'file_size_unit') === 'kb' ? 'kb' : 'mb');
    }

    private static function getPosted(array $postedData): array
    {
        $posted = Arr::get($postedData, 'custom_fields');

        return is_array($posted) ? $posted : [];
    }

    private static function cleanValue(array $field, $value)
    {
        $type = $field['type'];

        if (in_array($type, self::ARRAY_TYPES, true)) {
            $value = is_array($value) ? $value : (($value === null || $value === '') ? [] : [$value]);

            return array_values(array_filter(array_map([self::class, 'sanitizeText'], array_filter($value, 'is_scalar')), 'strlen'));
        }

        if (!is_scalar($value)) {
            $value = '';
        }

        if ($type === 'checkbox') {
            // The renderer's native checkbox posts 'yes'; stored value stays 'Yes'.
            return strtolower((string) $value) === 'yes' ? 'Yes' : 'No';
        }

        if ($type === 'terms-and-conditions') {
            return $value === 'Accepted' ? 'Accepted' : 'Not Accepted';
        }

        return self::cleanText($field, (string) $value);
    }

    private static function cleanText(array $field, string $value): string
    {
        return self::sanitizeText($value, Arr::get($field, 'type') === 'textarea');
    }

    /**
     * sanitize_text_field() (sanitize_textarea_field() with $keepLines) with a "<" that cannot open a tag kept as
     * typed, so "Size <10> kg" is neither stripped nor encoded. Public so FluentCart Pro cleans its settings the same way.
     */
    public static function sanitizeText(string $value, bool $keepLines = false): string
    {
        // WordPress keeps \x01, so it hides those "<" through the sanitizer; one typed in is dropped first.
        $value = preg_replace('/<(?![a-zA-Z\/!?])/', "\x01", str_replace("\x01", '', $value));
        $value = $keepLines ? sanitize_textarea_field($value) : sanitize_text_field($value);

        // The sanitizer can join a kept "<" to a letter ("<<b>x" leaves "<x"): any "<" that could open a tag is encoded.
        return preg_replace('/<(?=[a-zA-Z\/!?])/', '&lt;', str_replace("\x01", '<', $value));
    }

    // Options cleaned as a picked answer is, so the two still compare equal.
    private static function getCleanOptions(array $field): array
    {
        return array_map(function ($option) {
            return self::sanitizeText((string) $option);
        }, array_values(array_filter((array) Arr::get($field, 'options', []), 'is_scalar')));
    }

    /**
     * @return array|null [rule, message] when the value fails its type check.
     */
    private static function checkValue(array $field, $value)
    {
        $type = $field['type'];
        $label = Arr::get($field, 'label') ?: $field['name'];
        $options = self::getCleanOptions($field);

        $valid = true;
        if ($type === 'email') {
            $valid = (bool) is_email($value);
        } elseif ($type === 'number') {
            $valid = is_numeric($value);
        } elseif ($type === 'phone') {
            $valid = self::isValidPhone($value);
        } elseif ($type === 'radio' || $type === 'dropdown') {
            $valid = in_array($value, $options, true);
        } elseif ($type === 'multi-select' || $type === 'checkbox-group') {
            $valid = !array_diff($value, $options);
        } elseif ($type === 'date') {
            $valid = self::cleanDate($value) !== '';
            $minDate = Arr::get($field, 'min_date');
            $maxDate = Arr::get($field, 'max_date');

            if ($valid && $minDate && $value < $minDate) {
                return ['min_date', sprintf(
                    /* translators: 1: field label, 2: minimum date */
                    __('%1$s cannot be earlier than %2$s.', 'fluent-cart'),
                    $label,
                    $minDate
                )];
            }

            if ($valid && $maxDate && $value > $maxDate) {
                return ['max_date', sprintf(
                    /* translators: 1: field label, 2: maximum date */
                    __('%1$s cannot be later than %2$s.', 'fluent-cart'),
                    $label,
                    $maxDate
                )];
            }
        }

        if ($valid) {
            return null;
        }

        return ['invalid', sprintf(
            /* translators: 1: field label */
            __('%1$s is invalid.', 'fluent-cart'),
            $label
        )];
    }

    private static function isValidPhone($phone): bool
    {
        if (!preg_match('/^\+?[0-9\s().\-]+$/', $phone)) {
            return false;
        }

        $digits = strlen(preg_replace('/\D/', '', $phone));

        return $digits >= 7 && $digits <= 15;
    }

    // Public so FluentCart Pro cleans saved dates the same way.
    public static function cleanDate($date): string
    {
        if (!is_string($date) || $date === '') {
            return '';
        }

        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        return $parsed && $parsed->format('Y-m-d') === $date ? $date : '';
    }

    // Allowed extensions; 'image' stands for the common image extensions.
    private static function getFileTypes(array $field): array
    {
        $types = array_map('strtolower', array_filter((array) Arr::get($field, 'allow_file_types', []), 'is_string'));
        if (in_array('image', $types, true)) {
            $types = array_merge(array_diff($types, ['image']), self::IMAGE_EXTENSIONS);
        }

        return array_values(array_unique(array_intersect($types, self::SAFE_FILE_EXTENSIONS)));
    }
}
