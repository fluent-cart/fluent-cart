<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\ProductGalleryBlockEditor;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductMeta;
use FluentCart\App\Services\Renderer\ProductRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * The Product Gallery: empty it renders its default layout; with inner blocks a Gallery Content
 * and a Gallery Controls block lay it out inside the gallery's container.
 */
class ProductGalleryInnerBlocksTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    private $product;

    public function setUp(): void
    {
        parent::setUp();
        $this->product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'Small', 'sku' => 'PG-S'], ['variation_title' => 'Large', 'sku' => 'PG-L']]);

        update_post_meta($this->product->ID, 'fluent-products-gallery-image', [
            ['id' => 0, 'url' => 'https://cdn.example.com/gallery-1.jpg', 'title' => 'Gallery 1'],
            ['id' => 0, 'url' => 'https://cdn.example.com/gallery-2.jpg', 'title' => 'Gallery 2'],
        ]);
        wp_update_post(['ID' => $this->product->ID, 'post_title' => 'Gallery Product']);
        foreach ($this->product->variants as $index => $variant) {
            ProductMeta::query()->create([
                'object_id'   => $variant->id,
                'object_type' => 'product_variant_info',
                'meta_key'    => 'product_thumbnail',
                'meta_value'  => [['id' => 0, 'url' => 'https://cdn.example.com/variant-' . $index . '.jpg', 'title' => 'Variant ' . $index]],
            ]);
        }
    }

    private function renderer(): ProductRenderer
    {
        return new ProductRenderer(Product::query()->with(['variants'])->find($this->product->ID));
    }

    private function captured(callable $render): string
    {
        ob_start();
        $render();

        return ob_get_clean();
    }

    // Ids differ per run; the markup around them must not.
    private function normalize(string $html): string
    {
        // The map is keyed by variant id: ids 0..n encode as a JSON list, other ids as an object.
        $html = preg_replace_callback('/data-variant-first-media-map="([^"]*)"/', function ($match) {
            $map = json_decode(html_entity_decode($match[1]), true);
            return 'data-variant-first-media-map="' . esc_attr(wp_json_encode($map, JSON_FORCE_OBJECT)) . '"';
        }, $html);

        $ids = [(string) $this->product->ID => 'PRODUCT'];
        foreach ($this->product->variants as $index => $variant) {
            $ids[(string) $variant->id] = 'VARIANT' . $index;
        }
        // Only whole quoted values (attributes and JSON), so alt text like "Gallery 1" never turns into an id.
        $html = preg_replace_callback('/(?<="|&quot;)\d+(?="|&quot;)/', function ($match) use ($ids) {
            return $ids[$match[0]] ?? $match[0];
        }, $html);

        return trim(preg_replace('/\s+/', ' ', $html));
    }

    public function test_the_default_gallery_markup_is_unchanged(): void
    {
        $file = dirname(__DIR__, 2) . '/Support/Data/product-gallery-default.html';
        $html = $this->normalize($this->captured(function () {
            $this->renderer()->renderGallery(['thumb_position' => 'left', 'scrollable_thumbs' => 'yes', 'max_thumbnails' => 2]);
        }));

        if (getenv('FCT_WRITE_SNAPSHOT')) {
            file_put_contents($file, $html);
        }

        $this->assertSame(trim(file_get_contents($file)), $html);
    }

    public function test_the_enable_image_zoom_setting_reaches_the_wrapper(): void
    {
        $render = function (string $zoom) {
            return (new ProductGalleryBlockEditor())->render([
                'query_type'      => 'custom',
                'product_id'      => (string) $this->product->ID,
                'enableImageZoom' => $zoom,
            ]);
        };

        $this->assertStringContainsString('data-enable-zoom="no"', $render('no'));
        $this->assertStringNotContainsString('data-enable-zoom="no"', $render('yes'));
    }

    public function test_the_strip_renders_alone_on_a_fresh_renderer(): void
    {
        set_error_handler(function ($no, $message) {
            throw new \ErrorException($message);
        });
        try {
            $html = $this->captured(function () {
                $this->renderer()->renderGalleryThumbControls();
            });
        } finally {
            restore_error_handler();
        }

        $this->assertStringContainsString('fct-gallery-thumb-controls', $html);
        $this->assertGreaterThan(0, substr_count($html, 'data-fluent-cart-thumb-control-button'));
        $this->assertStringNotContainsString('fct-product-gallery-thumb"', $html);
    }

    public function test_wrapper_attributes_merge_onto_the_roots(): void
    {
        $attributes = 'class="wp-block-fluent-cart-gallery-content has-custom" style="--fct-container-radius:4px"';
        $html = $this->captured(function () use ($attributes) {
            $renderer = $this->renderer();
            $renderer->renderGalleryThumb($attributes);
            $renderer->renderGalleryThumbControls(null, $attributes);
        });

        $this->assertSame(2, substr_count($html, 'has-custom'));
        $this->assertSame(2, substr_count($html, '--fct-container-radius:4px'));
        $this->assertStringContainsString('class="fct-product-gallery-thumb wp-block-fluent-cart-gallery-content has-custom"', $html);
        $this->assertStringContainsString('class="fct-gallery-thumb-controls wp-block-fluent-cart-gallery-content has-custom"', $html);
    }

    private function gallery(string $children, array $attributes = []): string
    {
        $attributes = array_merge(['query_type' => 'custom', 'product_id' => (string) $this->product->ID], $attributes);

        return '<!-- wp:fluent-cart/product-gallery ' . wp_json_encode($attributes) . ' -->' . $children . '<!-- /wp:fluent-cart/product-gallery -->';
    }

    private function inColumns(string $first, string $second): string
    {
        return '<!-- wp:columns --><div class="wp-block-columns">'
            . '<!-- wp:column --><div class="wp-block-column">' . $first . '</div><!-- /wp:column -->'
            . '<!-- wp:column --><div class="wp-block-column">' . $second . '</div><!-- /wp:column -->'
            . '</div><!-- /wp:columns -->';
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');

        return new \DOMXPath($dom);
    }

    private function withClass(string $class): string
    {
        return '//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]';
    }

    private function asAdmin(callable $callback)
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        try {
            return $callback();
        } finally {
            wp_set_current_user(0);
        }
    }

    public function test_an_empty_gallery_renders_the_default_layout(): void
    {
        $html = do_blocks('<!-- wp:fluent-cart/product-gallery ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $this->product->ID, 'thumbPosition' => 'left']) . ' /-->');

        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query($this->withClass('thumb-pos-left'))->length);
        $this->assertSame(1, $xpath->query($this->withClass('fct-product-gallery-thumb'))->length);
        $this->assertSame(1, $xpath->query($this->withClass('fct-gallery-thumb-controls'))->length);
        $this->assertStringNotContainsString('wp-block-fluent-cart-gallery', $html);
    }

    public function test_children_render_inside_one_wrapper_at_any_depth_in_saved_order(): void
    {
        $other = (new ProductFactory())->create();
        $GLOBALS['fct_product'] = $other;
        try {
            $html = do_blocks($this->gallery($this->inColumns('<!-- wp:fluent-cart/gallery-controls /-->', '<!-- wp:fluent-cart/gallery-content /-->')));
            // The gallery restores the product it found.
            $this->assertSame($other, $GLOBALS['fct_product']);
        } finally {
            unset($GLOBALS['fct_product']);
        }

        $xpath = $this->xpath($html);
        $wrappers = $xpath->query('//*[@data-fluent-cart-product-gallery-wrapper]');
        $this->assertSame(1, $wrappers->length);
        $wrapper = $wrappers->item(0);
        $this->assertSame((string) $this->product->ID, $wrapper->getAttribute('data-product-id'));
        // The children are the layout.
        $this->assertStringNotContainsString('thumb-pos-', $wrapper->getAttribute('class'));

        $parts = $xpath->query('.//*[contains(@class, "wp-block-column")]/*[contains(@class, "fct-gallery-thumb-controls") or contains(@class, "fct-product-gallery-thumb")]', $wrapper);
        $this->assertSame(2, $parts->length);
        $this->assertStringContainsString('fct-gallery-thumb-controls wp-block-fluent-cart-gallery-controls', $parts->item(0)->getAttribute('class'));
        $this->assertStringContainsString('fct-product-gallery-thumb wp-block-fluent-cart-gallery-content', $parts->item(1)->getAttribute('class'));
        $this->assertTrue($parts->item(0)->hasAttribute('data-fluent-cart-single-product-page-product-thumbnail-controls'));
        $this->assertSame(1, $xpath->query('.//*[@data-fluent-cart-single-product-page-product-thumbnail]', $wrapper)->length);
    }

    public function test_the_controls_settings_reach_the_strip(): void
    {
        $html = do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-content {"enableImageZoom":"no"} /--><!-- wp:fluent-cart/gallery-controls {"maxThumbnails":"1","orientation":"vertical","scrollableThumbs":"yes"} /-->'));

        $xpath = $this->xpath($html);
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);
        $this->assertStringContainsString('is-vertical', $strip->getAttribute('class'));
        $this->assertSame('yes', $strip->getAttribute('data-scrollable-thumbs'));
        $this->assertSame(1, $xpath->query('.//*[@data-fluent-cart-thumb-control-button][not(contains(@class, "is-hidden"))]', $strip)->length);
        $this->assertSame(1, $xpath->query('.//*[@data-fluent-cart-gallery-see-more]', $strip)->length);

        // Zoom is the image's setting now, so it sits on the image root, not the wrapper.
        $this->assertSame('no', $xpath->query($this->withClass('fct-product-gallery-thumb'))->item(0)->getAttribute('data-enable-zoom'));
        $this->assertFalse($xpath->query('//*[@data-fluent-cart-product-gallery-wrapper]')->item(0)->hasAttribute('data-enable-zoom'));

        $plain = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls /-->')))->query($this->withClass('fct-gallery-thumb-controls'))->item(0);
        $this->assertStringNotContainsString('is-vertical', $plain->getAttribute('class'));
        $this->assertSame('no', $plain->getAttribute('data-scrollable-thumbs'));
    }

    public function test_controls_alone_render_the_strip_without_a_notice(): void
    {
        set_error_handler(function ($no, $message) {
            throw new \ErrorException($message);
        });
        try {
            $html = do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls /-->'));
        } finally {
            restore_error_handler();
        }

        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query($this->withClass('fct-gallery-thumb-controls'))->length);
        $this->assertSame(0, $xpath->query($this->withClass('fct-product-gallery-thumb'))->length);
    }

    public function test_children_outside_a_gallery_render_nothing(): void
    {
        $registry = \WP_Block_Type_Registry::get_instance();
        foreach (['gallery-content', 'gallery-controls'] as $name) {
            $this->assertSame(['fluent-cart/product-gallery'], $registry->get_registered('fluent-cart/' . $name)->ancestor, $name);
        }

        $GLOBALS['fct_product'] = $this->product;
        try {
            $html = do_blocks('<!-- wp:fluent-cart/gallery-content /--><!-- wp:fluent-cart/gallery-controls /-->');
        } finally {
            unset($GLOBALS['fct_product']);
        }
        $this->assertSame('', trim(preg_replace('/<style[^>]*>.*?<\/style>/s', '', $html)));
    }

    public function test_style_settings_print_only_valid_values_on_the_child_roots(): void
    {
        $valid = do_blocks($this->gallery(
            '<!-- wp:fluent-cart/gallery-content {"border_radius":"12px","border_width":"2px","border_color":"#ff0000","bg_color":"var(--wp--preset--color--base)"} /-->'
            . '<!-- wp:fluent-cart/gallery-controls {"thumb_size":"8vw","gap":"2vh","border_radius":"50%","border_color":"#00ff00","active_border_color":"#0000ff"} /-->'
        ));
        $xpath = $this->xpath($valid);
        $content = $xpath->query($this->withClass('fct-product-gallery-thumb'))->item(0)->getAttribute('style');
        $controls = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0)->getAttribute('style');
        foreach (['--fct-container-radius:12px', 'border-width:2px', '--fct-single-product-border-color:#ff0000', 'background-color:var(--wp--preset--color--base)'] as $declaration) {
            $this->assertStringContainsString($declaration, $content);
        }
        foreach (['--fct-gallery-thumb-size:8vw', 'gap:2vh', '--fct-container-radius:50%', '--fct-single-product-border-color:#00ff00', '--fct-single-product-active-border-color:#0000ff'] as $declaration) {
            $this->assertStringContainsString($declaration, $controls);
        }

        $invalid = do_blocks($this->gallery(
            '<!-- wp:fluent-cart/gallery-content {"border_radius":"10","border_width":"5%","border_color":"red;}body{","bg_color":"url(x)"} /-->'
            . '<!-- wp:fluent-cart/gallery-controls {"thumb_size":"10","gap":"1px;color:red","active_border_color":"red;}body{"} /-->'
        ));
        $this->assertStringNotContainsString('--fct-container-radius', $invalid);
        $this->assertStringNotContainsString('--fct-gallery-thumb-size', $invalid);
        $this->assertStringNotContainsString('border-color', $invalid);
        $this->assertStringNotContainsString('gap:', $invalid);
        $this->assertStringNotContainsString('body{', $invalid);
        $this->assertStringNotContainsString('url(x)', $invalid);
        // A border width cannot be a percentage.
        $this->assertStringNotContainsString('border-width', $invalid);
    }

    // Every Gallery Content and Gallery Controls renders; ImageGallery.js binds them as one gallery.
    public function test_several_content_and_controls_all_render_in_one_wrapper(): void
    {
        $parts = '<!-- wp:fluent-cart/gallery-content /--><!-- wp:fluent-cart/gallery-controls /-->';
        $html = $this->asAdmin(function () use ($parts) {
            return do_blocks($this->gallery($parts . $this->inColumns($parts, '')));
        });

        $xpath = $this->xpath($html);
        $wrappers = $xpath->query('//*[@data-fluent-cart-product-gallery-wrapper]');
        $this->assertSame(1, $wrappers->length);
        $wrapper = $wrappers->item(0);
        $this->assertSame(2, $xpath->query('.//*[@data-fluent-cart-single-product-page-product-thumbnail]', $wrapper)->length);
        $strips = $xpath->query('.//*[@data-fluent-cart-single-product-page-product-thumbnail-controls]', $wrapper);
        $this->assertSame(2, $strips->length);
        foreach ($strips as $strip) {
            $this->assertSame(1, $xpath->query('.//*[@data-fluent-cart-thumb-control-button][contains(concat(" ", @class, " "), " active ")]', $strip)->length);
        }
        $this->assertSame(0, $xpath->query($this->withClass('fct-admin-notice'))->length);

        $ids = [];
        foreach ($xpath->query('.//*[@id]', $wrapper) as $node) {
            $ids[] = $node->getAttribute('id');
        }
        $this->assertSame(array_unique($ids), $ids);
    }

    public function test_two_galleries_on_a_page_each_render_their_own_parts(): void
    {
        $other = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'One', 'sku' => 'PG2-1'], ['variation_title' => 'Two', 'sku' => 'PG2-2']]);
        $parts = '<!-- wp:fluent-cart/gallery-content /--><!-- wp:fluent-cart/gallery-controls /-->';

        $xpath = $this->xpath(do_blocks($this->gallery($parts) . $this->gallery($parts, ['product_id' => (string) $other->ID])));

        $wrappers = $xpath->query('//*[@data-fluent-cart-product-gallery-wrapper]');
        $this->assertSame(2, $wrappers->length);
        foreach ([(string) $this->product->ID, (string) $other->ID] as $index => $productId) {
            $wrapper = $wrappers->item($index);
            $this->assertSame($productId, $wrapper->getAttribute('data-product-id'));
            $this->assertSame(1, $xpath->query('.' . $this->withClass('fct-product-gallery-thumb'), $wrapper)->length);
            $this->assertSame(1, $xpath->query('.' . $this->withClass('fct-gallery-thumb-controls'), $wrapper)->length);
        }
    }

    // With no strip, ImageGallery.js reads the variant images and the lightbox album from the wrapper.
    public function test_a_content_only_gallery_prints_the_image_data_on_the_wrapper(): void
    {
        $wrapper = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-content /-->')))
            ->query('//*[@data-fluent-cart-product-gallery-wrapper]')->item(0);

        $map = json_decode($wrapper->getAttribute('data-variant-first-media-map'), true);
        $variant = $this->product->variants[1];
        $this->assertSame('https://cdn.example.com/variant-1.jpg', $map[$variant->id]['url']);
        $this->assertCount(4, json_decode($wrapper->getAttribute('data-all-gallery-images'), true));
    }

    // The editor copies the gallery's zoom into each Gallery Content on insert, so each one's own toggle decides.
    public function test_with_inner_blocks_each_gallery_content_decides_zoom(): void
    {
        $xpath = $this->xpath(do_blocks($this->gallery(
            '<!-- wp:fluent-cart/gallery-content /--><!-- wp:fluent-cart/gallery-content {"enableImageZoom":"no"} /-->',
            ['enableImageZoom' => 'no']
        )));
        $images = $xpath->query($this->withClass('fct-product-gallery-thumb'));

        $this->assertFalse($xpath->query('//*[@data-fluent-cart-product-gallery-wrapper]')->item(0)->hasAttribute('data-enable-zoom'));
        $this->assertFalse($images->item(0)->hasAttribute('data-enable-zoom'));
        $this->assertSame('no', $images->item(1)->getAttribute('data-enable-zoom'));
    }

    // Image urls of the strip's thumbs, split into shown and hidden.
    private function stripThumbs(\DOMXPath $xpath, \DOMNode $strip): array
    {
        $thumbs = ['shown' => [], 'hidden' => []];
        foreach ($xpath->query('.//*[@data-fluent-cart-thumb-control-button]', $strip) as $button) {
            $hidden = strpos(' ' . $button->getAttribute('class') . ' ', ' is-hidden ') !== false;
            $thumbs[$hidden ? 'hidden' : 'shown'][] = basename($button->getAttribute('data-url'));
        }

        return $thumbs;
    }

    private function startingIndex(): int
    {
        $starting = ProductRenderer::startingVariant(Product::query()->with(['variants'])->find($this->product->ID));
        foreach ($this->product->variants as $index => $variant) {
            if ($variant->id == $starting->id) {
                return $index;
            }
        }

        return -1;
    }

    public function test_selected_variation_only_hides_the_other_variants_on_the_server(): void
    {
        $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants"} /-->')));
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);

        $starting = $this->startingIndex();
        $this->assertSame('by-variants', $strip->getAttribute('data-thumbnail-mode'));
        $this->assertSame([
            'shown'  => ['gallery-1.jpg', 'gallery-2.jpg', 'variant-' . $starting . '.jpg'],
            'hidden' => ['variant-' . (1 - $starting) . '.jpg'],
        ], $this->stripThumbs($xpath, $strip));
    }

    public function test_all_images_is_the_default_and_renders_as_before(): void
    {
        $default = do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"maxThumbnails":"2"} /-->'));

        $this->assertSame($default, do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"maxThumbnails":"2","thumbnailMode":"all"} /-->')));
        $this->assertStringNotContainsString('is-hidden', $default);
        $this->assertStringNotContainsString('data-thumbnail-mode="by-variants"', $default);
    }

    public function test_two_strips_each_follow_their_own_mode(): void
    {
        $xpath = $this->xpath(do_blocks($this->gallery(
            '<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants"} /--><!-- wp:fluent-cart/gallery-controls /-->'
        )));
        $strips = $xpath->query($this->withClass('fct-gallery-thumb-controls'));

        $this->assertCount(1, $this->stripThumbs($xpath, $strips->item(0))['hidden']);
        $this->assertCount(0, $this->stripThumbs($xpath, $strips->item(1))['hidden']);
        $this->assertFalse($strips->item(1)->hasAttribute('data-thumbnail-mode'));
    }

    public function test_a_variant_without_images_shows_the_shared_images(): void
    {
        $starting = $this->product->variants[$this->startingIndex()];
        ProductMeta::query()->where('object_id', $starting->id)->where('meta_key', 'product_thumbnail')->delete();

        $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants"} /-->')));
        $thumbs = $this->stripThumbs($xpath, $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0));

        $this->assertSame(['gallery-1.jpg', 'gallery-2.jpg'], $thumbs['shown']);
        $this->assertCount(1, $thumbs['hidden']);
    }

    // Every thumb renders so a variant change can show it; the limit and See more count only the shown ones.
    public function test_max_thumbnails_counts_only_the_selected_variation(): void
    {
        $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants","maxThumbnails":"2"} /-->')));
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);

        $thumbs = $this->stripThumbs($xpath, $strip);
        $this->assertSame(['gallery-1.jpg', 'gallery-2.jpg'], $thumbs['shown']);
        $this->assertCount(2, $thumbs['hidden']);
        $this->assertSame('2', $strip->getAttribute('data-max-thumbnails'));
        $seeMore = $xpath->query('.//*[@data-fluent-cart-gallery-see-more]', $strip)->item(0);
        $this->assertStringNotContainsString('is-hidden', $seeMore->getAttribute('class'));
        $this->assertSame('1', trim($xpath->query('.//*[contains(@class, "fct-see-more-count")]', $seeMore)->item(0)->textContent));
    }

    public function test_an_empty_gallery_takes_the_thumbnails_setting(): void
    {
        $render = function (array $attributes) {
            return do_blocks('<!-- wp:fluent-cart/product-gallery ' . wp_json_encode(array_merge(['query_type' => 'custom', 'product_id' => (string) $this->product->ID], $attributes)) . ' /-->');
        };

        $xpath = $this->xpath($render(['thumbnailMode' => 'by-variants']));
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);
        $starting = $this->startingIndex();
        $this->assertSame('by-variants', $strip->getAttribute('data-thumbnail-mode'));
        $this->assertSame(['variant-' . (1 - $starting) . '.jpg'], $this->stripThumbs($xpath, $strip)['hidden']);

        $default = $render([]);
        $this->assertSame($default, $render(['thumbnailMode' => 'all']));
        $this->assertSame($default, $render(['thumbnailMode' => 'bogus']));
        $this->assertStringNotContainsString('is-hidden', $default);
    }

    // No image of the starting variant and none shared: every thumb still prints, so another variant can show its own.
    public function test_the_show_all_fallback_still_prints_every_thumb(): void
    {
        delete_post_meta($this->product->ID, 'fluent-products-gallery-image');
        $starting = $this->startingIndex();
        $other = $this->product->variants[1 - $starting];
        ProductMeta::query()->where('object_id', $this->product->variants[$starting]->id)->where('meta_key', 'product_thumbnail')->delete();
        ProductMeta::query()->where('object_id', $other->id)->where('meta_key', 'product_thumbnail')->update(['meta_value' => wp_json_encode([
            ['id' => 0, 'url' => 'https://cdn.example.com/other-1.jpg', 'title' => 'Other 1'],
            ['id' => 0, 'url' => 'https://cdn.example.com/other-2.jpg', 'title' => 'Other 2'],
            ['id' => 0, 'url' => 'https://cdn.example.com/other-3.jpg', 'title' => 'Other 3'],
        ])]);

        $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants","maxThumbnails":"2"} /-->')));
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);

        $this->assertSame('by-variants', $strip->getAttribute('data-thumbnail-mode'));
        $this->assertSame(['shown' => ['other-1.jpg', 'other-2.jpg'], 'hidden' => ['other-3.jpg']], $this->stripThumbs($xpath, $strip));
        $this->assertSame('1', trim($xpath->query('.//*[contains(@class, "fct-see-more-count")]', $strip)->item(0)->textContent));
    }

    // Builders send other values (Elementor: 'horizontal', 'vertical'); anything but 'all' filters, as it always did.
    public function test_any_renderer_mode_other_than_all_filters_by_variation(): void
    {
        $html = $this->captured(function () {
            $this->renderer()->renderGallery(['thumbnail_mode' => 'horizontal']);
        });
        $xpath = $this->xpath($html);
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);

        $this->assertSame('by-variants', $strip->getAttribute('data-thumbnail-mode'));
        $this->assertCount(1, $this->stripThumbs($xpath, $strip)['hidden']);
    }

    // A product card swatch links with ?selected=; the strip starts on that variant when it is one of the product's.
    public function test_a_selected_link_starts_the_strip_on_that_variant(): void
    {
        $starting = $this->startingIndex();
        $render = function ($selected) {
            $_GET['selected'] = $selected;
            try {
                $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants"} /-->')));
            } finally {
                unset($_GET['selected']);
            }

            return $this->stripThumbs($xpath, $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0))['hidden'];
        };

        $this->assertSame(['variant-' . $starting . '.jpg'], $render((string) $this->product->variants[1 - $starting]->id));
        $this->assertSame(['variant-' . (1 - $starting) . '.jpg'], $render('999999999'));
        // Only a plain number names a variant, as the variant pickers read it.
        $this->assertSame(['variant-' . (1 - $starting) . '.jpg'], $render($this->product->variants[1 - $starting]->id . 'abc'));
    }

    // Two colours may use one photo; it prints once and must show for either colour.
    public function test_a_photo_of_two_advanced_variants_shows_for_either(): void
    {
        \FluentCart\App\Models\ProductDetail::query()->where('post_id', $this->product->ID)->update(['variation_type' => Helper::PRODUCT_TYPE_ADVANCE_VARIATION]);
        foreach ($this->product->variants as $variant) {
            ProductMeta::query()->where('object_id', $variant->id)->where('meta_key', 'product_thumbnail')
                ->update(['meta_value' => wp_json_encode([['id' => 0, 'url' => 'https://cdn.example.com/both.jpg', 'title' => 'Both']])]);
        }
        $terms = [];
        foreach ($this->product->variants as $index => $variant) {
            $terms[$variant->id] = 100 + $index;
        }
        $termMap = function ($data) use ($terms) {
            $data['variant_term_map'] = $terms;
            return $data;
        };
        add_filter('fluent_cart/product/gallery_variation_data', $termMap, 20);
        $_GET['selected'] = (string) $this->product->variants[1]->id;
        try {
            $xpath = $this->xpath(do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-controls {"thumbnailMode":"by-variants"} /-->')));
        } finally {
            unset($_GET['selected']);
            remove_filter('fluent_cart/product/gallery_variation_data', $termMap, 20);
        }
        $strip = $xpath->query($this->withClass('fct-gallery-thumb-controls'))->item(0);

        $this->assertSame(['shown' => ['gallery-1.jpg', 'gallery-2.jpg', 'both.jpg'], 'hidden' => []], $this->stripThumbs($xpath, $strip));
        $both = $xpath->query('.//*[@data-url="https://cdn.example.com/both.jpg"]', $strip)->item(0);
        $this->assertSame(implode(',', array_keys($terms)), $both->getAttribute('data-variation-ids'));
    }

    public function test_a_gallery_with_inner_blocks_keeps_the_image_gate(): void
    {
        $hide = function () {
            return false;
        };
        add_filter('fluent_cart/product/show_image', $hide);
        try {
            $html = do_blocks($this->gallery('<!-- wp:fluent-cart/gallery-content /-->'));
        } finally {
            remove_filter('fluent_cart/product/show_image', $hide);
        }

        $this->assertStringNotContainsString('fct-product-gallery-wrapper', $html);
        $this->assertStringNotContainsString('fct-product-gallery-thumb', $html);
    }

    public function test_the_gallery_registers_as_a_parent_for_its_children(): void
    {
        $seen = null;
        $spy = function ($html, $block) use (&$seen) {
            if ($block['blockName'] === 'core/paragraph') {
                $seen = \FluentCart\App\Services\Renderer\RenderHelper::parentProduct('product_gallery');
            }
            return $html;
        };
        add_filter('render_block', $spy, 10, 2);
        do_blocks($this->gallery('<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->'));
        remove_filter('render_block', $spy, 10);

        $this->assertNotNull($seen);
        $this->assertSame($this->product->ID, (int) $seen->ID);
        $this->assertNull(\FluentCart\App\Services\Renderer\RenderHelper::parentProduct('product_gallery'));
    }
}
