<?php

namespace Tests\Integration\Blocks;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Hooks\Handlers\BlockEditors\Buttons\AddToCartButtonBlockEditor;
use FluentCart\App\Hooks\Handlers\BlockEditors\Buttons\BuyNowButtonBlockEditor;
use FluentCart\App\Services\Theme\ColorPalette;
use FluentCart\App\Services\Theme\FrontendTheme;
use FluentCart\App\Services\Theme\ThemePalette;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * Standalone Buy Now / Add To Cart keep WordPress's button markup; the store colour rules must reach it.
 */
class StandaloneButtonColoursTest extends WPTestCase
{
    /**
     * The standalone rules whose whole selector sits in :where(), so they weigh (0,1,1) and a builder rule wins.
     */
    private function standaloneRules(string $file, string $dataAttribute): array
    {
        $scss = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/public/buttons/' . $file . '/style/style.scss');
        preg_match_all('/^body:not\(\.fluent-cart-no-colors\) :where\(([^{]*)\) \{([^}]*)\}/m', $scss, $matches, PREG_SET_ORDER);

        return array_values(array_filter($matches, function ($match) use ($dataAttribute) {
            return strpos($match[1], '[' . $dataAttribute . ']') !== false;
        }));
    }

    public function test_store_colours_target_the_standalone_buttons_and_block_colours_stay(): void
    {
        $variant = (int) (new ProductFactory())->create()->variants->first()->id;
        $cases = [
            'buy-now-button'     => ['direct-checkout', 'data-fluent-cart-direct-checkout-button'],
            'add-to-cart-button' => ['add-to-cart', 'data-fluent-cart-add-to-cart-button'],
        ];

        foreach ($cases as $block => list($file, $dataAttribute)) {
            $rules = $this->standaloneRules($file, $dataAttribute);
            $this->assertCount(2, $rules, $block . ': resting and hover rules');
            foreach ($rules as $rule) {
                $this->assertStringContainsString('.wp-element-button', $rule[1]);
                // The editor's button carries only the block type, not the data attribute.
                $this->assertStringContainsString('[data-type="fluent-cart/' . $block . '"]', $rule[1]);
                // A block or add-on background (fct-has-background) keeps its own text colour, not the store's.
                $this->assertStringContainsString(':not(.has-background, .fct-has-background)', $rule[1], $block);
                // A gloss image would cover a builder's background-color.
                $this->assertStringNotContainsString('gradient', $rule[2]);
            }

            $html = do_blocks('<!-- wp:fluent-cart/' . $block . ' {"variant_ids":["' . $variant . '"],"style":{"color":{"background":"#ff0000"}}} /-->');
            $this->assertMatchesRegularExpression('/class="[^"]*\bwp-element-button\b[^"]*\bhas-background\b[^"]*" ' . $dataAttribute . '=""/', $html, $block);
            $this->assertStringContainsString('background-color:#ff0000', $html, $block);
        }
    }

    public function test_editor_loads_store_button_colours_only_when_the_store_supplies_them(): void
    {
        $saved = get_option('fluent_cart_store_settings');
        $editors = [
            'direct-checkout' => new BuyNowButtonBlockEditor(),
            'add-to-cart'     => new AddToCartButtonBlockEditor(),
        ];

        try {
            $this->useAppearance(['appearance_source' => ColorPalette::SOURCE_CUSTOM, 'appearance_colors' => []]);
            $this->assertNotContains('fluent-cart-no-colors', FrontendTheme::bodyClasses([]), 'precondition: store supplies colours');
            foreach ($editors as $file => $editor) {
                $this->assertContains(
                    ['source' => 'public/buttons/' . $file . '/style/style.scss', 'handle' => 'fluentcart-' . $file . '-btn-css'],
                    $editor->getStyles(),
                    get_class($editor)
                );
            }

            $this->useAppearance(['appearance_source' => ColorPalette::SOURCE_THEME, 'appearance_colors' => []]);
            add_filter('fluent_cart/theme/palette', '__return_empty_array');
            ThemePalette::clearCache();
            $this->assertContains('fluent-cart-no-colors', FrontendTheme::bodyClasses([]), 'precondition: storefront has no store colours');
            foreach ($editors as $editor) {
                // The editor canvas never gets the body class, so the colour stylesheet must stay out.
                $this->assertSame(['admin/BlockEditor/Buttons/style/button-block-editor.scss'], $editor->getStyles(), get_class($editor));
            }
        } finally {
            remove_filter('fluent_cart/theme/palette', '__return_empty_array');
            $saved === false ? delete_option('fluent_cart_store_settings') : update_option('fluent_cart_store_settings', $saved);
            ColorPalette::clearCache();
            ThemePalette::clearCache();
            StoreSettings::clearCache();
        }
    }

    private function useAppearance(array $settings): void
    {
        update_option('fluent_cart_store_settings', $settings);
        ColorPalette::clearCache();
        ThemePalette::clearCache();
        StoreSettings::clearCache();
    }
}
