<?php

namespace FluentCart\Api\Resource;

use FluentCart\App\App;
use FluentCart\App\Modules\MultiCurrency\Services\StorefrontPrice;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\WpModels\TermRelationship;
use FluentCart\App\Services\Filter\ShopAttributeFilter;
use FluentCart\Framework\Database\Orm\Builder;
use FluentCart\Framework\Pagination\Cursor;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Support\Str;

class ShopResource extends BaseResourceApi
{

    public static function getQuery(): Builder
    {
        return Product::query();
    }

    /**
     * Get product lists with specified filters.
     *
     * @param array $params Array containing the necessary parameters.
     *
     * $params = [
     *     'filters' => (array) Optional. Additional filters for product retrieval
     *           [
     *             'wildcard' => (string) Optional. Wildcard for filtering by name,
     *             'enable_wildcard_for_post_content' => (int) Optional. Filter for post content,
     *             'categories' => (array) Optional. Filter by Category,
     *             'price_range_from' => (float) Optional. Minimum price for filtering,
     *             'price_range_to' => (float) Optional. Maximum price for filtering
     *           ]
     *     'selected_status' => (bool) Optional. Whether to filter by selected status for Shop only,
     *     'status' => (array) Optional.
     *           [ "post_status" => [
     *               "column" => "post_status",
     *               "operator" => "(string)",
     *               "value" => (string|array) ]
     *           ],
     *    'term_ids_for_filter' => (array) Optional. IDs for filtering by category or tag,
     *     'select' => (string|array) Optional. Columns to select in the query,
     *     'with' => (an array) Optional.  Relationships name to be eager loaded,
     *     "admin_all_statuses" => (array) Optional.
     *            [ "post_status" => [
     *               "column" => "post_status",
     *               "operator" => "(string)",
     *               "value" => (string|array) ]
     *            ],
     *     "admin_search" => (array) Optional.
     *            [ "post_title" => [
     *                "column" => "post_title",
     *                "operator" => "(string)",
     *                "value" => (string|array) ]
     *            ],
     *     "admin_filters" => (array)Optional.
     *             [ "column name" => [
     *                "column" => "column name",
     *                "operator" => "(string)",
     *                "value" => (string|array)]
     *             ],
     *     'order_by' => (string) Optional. Column to order by,
     *     'order_type' => (string) Optional. Order type for sorting (ASC or DESC),
     *     'per_page' => (int) Optional. Number of items for per page,
     *     'page' => (int) Optional. Page number for pagination
     * ];
     */
    // Shop pages are public: cap like WordPress REST collections (100). Keep it
    // positive too, since callers divide by it for last_page.
    public static function clampPerPage($perPage, int $default = 10): int
    {
        $perPage = (int) $perPage;

        return $perPage > 0 ? min($perPage, 100) : $default;
    }

    public static function get(array $params = []): array
    {
        $shopAppDefaultFilters = Arr::get($params, 'shop_app_default_filters');
        $defaultFilters = Arr::get($params, 'default_filters', []);
        $filters = Arr::get($params, 'filters', []);

        // @TODO: move two below check to appropriate place after checking
        if (is_string($filters)) {
            $filters = json_decode($filters, true) ?: [];
        }
        if (is_string($defaultFilters)) {
            $defaultFilters = json_decode($defaultFilters, true) ?: [];
        }
        $priceFrom = Arr::get($filters, 'price_range_from');
        $priceTo = Arr::get($filters, 'price_range_to');

        $taxonomy_filters = Arr::get($params, 'taxonomy_filters', []);
        $attributeSelection = ShopAttributeFilter::parseSelection($filters);


        $defaultWildcard = Arr::get($defaultFilters, 'wildcard', null);
        $wildcard = Arr::get($filters, 'wildcard', null);

        $status = Arr::get($params, 'status');

        $adminSearch = Arr::get($params, 'admin_search', null);
        $adminFilters = Arr::get($params, 'admin_filters', []);
        $excludedId = Arr::get($params, 'excluded_id');


        $query = static::getQuery()
            ->select(Arr::get($params, 'select', '*'))
            ->with(static::expandAppendRelations(Arr::get($params, 'with', [])));

        $query = apply_filters('fluent_cart/shop_query', $query, $params);

        $query = $query->when(!Arr::get($params, 'selected_status'), function ($query) use ($params) {
            return $query->search(Arr::get($params, 'admin_all_statuses', []));
        })
            ->when($adminSearch, function ($query) use ($adminSearch) {
                return $query->search([
                    'post_title' => [
                        'column'   => 'post_title',
                        'operator' => 'like_all',
                        'value'    => $adminSearch
                    ]
                ])
                    ->orWhere('ID', 'like', '%' . $adminSearch . '%')
                    ->orWhereHas('detail', function ($detailQuery) use ($adminSearch) {
                        $detailQuery->where('fulfillment_type', 'like', '%' . $adminSearch . '%');
                    });
            })
            //Handel default wildcard
            ->when($defaultWildcard, function ($query) use ($defaultWildcard) {
                return $query->search(["post_title" => ["column" => "post_title", "operator" => "like_all", "value" => $defaultWildcard]]);
            })
            ->when($wildcard, function ($query) use ($wildcard, $filters) {
                return $query->search(["post_title" => ["column" => "post_title", "operator" => "like_all", "value" => $wildcard]])
                    ->when(Arr::get($filters, 'enable_wildcard_for_post_content', 0), function ($query) use ($wildcard) {
                        return $query->search(["post_content" => ["column" => "post_content", "operator" => "or_like_all", "value" => $wildcard]]);
                    });
            })
            ->when(Arr::get($shopAppDefaultFilters, 'enabled', 0), function ($query) use ($shopAppDefaultFilters) {
                return $query->when(Arr::get($shopAppDefaultFilters, 'wildcard'), function ($query) use ($shopAppDefaultFilters) {
                    return $query->where(function ($query) use ($shopAppDefaultFilters) {
                        return $query->search(["post_title" => ["column" => "post_title", "operator" => "like_all", "value" => $shopAppDefaultFilters['wildcard']]]);
                    });
                });
            })
            // Both bounds must be numbers; 0 is one, which empty() would treat as no value.
            ->when(is_numeric($priceFrom) && is_numeric($priceTo), function ($query) use ($priceFrom, $priceTo) {
                return $query->whereHas('detail', function ($query) use ($priceFrom, $priceTo) {
                    // The shopper's bounds are in their currency; min_price is base
                    return $query->search(["min_price" => ["column" => "min_price", "operator" => "between", "value" => StorefrontPrice::rangeToBase(Helper::toCent($priceFrom), Helper::toCent($priceTo))]]);
                });
            })
            ->when(!empty($taxonomy_filters), function ($query) use ($taxonomy_filters) {

                //or filter
                foreach ($taxonomy_filters as $taxonomy => $terms) {
                    $query->whereHas('wpTerms', function ($query) use ($terms) {
                        return $query->search(["term_id" => ["column" => "term_id", "operator" => "in", "value" => $terms]]);
                    });
                }
            })
            ->when($attributeSelection, function ($query) use ($attributeSelection) {
                return ShopAttributeFilter::apply($query, $attributeSelection);
            })
            // Shortcode filter: include specific product IDs
            ->when(!empty(Arr::get($params, 'include_ids')), function ($query) use ($params) {
                return $query->whereIn('ID', Arr::get($params, 'include_ids'));
            })
            // Shortcode filter: exclude specific product IDs
            ->when(!empty(Arr::get($params, 'exclude_ids')), function ($query) use ($params) {
                return $query->whereNotIn('ID', Arr::get($params, 'exclude_ids'));
            })
            // Shortcode filter: product type (unified: fulfillment_type, payment_type on variants; variation_type on detail) 
            ->when(!empty(Arr::get($params, 'product_type')), function ($query) use ($params) {
                $type = Arr::get($params, 'product_type');
                if (in_array($type, ['physical', 'digital'])) {
                    return $query->whereHas('variants', function ($q) use ($type) {
                        $q->where('fulfillment_type', $type);
                    });
                }
                if (in_array($type, ['subscription', 'onetime'])) {
                    return $query->whereHas('variants', function ($q) use ($type) {
                        $q->where('payment_type', $type);
                    });
                }
                if (in_array($type, ['simple', 'simple_variations'])) {
                    return $query->whereHas('detail', function ($q) use ($type) {
                        $q->where('variation_type', $type);
                    });
                }
                return $query;
            })
            // Shortcode filter: on sale
            ->when(!empty(Arr::get($params, 'on_sale')), function ($query) {
                return $query->whereHas('variants', function ($q) {
                    $q->where('compare_price', '>', 0)
                      ->whereRaw('item_price < compare_price');
                });
            })
            ->when($adminFilters, function ($query) use ($adminFilters) {
                return $query->whereHas('detail', function ($query) use ($adminFilters) {
                    return $query->search($adminFilters);
                });
            })
            ->when($excludedId, function ($query) use ($excludedId) {
                return $query->search($excludedId);
            })
            ->when($status, function ($query) use ($status) {
                return $query->search($status);
            });

        $totalCount = $query->cloneWithout(['columns', 'orders', 'limit', 'offset', 'joins', 'lock', 'union'])->cloneWithoutBindings(['order'])->count('*');


        // --- Sorting
        $sortBy = Arr::get($filters, 'sort_by', 'name-asc');

        $sortMapping = [
            'name-asc'    => ['column' => 'post_title', 'order' => 'ASC'],
            'name-desc'   => ['column' => 'post_title', 'order' => 'DESC'],
            'price-low'   => ['column' => 'min_price', 'order' => 'ASC'],
            'price-high'  => ['column' => 'min_price', 'order' => 'DESC'],
            'date-newest' => ['column' => 'ID', 'order' => 'DESC'],
            'date-oldest' => ['column' => 'ID', 'order' => 'ASC'],
        ];

        // $orderBy = Arr::get($params, 'order_by', 'ID');
        // $orderType = Arr::get($params, 'order_type', 'ASC');

        // Apply sorting
        if ($mapping = Arr::get($sortMapping, $sortBy)) {
            $sortColumn = Arr::get($mapping, 'column');
            $sortOrder = Arr::get($mapping, 'order');

            // Sorting by price - use COALESCE to handle NULL min_price for cursor pagination
            if ($sortColumn == 'min_price') {
                $query->leftJoin('fct_product_details as pd', 'posts.ID', '=', 'pd.post_id')
                    ->select('posts.*')
                    ->selectRaw('COALESCE(pd.min_price, 0) as sort_price')
                    ->orderBy('sort_price', $sortOrder)
                    ->orderBy('posts.ID', 'ASC');
            } elseif ($sortColumn == 'post_title') {
                //Extract number from start of title (e.g., "30 Day Retreat" → 30)
                global $wpdb;
                $postTable = $wpdb->prefix . 'posts';

                // Aliased because cursor pagination drops raw ORDER BY terms from the cursor.
                $query = $query->selectRaw(static::titleNumberSql("$postTable.post_title") . ' as sort_title_num')
                    ->orderBy('sort_title_num', $sortOrder)
                    ->orderBy('posts.post_title', $sortOrder);

                if (Arr::get($params, 'paginate_using') === 'cursor') {
                    $query = $query->orderBy("posts.ID", 'ASC');
                }

            } else {
                $query = $query->orderBy($sortColumn, $sortOrder);
            }
        }

        $cursorRestarted = false;
        if (Arr::get($params, 'paginate_using') === 'cursor') {
            $perPage = static::clampPerPage(Arr::get($params, 'per_page', 10));
            try {
                $products = (clone $query)->cursorPaginate($perPage, ['*'], 'cursor', Arr::get($params, 'cursor'));
            } catch (\UnexpectedValueException $e) {
                // A cursor minted before a deploy (or under another sort) lacks this
                // sort's keys. With no cursor param the paginator read the request's,
                // as the block template does, so upgrade that one.
                $stale = Arr::get($params, 'cursor');
                if ($stale === null) {
                    $stale = App::request()->get('cursor');
                }
                $cursor = static::upgradeStaleCursor($query, $stale);
                // A restart serves page 1 again; callers must replace their list, not append.
                $cursorRestarted = $cursor === '';
                $products = $query->cursorPaginate($perPage, ['*'], 'cursor', $cursor);
            }
        } else {
            $products = $query->simplePaginate(static::clampPerPage(Arr::get($params, 'per_page', 10)), ['*'], 'current_page', Arr::get($params, 'page'));
        }

        // The name sort's cursor key is internal; the cursor still reads it.
        $products->getCollection()->makeHidden('sort_title_num');

        static::primePostCaches($products);

        return [
            'products'         => $products,
            'total'            => $totalCount,
            'cursor_restarted' => $cursorRestarted,
        ];
    }

    /**
     * Expand the caller's `with` list so the relations that the models' default
     * appends read are eager loaded rather than fetched one row at a time.
     *
     * `ProductVariation::$appends` renders `thumbnail` from `media` and `simpleProductGallery`, and
     * `ProductDetail::$appends` renders `featured_media` from `galleryImage`, so every
     * serialized row issued its own query — one per variant plus one per product, on a
     * public list endpoint. Only relations the caller already asked for are expanded,
     * so the response shape is byte-identical; callers that never load `variants` or
     * `detail` are untouched.
     *
     * @param array|string $with Relations the caller requested.
     * @return array
     */
    protected static function expandAppendRelations($with): array
    {
        $with = Arr::wrap($with);

        $appendRelations = [
            'variants' => ['variants.media', 'variants.simpleProductGallery'],
            'detail'   => ['detail.galleryImage'],
        ];

        foreach ($appendRelations as $relation => $nestedRelations) {
            if (!in_array($relation, $with, true)) {
                continue;
            }
            foreach ($nestedRelations as $nestedRelation) {
                if (!in_array($nestedRelation, $with, true)) {
                    $with[] = $nestedRelation;
                }
            }
        }

        return $with;
    }

    /**
     * Prime the WordPress post cache for the products on this page.
     *
     * These rows come from the ORM, not WP_Query, so nothing populates the `posts`
     * cache. Every `get_permalink()` behind the `view_url` append — and every core
     * template helper a storefront card calls — then fell through to `get_post()`,
     * one SELECT per product. This replaces them with a single `IN (...)` read.
     * Terms and meta are deliberately not primed: no product-list path reads them
     * here, and priming them would cost two more queries.
     *
     * @param mixed $products Paginator returned by the list query.
     * @return void
     */
    protected static function primePostCaches($products)
    {
        if (!$products || !method_exists($products, 'getCollection')) {
            return;
        }

        $postIds = $products->getCollection()->pluck('ID')->filter()->all();

        if ($postIds) {
            _prime_post_caches($postIds, false, false);
        }
    }

    /**
     * Find product by its ID.
     *
     * @param int $productId The ID of the post.
     * @param array $data Additional data for finding product (optional).
     *
     */
    public static function find($productId, $data = []): ?array
    {
        $product = static::getQuery()
            ->with('postmeta')
            ->with('detail')
            ->with('licensesMeta')
            ->with(['variants' => function ($query) {
                $query->with('media')->orderBy('serial_index', 'ASC');
            }])
            ->where('id', $productId)->first();

        if (empty($product)) {
            return null;
        }

        //Below lines are required
        $product->view_url = $product->view_url;
        $product->edit_url = $product->edit_url;
        $product->featured_media = $product->featured_media;

        return $product->toArray();
    }

    /**
     * Retrieve similar product by its ID.
     *
     * @param int $id The ID of the post.
     *
     */
    public static function getSimilarProducts($id, $asArray = true, $config = [])
    {
        $post = get_post($id);

        if (!$post) {
            return [];
        }

        $relatedBy = Arr::get($config, 'related_by');
        $orderBy = Arr::get($config, 'order_by', 'title_asc');
        $postsPerPage = (int) Arr::get($config, 'posts_per_page', 6);
        $postsPerPage = max(1, min($postsPerPage, 24));

        $taxQuery = static::buildTaxQuery($id, $post->post_type, $relatedBy);

        if (!$taxQuery) {
            return [];
        }

        [$orderField, $orderDir] = static::parseOrderBy($orderBy);

        $args = [
            'post_type'      => $post->post_type,
            'post_status'    => 'publish',
            'posts_per_page' => $postsPerPage,
            'post__not_in'   => [$id],
            'tax_query'      => $taxQuery,
            'fields'         => 'ids'
        ];

        // Price ordering needs custom SQL
        $priceFilter = null;
        if ($orderField === 'price') {
            $priceFilter = static::applyPriceOrdering($orderDir);
        } else {
            $args['orderby'] = $orderField;
            $args['order']   = $orderDir;
        }

        // Filters the query arguments used to fetch related products.
        // Developers can customize the query as needed, such as excluding products
        // or modifying the query parameters.
        $args = apply_filters(
            'fluent_cart/related_products/query_args',
            $args,
            [
                'product_id' => $id,
                'post'       => $post,
                'config'     => $config,
            ]
        );

        $query = new \WP_Query($args);

        // Remove the price filter if applied
        if ($priceFilter) {
            remove_filter('posts_clauses', $priceFilter);
        }

        if (empty($query->posts)) {
            return [];
        }

        $results = [];

        // One query for all, then the related query's order.
        $similarProducts = static::getQuery()
            ->with(['postmeta', 'detail', 'detail.galleryImage', 'variants'])
            ->whereIn('ID', $query->posts)
            ->get()
            ->keyBy('ID');

        foreach ($query->posts as $postId) {
            $similarProduct = $similarProducts->get($postId);
            if ($similarProduct) {
                $similarProduct->setAppends(['view_url', 'edit_url', 'thumbnail']);
                $results[] = $similarProduct;
            }
        }

        // Return array or objects
        if ($asArray) {
            return array_map(fn ($product) => $product->toArray(), $results);
        }

        return $results;
    }

    private static function applyPriceOrdering(string $orderDir): \Closure
    {
        global $wpdb;
        $detailsTable = $wpdb->prefix . 'fct_product_details';
        $postsTable   = $wpdb->posts;

        $orderDir = strtoupper($orderDir);
        $orderDir = in_array($orderDir, ['ASC', 'DESC'], true) ? $orderDir : 'ASC';

        $filter = function ($clauses) use ($detailsTable, $postsTable, $orderDir) {
            // Prevent duplicate join
            if (strpos($clauses['join'], $detailsTable) === false) {
                $clauses['join']    .= " LEFT JOIN {$detailsTable} ON {$detailsTable}.post_id = {$postsTable}.ID";
            }

            $clauses['orderby']  = "{$detailsTable}.min_price {$orderDir}";
            return $clauses;
        };

        add_filter('posts_clauses', $filter);

        return $filter;
    }

    private static function buildTaxQuery($productId, $postType, $relatedBy): ?array
    {
        // null = no filter, use all taxonomies
        // empty array = filters provided but none selected, return empty
        if (is_array($relatedBy) && empty($relatedBy)) {
            return null;
        }

        $taxonomies = $relatedBy ?: get_object_taxonomies($postType);
        $termIds = [];

        foreach ($taxonomies as $taxonomy) {
            $terms = wp_get_post_terms($productId, $taxonomy, ['fields' => 'ids']);
            if ($terms) {
                $termIds[$taxonomy] = $terms;
            }
        }

        if (!$termIds) {
            return null;
        }

        $taxQuery = ['relation' => 'OR'];
        foreach ($termIds as $taxonomy => $ids) {
            $taxQuery[] = [
                'taxonomy' => $taxonomy,
                'field'    => 'term_id',
                'terms'    => $ids,
                'operator' => 'IN',
            ];
        }

        return $taxQuery;
    }

    /**
     * Complete an older cursor of the current sort with the key it lacks.
     *
     * @return Cursor|string
     */
    private static function upgradeStaleCursor(Builder $query, $encoded)
    {
        $stale = is_string($encoded) ? Cursor::fromEncoded($encoded) : null;
        $keys = $stale ? $stale->toArray() : [];
        unset($keys['_pointsToNextItems']);

        $columns = [];
        foreach ((array) $query->getQuery()->orders as $order) {
            if (isset($order['direction'])) {
                $columns[] = $order['column'];
            }
        }

        // Only an older cursor of this sort (its keys a subset of this order) has an exact
        // place to resume; another sort's last product would repeat or skip what was shown.
        if (!$keys || array_diff(array_keys($keys), $columns)) {
            return '';
        }

        // The name-sort cursor from before sort_title_num: the database derives the number from
        // the title it holds, with the sort's own SQL. The cursor's own values, not the product
        // row, keep the place even if the product changed since.
        if (in_array('sort_title_num', $columns, true) && !isset($keys['sort_title_num']) && isset($keys['posts.post_title'])) {
            global $wpdb;
            // Quote once and reuse: the SQLite form names the title several times.
            $keys['sort_title_num'] = $wpdb->get_var('SELECT ' . static::titleNumberSql($wpdb->prepare('%s', (string) $keys['posts.post_title'])));
        }

        // shortcut: a cursor from another sort, or one still missing a key, restarts at
        // page 1. '' not null: null re-reads the request cursor.
        if (array_diff($columns, array_keys($keys))) {
            return '';
        }

        $parameters = [];
        foreach ($columns as $column) {
            $parameters[$column] = $keys[$column];
        }

        return new Cursor($parameters, $stale->pointsToNextItems());
    }

    // The name sort's leading-number key, e.g. "30 Day Retreat" → 30.
    private static function titleNumberSql(string $title): string
    {
        if (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') {
            return static::sqliteTitleNumberSql($title);
        }

        return "CAST(SUBSTRING_INDEX($title, ' ', 1) AS UNSIGNED)";
    }

    private static function sqliteTitleNumberSql(string $title): string
    {
        // The SQLite Database Integration plugin has no SUBSTRING_INDEX. UNSIGNED INTEGER, not
        // UNSIGNED: its legacy driver passes the type through, and only "INT" truncates "2.5" to 2.
        $number = "CAST(CASE WHEN INSTR($title, ' ') > 0 THEN SUBSTR($title, 1, INSTR($title, ' ') - 1) ELSE $title END AS UNSIGNED INTEGER)";

        // SQLite keeps a negative number; MySQL's UNSIGNED wraps it above every positive one.
        // Move it there too, in the same order among negatives (-5 before -2). The outer CAST
        // types the CASE, or SQLite ranks it below the cursor's text value.
        return "CAST(CASE WHEN $number < 0 THEN 9223372036854775807 + $number ELSE $number END AS UNSIGNED INTEGER)";
    }

    private static function parseOrderBy(string $orderBy): array
    {
        // Parse combined value like "date_desc", "title_asc", "price_desc", "rand"
        $allowedFields = ['date', 'title', 'price', 'rand'];
        $allowedOrders = ['asc', 'desc'];

        $field = 'title';
        $dir = 'ASC';

        if ($orderBy === 'rand') {
            return ['rand', 'ASC'];
        }

        if (strpos($orderBy, '_') !== false) {
            [$f, $d] = explode('_', $orderBy, 2);

            if (in_array($f, $allowedFields, true)) {
                $field = $f;
            }

            if (in_array($d, $allowedOrders, true)) {
                $dir = strtoupper($d);
            }
        }

        return [$field, $dir];
    }

    public static function create($data, $params = [])
    {
    }

    public static function update($productDetail, $postId, $params = [])
    {

    }

    public static function delete($detailId, $params = [])
    {

    }
}
