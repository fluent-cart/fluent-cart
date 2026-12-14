<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeRelation;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Services\AdvancedVariationLinkRepair;
use FluentCart\App\Services\AdvancedVariationService;
use FluentCart\App\Services\Renderer\AdvancedVariationRenderer;
use Tests\Support\Factory\ProductFactory;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The repair rebuilds variant attribute links that the 1.0.3 to 1.7.0
 * ProductDetail delete hook removed, from each variant's variation_identifier.
 */
class AdvancedVariationLinkRepairTest extends WPTestCase
{
    private $product;
    private $options;
    private $variants;

    public function setUp(): void
    {
        parent::setUp();
        $colour = AttributeGroup::query()->create(['title' => 'Colour', 'slug' => 'colour-' . wp_generate_password(6, false)]);
        $size = AttributeGroup::query()->create(['title' => 'Size', 'slug' => 'size-' . wp_generate_password(6, false)]);
        $terms = [];
        foreach ([[$colour, 'Red'], [$colour, 'Blue'], [$size, 'S'], [$size, 'M']] as [$group, $title]) {
            $terms[] = AttributeTerm::query()->create(['title' => $title, 'slug' => strtolower($title), 'group_id' => $group->id])->id;
        }
        $this->options = ['options' => [
            ['group_id' => $colour->id, 'variants' => [$terms[0], $terms[1]]],
            ['group_id' => $size->id, 'variants' => [$terms[2], $terms[3]]],
        ]];

        $this->product = (new ProductFactory())->withoutVariant()->create();
        AdvancedVariationService::syncVariantOption($this->product->ID, $this->options);
        $this->variants = ProductVariation::query()->where('post_id', $this->product->ID)->orderBy('serial_index')->get();
    }

    public function test_deleted_links_come_back_and_the_map_has_one_key_per_variant(): void
    {
        $this->assertCount(4, $this->variants, 'Two groups of two terms make four variants');
        $variantIds = $this->variants->pluck('id')->all();
        $kept = AttributeRelation::query()->where('object_id', $variantIds[3])->orderBy('id')->get()->toArray();
        AttributeRelation::query()->whereIn('object_id', [$variantIds[0], $variantIds[1]])->delete();
        AttributeRelation::query()->where('object_id', $variantIds[2])->limit(1)->delete();

        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertSame(5, $report[0]['links_added'], 'Two variants lost both links and one lost one');
        $this->assertSame([], $report[0]['skipped'], 'Every identifier resolves to a real term');
        $this->assertSame(8, AttributeRelation::query()->whereIn('object_id', $variantIds)->count(), 'Every variant has its two links again');
        $this->assertSame($kept, AttributeRelation::query()->where('object_id', $variantIds[3])->orderBy('id')->get()->toArray(), 'An intact variant keeps its rows as they were');

        ob_start();
        (new AdvancedVariationRenderer(Product::query()->with(['detail', 'variants'])->find($this->product->ID)))->render();
        preg_match('/data-variation-map="([^"]*)"/', ob_get_clean(), $match);
        $map = json_decode(html_entity_decode($match[1]), true);
        $expected = [];
        foreach ($this->variants as $variant) {
            $expected[$variant->variation_identifier] = (int) $variant->id;
        }
        ksort($map);
        ksort($expected);
        $this->assertSame($expected, $map, 'The storefront map resolves one key per variant');
    }

    public function test_a_second_run_adds_nothing(): void
    {
        AttributeRelation::query()->where('object_id', $this->variants[0]->id)->delete();

        AdvancedVariationLinkRepair::run(false, $this->product->ID);
        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertSame(0, $report[0]['links_added'], 'The repair is idempotent');
        $this->assertSame(8, AttributeRelation::query()->whereIn('object_id', $this->variants->pluck('id'))->count(), 'No duplicate links are written');
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        AttributeRelation::query()->where('object_id', $this->variants[0]->id)->delete();
        ProductDetail::query()->where('post_id', $this->product->ID)->update(['default_variation_id' => null]);

        $report = AdvancedVariationLinkRepair::run(true, $this->product->ID);

        $this->assertSame(2, $report[0]['links_added'], 'A dry run reports the links it would add');
        $this->assertSame((int) $this->variants[0]->id, $report[0]['default_fixed'], 'A dry run reports the default it would set');
        $this->assertSame(6, AttributeRelation::query()->whereIn('object_id', $this->variants->pluck('id'))->count(), 'A dry run adds no link');
        $this->assertNull(ProductDetail::query()->where('post_id', $this->product->ID)->value('default_variation_id'), 'A dry run keeps the default');
    }

    public function test_an_unresolvable_term_is_skipped_and_never_inserted(): void
    {
        $outsider = AttributeGroup::query()->create(['title' => 'Material', 'slug' => 'material-' . wp_generate_password(6, false)]);
        $foreignTerm = AttributeTerm::query()->create(['title' => 'Wool', 'slug' => 'wool', 'group_id' => $outsider->id])->id;
        [$first, $second] = [$this->variants[0], $this->variants[1]];
        AttributeRelation::query()->whereIn('object_id', [$first->id, $second->id])->delete();
        $firstTerms = explode('_', $first->variation_identifier);
        ProductVariation::query()->where('id', $first->id)->update(['variation_identifier' => $firstTerms[0] . '_999999']);
        ProductVariation::query()->where('id', $second->id)->update(['variation_identifier' => $firstTerms[0] . '_' . $foreignTerm]);

        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertCount(2, $report[0]['skipped'], 'Both variants are reported as skipped');
        $this->assertSame(0, $report[0]['links_added'], 'A variant with any unresolvable term gets no partial links');
        $this->assertSame(0, AttributeRelation::query()->whereIn('object_id', [$first->id, $second->id])->count(), 'Neither the unknown nor the foreign term is linked');
    }

    public function test_a_default_outside_the_product_becomes_its_first_active_variant(): void
    {
        $other = (new ProductFactory())->create();
        ProductDetail::query()->where('post_id', $this->product->ID)->update(['default_variation_id' => $other->variants->first()->id]);
        ProductVariation::query()->where('id', $this->variants[0]->id)->update(['item_status' => 'inactive']);

        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertSame((int) $this->variants[1]->id, $report[0]['default_fixed'], 'The report names the new default');
        $this->assertSame((int) $this->variants[1]->id, (int) ProductDetail::query()->where('post_id', $this->product->ID)->value('default_variation_id'), 'The first active variant by serial index becomes the default');
    }

    public function test_an_unordered_variant_does_not_become_the_default(): void
    {
        ProductDetail::query()->where('post_id', $this->product->ID)->update(['default_variation_id' => null]);
        ProductVariation::query()->where('id', $this->variants[2]->id)->update(['serial_index' => null]);

        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertSame((int) $this->variants[0]->id, $report[0]['default_fixed'], 'A NULL serial_index sorts after numbered variants, as on the storefront');
    }

    public function test_an_invalid_product_id_is_refused_before_any_write(): void
    {
        AttributeRelation::query()->where('object_id', $this->variants[0]->id)->delete();

        foreach ([0, '0', 'abc', '-3', '1.5', true] as $productId) {
            try {
                AdvancedVariationLinkRepair::run(false, $productId);
                $this->fail('Accepted product id ' . var_export($productId, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('positive integer', $e->getMessage());
            }
        }

        $this->assertSame(6, AttributeRelation::query()->whereIn('object_id', $this->variants->pluck('id'))->count(), 'No product was repaired');
    }

    public function test_a_failed_write_is_flagged_and_rolled_back(): void
    {
        AttributeRelation::query()->where('object_id', $this->variants[0]->id)->delete();
        $breakInsert = function ($query) {
            return stripos($query, 'INSERT INTO') === 0 && strpos($query, 'fct_atts_relations') !== false
                ? 'INSERT INTO fct_no_such_table (id) VALUES (1)'
                : $query;
        };
        add_filter('query', $breakInsert);
        $wasSuppressed = $GLOBALS['wpdb']->suppress_errors();
        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);
        $GLOBALS['wpdb']->suppress_errors($wasSuppressed);
        remove_filter('query', $breakInsert);

        $this->assertTrue($report[0]['write_failed'], 'The row says the write failed, so the command can exit nonzero');
        $this->assertSame(6, AttributeRelation::query()->whereIn('object_id', $this->variants->pluck('id'))->count(), 'No link was added');
    }

    public function test_other_products_are_untouched(): void
    {
        $other = (new ProductFactory())->withoutVariant()->create();
        AdvancedVariationService::syncVariantOption($other->ID, $this->options);
        $otherIds = ProductVariation::query()->where('post_id', $other->ID)->pluck('id');
        AttributeRelation::query()->whereIn('object_id', $otherIds)->delete();
        ProductDetail::query()->where('post_id', $other->ID)->update(['default_variation_id' => null]);

        $report = AdvancedVariationLinkRepair::run(false, $this->product->ID);

        $this->assertSame([(int) $this->product->ID], array_column($report, 'product_id'), 'Only the named product is repaired');
        $this->assertSame(0, AttributeRelation::query()->whereIn('object_id', $otherIds)->count(), 'Another product gets no links');
        $this->assertNull(ProductDetail::query()->where('post_id', $other->ID)->value('default_variation_id'), 'Another product keeps its default');
    }
}
