<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\CouponFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\JudgesCheckoutFieldConditions;

/**
 * show_when / required_when on custom fields and cards. Free only asks the conditions filter; the engine is Pro's.
 */
class CheckoutCustomFieldConditionsTest extends DatabaseTestCase
{
    use JudgesCheckoutFieldConditions;

    const FILTER = 'fluent_cart/checkout/custom_field_conditions_match';

    const GROUPS = [[['key' => 'cart.quantity', 'operator' => 'more_than', 'value' => '1']]];

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('fluent_cart/checkout/custom_sections');
        remove_all_filters(self::FILTER);
        wp_set_current_user(0);
        \FluentCart\Api\Resource\CustomerResource::resetCurrentCustomerRuntimeCache();
        parent::tearDown();
    }

    public function test_a_hidden_field_is_not_rendered_validated_or_saved(): void
    {
        $this->useFields([
            $this->text('gift', ['required' => true, 'show_when' => self::GROUPS]),
            $this->text('note'),
            ['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'default_value' => 'ad', 'section' => 'extra', 'show_when' => self::GROUPS],
        ]);
        $this->answer(['gift:show' => false, 'src:show' => false]);

        $this->assertSame(['custom_fields[note]'], $this->renderedNames(Service::getRenderFields()));

        $result = Service::validateAnswers(['custom_fields' => ['gift' => 'Hi', 'note' => 'N']]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['note' => 'N'], $result['values']);
    }

    public function test_a_shown_field_and_hidden_type_field_behave_as_today(): void
    {
        $this->useFields([
            $this->text('gift', ['required' => true, 'show_when' => self::GROUPS]),
            ['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'default_value' => 'ad', 'section' => 'extra', 'show_when' => self::GROUPS],
        ]);
        $this->answer(['gift:show' => true, 'src:show' => true]);

        $this->assertSame(['custom_fields[gift]', 'custom_fields[src]'], $this->renderedNames(Service::getRenderFields()));
        $this->assertArrayHasKey('custom_fields[gift]', Service::validateAnswers([])['errors']);
        $this->assertSame(['gift' => 'Hi', 'src' => 'ad'], Service::validateAnswers(['custom_fields' => ['gift' => 'Hi']])['values']);
    }

    public function test_a_hidden_card_hides_all_its_fields_without_asking_for_them(): void
    {
        $this->useFields(
            [$this->text('box', ['section' => 'gift', 'required' => true, 'show_when' => self::GROUPS]), $this->text('note')],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]
        );
        $this->answer(['gift:show' => false]);

        $this->assertSame([], Service::getRenderFields([], 'gift'));
        $this->assertSame(['gift:show'], $this->askedKeys(), 'A field in a hidden card asks neither show nor required');
        $result = Service::validateAnswers(['custom_fields' => ['box' => 'x', 'note' => 'N']]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['note' => 'N'], $result['values']);
        $this->assertNotContains('box:show', $this->askedKeys());
        $this->assertSame('card', $this->asked[0][0]);

        // The renderer prints an empty placeholder, so the card can come back as a fragment.
        $cart = (new CartFactory())->create();
        ob_start();
        (new CheckoutRenderer($cart))->renderCustomFields('gift');
        $this->assertSame('<div data-fct-custom-card="gift" data-fct-visible="" style="display:contents"></div>', trim((string) ob_get_clean()));
    }

    public function test_a_field_condition_needs_its_card(): void
    {
        $this->useFields(
            [
                $this->text('box', ['section' => 'gift', 'required' => true, 'show_when' => self::GROUPS]),
                $this->text('memo', ['section' => 'plain', 'show_when' => self::GROUPS]),
            ],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS], ['id' => 'plain', 'title' => 'Plain'], ['id' => 'other', 'title' => 'Other']]
        );
        $this->answer([]);

        // Card first, then the field's own rule.
        $this->assertSame(['custom_fields[box]'], array_keys(Service::validateAnswers([])['errors']));
        $this->assertSame(['gift:show', 'box:show', 'memo:show'], $this->askedKeys());

        // A field condition alone makes its custom card refresh with the cart.
        $this->assertSame(['gift', 'plain'], Service::getConditionalSections());
    }

    public function test_required_when_decides_if_a_required_field_is_required(): void
    {
        $this->useFields([
            $this->text('po', ['required' => true, 'required_when' => self::GROUPS]),
            $this->text('opt', ['required' => false, 'required_when' => self::GROUPS]),
        ]);
        $this->answer(['po:required' => false]);

        $this->assertSame('no', Service::getRenderFields()[0]['fields'][0]['required']);
        $this->assertSame([], Service::validateAnswers([])['errors']);
        $this->assertNotContains('opt:required', $this->askedKeys(), 'An optional field never asks its required rule');

        remove_all_filters(self::FILTER);
        $this->answer(['po:required' => true]);
        $this->assertSame('yes', Service::getRenderFields()[0]['fields'][0]['required']);
        $this->assertSame(['custom_fields[po]'], array_keys(Service::validateAnswers([])['errors']));
    }

    public function test_hidden_wins_over_required(): void
    {
        $this->useFields([$this->text('po', ['required' => true, 'show_when' => self::GROUPS, 'required_when' => self::GROUPS])]);
        $this->answer(['po:show' => false, 'po:required' => true]);

        $this->assertSame(['values' => [], 'errors' => []], Service::validateAnswers([]));
        Service::getRenderFields();
        $this->assertNotContains('po:required', $this->askedKeys(), 'A hidden field never asks its required rule');
        $this->assertStringStartsWith(dirname(__DIR__, 4) . '/app/', (new \ReflectionClass(Service::class))->getFileName(), 'This checkout\'s code is under test');
    }

    public function test_empty_groups_never_ask_and_no_listener_shows_everything(): void
    {
        $this->useFields(
            [$this->text('a', ['section' => 'gift', 'required' => true, 'show_when' => [], 'required_when' => []]), $this->text('b', ['show_when' => self::GROUPS, 'required' => true, 'required_when' => self::GROUPS])],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => []]]
        );

        // No listener: the default true keeps today's behaviour.
        $this->assertSame(['custom_fields[a]'], $this->renderedNames(Service::getRenderFields([], 'gift')));
        $this->assertSame(['custom_fields[a]', 'custom_fields[b]'], array_keys(Service::validateAnswers([])['errors']));

        $this->answer([]);
        Service::validateAnswers([]);
        $this->assertSame(['b:show', 'b:required'], $this->askedKeys());
        $this->assertSame(self::GROUPS, $this->asked[0][2]);

        // A card with nothing conditional renders exactly as before.
        ob_start();
        (new CheckoutRenderer((new CartFactory())->create()))->renderCustomFields('gift');
        $this->assertStringNotContainsString('data-fct-custom-card', (string) ob_get_clean());
    }

    public function test_context_carries_the_cart_and_the_judged_form_data(): void
    {
        $this->useFields([$this->text('a', ['show_when' => self::GROUPS])]);
        $this->answer([]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['billing_country' => 'DE', 'custom_fields' => ['a' => 'kept']]];

        Service::getRenderFields([], null, [], $cart);
        Service::validateAnswers(['billing_country' => 'US'], $cart);

        $this->assertSame('DE', $this->asked[0][3]['billing_country'], 'Render judges the cart form data');
        $this->assertSame($cart, $this->asked[0][4]);
        $this->assertSame(['billing_country' => 'US'], $this->asked[1][3], 'Validate judges the posted data');
    }

    public function test_autosave_keeps_a_hidden_field_cart_value_and_saves_visible_ones(): void
    {
        $this->useFields([
            $this->text('gift', ['show_when' => self::GROUPS]),
            $this->text('wrap', ['show_when' => self::GROUPS]),
            $this->text('note'),
        ]);
        $this->answer(['gift:show' => false, 'wrap:show' => false]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['gift' => 'typed before', 'note' => 'old']]];

        $this->assertSame(
            ['gift' => 'typed before', 'note' => 'new'],
            Service::getFormValues(['custom_fields' => ['gift' => 'posted', 'wrap' => 'posted', 'note' => 'new']], $cart)
        );

        // Shown again: the kept cart value prefills the field.
        remove_all_filters(self::FILTER);
        $this->assertSame('typed before', Service::getRenderFields(['gift' => 'typed before'])[0]['fields'][0]['value']);
    }

    public function test_patch_keeps_the_hidden_cart_value_and_refreshes_conditional_cards(): void
    {
        $this->useFields(
            [$this->text('box', ['section' => 'gift']), $this->text('gift_msg', ['show_when' => self::GROUPS]), $this->text('note')],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS], ['id' => 'plain', 'title' => 'Plain']]
        );
        $this->answer(['gift:show' => false, 'gift_msg:show' => false]);
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $item = CartHelper::generateCartItemFromVariation($product->variants->first(), 1);
        $cart = (new CartFactory())->withCartItems([$item])->create(['cart_group' => 'instant']);
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['box' => 'kept', 'gift_msg' => 'kept too']]];
        $cart->save();

        $result = $this->patch(['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'billing_country', 'data_value' => 'DE', 'billing_country' => 'DE']);

        $saved = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields'];
        $this->assertSame(['box' => 'kept', 'gift_msg' => 'kept too', 'note' => ''], $saved);

        $selectors = array_column($result['fragments'], 'content', 'selector');
        $this->assertArrayHasKey('[data-fct-custom-card="gift"]', $selectors);
        $this->assertSame('', trim($selectors['[data-fct-custom-card="gift"]']));
        $this->assertArrayNotHasKey('[data-fct-custom-card="plain"]', $selectors, 'A card with no condition is not re-rendered');

        // Typing in a custom field changes no cart data, so no card is swapped under the shopper.
        $result = $this->patch(['fct_cart_hash' => $cart->cart_hash, 'data_key' => 'custom_fields[note]', 'data_value' => '', 'billing_country' => 'DE', 'custom_fields' => ['note' => 'typing']]);
        $this->assertSame([], $result['changes']);
        $this->assertArrayNotHasKey('[data-fct-custom-card="gift"]', array_column($result['fragments'], 'content', 'selector'));
        $saved = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields'];
        $this->assertSame(['box' => 'kept', 'gift_msg' => 'kept too', 'note' => 'typing'], $saved);
    }

    public function test_item_and_coupon_responses_refresh_conditional_cards(): void
    {
        $this->useFields([$this->text('box', ['section' => 'gift'])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]);
        $this->answer(['gift:show' => true]);
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $item = CartHelper::generateCartItemFromVariation($product->variants->first(), 1);
        $cart = (new CartFactory())->withCartItems([$item])->create(['cart_group' => 'instant']);
        $coupon = (new CouponFactory())->create();
        $base = ['fct_cart_hash' => $cart->cart_hash, 'coupon_code' => $coupon->code];
        $selector = '[data-fct-custom-card="gift"]';

        // Summary view: the checkout asks for it after an item add, remove or quantity change.
        foreach (['handleGetCheckoutSummaryViewAjax', 'handleApplyCouponAjax', 'handleRemoveCouponAjax'] as $method) {
            $result = $this->callCheckoutHandler($method, $base);
            $this->assertIsArray($result, $method . ': ' . (is_wp_error($result) ? $result->get_error_message() : ''));
            $contents = array_column($result['fragments'], 'content', 'selector');
            $this->assertArrayHasKey($selector, $contents, $method);
            $this->assertStringContainsString('custom_fields[box]', $contents[$selector], $method);
        }
    }

    public function test_field_rules_apply_in_every_section(): void
    {
        // Was test_field_rules_apply_only_in_custom_cards: built-in card and no-card fields now follow their rules too.
        $this->useFields([
            $this->text('po', ['section' => 'basic_info', 'required' => true, 'show_when' => self::GROUPS, 'required_when' => self::GROUPS]),
            $this->text('loose', ['section' => '', 'show_when' => self::GROUPS]),
            $this->text('biz', ['section' => 'business_details', 'required' => true, 'required_when' => self::GROUPS]),
            $this->text('boxed', ['show_when' => self::GROUPS]),
        ]);
        $this->answer(['po:show' => false, 'loose:show' => false, 'boxed:show' => false, 'biz:required' => false]);

        $this->assertSame(['custom_fields[biz]'], $this->renderedNames(Service::getRenderFields()), 'Hidden in every section');
        $this->assertSame([], Service::validateAnswers(['is_business' => 'yes'])['errors'], 'Hidden or optional: nothing is required');
        $this->assertSame(['po:show', 'loose:show', 'biz:required', 'boxed:show'], array_values(array_unique($this->askedKeys())));

        remove_all_filters(self::FILTER);
        $this->answer(['po:required' => true, 'biz:required' => true]);
        $this->assertSame(['custom_fields[po]', 'custom_fields[biz]'], array_keys(Service::validateAnswers(['is_business' => 'yes'])['errors']));
        $this->assertSame(['custom_fields[po]'], array_keys(Service::validateAnswers([])['errors']), 'Not buying as a business: business fields are never required');
    }

    public function test_a_built_in_card_field_with_a_cart_rule_refreshes_in_its_own_slot(): void
    {
        $this->useFields([
            $this->text('po', ['section' => 'basic_info', 'show_when' => self::GROUPS]),
            $this->text('ref', ['section' => 'basic_info', 'show_when' => [[['key' => 'field.po', 'operator' => 'is_filled', 'value' => '']]]]),
            $this->text('loose', ['section' => '', 'required' => true, 'required_when' => self::GROUPS]),
            $this->text('biz', ['section' => 'business_details', 'show_when' => self::GROUPS]),
            $this->text('src', ['type' => 'hidden', 'section' => 'basic_info', 'default_value' => 'ad', 'show_when' => self::GROUPS]),
        ]);
        $this->answer(['po:show' => false, 'loose:required' => false, 'biz:show' => true, 'src:show' => false]);
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $cart = (new CartFactory())->withCartItems([CartHelper::generateCartItemFromVariation($product->variants->first(), 1)])->create(['cart_group' => 'instant']);
        $cart->checkout_data = ['form_data' => ['custom_fields' => ['po' => 'kept']]];
        $cart->save();

        ob_start();
        (new CheckoutRenderer($cart))->renderNameFields(true);
        $basic = (string) ob_get_clean();
        $tag = $this->tagOf($basic, 'data-fct-cf-slot="po"');
        $this->assertMatchesRegularExpression('/\shidden[\s>]/', $tag, 'A cart-hidden field leaves an empty placeholder, so it can come back');
        $this->assertStringNotContainsString('data-fct-cf=', $tag, 'The page counts a placeholder as no field');
        $this->assertStringNotContainsString('custom_fields[po]', $basic);
        $this->assertStringNotContainsString('data-fct-cf-slot="ref"', $basic, 'Field rows alone are judged by the page: no slot');
        $src = $this->tagOf($basic, 'data-fct-cf-slot="src"');
        $this->assertMatchesRegularExpression('/^<input[^>]*\sdisabled[\s>\/]/', $src, 'A hidden-type placeholder stays an input among the hidden ones, posting nothing');
        $this->assertStringNotContainsString('name=', $src);
        $this->assertStringContainsString('data-fct-show-when=', $this->tagOf($basic, 'data-fct-cf="ref"'), 'A Basic Info field gets its live rule');

        ob_start();
        (new CheckoutRenderer($cart))->renderCustomFields('');
        $loose = $this->tagOf((string) ob_get_clean(), 'data-fct-cf-slot="loose"');
        $this->assertStringContainsString('data-fct-cf="loose"', $loose, 'A shown field is its own slot');

        $slots = $this->slotFragments($cart);
        $this->assertSame(['[data-fct-cf-slot="po"]', '[data-fct-cf-slot="loose"]', '[data-fct-cf-slot="biz"]', '[data-fct-cf-slot="src"]'], array_keys($slots));
        $this->assertSame('outer', $slots['[data-fct-cf-slot="po"]']['type']);
        $this->assertSame('', $slots['[data-fct-cf-slot="po"]']['visible']);
        $this->assertSame($this->keyOf($loose), $slots['[data-fct-cf-slot="loose"]']['visible'], 'The fragment key equals the page key');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="custom_fields\[loose\]"[^>]*required/', $slots['[data-fct-cf-slot="loose"]']['content']);
        $this->assertStringContainsString('custom_fields[biz]', $slots['[data-fct-cf-slot="biz"]']['content'], 'A Business Details field gets a slot too');

        // The cart rules flip: po comes back with its kept answer, loose turns required.
        remove_all_filters(self::FILTER);
        $this->answer(['po:show' => true, 'loose:required' => true, 'biz:show' => true, 'src:show' => true]);
        $cart->checkout_data = ['form_data' => ['billing_country' => 'DE', 'custom_fields' => ['po' => 'kept']]];
        $cart->save();
        $again = $this->slotFragments($cart);
        $this->assertNotSame('', $again['[data-fct-cf-slot="po"]']['visible']);
        $this->assertMatchesRegularExpression('/<div[^>]*data-fct-cf="po"[^>]*>/', $again['[data-fct-cf-slot="po"]']['content']);
        $this->assertMatchesRegularExpression('/<input[^>]*value="kept"/', $again['[data-fct-cf-slot="po"]']['content']);
        $this->assertNotSame($slots['[data-fct-cf-slot="loose"]']['visible'], $again['[data-fct-cf-slot="loose"]']['visible']);
        $this->assertMatchesRegularExpression('/<input[^>]*name="custom_fields\[loose\]"[^>]*required/', $again['[data-fct-cf-slot="loose"]']['content']);
        $this->assertSame($slots['[data-fct-cf-slot="biz"]']['visible'], $again['[data-fct-cf-slot="biz"]']['visible'], 'Unchanged slot, unchanged key');
    }

    public function test_a_slot_key_ignores_field_row_results(): void
    {
        $this->useFields([
            $this->text('n', ['section' => 'basic_info']),
            $this->text('po', ['section' => 'basic_info', 'show_when' => [[self::GROUPS[0][0], ['key' => 'field.n', 'operator' => 'is_filled', 'value' => '']]]]),
        ]);
        $this->answer(['po:show' => true]);
        $keys = [];
        foreach (['', 'x'] as $value) {
            $cart = new Cart();
            $cart->checkout_data = ['form_data' => ['custom_fields' => ['n' => $value]]];
            ob_start();
            (new CheckoutRenderer($cart))->renderNameFields(true);
            $keys[] = $this->keyOf($this->tagOf((string) ob_get_clean(), 'data-fct-cf-slot="po"'));
        }

        $this->assertSame($keys[0], $keys[1], 'The page judges n; its answer never swaps the slot');
        $this->assertNotSame('', $keys[0]);
    }

    public function test_a_slot_placeholder_keeps_the_field_place_in_the_joined_group(): void
    {
        $this->useFields([$this->text('po', ['section' => 'basic_info', 'show_when' => self::GROUPS])]);
        $builtIns = ['name' => [['type' => 'text', 'name' => 'billing_full_name']], 'email' => [['type' => 'email', 'name' => 'billing_email']]];
        $items = Service::getRenderFields([], 'basic_info', $builtIns);
        $this->answer(['po:show' => false]);
        $hidden = Service::getRenderFields([], 'basic_info', $builtIns);

        $this->assertCount(1, $items, 'Shown: one joined group');
        $this->assertCount(1, $hidden, 'Hidden: still one joined group');
        $this->assertSame(count($items[0]['fields']), count($hidden[0]['fields']), 'The placeholder takes the field place');
        $this->assertSame('cf_slot', end($hidden[0]['fields'])['type']);
    }

    public function test_the_business_toggle_stays_while_its_only_fields_are_cart_hidden_whatever_their_type(): void
    {
        // The slot brings the field back on a cart change, so the toggle must be there for it, for every field type.
        foreach (['po' => ['type' => 'text'], 'agree' => ['type' => 'checkbox']] as $name => $extra) {
            remove_all_filters('fluent_cart/checkout/custom_fields');
            remove_all_filters(self::FILTER);
            $this->useFields([$this->text($name, $extra + ['section' => 'business_details', 'show_when' => self::GROUPS])]);
            $this->answer([$name . ':show' => false]);

            ob_start();
            (new CheckoutRenderer((new CartFactory())->create()))->renderB2BToggle();
            $html = (string) ob_get_clean();

            $this->assertStringContainsString('data-fluent-cart-b2b-toggle', $html, $extra['type']);
            $this->assertStringContainsString('data-fct-cf-slot="' . $name . '"', $html, $extra['type'] . ': the placeholder is printed so the field can come back');
        }
    }

    public function test_a_card_fragment_carries_the_key_of_its_shown_fields(): void
    {
        $this->useFields(
            [$this->text('box', ['section' => 'gift', 'required' => true]), $this->text('note', ['section' => 'gift'])],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]
        );
        $this->answer(['gift:show' => true]);
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $cart = (new CartFactory())->withCartItems([CartHelper::generateCartItemFromVariation($product->variants->first(), 1)])->create(['cart_group' => 'instant']);

        ob_start();
        (new CheckoutRenderer($cart))->renderCustomFields('gift');
        $this->assertStringContainsString('data-fct-visible="box*,note"', (string) ob_get_clean(), 'The page wrapper carries the key');

        $result = $this->callCheckoutHandler('handleGetCheckoutSummaryViewAjax', ['fct_cart_hash' => $cart->cart_hash]);
        $fragment = array_values(array_filter($result['fragments'], function ($fragment) {
            return $fragment['selector'] === '[data-fct-custom-card="gift"]';
        }))[0];
        $this->assertSame('box*,note', $fragment['visible'], 'The fragment carries the same key, so the checkout keeps the card');

        remove_all_filters(self::FILTER);
        $this->answer(['gift:show' => false]);
        $this->assertSame('', Service::getVisibleKey(Cart::query()->find($cart->id), 'gift'), 'A hidden card has an empty key');
    }

    public function test_the_card_key_marks_required_fields_as_place_order_does_and_skips_hidden_type_fields(): void
    {
        $this->useFields(
            [
                $this->text('msg', ['section' => 'gift', 'required' => true, 'show_when' => self::GROUPS, 'required_when' => self::GROUPS]),
                ['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'enabled' => true, 'section' => 'gift', 'default_value' => 'ad', 'show_when' => self::GROUPS],
            ],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]
        );
        $cart = (new CartFactory())->create();
        $states = [
            'shown, required' => [['msg:required' => true], 'msg*', true],
            'shown, optional' => [['msg:required' => false], 'msg', false],
            'field hidden'    => [['msg:show' => false], '', false],
            'card hidden'     => [['gift:show' => false], '', false],
        ];
        foreach ($states as $state => list($answers, $key, $required)) {
            foreach ([true, false] as $saved) {
                remove_all_filters(self::FILTER);
                // A hidden-type field is never on the page, so its flip must not swap the card.
                $this->answer($answers + ['src:show' => $saved]);
                $cart->checkout_data = ['form_data' => ['billing_country' => $state . (int) $saved]];
                $this->assertSame($key, Service::getVisibleKey($cart, 'gift'), $state);
                $errors = Service::validateAnswers(['billing_country' => $state . (int) $saved], $cart)['errors'];
                $this->assertSame($required, isset($errors['custom_fields[msg]']), $state . ': Place Order agrees with the star');
            }
        }
    }

    public function test_a_card_is_judged_once_per_cart_state_in_a_request(): void
    {
        $this->useFields([$this->text('box', ['section' => 'gift'])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]);
        $this->answer([]);
        $cart = (new CartFactory())->create();

        Service::getRenderFields([], 'gift', [], $cart);
        Service::getRenderFields([], 'gift', [], $cart);
        $this->assertSame(['gift:show'], $this->askedKeys(), 'Asked once for the same cart state');

        $cart->checkout_data = ['form_data' => ['billing_country' => 'DE']];
        Service::getRenderFields([], 'gift', [], $cart);
        $this->assertSame(['gift:show', 'gift:show'], $this->askedKeys(), 'Asked again when the form data changes');
    }

    public function test_save_answers_keeps_the_values_place_order_validated(): void
    {
        $this->useFields([$this->text('box', ['show_when' => self::GROUPS])]);
        $this->answer(['box:show' => false]);
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);

        Service::saveAnswers($order, ['custom_fields' => ['box' => 'late']], null, ['box' => 'judged']);

        $this->assertSame([], $this->askedKeys(), 'The given values are saved without judging again');
        $this->assertSame('judged', $order->getMeta('custom_fields_data')['box']['value']);
    }

    public function test_a_card_a_post_reveals_keeps_its_cart_answers(): void
    {
        $this->useFields(
            [$this->text('box', ['section' => 'gift']), ['name' => 'wrap', 'type' => 'checkbox', 'label' => 'Wrap', 'enabled' => true, 'section' => 'gift']],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]
        );
        // The card shows for billing country DE, judged on the form data being saved.
        add_filter(self::FILTER, function ($matches, $groups, $context) {
            return Arr::get($context, 'form_data.billing_country') === 'DE';
        }, 10, 3);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['billing_country' => 'US', 'custom_fields' => ['box' => 'kept', 'wrap' => 'Yes']]];

        // The page never rendered the card, so the post that reveals it has none of its inputs.
        $this->assertSame(
            ['box' => 'kept', 'wrap' => 'Yes'],
            Service::getFormValues(['billing_country' => 'DE'], $cart),
            'Answers kept in the cart survive the post that shows the card'
        );
    }

    public function test_a_shown_field_posted_without_its_input_is_cleared(): void
    {
        $this->useFields(
            [['name' => 'wrap', 'type' => 'checkbox', 'label' => 'Wrap', 'enabled' => true, 'section' => 'gift'], ['name' => 'days', 'type' => 'checkbox-group', 'label' => 'Days', 'enabled' => true, 'section' => 'gift', 'options' => ['Mon']]],
            [['id' => 'gift', 'title' => 'Gift', 'show_when' => self::GROUPS]]
        );
        add_filter(self::FILTER, function ($matches, $groups, $context) {
            return Arr::get($context, 'form_data.billing_country') === 'DE';
        }, 10, 3);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['billing_country' => 'DE', 'custom_fields' => ['wrap' => 'Yes', 'days' => ['Mon']]]];

        // An unticked checkbox and an empty group post nothing.
        $this->assertSame(['wrap' => 'No', 'days' => []], Service::getFormValues(['billing_country' => 'DE'], $cart), 'Shown before and after: cleared');
    }

    public function test_conditions_see_the_saved_address_the_page_shows(): void
    {
        [$de, $fr] = $this->signedInWithSavedAddresses();
        $cart = new Cart();

        // Picked address: the form data holds only its id.
        $cart->checkout_data = ['form_data' => ['billing_address_id' => $de]];
        $this->assertSame(['custom_fields[box]'], $this->renderedNames(Service::getRenderFields([], 'gift', [], $cart)), 'Picked DE address shows the card');
        // Place order expands the saved address; the server agrees with the page.
        $this->assertArrayHasKey('custom_fields[box]', Service::validateAnswers(['billing_address_id' => $de, 'billing_country' => 'DE'], $cart)['errors']);

        // No pick: the primary address the page preselects.
        $cart->checkout_data = ['form_data' => []];
        $this->assertSame(['custom_fields[box]'], $this->renderedNames(Service::getRenderFields([], 'gift', [], $cart)), 'Primary DE address shows the card');

        // Another saved address, or a typed country, wins over the primary one.
        $cart->checkout_data = ['form_data' => ['billing_address_id' => $fr]];
        $this->assertSame([], Service::getRenderFields([], 'gift', [], $cart), 'Picked FR address hides the card');
        $cart->checkout_data = ['form_data' => ['billing_country' => 'FR']];
        $this->assertSame([], Service::getRenderFields([], 'gift', [], $cart), 'A typed country wins');
    }

    public function test_autosave_sees_the_saved_address_the_page_shows(): void
    {
        [$de] = $this->signedInWithSavedAddresses();
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['billing_address_id' => $de, 'custom_fields' => ['box' => 'kept']]];

        // The card was on the page, so its posted answer is saved.
        $this->assertSame(['box' => 'typed'], Service::getFormValues(['billing_address_id' => $de, 'custom_fields' => ['box' => 'typed']], $cart));
    }

    public function test_a_guest_never_gets_a_saved_address(): void
    {
        [$de] = $this->signedInWithSavedAddresses();
        wp_set_current_user(0);
        \FluentCart\Api\Resource\CustomerResource::resetCurrentCustomerRuntimeCache();
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => ['billing_address_id' => $de]];

        $this->assertSame([], Service::getRenderFields([], 'gift', [], $cart), 'Someone else\'s address id is not read');
    }

    private function tagOf(string $html, string $hook): string
    {
        $this->assertSame(1, preg_match('/<(?:div|input)[^>]*' . preg_quote($hook, '/') . '[^>]*>/', $html, $tag), $hook . ' in ' . $html);

        return $tag[0];
    }

    // What the browser reads from data-fct-cf-key.
    private function keyOf(string $tag): string
    {
        return preg_match('/data-fct-cf-key="([^"]*)"/', $tag, $match) ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    }

    private function slotFragments(Cart $cart): array
    {
        $result = $this->callCheckoutHandler('handleGetCheckoutSummaryViewAjax', ['fct_cart_hash' => $cart->cart_hash]);
        $this->assertIsArray($result);

        return array_column(array_filter($result['fragments'], function ($fragment) {
            return strpos($fragment['selector'], '[data-fct-cf-slot=') === 0;
        }), null, 'selector');
    }
}
