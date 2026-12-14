<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\Cart;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Traits\JudgesCheckoutFieldConditions;

/**
 * Conditions on another custom field's value (`field.<name>` rows): judged in free, live on the page.
 * The table in tests/js/fixtures/checkout-field-conditions.json is shared with the checkout JS test.
 */
class CheckoutCustomFieldValueConditionsTest extends DatabaseTestCase
{
    use JudgesCheckoutFieldConditions;

    const FILTER = 'fluent_cart/checkout/custom_field_conditions_match';

    const CART_ROW = ['key' => 'cart.quantity', 'operator' => 'more_than', 'value' => '1'];

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('fluent_cart/checkout/custom_sections');
        remove_all_filters(self::FILTER);
        parent::tearDown();
    }

    public function test_the_shared_table_agrees_on_the_page_and_at_place_order(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/js/fixtures/checkout-field-conditions.json'), true);
        $this->assertNotEmpty($table['cases']);

        foreach ($table['cases'] as $case) {
            remove_all_filters('fluent_cart/checkout/custom_fields');
            remove_all_filters('fluent_cart/checkout/custom_sections');
            $fields = array_map(function ($field) {
                return $this->text($field['name'], $field);
            }, $case['fields']);
            $this->useFields($fields, Arr::get($case, 'cards', []));
            // Every non-field row gets the case's cart answer, as Pro's filter would give it.
            remove_all_filters(self::FILTER);
            $cartPasses = Arr::get($case, 'cart', true);
            add_filter(self::FILTER, function () use ($cartPasses) {
                return $cartPasses;
            });
            $business = array_column(array_filter($fields, function ($field) {
                return $field['section'] === 'business_details';
            }), 'name');
            $formData = ['custom_fields' => (array) $case['values'], 'is_business' => Arr::get($case, 'is_business') ? 'yes' : 'no'];

            // The page: rendered from the cart, a live field the server judges hidden comes disabled.
            $cart = new Cart();
            $cart->checkout_data = ['form_data' => $formData];
            $visible = [];
            $required = [];
            foreach ($this->renderedFields(Service::getRenderFields((array) $case['values'], null, [], $cart)) as $data) {
                $name = substr($data['name'], 14, -1);
                if (in_array($name, $business, true) || !empty($data['disabled'])) {
                    continue;
                }
                $visible[] = $name;
                if ($data['required'] === 'yes') {
                    $required[] = $name;
                }
            }
            $this->assertEqualsCanonicalizing($case['visible'], $visible, $case['name'] . ': page visible');
            $this->assertEqualsCanonicalizing($case['required'], $required, $case['name'] . ': page required');

            // Place Order on the same data validates and saves the same fields.
            $result = Service::validateAnswers($formData);
            $judged = array_diff(array_merge(array_keys($result['values']), array_map(function ($key) {
                return substr($key, 14, -1);
            }, array_keys($result['errors']))), $business);
            $this->assertEqualsCanonicalizing($case['visible'], array_values($judged), $case['name'] . ': place order visible');
        }
    }

    public function test_the_shared_clean_table_matches_what_place_order_keeps(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/js/fixtures/checkout-field-conditions.json'), true);
        $this->assertNotEmpty($table['clean']);
        $this->useFields([$this->text('text'), $this->text('textarea', ['type' => 'textarea'])]);

        foreach ($table['clean'] as $entry) {
            $values = Service::validateAnswers(['custom_fields' => [$entry['type'] => $entry['raw']]])['values'];
            $this->assertSame($entry['clean'], $values[$entry['type']], $entry['type'] . ' ' . json_encode($entry['raw']));
        }
    }

    public function test_an_option_answer_is_checked_and_reselected_on_its_cleaned_form(): void
    {
        $this->useFields([
            $this->text('dd', ['type' => 'dropdown', 'options' => ['A%20B', 'Plain']]),
            $this->text('cg', ['type' => 'checkbox-group', 'options' => ['x&y', 'a<b']]),
        ]);

        $result = Service::validateAnswers(['custom_fields' => ['dd' => 'A%20B', 'cg' => ['a<b']]]);
        $this->assertSame([], $result['errors'], 'A picked option is valid after cleaning');
        $this->assertSame(['dd' => 'AB', 'cg' => ['a&lt;b']], $result['values']);

        // The cart keeps the cleaned answer; the page must still select the option it came from.
        $rendered = array_column($this->renderedFields(Service::getRenderFields($result['values'])), 'value', 'name');
        $this->assertSame('A%20B', $rendered['custom_fields[dd]']);
        $this->assertSame(['a<b'], $rendered['custom_fields[cg]']);
    }

    public function test_field_rows_never_reach_the_conditions_filter(): void
    {
        $this->useFields([
            $this->text('n'),
            $this->text('a', ['show_when' => [[self::CART_ROW, ['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']], [['key' => 'field.n', 'operator' => 'is', 'value' => 'go']]]]),
        ]);
        $this->answer([]);

        Service::validateAnswers(['custom_fields' => ['n' => 'go']]);

        $this->assertSame([[[self::CART_ROW]]], array_column($this->asked, 2), 'Only the other rows are asked, one group at a time');
        $this->assertSame(['field'], array_column($this->asked, 0), 'The filter still learns what it judges');
    }

    public function test_a_live_field_renders_with_its_reduced_conditions(): void
    {
        $this->useFields([
            $this->text('n'),
            $this->text('a', [
                'required'      => true,
                // The first group fails on the cart row, so the page never sees it; the deleted target is dropped.
                'show_when'     => [[self::CART_ROW, ['key' => 'field.n', 'operator' => 'is', 'value' => 'x']], [['key' => 'field.n', 'operator' => 'is_filled', 'value' => ''], ['key' => 'field.gone', 'operator' => 'is_filled', 'value' => '']]],
                'required_when' => [[['key' => 'field.n', 'operator' => 'is', 'value' => ' yes ']]],
            ]),
            ['name' => 'cb', 'type' => 'checkbox', 'label' => 'Cb', 'enabled' => true, 'section' => 'extra', 'required' => true, 'show_when' => [[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]],
        ]);
        $this->answer(['a:show' => false]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['custom_fields' => []]];

        $html = $this->renderCard($cart, 'extra');

        $this->assertStringContainsString('data-fct-cf="n"', $html, 'Every field wrapper carries its name');
        preg_match('/<div[^>]*data-fct-cf="n"[^>]*>/', $html, $wrapper);
        $this->assertStringNotContainsString('fct-collapse', $wrapper[0], 'A field with no show rule never closes');
        $show = esc_attr(wp_json_encode([[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]));
        $this->assertMatchesRegularExpression('/<div[^>]*data-fct-cf="a"[^>]*>/', $html);
        preg_match('/<div[^>]*data-fct-cf="a"[^>]*>/', $html, $wrapper);
        $this->assertStringContainsString('data-fct-show-when="' . $show . '"', $wrapper[0]);
        $this->assertStringContainsString('data-fct-required-when="' . esc_attr(wp_json_encode([[['key' => 'field.n', 'operator' => 'is', 'value' => 'yes']]])) . '"', $wrapper[0]);
        $this->assertStringContainsString('data-fct-cf-label="A"', $wrapper[0], 'The plain label, so the page can mark the placeholder');
        $this->assertCollapse(false, $html, 'data-fct-cf="a"', 'n is empty, so a starts closed');
        $this->assertMatchesRegularExpression('/<input[^>]*name="custom_fields\[a\]"[^>]*disabled/', $html, 'A hidden input posts nothing');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="custom_fields\[a\]"[^>]*required/', $html);
        $this->assertStringContainsString('placeholder="A"', $html);

        // Always required while shown: the page gets an always-group.
        preg_match('/<div[^>]*data-fct-cf="cb"[^>]*>/', $html, $wrapper);
        $this->assertStringContainsString('data-fct-required-when="' . esc_attr('[[]]') . '"', $wrapper[0]);

        $this->assertCollapse(false, $html, 'data-fct-cf="cb"', 'A choice field closes the same way');

        // The card holds live fields and n still shows, so it is open.
        $this->assertMatchesRegularExpression('/<div[^>]*data-fct-cf-card="extra"[^>]*data-fct-checkout-form-section/', $html);
        $this->assertCollapse(true, $html, 'data-fct-cf-card="extra"');

        // n filled: shown, enabled and required now.
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => 'yes']]];
        $html = $this->renderCard($cart, 'extra');
        preg_match('/<div[^>]*data-fct-cf="a"[^>]*>/', $html, $wrapper);
        $this->assertCollapse(true, $html, 'data-fct-cf="a"');
        $this->assertMatchesRegularExpression('/<input[^>]*name="custom_fields\[a\]"[^>]*required/', $html);
        $this->assertStringContainsString('placeholder="A *"', $html);
    }

    public function test_every_field_type_with_a_show_rule_renders_as_a_closed_collapse(): void
    {
        $types = ['text', 'email', 'phone', 'number', 'textarea', 'dropdown', 'multi-select', 'radio', 'checkbox', 'checkbox-group', 'terms-and-conditions', 'date'];
        $show = [[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]];
        $fields = [$this->text('n')];
        foreach ($types as $type) {
            $fields[] = $this->text(str_replace('-', '_', $type), ['type' => $type, 'options' => ['A', 'B'], 'searchable' => $type === 'dropdown', 'show_when' => $show]);
        }
        $this->useFields($fields);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['custom_fields' => []]];

        $html = $this->renderCard($cart, 'extra');

        foreach ($types as $type) {
            $this->assertCollapse(false, $html, 'data-fct-cf="' . str_replace('-', '_', $type) . '"', $type);
        }
    }

    public function test_a_live_card_carries_its_condition_and_starts_hidden(): void
    {
        $show = [[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]];
        $this->useFields([$this->text('n'), $this->text('g', ['section' => 'gift', 'required' => true])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => $show]]);
        $cart = (new CartFactory())->create();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['g' => 'kept']]];

        ob_start();
        (new CheckoutRenderer($cart))->renderCustomFields('gift');
        $html = (string) ob_get_clean();

        $this->assertMatchesRegularExpression('/<div[^>]*data-fct-cf-card="gift"[^>]*data-fct-show-when="' . preg_quote(esc_attr(wp_json_encode($show)), '/') . '"/', $html);
        $this->assertCollapse(false, $html, 'data-fct-cf-card="gift"', 'n is empty, so the card starts closed');
        $this->assertMatchesRegularExpression('/<input[^>]*value="kept"[^>]*disabled/', $html, 'The kept value waits in the hidden card');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="custom_fields\[g\]"[^>]*required/', $html, 'Hidden, so not required now');
        preg_match('/<div[^>]*data-fct-cf="g"[^>]*>/', $html, $wrapper);
        $this->assertStringContainsString('data-fct-required-when="' . esc_attr('[[]]') . '"', $wrapper[0], 'Required once the card shows');
    }

    public function test_the_card_key_changes_only_with_the_server_side_part(): void
    {
        $this->useFields(
            [$this->text('n'), $this->text('g', ['section' => 'gift', 'required' => true, 'show_when' => [[self::CART_ROW, ['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]])],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => [[['key' => 'field.n', 'operator' => 'is', 'value' => 'x']]]]]
        );
        $cart = new Cart();
        $keys = [];
        foreach (['', 'x', 'y'] as $value) {
            $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => $value]]];
            $keys[] = Service::getVisibleKey($cart, 'gift');
        }
        $this->assertCount(1, array_unique($keys), 'A field-row result flip keeps the card');
        $this->assertNotSame('', $keys[0]);

        // The cart row flips: the page's conditions change, so the card is swapped.
        $this->answer(['g:show' => false]);
        $this->assertSame('', Service::getVisibleKey($cart, 'gift'));
    }

    public function test_an_entity_in_a_condition_value_survives_the_attribute_round_trip(): void
    {
        // sanitize_text_field stores "a<b" as "a&lt;b"; esc_attr keeps an entity as is, so the browser would read "a<b".
        $row = ['key' => 'field.n', 'operator' => 'is', 'value' => 'a&lt;b'];
        $this->useFields([$this->text('n'), $this->text('g', ['section' => 'gift', 'required' => true, 'required_when' => [[$row]], 'show_when' => [[$row]]])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => [[$row]]]]);
        $cart = (new CartFactory())->create();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => 'a&lt;b']]];

        $html = $this->renderCard($cart, 'gift');
        $read = function ($pattern) use ($html) {
            $this->assertMatchesRegularExpression($pattern, $html);
            preg_match($pattern, $html, $match);
            // What the browser hands the script.
            return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        };

        $this->assertSame(Service::getVisibleKey($cart, 'gift'), $read('/data-fct-visible="([^"]*)"/'), 'The page key equals the fragment key');
        $this->assertSame([[$row]], json_decode($read('/data-fct-cf-card="gift"[^>]*data-fct-show-when="([^"]*)"/'), true));
        $this->assertSame([[$row]], json_decode($read('/data-fct-cf="g"[^>]*data-fct-show-when="([^"]*)"/'), true));
        $this->assertSame([[$row]], json_decode($read('/data-fct-cf="g"[^>]*data-fct-required-when="([^"]*)"/'), true));
    }

    public function test_a_card_render_judges_each_rule_once(): void
    {
        $this->useFields([$this->text('n'), $this->text('g', ['section' => 'gift', 'show_when' => [[self::CART_ROW, ['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]])], [['id' => 'gift', 'title' => 'Gift']]);
        $this->answer([]);
        $cart = (new CartFactory())->create();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => 'x']]];

        // Key, card attributes and fields: three reads of the same states.
        $this->renderCard($cart, 'gift');
        (new CheckoutRenderer($cart))->getCustomCardFragment('gift');
        $this->assertSame(['g:show'], $this->askedKeys());

        // New form data is a new answer.
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => 'y']]];
        $this->renderCard($cart, 'gift');
        $this->assertSame(['g:show', 'g:show'], $this->askedKeys());
    }

    public function test_autosave_saves_a_live_field_the_post_shows_and_keeps_a_hidden_one(): void
    {
        $this->useFields([
            $this->text('a'),
            $this->text('b', ['show_when' => [[['key' => 'field.a', 'operator' => 'is_filled', 'value' => '']]]]),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['b' => 'kept']]];

        // b was on the page (hidden, a empty); the shopper fills a, b shows and is typed before a's save lands.
        $this->assertSame(['a' => 'x', 'b' => 'typed'], Service::getFormValues(['custom_fields' => ['a' => 'x', 'b' => 'typed']], $cart));

        // a emptied: b hides, its disabled input posts nothing and the cart value stays.
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['a' => 'x', 'b' => 'typed']]];
        $this->assertSame(['a' => '', 'b' => 'typed'], Service::getFormValues(['custom_fields' => ['a' => '']], $cart));
    }

    public function test_autosave_from_a_page_without_the_card_keeps_its_answers(): void
    {
        $this->useFields([$this->text('n'), $this->text('g', ['section' => 'gift'])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => [[['key' => 'checkout_billing_country', 'operator' => 'is', 'value' => 'DE']]]]]);
        add_filter(self::FILTER, function ($matches, $groups, $context) {
            return Arr::get($context, 'form_data.billing_country') === 'DE';
        }, 10, 3);
        $cart = new Cart();
        // An address save already stored DE; its card fragment has not reached the page that posts this save.
        $cart->checkout_data = ['form_data' => ['billing_country' => 'DE', 'custom_fields' => ['g' => 'kept']]];

        $values = Service::getFormValues(['billing_country' => 'DE', 'custom_fields' => ['n' => 'typed']], $cart);

        $this->assertSame(['n' => 'typed', 'g' => 'kept'], $values, 'No g input was posted, so g keeps its answer');
        $this->assertSame('', Service::getFormValues(['billing_country' => 'DE', 'custom_fields' => ['g' => '']], $cart)['g'], 'An emptied input still clears it');
    }

    public function test_place_order_validates_a_field_shown_live(): void
    {
        $this->useFields([
            $this->text('a'),
            $this->text('b', ['required' => true, 'show_when' => [[['key' => 'field.a', 'operator' => 'is', 'value' => 'go']]]]),
        ]);

        $this->assertArrayHasKey('custom_fields[b]', Service::validateAnswers(['custom_fields' => ['a' => 'go']])['errors']);
        $this->assertSame(['a' => 'go', 'b' => 'B!'], Service::validateAnswers(['custom_fields' => ['a' => 'go', 'b' => 'B!']])['values']);
        $this->assertSame(['a' => 'stop'], Service::validateAnswers(['custom_fields' => ['a' => 'stop', 'b' => 'stale']])['values'], 'Hidden: not validated, not saved');
    }

    public function test_a_card_fragment_swap_renders_the_live_attributes(): void
    {
        $this->useFields([$this->text('n'), $this->text('g', ['section' => 'gift', 'show_when' => [[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => [[self::CART_ROW]]]]);
        $cart = (new CartFactory())->create();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => 'x']]];

        $fragment = (new CheckoutRenderer($cart))->getCustomCardFragment('gift');

        $this->assertMatchesRegularExpression('/data-fct-cf-card="gift"/', $fragment);
        $this->assertMatchesRegularExpression('/<div[^>]*data-fct-cf="g"[^>]*data-fct-show-when=/', $fragment);
        $this->assertCollapse(true, $fragment, 'data-fct-cf="g"', 'n is filled in the cart');
    }

    // A live item opens and closes as a .fct-collapse (no hidden attribute, which cannot animate), its content in __inner.
    public function test_a_hidden_target_renders_in_every_section_even_with_nothing_else_there(): void
    {
        $hidden = function ($name, $section) {
            return $this->text($name, ['type' => 'hidden', 'section' => $section, 'default_value' => 'go']);
        };
        $this->useFields([
            $hidden('hc', 'extra'),
            $hidden('hn', ''),
            $hidden('hb', 'basic_info'),
            $hidden('hz', 'business_details'),
            $hidden('hg', 'gift'),
            $this->text('n', ['section' => 'deps']),
            $this->text('a', ['section' => 'deps', 'show_when' => [[['key' => 'field.hc', 'operator' => 'is', 'value' => 'go']], [['key' => 'field.hn', 'operator' => 'is_filled', 'value' => '']], [['key' => 'field.hb', 'operator' => 'is_filled', 'value' => '']], [['key' => 'field.hz', 'operator' => 'is_filled', 'value' => '']], [['key' => 'field.hg', 'operator' => 'is_filled', 'value' => '']]]]),
        ], [['id' => 'deps', 'title' => 'Deps'], ['id' => 'gift', 'title' => 'Gift', 'show_when' => [[['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]]]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['custom_fields' => []]];
        $input = '/<input[^>]*data-fct-cf="%s"[^>]*>/';

        $this->assertMatchesRegularExpression(sprintf($input, 'hc'), $this->renderCard($cart, 'extra'), 'Alone in a custom card');
        $this->assertMatchesRegularExpression(sprintf($input, 'hn'), $this->renderCard($cart, ''), 'Alone with no card');
        $this->assertStringNotContainsString('fct_form_section_header', $this->renderCard($cart, 'extra'), 'No empty card heading');

        // A live card holding only a hidden field still tells the page its condition.
        $gift = $this->renderCard($cart, 'gift');
        $this->assertMatchesRegularExpression(sprintf($input, 'hg'), $gift);
        $this->assertMatchesRegularExpression('/data-fct-cf-card="gift"[^>]*data-fct-show-when=|data-fct-show-when=[^>]*data-fct-cf-card="gift"/', $gift);

        ob_start();
        (new CheckoutRenderer($cart))->renderNameFields(true);
        $this->assertMatchesRegularExpression(sprintf($input, 'hb'), (string) ob_get_clean(), 'After the basic info fields');

        $original = fluent_cart_get_option('_fc_checkout_fields', [], false);
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        foreach (['company_name', 'vat_number', 'legal_registration_id'] as $key) {
            $settings['business_details'][$key]['enabled'] = 'no';
        }
        try {
            // No business card to tick: the server counts the business field empty, so the page must not have it.
            fluent_cart_update_option('_fc_checkout_fields', $settings);
            CheckoutFieldsSchema::resetFieldsCache();
            $this->assertStringNotContainsString('data-fct-cf="hz"', $this->renderBusiness($cart));

            // B2B Only Mode: always a business, so the page reads the default, inside the business section.
            $settings['business_details']['b2b_only_mode']['enabled'] = 'yes';
            fluent_cart_update_option('_fc_checkout_fields', $settings);
            CheckoutFieldsSchema::resetFieldsCache();
            $this->assertMatchesRegularExpression('/data-fluent-cart-b2b-section[^>]*>\s*' . trim(sprintf($input, 'hz'), '/') . '/', $this->renderBusiness($cart));
        } finally {
            fluent_cart_update_option('_fc_checkout_fields', $original);
            CheckoutFieldsSchema::resetFieldsCache();
        }
    }

    public function test_the_card_key_follows_a_hidden_field_another_field_reads(): void
    {
        $this->useFields([
            $this->text('hg', ['type' => 'hidden', 'section' => 'gift', 'default_value' => 'go']),
            $this->text('a', ['section' => 'deps', 'show_when' => [[['key' => 'field.hg', 'operator' => 'is', 'value' => 'go']]]]),
        ], [['id' => 'deps', 'title' => 'Deps'], ['id' => 'gift', 'title' => 'Gift', 'show_when' => [[self::CART_ROW]]]]);
        $keys = [];
        foreach ([true, false] as $shown) {
            remove_all_filters(self::FILTER);
            $this->answer(['gift:show' => $shown]);
            $cart = new Cart();
            $cart->checkout_data = ['form_data' => ['billing_country' => (string) (int) $shown]];
            $keys[] = Service::getVisibleKey($cart, 'gift');
        }

        // Else a cart change would leave the page reading a stale (or missing) input.
        $this->assertNotSame($keys[0], $keys[1]);
    }

    private function renderBusiness(Cart $cart): string
    {
        ob_start();
        (new CheckoutRenderer($cart))->renderB2BToggle();
        return (string) ob_get_clean();
    }

    private function assertCollapse(bool $open, string $html, string $hook, string $message = ''): void
    {
        $this->assertSame(1, preg_match('/<div[^>]*' . preg_quote($hook, '/') . '[^>]*>/', $html, $tag), $hook);
        $this->assertMatchesRegularExpression('/class="[^"]*\bfct-collapse\b/', $tag[0], $message);
        $this->assertSame($open, (bool) preg_match('/class="[^"]*\bis-open\b/', $tag[0]), $message);
        $this->assertStringNotContainsString(' hidden', $tag[0], $message);
        $this->assertMatchesRegularExpression('/' . preg_quote($tag[0], '/') . '\s*<div class="fct-collapse__inner">/', $html, $message);
    }

    private function renderCard(Cart $cart, string $section): string
    {
        ob_start();
        (new CheckoutRenderer($cart))->renderCustomFields($section);
        return (string) ob_get_clean();
    }

    private function renderedFields(array $items): array
    {
        $fields = [];
        foreach ($items as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                // A slot placeholder has no input.
                if (isset($field['name'])) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }
}
