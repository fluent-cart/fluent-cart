<?php

namespace Tests\Support\Traits;

use FluentCart\App\Models\Cart;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use FluentCart\App\Services\Renderer\FormFieldRenderer;

/**
 * Capture helper for the checkout custom field named `f`, which FormFieldRenderer echoes rather than returns.
 */
trait RendersCheckoutFileField
{
    protected function renderedFileField(Cart $cart): string
    {
        foreach (Service::getRenderFields([], null, [], $cart) as $item) {
            foreach (isset($item['fields']) ? $item['fields'] : [$item] as $field) {
                if ($field['name'] === 'custom_fields[f]') {
                    ob_start();
                    (new FormFieldRenderer())->renderField($field);
                    return (string) ob_get_clean();
                }
            }
        }

        return '';
    }
}
