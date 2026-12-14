<?php

namespace Tests\Integration\Renderer;

use FluentCart\App\App;
use FluentCart\App\Http\Controllers\CheckoutFieldsController;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use FluentCart\Framework\Http\Request\Request as FluentRequest;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;

/**
 * Checkout Fields cards: the saved card order drives the checkout section order.
 */
class CheckoutSectionOrderTest extends DatabaseTestCase
{
    private $fieldSettings;

    public function setUp(): void
    {
        parent::setUp();
        $this->fieldSettings = fluent_cart_get_option('_fc_checkout_fields', [], false);
        delete_option(CheckoutFieldsSchema::addressFieldOrderKey('section'));

        // Business fields and terms on, so every section renders something.
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['company_name']['enabled'] = 'yes';
        $settings['agree_terms']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
    }

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_sections');
        remove_all_filters('fluent_cart/checkout/custom_fields');
        delete_option(CheckoutFieldsSchema::addressFieldOrderKey('section'));
        delete_option(CheckoutFieldsSchema::FIELD_ORDER_KEY);
        fluent_cart_update_option('_fc_checkout_fields', $this->fieldSettings);
        CheckoutFieldsSchema::resetFieldsCache();
        parent::tearDown();
    }

    public function test_sanitize_drops_unknown_and_duplicate_keys_and_appends_missing_in_default_order(): void
    {
        $this->assertSame(
            ['agree_terms', 'address', 'basic_info', 'business_details'],
            CheckoutFieldsSchema::sanitizeSectionOrder(['agree_terms', 'evil<script>', ['nested'], 'agree_terms', 'address'])
        );
        $this->assertSame(CheckoutFieldsSchema::defaultSectionOrder(), CheckoutFieldsSchema::sanitizeSectionOrder('not-a-list'));
    }

    public function test_save_field_order_endpoint_saves_the_card_order(): void
    {
        $controller = new CheckoutFieldsController();
        $response = $controller->saveFieldOrder(new FluentRequest(App::getInstance(), [
            'section' => 'section',
            'order'   => ['address', 'bogus', 'basic_info'],
        ], []));

        $expected = ['address', 'basic_info', 'business_details', 'agree_terms'];
        $this->assertSame($expected, $response['order']);
        $this->assertSame($expected, get_option(CheckoutFieldsSchema::addressFieldOrderKey('section')));
        $this->assertSame($expected, $controller->getFields()['section_order']);
    }

    private function useCards(array $cards, array $fields = []): void
    {
        add_filter('fluent_cart/checkout/custom_sections', function () use ($cards) {
            return $cards;
        });
        add_filter('fluent_cart/checkout/custom_fields', function () use ($fields) {
            return $fields;
        });
    }

    private function textField(string $name, $section = null): array
    {
        $field = ['name' => $name, 'type' => 'text', 'label' => ucfirst($name), 'enabled' => true];
        if ($section !== null) {
            $field['section'] = $section;
        }

        return $field;
    }

    public function test_custom_sections_are_cleaned(): void
    {
        $this->useCards([
            ['id' => 'Gift Wrap', 'title' => 'Gift <b>wrap</b>'],
            ['id' => 'giftwrap', 'title' => 'Duplicate'],
            ['id' => 'address', 'title' => 'Built-in key'],
            ['id' => 'billing_address', 'title' => 'Address list key'],
            ['id' => 'shipping_address', 'title' => 'Address list key'],
            ['id' => '', 'title' => 'No id'],
            'not-a-card',
            ['id' => ['x'], 'title' => 'Array id'],
            ['id' => 'extra', 'title' => ['x']],
            ['id' => 'quiet', 'title' => 'Quiet', 'hide_title' => true, 'subtitle' => ' For <b>gifts</b> '],
            ['id' => 'loud', 'title' => 'Loud', 'hide_title' => false, 'subtitle' => '  '],
            ['id' => 'odd', 'title' => 'Odd', 'subtitle' => ['x']],
        ]);

        // Only a card whose title is hidden, or that has a subtitle, carries the key.
        $this->assertSame([
            ['id' => 'giftwrap', 'title' => 'Gift wrap'],
            ['id' => 'extra', 'title' => ''],
            ['id' => 'quiet', 'title' => 'Quiet', 'hide_title' => true, 'subtitle' => 'For gifts'],
            ['id' => 'loud', 'title' => 'Loud'],
            ['id' => 'odd', 'title' => 'Odd'],
        ], CheckoutFieldsSchema::getCustomSections());
    }

    public function test_the_settings_page_gets_the_cleaned_custom_cards_and_their_order(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift <b>wrap</b>'], ['id' => 'address', 'title' => 'Built-in key']]);
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['gift', 'address']);

        $data = (new CheckoutFieldsController())->getFields();

        $this->assertSame([['id' => 'gift', 'title' => 'Gift wrap']], $data['custom_sections']);
        $this->assertSame(['gift', 'address', 'basic_info', 'business_details', 'agree_terms'], $data['section_order']);
    }

    public function test_section_order_keeps_custom_cards_drops_removed_ones_and_appends_missing(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift'], ['id' => 'extra', 'title' => 'Extra']]);

        $this->assertSame(
            ['extra', 'address', 'basic_info', 'business_details', 'agree_terms', 'gift'],
            CheckoutFieldsSchema::sanitizeSectionOrder(['extra', 'removed_card', 'address'])
        );
        $this->assertSame(['basic_info', 'business_details', 'address', 'agree_terms', 'gift', 'extra'], CheckoutFieldsSchema::getSectionOrder());
    }

    public function test_saving_the_built_in_card_order_keeps_custom_cards(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift']]);
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['basic_info', 'gift', 'business_details', 'address', 'agree_terms']);

        // The admin page lists built-in cards only, so its save leaves the custom id out; gift keeps its slot.
        $response = (new CheckoutFieldsController())->saveFieldOrder(new FluentRequest(App::getInstance(), [
            'section' => 'section',
            'order'   => ['business_details', 'basic_info', 'address', 'agree_terms'],
        ], []));

        $expected = ['business_details', 'gift', 'basic_info', 'address', 'agree_terms'];
        $this->assertSame($expected, $response['order']);
        $this->assertSame($expected, get_option(CheckoutFieldsSchema::addressFieldOrderKey('section')));
    }

    public function test_custom_fields_render_inside_their_cards(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift & wrap'], ['id' => 'empty', 'title' => 'Empty']], [
            $this->textField('loose'),
            $this->textField('nickname', 'basic_info'),
            $this->textField('po_number', 'business_details'),
            $this->textField('gift_note', 'gift'),
            $this->textField('lost', 'removed_card'),
            ['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'section' => 'empty'],
        ]);
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['basic_info', 'gift', 'business_details', 'address', 'agree_terms']);

        $html = $this->renderForm();
        $pos = function ($needle) use ($html) {
            $this->assertSame(1, substr_count($html, $needle), $needle . ' must render once.');
            return strpos($html, $needle);
        };

        // Basic: after email and create account, before the next card.
        $this->assertLessThan($pos('name="custom_fields[nickname]"'), $pos('id="billing_email"'));
        $this->assertLessThan($pos('id="custom_fields_section_gift"'), $pos('name="custom_fields[nickname]"'));

        // Custom card: titled, at its saved place.
        $this->assertMatchesRegularExpression('#id="custom_fields_section_gift_heading">\s*Gift &amp; wrap\s*</h2>#', $html);
        $this->assertLessThan($pos('name="custom_fields[gift_note]"'), $pos('id="custom_fields_section_gift"'));
        $this->assertLessThan($pos('data-fluent-cart-b2b-toggle'), $pos('name="custom_fields[gift_note]"'));

        // Business: inside the toggled section.
        $section = substr($html, $pos('id="fct_b2b_business_section"'));
        $section = substr($section, 0, strpos($section, 'class="fct_checkout_billing_and_shipping"'));
        $this->assertStringContainsString('name="custom_fields[po_number]"', $section);

        // No card or a removed card: the old place, after the cards and before payment, with no heading.
        $this->assertLessThan($pos('id="custom_fields_section"'), $pos('id="agree_terms"'));
        $this->assertLessThan($pos('data-fluent-cart-checkout-payment-methods'), $pos('name="custom_fields[lost]"'));
        $this->assertLessThan($pos('name="custom_fields[lost]"'), $pos('name="custom_fields[loose]"'));
        $this->assertStringNotContainsString('custom_fields_section_heading', $html);

        // A card with only hidden fields renders nothing.
        $this->assertStringNotContainsString('custom_fields_section_empty', $html);
    }

    public function test_a_card_with_a_hidden_title_shows_no_heading_but_keeps_its_name_for_screen_readers(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift & wrap', 'hide_title' => true]], [$this->textField('gift_note', 'gift')]);

        $html = $this->renderForm();

        $this->assertStringContainsString('name="custom_fields[gift_note]"', $html);
        $this->assertStringNotContainsString('custom_fields_section_gift_heading', $html);
        $this->assertMatchesRegularExpression('#id="custom_fields_section_gift"[^>]*role="region"[^>]*aria-label="Gift &amp; wrap"|aria-label="Gift &amp; wrap"[^>]*id="custom_fields_section_gift"#', $html);
    }

    public function test_a_card_subtitle_renders_under_the_title_and_alone_when_the_title_is_hidden(): void
    {
        $this->useCards([
            ['id' => 'gift', 'title' => 'Gift', 'subtitle' => 'Wrapped & sent'],
            ['id' => 'quiet', 'title' => 'Quiet', 'hide_title' => true, 'subtitle' => 'No heading here'],
            ['id' => 'plain', 'title' => 'Plain'],
        ], [$this->textField('gift_note', 'gift'), $this->textField('quiet_note', 'quiet'), $this->textField('plain_note', 'plain')]);

        $html = $this->renderForm();

        $this->assertMatchesRegularExpression('#id="custom_fields_section_gift_heading">\s*Gift\s*</h2>\s*<p class="fct_form_section_header_subtitle" id="custom_fields_section_gift_subtitle">\s*Wrapped &amp; sent\s*</p>#', $html);
        $this->assertMatchesRegularExpression('#id="custom_fields_section_gift"[^>]*aria-describedby="custom_fields_section_gift_subtitle"#', $html);
        $this->assertStringNotContainsString('custom_fields_section_quiet_heading', $html);
        $this->assertMatchesRegularExpression('#<p class="fct_form_section_header_subtitle" id="custom_fields_section_quiet_subtitle">\s*No heading here\s*</p>#', $html);
        $this->assertStringNotContainsString('custom_fields_section_plain_subtitle', $html);
    }

    // Input names in the joined input group around $name, or null when it stands alone.
    private function groupOf(string $html, string $name): ?array
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($doc);
        $groups = $xpath->query('//*[@name="' . $name . '"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " fct_checkout_input_group ")][1]');
        if (!$groups->length) {
            return null;
        }
        $names = [];
        foreach ($xpath->query('.//input[@name]|.//select[@name]|.//textarea[@name]', $groups->item(0)) as $input) {
            $names[] = $input->getAttribute('name');
        }

        return array_values(array_unique($names));
    }

    private function customFields(string $section): array
    {
        return [
            ['name' => $section . '_phone', 'type' => 'phone', 'label' => 'Phone', 'enabled' => true, 'section' => $section],
            ['name' => $section . '_src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'section' => $section],
            ['name' => $section . '_size', 'type' => 'radio', 'label' => 'Size', 'enabled' => true, 'section' => $section, 'options' => ['S', 'L']],
            $this->textField($section . '_note', $section),
        ];
    }

    public function test_card_input_fields_join_the_built_in_group_until_a_choice_field(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift']], array_merge(
            $this->customFields('basic_info'),
            $this->customFields('business_details'),
            $this->customFields('gift')
        ));

        $html = $this->renderForm();

        // Built-in group, then the card's input run, then the choice alone, then a new group.
        $basic = $this->groupOf($html, 'custom_fields[basic_info_phone]');
        $this->assertSame(['billing_email', 'custom_fields[basic_info_phone]'], array_slice($basic, -2));
        $this->assertNull($this->groupOf($html, 'custom_fields[basic_info_size]'));
        $this->assertSame(['custom_fields[basic_info_note]'], $this->groupOf($html, 'custom_fields[basic_info_note]'));
        $this->assertLessThan(strpos($html, 'name="custom_fields[basic_info_size]"'), strpos($html, 'name="custom_fields[basic_info_phone]"'));
        $this->assertLessThan(strpos($html, 'name="custom_fields[basic_info_note]"'), strpos($html, 'name="custom_fields[basic_info_size]"'));
        // Each field keeps its own wrapper class, which error placement looks for.
        $this->assertMatchesRegularExpression('#class="fct_input_wrapper [^"]*\bfct_custom_field [^"]*fct_custom_field_name_basic_info_phone"#', $html);

        $business = $this->groupOf($html, 'custom_fields[business_details_phone]');
        $this->assertSame(['billing_company_name', 'custom_fields[business_details_phone]'], [$business[0], end($business)]);
        $this->assertNull($this->groupOf($html, 'custom_fields[business_details_size]'));
        $this->assertSame(['custom_fields[business_details_note]'], $this->groupOf($html, 'custom_fields[business_details_note]'));

        // A custom card has no built-in group: the same rule from its first field.
        $this->assertSame(['custom_fields[gift_phone]'], $this->groupOf($html, 'custom_fields[gift_phone]'));
        $this->assertNull($this->groupOf($html, 'custom_fields[gift_size]'));
        $this->assertSame(['custom_fields[gift_note]'], $this->groupOf($html, 'custom_fields[gift_note]'));
        foreach (['basic_info', 'business_details', 'gift'] as $section) {
            $this->assertSame(1, substr_count($html, 'name="custom_fields[' . $section . '_src]"'));
        }
    }

    public function test_basic_info_fields_render_in_the_saved_field_order_and_join_by_that_order(): void
    {
        $this->useCards([], [
            $this->textField('nickname', 'basic_info'),
            ['name' => 'size', 'type' => 'checkbox', 'label' => 'Size', 'enabled' => true, 'section' => 'basic_info'],
            $this->textField('later', 'basic_info'),
        ]);
        update_option(CheckoutFieldsSchema::FIELD_ORDER_KEY, ['basic_info' => ['custom:nickname', 'email', 'custom:size', 'name']]);

        $html = $this->renderForm();
        $pos = function ($needle) use ($html) {
            $this->assertSame(1, substr_count($html, $needle), $needle . ' must render once.');
            return strpos($html, $needle);
        };

        $this->assertLessThan($pos('id="billing_email"'), $pos('name="custom_fields[nickname]"'));
        $this->assertLessThan($pos('name="custom_fields[size]"'), $pos('id="billing_email"'));
        $this->assertLessThan($pos('id="billing_full_name"'), $pos('name="custom_fields[size]"'));
        // A field the order leaves out follows the saved ones.
        $this->assertLessThan($pos('name="custom_fields[later]"'), $pos('id="billing_full_name"'));
        // Inputs join by the saved order: the choice field splits the built-in fields into two groups.
        $this->assertSame(['custom_fields[nickname]', 'billing_email'], $this->groupOf($html, 'billing_email'));
        $this->assertSame(['billing_full_name', 'custom_fields[later]'], $this->groupOf($html, 'billing_full_name'));
        $this->assertSame(1, substr_count($html, 'id="billing_personal_information_section"'));
    }

    public function test_a_name_schema_field_from_a_filter_keeps_its_place_and_moves_with_the_next_field(): void
    {
        $schemaFilter = function ($fields) {
            return ['billing_title' => ['name' => 'billing_title', 'id' => 'billing_title', 'type' => 'text', 'label' => '', 'placeholder' => 'Title']] + $fields;
        };
        add_filter('fluent_cart/checkout_page_name_fields_schema', $schemaFilter);

        try {
            $html = $this->renderForm();
            $this->assertLessThan(strpos($html, 'id="billing_full_name"'), strpos($html, 'id="billing_title"'));

            update_option(CheckoutFieldsSchema::FIELD_ORDER_KEY, ['basic_info' => ['email', 'name']]);
            $html = $this->renderForm();
            $this->assertLessThan(strpos($html, 'id="billing_title"'), strpos($html, 'id="billing_email"'));
            $this->assertLessThan(strpos($html, 'id="billing_full_name"'), strpos($html, 'id="billing_title"'));
        } finally {
            remove_filter('fluent_cart/checkout_page_name_fields_schema', $schemaFilter);
        }
    }

    public function test_a_save_keeps_the_positions_of_cards_and_fields_whose_add_on_is_off(): void
    {
        update_option(CheckoutFieldsSchema::FIELD_ORDER_KEY, [
            'basic_info' => ['custom:seats', 'email', 'custom:phone', 'name'],
            'gift'       => ['custom:note'],
        ]);

        // No add-on filters: the page only knows the built-in keys.
        (new CheckoutFieldsController())->saveFields(new FluentRequest(App::getInstance(), [
            'settings'    => CheckoutFieldsSchema::getFieldsSettings(),
            'field_order' => ['basic_info' => ['name', 'email'], 'business_details' => ['vat_number', 'company_name', 'legal_registration_id']],
        ], []));

        // Card order in the option does not matter; each card's key order does.
        $this->assertEquals([
            'basic_info'       => ['custom:seats', 'name', 'email', 'custom:phone'],
            'business_details' => ['vat_number', 'company_name', 'legal_registration_id'],
            'gift'             => ['custom:note'],
        ], get_option(CheckoutFieldsSchema::FIELD_ORDER_KEY));
    }

    public function test_business_fields_render_in_the_saved_field_order(): void
    {
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['legal_registration_id']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        $this->useCards([], [$this->textField('po_number', 'business_details')]);
        update_option(CheckoutFieldsSchema::FIELD_ORDER_KEY, ['business_details' => ['legal_registration_id', 'custom:po_number', 'company_name']]);

        $html = $this->renderForm();

        $this->assertLessThan(strpos($html, 'name="custom_fields[po_number]"'), strpos($html, 'id="billing_legal_registration_id"'));
        $this->assertLessThan(strpos($html, 'id="billing_company_name"'), strpos($html, 'name="custom_fields[po_number]"'));
        $this->assertSame(
            ['billing_legal_registration_id', 'custom_fields[po_number]', 'billing_company_name'],
            $this->groupOf($html, 'billing_company_name')
        );
    }

    public function test_the_vat_field_moves_with_its_action_and_the_action_fires_once_without_it(): void
    {
        $marker = function () {
            echo '<input type="text" name="vat_marker"/>';
        };
        add_action('fluent_cart/checkout/b2b_extra_fields', $marker, 99);
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['vat_number']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        update_option(CheckoutFieldsSchema::FIELD_ORDER_KEY, ['business_details' => ['vat_number', 'company_name']]);

        try {
            $html = $this->renderForm();
            $this->assertSame(1, substr_count($html, 'name="vat_marker"'));
            $this->assertLessThan(strpos($html, 'id="billing_company_name"'), strpos($html, 'name="vat_marker"'));

            // VAT off: other code on the action still gets it once, in the built-in group.
            $settings['business_details']['vat_number']['enabled'] = 'no';
            fluent_cart_update_option('_fc_checkout_fields', $settings);
            CheckoutFieldsSchema::resetFieldsCache();
            $html = $this->renderForm();
            $this->assertSame(1, substr_count($html, 'name="vat_marker"'));
            $this->assertContains('vat_marker', $this->groupOf($html, 'billing_company_name'));

            // No built-in business field, only a custom one: the action still runs once, in the section.
            $settings['business_details']['company_name']['enabled'] = 'no';
            fluent_cart_update_option('_fc_checkout_fields', $settings);
            CheckoutFieldsSchema::resetFieldsCache();
            $this->useCards([], [$this->textField('po_number', 'business_details')]);
            $html = $this->renderForm();
            $this->assertSame(1, substr_count($html, 'name="vat_marker"'));
            $section = substr($html, strpos($html, 'id="fct_b2b_business_section"'));
            $this->assertLessThan(strpos($section, 'class="fct_checkout_billing_and_shipping"'), strpos($section, 'name="vat_marker"'));
        } finally {
            remove_action('fluent_cart/checkout/b2b_extra_fields', $marker, 99);
        }
    }

    public function test_the_field_order_keeps_known_cards_and_keys_and_the_page_gets_it_complete(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift']], [
            $this->textField('nickname', 'basic_info'),
            $this->textField('gift_note', 'gift'),
            $this->textField('note', 'business_details'),
        ]);

        $clean = CheckoutFieldsSchema::sanitizeFieldOrder([
            'basic_info'       => ['custom:nickname', 'email', 'email', 'custom:gift_note', 'company_name', ['x']],
            'gift'             => ['custom:gift_note', 'name'],
            'address'          => ['postcode'],
            'removed_card'     => ['custom:x'],
            'business_details' => 'not-a-list',
        ]);
        $this->assertSame(['basic_info' => ['custom:nickname', 'email'], 'gift' => ['custom:gift_note']], $clean);

        // The settings page saves it with the page Save, and reads it back with missing keys in their default place.
        (new CheckoutFieldsController())->saveFields(new FluentRequest(App::getInstance(), [
            'settings'    => CheckoutFieldsSchema::getFieldsSettings(),
            'field_order' => ['basic_info' => ['custom:nickname', 'email']],
        ], []));
        $this->assertSame([
            'basic_info'       => ['custom:nickname', 'email', 'name'],
            'business_details' => ['company_name', 'legal_registration_id', 'vat_number', 'custom:note'],
            'gift'             => ['custom:gift_note'],
        ], (new CheckoutFieldsController())->getFields()['field_order']);
    }

    public function test_only_custom_business_fields_still_get_the_toggle_and_section(): void
    {
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['company_name']['enabled'] = 'no';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        $this->useCards([], [$this->textField('po_number', 'business_details'), $this->textField('vat_email', 'business_details')]);

        $html = $this->renderForm();
        $this->assertSame(1, substr_count($html, 'data-fluent-cart-b2b-toggle'));
        $this->assertStringContainsString('aria-controls="fct_b2b_business_section"', $html);
        $this->assertMatchesRegularExpression('#id="fct_b2b_business_section"[^>]*style="display:none"#', $html);
        $this->assertStringContainsString('name="custom_fields[po_number]"', $html);
        $this->assertStringNotContainsString('id="billing_company_name"', $html);
        // With no built-in field, the custom inputs form the group themselves.
        $this->assertSame(['custom_fields[po_number]', 'custom_fields[vat_email]'], $this->groupOf($html, 'custom_fields[po_number]'));

        $settings['business_details']['b2b_only_mode']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();

        $html = $this->renderForm();
        $this->assertStringNotContainsString('data-fluent-cart-b2b-toggle', $html);
        $this->assertMatchesRegularExpression('#id="fct_b2b_business_section"[^>]*style=""#', $html);
        $this->assertStringContainsString('name="custom_fields[po_number]"', $html);
    }

    public function test_required_business_custom_fields_are_required_only_while_the_section_shows(): void
    {
        $required = ['enabled' => true, 'required' => true, 'section' => 'business_details'];
        $this->useCards([], [
            ['name' => 'po_number', 'type' => 'text', 'label' => 'PO'] + $required,
            ['name' => 'size', 'type' => 'dropdown', 'label' => 'Size', 'options' => ['S', 'L']] + $required,
            ['name' => 'notes', 'type' => 'textarea', 'label' => 'Notes'] + $required,
            ['name' => 'tier', 'type' => 'radio', 'label' => 'Tier', 'options' => ['A', 'B']] + $required,
            ['name' => 'agree', 'type' => 'checkbox', 'label' => 'Agree'] + $required,
        ]);
        $controls = function (string $html): array {
            $doc = new \DOMDocument();
            libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
            libxml_clear_errors();
            $found = [];
            foreach ((new \DOMXPath($doc))->query('//*[starts-with(@name, "custom_fields[")]') as $node) {
                $found[] = [$node->getAttribute('name'), $node->getAttribute('data-b2b-required'), $node->hasAttribute('required')];
            }

            return $found;
        };
        $expect = function (bool $isRequired) {
            $rows = [];
            foreach (['po_number', 'size', 'notes', 'tier', 'tier', 'agree'] as $name) {
                $rows[] = ['custom_fields[' . $name . ']', 'yes', $isRequired];
            }

            return $rows;
        };

        $hidden = $this->renderForm();
        $this->assertSame($expect(false), $controls($hidden));
        // The visible marker stays.
        $this->assertStringContainsString('placeholder="PO *"', $hidden);

        $this->assertSame($expect(true), $controls($this->renderForm(['form_data' => ['is_business' => 'yes']])));

        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['b2b_only_mode']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        $this->assertSame($expect(true), $controls($this->renderForm()));
    }

    public function test_modal_checkout_renders_custom_fields_of_every_card(): void
    {
        $this->useCards([['id' => 'gift', 'title' => 'Gift']], [
            $this->textField('loose'),
            $this->textField('nickname', 'basic_info'),
            $this->textField('po_number', 'business_details'),
            $this->textField('gift_note', 'gift'),
        ]);
        $cart = (new CartFactory())->create(['cart_data' => [CartFactory::makeCartItem()]]);
        $modal = new ModalCheckoutRenderer($cart);

        ob_start();
        $modal->renderCheckoutDetails();
        $details = ob_get_clean();
        ob_start();
        $modal->renderCheckoutBilling();
        $billing = ob_get_clean();

        $this->assertStringContainsString('name="custom_fields[nickname]"', $billing);
        $this->assertStringContainsString('name="custom_fields[po_number]"', $details);
        $this->assertStringContainsString('id="custom_fields_section_gift"', $details);
        $this->assertStringContainsString('name="custom_fields[loose]"', $details);
        $this->assertSame(1, substr_count($details . $billing, 'name="custom_fields[nickname]"'));
    }

    private function sectionPositions(string $html): array
    {
        $markers = [
            'basic_info'       => 'id="billing_personal_information_section"',
            'business_details' => 'data-fluent-cart-b2b-toggle',
            'address'          => 'class="fct_checkout_billing_and_shipping"',
            'agree_terms'      => 'id="agree_terms"',
        ];
        $positions = [];
        foreach ($markers as $section => $marker) {
            $this->assertSame(1, substr_count($html, $marker), $section . ' must render once.');
            $positions[$section] = strpos($html, $marker);
        }
        asort($positions);

        return array_keys($positions);
    }

    private function renderForm(array $checkoutData = []): string
    {
        $cart = (new CartFactory())->create(['cart_data' => [CartFactory::makeCartItem()], 'checkout_data' => $checkoutData]);
        ob_start();
        (new CheckoutRenderer($cart))->renderCheckoutForm();

        return ob_get_clean();
    }

    public function test_checkout_renders_sections_in_the_default_order(): void
    {
        $this->assertSame(CheckoutFieldsSchema::defaultSectionOrder(), $this->sectionPositions($this->renderForm()));
    }

    public function test_checkout_renders_sections_in_the_saved_order(): void
    {
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['agree_terms', 'address', 'business_details', 'basic_info']);

        $this->assertSame(['agree_terms', 'address', 'business_details', 'basic_info'], $this->sectionPositions($this->renderForm()));
    }

    public function test_modal_checkout_renders_the_b2b_toggle_once(): void
    {
        $cart = (new CartFactory())->create(['cart_data' => [CartFactory::makeCartItem()]]);
        ob_start();
        (new ModalCheckoutRenderer($cart))->renderCheckoutDetails();
        $html = ob_get_clean();

        $this->assertSame(1, substr_count($html, 'data-fluent-cart-b2b-toggle'));
    }
}
