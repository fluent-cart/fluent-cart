<?php

namespace FluentCart\App\Http\Requests;

use FluentCart\Framework\Foundation\RequestGuard;

class UpgradePathSettingRequest extends RequestGuard
{

    public function rules(): array
    {
        return [
            'from_variant'    => 'required|exists:fct_product_variations,id',
            'to_variants'     => 'required|array',
            'discount_amount' => 'numeric',
            'include_signup_fee' => [
                'choice' => function ($attribute, $value, $rules, $data) {
                    if (array_key_exists($attribute, $data) && !in_array($value, [0, 1, '0', '1'], true)) {
                        return __('Signup fee credit must be enabled or disabled.', 'fluent-cart');
                    }
                    return null;
                },
            ],
            'to_variants.*'   => 'required|exists:fct_product_variations,id',
        ];
    }

    /**
     *
     * @return array
     */
    public function messages()
    {
        return [
            'from_variant.required'   => __('From is required.', 'fluent-cart'),
            'to_variants.required'  => __('Variation is required.', 'fluent-cart'),
            'to_variants.*.required'  => __('Variation is required.', 'fluent-cart'),
            'discount_amount.numeric' => __('Discount amount is should be a number.', 'fluent-cart'),
        ];
    }


    /**
     *
     * @return array
     */
    public function sanitize()
    {
        return [
            'title'       => 'sanitize_text_field',
            'description' => 'sanitize_text_field',
            'slug'        => 'sanitize_text_field'
        ];
    }
}
