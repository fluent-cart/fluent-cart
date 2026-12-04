<?php

namespace Tests\Support\Traits;

use FluentCart\Api\Resource\ShopResource;
use FluentCart\App\App;
use FluentCart\Framework\Pagination\Cursor;

trait WalksShopCursorPages
{
    // Product IDs by title, filled by the test's setUp().
    protected $shopProductIds = [];

    protected function shopCursorParams(string $sortBy): array
    {
        return [
            'select'          => '*',
            'selected_status' => true,
            'status'          => ['post_status' => ['column' => 'post_status', 'operator' => 'in', 'value' => ['publish']]],
            'filters'         => ['sort_by' => $sortBy],
            'per_page'        => 2,
            'paginate_using'  => 'cursor',
        ];
    }

    protected function shopTitlesInOrder(string $sortBy): array
    {
        $titles = [];
        foreach (ShopResource::get(array_merge($this->shopCursorParams($sortBy), ['paginate_using' => 'simple', 'per_page' => 100]))['products']->items() as $product) {
            $titles[] = $product->post_title;
        }
        return $titles;
    }

    // Every title served from $cursor to the end.
    protected function walkShopCursorFrom(string $sortBy, string $cursor): array
    {
        // The web request carries the cursor too, and a null cursor is re-read from it.
        App::request()->set('cursor', $cursor);
        $titles = [];
        $pages = 0;
        do {
            $page = ShopResource::get(array_merge($this->shopCursorParams($sortBy), ['cursor' => $cursor]))['products'];
            foreach ($page->items() as $product) {
                $titles[] = $product->post_title;
            }
            $next = $page->nextCursor();
            $cursor = $next ? $next->encode() : null;
            $pages++;
        } while ($cursor && $pages < 10);
        return $titles;
    }

    // The titles of one replayed page, with the cursor also on the web request.
    protected function shopPageTitlesFor(string $sortBy, string $cursor): array
    {
        App::request()->set('cursor', $cursor);
        $page = ShopResource::get(array_merge($this->shopCursorParams($sortBy), ['cursor' => $cursor]))['products'];
        return array_map(function ($product) {
            return $product->post_title;
        }, $page->items());
    }

    // The name-sort cursor shape before sort_title_num joined it, as open tabs still hold it.
    protected function oldNameSortCursor(string $title): string
    {
        return (new Cursor(['posts.post_title' => $title, 'posts.ID' => $this->shopProductIds[$title]]))->encode();
    }
}
