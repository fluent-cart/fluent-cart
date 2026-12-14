<?php

namespace Tests\Support\Traits;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\App;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\Framework\Http\Request\Request as FluentRequest;
use FluentCart\Framework\Support\Arr;
use Tests\Support\Factory\CustomerAddressFactory;
use Tests\Support\Factory\CustomerFactory;

/**
 * Custom fields and cards with show / required conditions, answered by a stand-in for Pro's filter.
 * Fields go in the plain custom card `extra` unless they name a section.
 */
trait JudgesCheckoutFieldConditions
{
    protected $asked = [];

    protected function useFields(array $fields, array $cards = []): void
    {
        $cards[] = ['id' => 'extra', 'title' => 'Extra'];
        add_filter('fluent_cart/checkout/custom_fields', function () use ($fields) {
            return $fields;
        });
        add_filter('fluent_cart/checkout/custom_sections', function () use ($cards) {
            return $cards;
        });
    }

    // "<name>:<rule>" => bool; anything not listed keeps the default.
    protected function answer(array $answers): void
    {
        add_filter('fluent_cart/checkout/custom_field_conditions_match', function ($matches, $groups, $context) use ($answers) {
            $key = $context['name'] . ':' . $context['rule'];
            $this->asked[] = [$context['target'], $key, $groups, $context['form_data'], $context['cart']];
            return array_key_exists($key, $answers) ? $answers[$key] : $matches;
        }, 10, 3);
    }

    protected function askedKeys(): array
    {
        return array_column($this->asked, 1);
    }

    protected function text(string $name, array $extra = []): array
    {
        return array_merge(['name' => $name, 'type' => 'text', 'label' => ucfirst($name), 'enabled' => true, 'section' => 'extra'], $extra);
    }

    protected function renderedNames(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                // A slot placeholder has no input.
                if (isset($field['name'])) {
                    $names[] = $field['name'];
                }
            }
        }

        return $names;
    }

    protected function patch(array $params): array
    {
        return $this->callCheckoutHandler('patchCheckoutData', $params);
    }

    protected function callCheckoutHandler(string $method, array $params)
    {
        $app = App::getInstance();
        $request = new FluentRequest($app, $params, []);
        $app->instance(FluentRequest::class, $request);
        $app->instance('request', $request);
        CartResource::resetCartCache();

        try {
            return (new WebCheckoutHandler())->{$method}();
        } finally {
            $empty = new FluentRequest($app, [], []);
            $app->instance(FluentRequest::class, $empty);
            $app->instance('request', $empty);
        }
    }

    /**
     * A signed-in customer with a primary DE billing address and a second one in FR. A custom card `gift` holding a
     * required `box` shows only for billing country DE, judged on the form data it is given.
     *
     * @return array [de address id, fr address id]
     */
    protected function signedInWithSavedAddresses(): array
    {
        $customer = (new CustomerFactory())->createWithUser();
        wp_set_current_user($customer->user_id);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        $de = (new CustomerAddressFactory())->create($customer->id, ['country' => 'DE', 'state' => 'DE-BE', 'city' => 'Berlin', 'postcode' => '10115', 'is_primary' => 1]);
        $fr = (new CustomerAddressFactory())->create($customer->id, ['country' => 'FR', 'state' => '', 'city' => 'Paris', 'postcode' => '75001']);

        $this->useFields([$this->text('box', ['section' => 'gift', 'required' => true])], [['id' => 'gift', 'title' => 'Gift', 'show_when' => [[['key' => 'checkout_billing_country', 'operator' => 'is', 'value' => 'DE']]]]]);
        add_filter('fluent_cart/checkout/custom_field_conditions_match', function ($matches, $groups, $context) {
            return Arr::get($context, 'form_data.billing_country') === 'DE';
        }, 10, 3);

        return [$de->id, $fr->id];
    }
}
