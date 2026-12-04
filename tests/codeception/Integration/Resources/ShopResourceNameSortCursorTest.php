<?php

namespace Tests\Integration\Resources;

use FluentCart\Api\Resource\ShopResource;
use FluentCart\App\App;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\WalksShopCursorPages;

/**
 * The name sort orders by the numeric prefix of the title first, so the
 * cursor must carry that key too — otherwise the next-page predicate and the
 * ORDER BY disagree and numeric-titled products never load (ticket #5194).
 */
class ShopResourceNameSortCursorTest extends DatabaseTestCase
{
    use WalksShopCursorPages;

    public function setUp(): void
    {
        parent::setUp();
        // Table resets truncate fct_* only, so product posts from earlier runs
        // survive without a details row and would land in these pages.
        $orphans = get_posts(['post_type' => 'fluent-products', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']);
        foreach ($orphans as $orphanId) {
            wp_delete_post($orphanId, true);
        }
        foreach (['10 Pack', '2 Pack', 'Apple', 'Banana', 'Cherry', 'Date'] as $title) {
            $this->shopProductIds[$title] = (int) (new ProductFactory())->create(['post_title' => $title, 'post_status' => 'publish'])->ID;
        }
    }

    public function tearDown(): void
    {
        App::request()->set('cursor', null);
        parent::tearDown();
    }

    public function nameSorts(): array
    {
        return [
            ['name-asc'],
            ['name-desc'],
        ];
    }

    /**
     * Every suite runs on MySQL. The cursor binds its key as text, and SQLite ranks an
     * untyped number below any text, so page 2 came back empty (A–Z) or repeated (Z–A).
     */
    public function test_the_sqlite_title_number_compares_with_a_text_cursor_value(): void
    {
        $method = new \ReflectionMethod(ShopResource::class, 'sqliteTitleNumberSql');
        $method->setAccessible(true);
        $sqlite = new \PDO('sqlite::memory:');

        $statement = $sqlite->prepare('SELECT ' . $method->invoke(null, "'5 Pack'") . ' > ?, ' . $method->invoke(null, "'-2 Pack'") . ' > ?');
        $statement->execute(['0', '99']);

        $this->assertSame(['1', '1'], array_map('strval', $statement->fetch(\PDO::FETCH_NUM)));
    }

    /**
     * @dataProvider nameSorts
     */
    public function test_name_sort_cursor_pages_cover_every_product_in_offset_order(string $sortBy): void
    {
        $expected = $this->shopTitlesInOrder($sortBy);
        $firstPage = ShopResource::get($this->shopCursorParams($sortBy))['products'];

        $walked = array_merge(
            array_map(function ($product) { return $product->post_title; }, $firstPage->items()),
            $this->walkShopCursorFrom($sortBy, $firstPage->nextCursor()->encode())
        );

        $this->assertCount(6, $expected, 'offset baseline lists every product');
        $this->assertSame($expected, $walked, "cursor pages under {$sortBy} must match the offset order with no gaps or repeats");
    }

    public function paginationModes(): array
    {
        return [
            ['simple'],
            ['cursor'],
        ];
    }

    /**
     * @dataProvider paginationModes
     */
    public function test_the_name_sort_key_stays_out_of_serialized_products(string $paginateUsing): void
    {
        $products = ShopResource::get(array_merge($this->shopCursorParams('name-asc'), ['paginate_using' => $paginateUsing]))['products'];

        $this->assertNotEmpty($products->items(), 'the name sort returns products');
        $this->assertArrayNotHasKey('sort_title_num', $products->items()[0]->toArray(), 'the cursor key stays out of the product payload');
    }

    public function test_an_old_format_name_cursor_continues_after_its_anchor(): void
    {
        $expected = $this->shopTitlesInOrder('name-asc');

        $walked = $this->walkShopCursorFrom('name-asc', $this->oldNameSortCursor($expected[1]));

        $this->assertSame($expected, array_merge(array_slice($expected, 0, 2), $walked), 'a deploy-time stale cursor continues the scroll with each product once');
    }

    public function test_an_old_format_cursor_on_the_request_only_continues_after_its_anchor(): void
    {
        $expected = $this->shopTitlesInOrder('name-asc');
        // The block template renders without a cursor param; the paginator reads the request's.
        App::request()->set('cursor', $this->oldNameSortCursor($expected[1]));

        $result = ShopResource::get($this->shopCursorParams('name-asc'));

        $this->assertSame(array_slice($expected, 2, 2), array_map(function ($product) { return $product->post_title; }, $result['products']->items()), 'the block shop continues a deploy-time cursor too');
        $this->assertFalse($result['cursor_restarted'], 'a continued cursor is not reported as restarted');
    }

    public function test_an_old_format_cursor_at_a_numbered_title_continues_after_it(): void
    {
        // The title's number (2) must be derived, or the next page would start over at the letters.
        $this->assertSame(['10 Pack'], $this->walkShopCursorFrom('name-asc', $this->oldNameSortCursor('2 Pack')), 'an old cursor resumes at the number the sort uses');
    }

    public function test_a_cursor_minted_under_another_sort_serves_the_first_page(): void
    {
        $staleCursor = ShopResource::get($this->shopCursorParams('date-newest'))['products']->nextCursor()->encode();
        $expected = $this->shopTitlesInOrder('name-asc');

        // Another sort's last product has no place in this order that skips what was shown.
        $this->assertSame(array_slice($expected, 0, 2), $this->shopPageTitlesFor('name-asc', $staleCursor), 'a cursor from another sort restarts this sort instead of a 500');
        // The caller must know, or it would append page 1 to its list.
        $this->assertTrue(ShopResource::get(array_merge($this->shopCursorParams('name-asc'), ['cursor' => $staleCursor]))['cursor_restarted'], 'the restart is reported');
    }

    public function test_a_stale_cursor_whose_anchor_was_unpublished_continues_from_its_place(): void
    {
        $before = $this->shopTitlesInOrder('name-asc');
        $cursor = $this->oldNameSortCursor($before[1]);
        wp_update_post(['ID' => $this->shopProductIds[$before[1]], 'post_status' => 'draft']);

        $this->assertSame(array_slice($before, 2), $this->walkShopCursorFrom('name-asc', $cursor), 'the scroll resumes where the hidden product sat, with no repeats');
    }

    public function test_a_stale_cursor_whose_anchor_was_deleted_continues_from_its_place(): void
    {
        $before = $this->shopTitlesInOrder('name-asc');
        $cursor = $this->oldNameSortCursor($before[1]);
        wp_delete_post($this->shopProductIds[$before[1]], true);

        $this->assertSame(array_slice($before, 2), $this->walkShopCursorFrom('name-asc', $cursor), 'the scroll resumes where the deleted product sat, with no repeats');
    }

    public function test_a_stale_cursor_whose_anchor_was_renamed_continues_from_its_old_place(): void
    {
        $cursor = $this->oldNameSortCursor('Banana');
        wp_update_post(['ID' => $this->shopProductIds['Banana'], 'post_title' => 'Zed']);

        // The shopper saw it as Banana; resuming at its new title would skip Cherry and Date.
        $this->assertSame(['Cherry', 'Date', 'Zed', '2 Pack', '10 Pack'], $this->walkShopCursorFrom('name-asc', $cursor), 'the scroll resumes from the title the cursor holds');
    }
}
