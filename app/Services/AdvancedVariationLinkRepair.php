<?php

namespace FluentCart\App\Services;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\AttributeRelation;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\Framework\Support\Arr;

/**
 * Rebuilds advanced-variation attribute links from each variant's variation_identifier.
 * From 1.0.3 to 1.7.0 every ProductDetail delete removed the links of the variant with the same id.
 * Insert-only: it never deletes or changes a link, variant or order.
 */
class AdvancedVariationLinkRepair
{
    /**
     * @param int|string|null $productId one product, or null for all
     * @return array[] one row per product: product_id, variants, links_added, default_fixed (new id or null), skipped, write_failed
     * @throws \InvalidArgumentException when $productId is given but not a positive integer
     */
    public static function run(bool $dryRun = false, $productId = null): array
    {
        $query = ProductDetail::query()->where('variation_type', Helper::PRODUCT_TYPE_ADVANCE_VARIATION);
        if ($productId !== null) {
            // A bare --product arrives as true, and 0 would mean every product.
            if (!(is_int($productId) || is_string($productId)) || !ctype_digit((string) $productId) || !(int) $productId) {
                throw new \InvalidArgumentException('The product id must be a positive integer.');
            }
            $query->where('post_id', (int) $productId);
        }

        $report = [];
        $query->chunkById(100, function ($details) use ($dryRun, &$report) {
            foreach ($details as $detail) {
                $report[] = self::repairProduct($detail, $dryRun);
            }
        });

        return $report;
    }

    private static function repairProduct(ProductDetail $detail, bool $dryRun): array
    {
        $row = [
            'product_id'    => (int) $detail->post_id,
            'variants'      => 0,
            'links_added'   => 0,
            'default_fixed' => null,
            'skipped'       => [],
            'write_failed'  => false,
        ];

        if (!get_post($detail->post_id)) {
            $row['skipped'][] = 'product has no post';
            return $row;
        }

        $groupIds = array_map('intval', array_column((array) Arr::get((array) $detail->other_info, 'attribute_config', []), 'group_id'));
        if (!$groupIds) {
            $row['skipped'][] = 'product has no attribute_config';
            return $row;
        }

        $variants = ProductVariation::query()
            ->where('post_id', $detail->post_id)
            ->orderBy('serial_index', 'asc')
            ->orderBy('id', 'asc')
            ->get();
        $row['variants'] = $variants->count();
        if ($variants->isEmpty()) {
            return $row;
        }

        $termIdsByVariant = [];
        foreach ($variants as $variant) {
            $termIdsByVariant[$variant->id] = explode('_', (string) $variant->variation_identifier);
        }
        $terms = AttributeTerm::query()
            ->whereIn('id', array_map('intval', array_merge(...array_values($termIdsByVariant))))
            ->get()
            ->keyBy('id');

        $existing = [];
        foreach (AttributeRelation::query()->whereIn('object_id', $variants->pluck('id'))->get(['object_id', 'term_id']) as $relation) {
            $existing[$relation->object_id . ':' . $relation->term_id] = true;
        }

        $now = gmdate('Y-m-d H:i:s');
        $inserts = [];
        foreach ($termIdsByVariant as $variantId => $termIds) {
            $rows = [];
            foreach ($termIds as $termId) {
                $term = ctype_digit($termId) ? $terms->get((int) $termId) : null;
                if (!$term || !in_array((int) $term->group_id, $groupIds, true)) {
                    // A partial link set gives the variant a wrong map key, so link all or nothing.
                    $row['skipped'][] = sprintf('variant %d: term "%s" is unknown or outside the product groups', $variantId, $termId);
                    continue 2;
                }
                $key = $variantId . ':' . $term->id;
                if (!isset($existing[$key])) {
                    $existing[$key] = true;
                    $rows[] = [
                        'object_id'  => (int) $variantId,
                        'term_id'    => (int) $term->id,
                        'group_id'   => (int) $term->group_id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            $inserts = array_merge($inserts, $rows);
        }
        $row['links_added'] = count($inserts);

        if (!in_array((int) $detail->default_variation_id, array_map('intval', $variants->pluck('id')->all()), true)) {
            $firstActive = $variants->sortBy([ProductVariation::class, 'serialSortKey'])->firstWhere('item_status', 'active');
            if ($firstActive) {
                $row['default_fixed'] = (int) $firstActive->id;
            } else {
                $row['skipped'][] = 'default variant not set: product has no active variant';
            }
        }

        if ($dryRun || (!$inserts && !$row['default_fixed'])) {
            return $row;
        }

        $db = ProductDetail::query()->getConnection();
        $db->beginTransaction();
        try {
            if ($inserts && !AttributeRelation::insert($inserts)) {
                throw new \RuntimeException('AttributeRelation::insert returned false');
            }
            if ($row['default_fixed']) {
                ProductDetail::query()->where('id', $detail->id)->update(['default_variation_id' => $row['default_fixed']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            $row['skipped'][] = 'write failed: ' . $e->getMessage();
            $row['write_failed'] = true;
            $row['links_added'] = 0;
            $row['default_fixed'] = null;
        }

        return $row;
    }
}
