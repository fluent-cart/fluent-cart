<?php

namespace Tests\Integration\Services\Filter;

use FluentCart\App\Services\Filter\OrderFilter;
use ReflectionMethod;
use Tests\Support\DatabaseTestCase;

/**
 * An advanced filter item is built from the option catalog. The request
 * supplies only the source pair, the operator and the value.
 *
 * applyAdvancedFilter() returns early without Pro, so these drive
 * parseSearchGroups() through reflection.
 */
class AdvancedFilterCatalogTest extends DatabaseTestCase
{
    private function parse(array $items): array
    {
        $filter = OrderFilter::make([]);

        $parse = new ReflectionMethod(OrderFilter::class, 'parseSearchGroups');
        $parse->setAccessible(true);

        return $parse->invoke($filter, wp_json_encode([$items]));
    }

    public function forgedRelations(): array
    {
        return [
            'query builder method'  => ['truncate', 'id'],
            'aggregate method'      => ['count', 'id'],
            'password hash oracle'  => ['customer.wpUser', 'user_pass'],
        ];
    }

    /**
     * @dataProvider forgedRelations
     */
    public function test_request_relation_and_column_are_ignored_on_a_catalog_item(string $relation, string $column): void
    {
        $groups = $this->parse([
            [
                'source'      => ['order', 'order_items'],
                'filter_type' => 'relation',
                'operator'    => 'contains',
                'value'       => ['1'],
                'relation'    => $relation,
                'column'      => $column,
            ],
        ]);

        $item = $groups[0]['order'][0];

        $this->assertSame('relation', $item['filter_type']);
        $this->assertSame('order_items', $item['relation'], 'The relation must come from the catalog');
        $this->assertSame('object_id', $item['column'], 'The column must come from the catalog');
    }

    /**
     * @dataProvider forgedRelations
     */
    public function test_request_cannot_turn_a_column_item_into_a_relation(string $relation, string $column): void
    {
        $groups = $this->parse([
            [
                'source'      => ['order', 'status'],
                'filter_type' => 'relation',
                'operator'    => 'in',
                'value'       => ['completed'],
                'relation'    => $relation,
                'column'      => $column,
            ],
        ]);

        $item = $groups[0]['order'][0];

        $this->assertNotSame('relation', $item['filter_type'], 'filter_type must come from the catalog');
        $this->assertArrayNotHasKey('relation', $item);
        $this->assertArrayNotHasKey('column', $item);
    }

    /**
     * @dataProvider forgedRelations
     */
    public function test_item_that_is_not_in_the_catalog_is_dropped(string $relation, string $column): void
    {
        $groups = $this->parse([
            [
                'source'      => ['order', 'not_a_catalog_property'],
                'filter_type' => 'relation',
                'operator'    => 'contains',
                'value'       => '$',
                'relation'    => $relation,
                'column'      => $column,
            ],
            [
                'source'      => ['not_a_provider', 'status'],
                'filter_type' => 'relation',
                'operator'    => 'contains',
                'value'       => '$',
                'relation'    => $relation,
                'column'      => $column,
            ],
        ]);

        $this->assertSame([], $groups);
    }

    public function test_catalog_item_keeps_its_operator_and_value(): void
    {
        $groups = $this->parse([
            [
                'source'   => ['order', 'order_items'],
                'operator' => 'contains',
                'value'    => ['7', '9'],
            ],
        ]);

        $this->assertSame(
            [
                'property'    => 'order_items',
                'operator'    => 'contains',
                'value'       => ['7', '9'],
                'filter_type' => 'relation',
                'relation'    => 'order_items',
                'column'      => 'object_id',
            ],
            $groups[0]['order'][0]
        );
    }
}
