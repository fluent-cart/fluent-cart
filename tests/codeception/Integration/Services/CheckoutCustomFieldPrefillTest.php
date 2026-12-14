<?php

namespace Tests\Integration\Services;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\App;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Hooks\Handlers\ShortCodes\Checkout\CheckoutPageHandler;
use FluentCart\App\Models\Cart;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\Framework\Http\Request\Request as FluentRequest;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\JudgesCheckoutFieldConditions;

/**
 * A field's default value fills its answer on the checkout page; `{{get.x}}` reads the page URL.
 */
class CheckoutCustomFieldPrefillTest extends DatabaseTestCase
{
    use JudgesCheckoutFieldConditions;

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('fluent_cart/checkout/custom_sections');
        remove_all_filters('fluent_cart/checkout/custom_field_conditions_match');
        $this->bindQuery([]);
        CartResource::resetCartCache();
        parent::tearDown();
    }

    public function test_a_url_value_is_cleaned_and_cannot_plant_a_code(): void
    {
        $text = $this->text('t', ['default_value' => 'Hi {{get.name}}']);
        $resolve = function ($query, $field = null) use ($text) {
            return Service::getDefaultValue($field ?: $text, $query);
        };

        $this->assertSame('Hi Bob', $resolve(['name' => '<b>Bob</b>']));
        $this->assertSame('Hi', $resolve([]), 'A missing parameter resolves to nothing');
        $this->assertSame('Hi', $resolve(['name' => 'javascript:alert(1)']));
        $this->assertSame('Hi', $resolve(['name' => 'JaVa Script :x']), 'Spaces do not hide a scheme');
        $this->assertSame('Hi', $resolve(['name' => 'vbscript:x']));
        $this->assertSame('Hi', $resolve(['name' => 'data:text/html,x']));
        $this->assertSame('Hi metadata: ok', $resolve(['name' => 'metadata: ok']), 'Only a scheme is dropped');
        $this->assertSame('Hi get.other', $resolve(['name' => '{{get.other}}', 'other' => 'x']), 'One pass, braces stripped');
        $this->assertSame('{get.name}', $resolve(['name' => 'x'], $this->text('s', ['default_value' => '{get.name}'])), 'Single braces are plain text');
        $this->assertSame('Hi ' . str_repeat('a', 255), $resolve(['name' => str_repeat('a', 300)]));
        $this->assertSame('Hi', $resolve(['name' => "bad\xC3\x28utf"]), 'Invalid UTF-8 is dropped');
        $this->assertSame("a\nb", $resolve(['n' => "a\nb"], $this->text('n', ['type' => 'textarea', 'default_value' => '{{get.n}}'])));
        $this->assertSame('Fixed', $resolve(['name' => 'x'], $this->text('f', ['default_value' => 'Fixed'])), 'A plain default stays');
    }

    public function test_each_choice_part_must_be_an_option(): void
    {
        $field = function ($type) {
            return $this->text('c', ['type' => $type, 'options' => ['A', 'B'], 'default_value' => '{{get.c}}']);
        };

        $this->assertSame('B', Service::getDefaultValue($field('dropdown'), ['c' => 'B']));
        $this->assertSame('', Service::getDefaultValue($field('dropdown'), ['c' => 'C']));
        $this->assertSame('', Service::getDefaultValue($field('radio'), ['c' => 'A,B']), 'One choice only');
        $this->assertSame(['A', 'B'], Service::getDefaultValue($field('multi-select'), ['c' => 'A, B']));
        $this->assertSame(['A', 'B'], Service::getDefaultValue($field('checkbox-group'), ['c' => ['A', 'B']]), 'c[]=A&c[]=B');
        $this->assertSame([], Service::getDefaultValue($field('checkbox-group'), ['c' => 'A,Z']), 'One unknown part selects nothing');
    }

    public function test_an_option_with_a_comma_is_matched_whole(): void
    {
        $field = function ($type) {
            return $this->text('c', ['type' => $type, 'options' => ['Red, blue', 'A', 'B'], 'default_value' => '{{get.c}}']);
        };

        $this->assertSame('Red, blue', Service::getDefaultValue($field('dropdown'), ['c' => 'Red, blue']));
        $this->assertSame('Red, blue', Service::getDefaultValue($field('radio'), ['c' => 'Red, blue']));
        $this->assertSame(['Red, blue'], Service::getDefaultValue($field('multi-select'), ['c' => 'Red, blue']));
        $this->assertSame(['Red, blue'], Service::getDefaultValue($field('multi-select'), ['c' => ['Red, blue']]), 'c[]=Red, blue');
        $this->assertSame(['Red, blue', 'A'], Service::getDefaultValue($field('multi-select'), ['c' => ['Red, blue', 'A']]));
        $this->assertSame(['Red, blue', 'B'], Service::getDefaultValue($field('checkbox-group'), ['c' => ['Red, blue', 'B']]));
        $this->assertSame(['A', 'B'], Service::getDefaultValue($field('checkbox-group'), ['c' => 'A,B']), 'Not an option, so split');
        $this->assertSame([], Service::getDefaultValue($field('multi-select'), ['c' => 'Red, blue, A']), 'Split parts must each be an option');
    }

    public function test_file_checkbox_and_terms_are_never_prefilled(): void
    {
        $this->useFields([
            $this->text('cb', ['type' => 'checkbox', 'default_value' => '{{get.v}}']),
            $this->text('tc', ['type' => 'terms-and-conditions', 'default_value' => '{{get.v}}']),
            $this->text('fl', ['type' => 'file', 'default_value' => '{{get.v}}']),
            $this->text('t', ['default_value' => '{{get.v}}']),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];

        Service::prefillCart($cart, ['v' => 'yes']);

        $this->assertSame(['t' => 'yes'], $cart->checkout_data['form_data']['custom_fields']);
    }

    public function test_the_page_render_fills_only_empty_answers_and_keeps_them_without_the_url(): void
    {
        $this->useFields([
            $this->text('typed', ['default_value' => '{{get.ref}}']),
            $this->text('fresh', ['default_value' => '{{get.ref}}']),
            $this->text('cleared', ['default_value' => '{{get.ref}}']),
            $this->text('dd', ['type' => 'dropdown', 'options' => ['url', 'other'], 'default_value' => '{{get.ref}}']),
        ]);
        $cart = $this->makeCart(['typed' => 'mine', 'cleared' => '']);

        $html = $this->renderPage($cart, ['ref' => 'url']);

        $stored = Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields'];
        $this->assertSame(['typed' => 'mine', 'cleared' => 'url', 'fresh' => 'url', 'dd' => 'url'], $stored, 'A typed answer wins');
        $this->assertStringContainsString('value="url"', $html);

        // A reload without the parameter, then one with another value: the stored answers stay.
        $this->assertStringContainsString('value="url"', $this->renderPage($cart, []));
        $this->renderPage($cart, ['ref' => 'other']);
        $this->assertSame($stored, Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields']);
    }

    public function test_a_default_fills_a_field_once_so_a_cleared_answer_stays_empty(): void
    {
        $this->useFields([
            $this->text('plain', ['default_value' => 'Plain']),
            $this->text('ref', ['default_value' => '{{get.ref}}']),
            $this->text('later', ['default_value' => '{{get.later}}']),
        ]);
        $cart = $this->makeCart([]);
        $stored = function () use ($cart) {
            return Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data;
        };

        $this->renderPage($cart, ['ref' => 'url']);
        $this->assertSame(['plain' => 'Plain', 'ref' => 'url'], $stored()['form_data']['custom_fields'], 'The first render fills each empty answer');

        // The shopper clears both prefilled answers; autosave posts every rendered input.
        (new \FluentCart\App\Hooks\Cart\WebCheckoutHandler())->applyCheckoutChanges(
            Cart::query()->where('cart_hash', $cart->cart_hash)->first(),
            ['custom_fields' => ['plain' => '', 'ref' => '', 'later' => '']]
        );
        $this->assertSame(['plain' => '', 'ref' => '', 'later' => ''], $stored()['form_data']['custom_fields'], 'Autosave keeps the cleared answers');

        $this->renderPage($cart, ['ref' => 'url', 'later' => 'new']);
        $this->assertSame(['plain' => '', 'ref' => '', 'later' => 'new'], $stored()['form_data']['custom_fields'], 'A cleared answer stays empty; a never-filled field still takes a later link');
        $this->assertSame(['plain', 'ref', 'later'], $stored()['custom_fields_prefilled'], 'The cart records the filled names outside the answers');
    }

    public function test_a_field_that_returns_after_autosave_dropped_its_answer_gets_its_default_again(): void
    {
        $fields = [
            $this->text('keep', ['default_value' => 'Keep']),
            $this->text('back', ['default_value' => 'Back']),
        ];
        $this->useFields($fields);
        $cart = $this->makeCart([]);
        $stored = function () use ($cart) {
            return Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data;
        };
        $this->renderPage($cart, []);
        $this->assertSame(['keep' => 'Keep', 'back' => 'Back'], $stored()['form_data']['custom_fields'], 'The first render fills both');

        // The field is filtered out, so autosave posts no answer for it and the map loses its key.
        $hide = function () use ($fields) {
            return [$fields[0]];
        };
        remove_all_filters('fluent_cart/checkout/custom_fields');
        add_filter('fluent_cart/checkout/custom_fields', $hide);
        (new \FluentCart\App\Hooks\Cart\WebCheckoutHandler())->applyCheckoutChanges(
            Cart::query()->where('cart_hash', $cart->cart_hash)->first(),
            ['custom_fields' => ['keep' => 'Keep']]
        );
        $this->assertSame(['keep' => 'Keep'], $stored()['form_data']['custom_fields'], 'Autosave drops the hidden field\'s answer');

        remove_filter('fluent_cart/checkout/custom_fields', $hide);
        add_filter('fluent_cart/checkout/custom_fields', function () use ($fields) {
            return $fields;
        });
        $this->renderPage($cart, []);
        $this->assertSame(['keep' => 'Keep', 'back' => 'Back'], $stored()['form_data']['custom_fields'], 'The returning field takes its default again');
        $this->assertSame(['keep', 'back'], $stored()['custom_fields_prefilled'], 'The marker holds each name once');
    }

    public function test_a_server_side_condition_sees_the_prefilled_value(): void
    {
        $this->useFields([
            $this->text('a', ['default_value' => '{{get.ref}}']),
            $this->text('b', ['show_when' => [[['key' => 'field.a', 'operator' => 'is', 'value' => 'go']]]]),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];
        $this->assertTrue($this->renderedB($cart)['disabled'] ?? false, 'Hidden before the prefill');

        Service::prefillCart($cart, ['ref' => 'go']);

        $this->assertArrayNotHasKey('disabled', $this->renderedB($cart));
    }

    public function test_a_field_hidden_by_its_conditions_or_the_business_toggle_is_not_filled(): void
    {
        $this->useFields([
            $this->text('a', ['default_value' => '{{get.a}}']),
            $this->text('shown', ['default_value' => '{{get.s}}', 'show_when' => [[['key' => 'field.a', 'operator' => 'is', 'value' => 'go']]]]),
            $this->text('hid', ['default_value' => '{{get.s}}', 'show_when' => [[['key' => 'field.a', 'operator' => 'is', 'value' => 'no']]]]),
            $this->text('biz', ['default_value' => '{{get.s}}', 'section' => 'business_details']),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];

        Service::prefillCart($cart, ['a' => 'go', 's' => 'x']);

        $this->assertSame(['a' => 'go', 'shown' => 'x'], $cart->checkout_data['form_data']['custom_fields'], 'A field shown by a prefilled answer is filled too');
    }

    public function test_a_default_whose_codes_find_no_url_value_is_not_stored(): void
    {
        $this->useFields([
            $this->text('mixed', ['default_value' => 'Hi {{get.who}}!']),
            $this->text('two', ['default_value' => '{{get.a}}-{{get.b}}']),
            $this->text('plain', ['default_value' => 'Plain']),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];

        Service::prefillCart($cart, ['who' => 'javascript:x']);
        $this->assertSame(['plain' => 'Plain'], $cart->checkout_data['form_data']['custom_fields'], 'Otherwise "Hi !" would block a later link');

        Service::prefillCart($cart, ['who' => 'Bob', 'b' => 'y']);
        $this->assertSame(['plain' => 'Plain', 'mixed' => 'Hi Bob!', 'two' => '-y'], $cart->checkout_data['form_data']['custom_fields']);
    }

    public function test_a_hidden_url_value_is_kept_and_saved_and_a_plain_hidden_default_stays_trusted(): void
    {
        $this->useFields([
            $this->text('utm', ['type' => 'hidden', 'default_value' => '{{get.utm}}']),
            $this->text('fixed', ['type' => 'hidden', 'default_value' => 'store']),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];

        Service::prefillCart($cart, ['utm' => 'mail']);

        $this->assertSame(['utm' => 'mail'], $cart->checkout_data['form_data']['custom_fields'], 'A plain hidden default is not stored');
        $rendered = array_column(array_merge(...array_map(function ($item) {
            return isset($item['fields']) ? $item['fields'] : [$item];
        }, Service::getRenderFields($cart->checkout_data['form_data']['custom_fields'], null, [], $cart))), 'value', 'name');
        $this->assertSame(['custom_fields[utm]' => 'mail', 'custom_fields[fixed]' => 'store'], $rendered);
        $this->assertSame(['utm' => 'mail'], Service::getFormValues(['custom_fields' => ['utm' => 'mail', 'fixed' => 'x']], $cart));
        $this->assertSame(['utm' => 'mail', 'fixed' => 'store'], Service::validateAnswers(['custom_fields' => ['utm' => '<i>mail</i>', 'fixed' => 'x']])['values'], 'The posted URL value is cleaned; a plain default ignores the post');
    }

    public function test_a_hidden_url_field_is_never_required(): void
    {
        $this->useFields([$this->text('utm', ['type' => 'hidden', 'default_value' => '{{get.utm}}', 'required' => true])]);

        $this->assertSame([], Service::validateAnswers(['custom_fields' => []])['errors']);
    }

    public function test_a_url_value_that_fails_the_type_check_is_not_stored(): void
    {
        $this->useFields([
            $this->text('qty', ['type' => 'number', 'default_value' => '{{get.qty}}']),
            $this->text('d', ['type' => 'date', 'default_value' => '{{get.d}}']),
            $this->text('ok', ['type' => 'number', 'default_value' => '{{get.ok}}']),
        ]);
        $cart = new Cart();
        $cart->checkout_data = ['form_data' => []];

        Service::prefillCart($cart, ['qty' => 'abc', 'd' => '2026-13-45', 'ok' => '3']);

        $this->assertSame(['ok' => '3'], $cart->checkout_data['form_data']['custom_fields']);
    }

    public function test_every_full_checkout_render_fills_through_the_asset_loader_and_stops_page_caching(): void
    {
        $this->useFields([$this->text('ref', ['default_value' => '{{get.ref}}'])]);
        $cart = $this->makeCart([]);
        $this->bindQuery(['ref' => 'alpha']);

        // A fragment builds a renderer; that must not refill an answer the shopper cleared.
        new CheckoutRenderer($cart);
        $this->assertSame([], $cart->checkout_data['form_data']['custom_fields']);

        AssetLoader::loadCheckoutAssets($cart);

        $this->assertSame(['ref' => 'alpha'], $cart->checkout_data['form_data']['custom_fields']);
        $this->assertTrue(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE, 'A page cache must not keep one visitor\'s value');
    }

    public function test_an_instant_checkout_link_forwards_each_url_value_whole(): void
    {
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create()->variants->first();
        $queryString = 'fluent-cart=instant_checkout&item_id=' . $variation->id . '&ref=' . rawurlencode('a&b=c#d+e%') . '&days%5B0%5D=Mon';
        parse_str($queryString, $get);
        $server = $_SERVER;
        $_SERVER['QUERY_STRING'] = $queryString;
        $_REQUEST = $get;
        $this->bindQuery($get);
        add_filter('wp_redirect', $stop = function ($url) {
            throw new \RuntimeException($url);
        });

        try {
            \FluentCart\App\Http\Routes\WebRoutes::registerRoutes();
            $url = '';
        } catch (\RuntimeException $e) {
            $url = $e->getMessage();
        } finally {
            remove_filter('wp_redirect', $stop);
            $_SERVER = $server;
            $_REQUEST = [];
        }

        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $forwarded);
        $this->assertSame('a&b=c#d+e%', $forwarded['ref'] ?? null, $url);
        $this->assertSame(['Mon'], $forwarded['days'] ?? null);
        $this->assertArrayHasKey('fct_cart_hash', $forwarded, 'A # in a value must not cut the cart off');
    }

    public function test_prefilled_answers_do_not_cross_between_two_guests_on_one_instant_link(): void
    {
        wp_set_current_user(0);
        $this->useFields([$this->text('ref', ['default_value' => '{{get.ref}}'])]);
        $variationId = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create()->variants->first()->id;

        $first = CartResource::generateCartForInstantCheckout($variationId, 1);
        $this->renderPage($first, ['ref' => 'A']);
        $second = CartResource::generateCartForInstantCheckout($variationId, 1);
        $this->renderPage($second, ['ref' => 'B']);

        $answer = function (Cart $cart) {
            return Cart::query()->where('cart_hash', $cart->cart_hash)->first()->checkout_data['form_data']['custom_fields'];
        };
        $this->assertSame(['ref' => 'A'], $answer($first));
        $this->assertSame(['ref' => 'B'], $answer($second));
    }

    private function renderedB(Cart $cart): array
    {
        foreach (Service::getRenderFields((array) ($cart->checkout_data['form_data']['custom_fields'] ?? []), null, [], $cart) as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                if (($field['name'] ?? '') === 'custom_fields[b]') {
                    return $field;
                }
            }
        }

        return [];
    }

    private function makeCart(array $answers): Cart
    {
        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create();
        $item = CartHelper::generateCartItemFromVariation($product->variants->first(), 1);

        return (new CartFactory())->withCartItems([$item])->create([
            'cart_group'    => 'instant',
            'checkout_data' => ['form_data' => ['custom_fields' => $answers]],
        ]);
    }

    private function renderPage(Cart $cart, array $query): string
    {
        $this->bindQuery($query);
        ob_start();
        (new CheckoutPageHandler())->renderCart(Cart::query()->where('cart_hash', $cart->cart_hash)->first());

        return (string) ob_get_clean();
    }

    private function bindQuery(array $query): void
    {
        $app = App::getInstance();
        $request = new FluentRequest($app, $query, []);
        $app->instance(FluentRequest::class, $request);
        $app->instance('request', $request);
    }
}
