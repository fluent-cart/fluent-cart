<?php

namespace Tests\Functional\Frontend\Customer;

use FluentCart\App\Helpers\Status;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\ProductDownloadFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\FunctionalTester;

/**
 * Route: GET /fluent-cart/v2/customer-profile/downloads
 * Controller: CustomerProfileController::getDownloads
 *
 * The Downloads search box sends `search`. The server matches it against the
 * file name over all of the customer's files, before it cuts them into pages.
 */
class CustomerDownloadListSearchCest
{
    public function searchListsOnlyTheCustomersMatchingFilesIgnoringCase(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);
        $other = (new CustomerFactory())->create(['email' => 'other-downloads-search@example.test']);

        $product = (new ProductFactory())->create(['post_title' => 'Downloads Search Mine']);
        $order = (new OrderFactory())->create(['customer_id' => $mine->id, 'payment_status' => Status::PAYMENT_PAID]);
        (new OrderItemFactory())->create((int) $order->id, ['post_id' => $product->ID]);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Invoice March.pdf']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Manual.pdf']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'invoice-april.html']);

        $othersProduct = (new ProductFactory())->create(['post_title' => 'Downloads Search Other']);
        $othersOrder = (new OrderFactory())->create(['customer_id' => $other->id, 'payment_status' => Status::PAYMENT_PAID]);
        (new OrderItemFactory())->create((int) $othersOrder->id, ['post_id' => $othersProduct->ID]);
        (new ProductDownloadFactory())->create((int) $othersProduct->ID, ['title' => 'Invoice Other.pdf']);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['search' => 'INVOICE']);

        Assert::assertSame(200, $status, 'download list must return 200. Body: ' . wp_json_encode($body));
        $titles = array_column((array) ($body['downloads']['data'] ?? []), 'title');
        Assert::assertSame(['Invoice March.pdf', 'invoice-april.html'], $titles, 'the search must match the file name and ignore case');
        Assert::assertNotContains('Invoice Other.pdf', $titles, 'another customer\'s file must never show');
        Assert::assertSame(2, (int) ($body['downloads']['total'] ?? -1), 'total must count only the matching files');
    }

    public function searchFindsAFileThatIsOnALaterPage(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $product = (new ProductFactory())->create(['post_title' => 'Downloads Search Pages']);
        $order = (new OrderFactory())->create(['customer_id' => $mine->id, 'payment_status' => Status::PAYMENT_PAID]);
        (new OrderItemFactory())->create((int) $order->id, ['post_id' => $product->ID]);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'First.zip']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Second.zip']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Handbook.pdf']);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['per_page' => 2, 'page' => 1]);
        Assert::assertSame(200, $status, 'download list must return 200. Body: ' . wp_json_encode($body));
        Assert::assertNotContains('Handbook.pdf', array_column((array) $body['downloads']['data'], 'title'), 'without a search the file must be on page 2');

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['per_page' => 2, 'page' => 1, 'search' => 'handbook']);
        Assert::assertSame(200, $status, 'searched download list must return 200. Body: ' . wp_json_encode($body));
        Assert::assertSame(['Handbook.pdf'], array_column((array) $body['downloads']['data'], 'title'), 'the search must find a file from a later page');
        Assert::assertSame(1, (int) $body['downloads']['total'], 'total must count the match, not every file');
        Assert::assertSame(1, (int) $body['downloads']['last_page'], 'the pager must fit the search results');
    }

    public function aZeroOrAccentedSearchFiltersLikeAnyOtherText(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $product = (new ProductFactory())->create(['post_title' => 'Downloads Search Zero']);
        $order = (new OrderFactory())->create(['customer_id' => $mine->id, 'payment_status' => Status::PAYMENT_PAID]);
        (new OrderItemFactory())->create((int) $order->id, ['post_id' => $product->ID]);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Report 2020.pdf']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'ÉTÉ Guide.pdf']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Plain.zip']);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['search' => '0']);
        Assert::assertSame(200, $status, "search='0' must return 200. Body: " . wp_json_encode($body));
        Assert::assertSame(['Report 2020.pdf'], array_column((array) $body['downloads']['data'], 'title'), "search='0' must filter, not list every file");

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['search' => 'été']);
        Assert::assertSame(200, $status, "search='été' must return 200. Body: " . wp_json_encode($body));
        Assert::assertSame(['ÉTÉ Guide.pdf'], array_column((array) $body['downloads']['data'], 'title'), 'an accented search must ignore case');
    }

    public function anEmptySearchListsEveryFileAndNoMatchListsNone(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $product = (new ProductFactory())->create(['post_title' => 'Downloads Search Empty']);
        $order = (new OrderFactory())->create(['customer_id' => $mine->id, 'payment_status' => Status::PAYMENT_PAID]);
        (new OrderItemFactory())->create((int) $order->id, ['post_id' => $product->ID]);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Alpha.zip']);
        (new ProductDownloadFactory())->create((int) $product->ID, ['title' => 'Beta.zip']);

        foreach (['', '   '] as $value) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['search' => $value]);
            Assert::assertSame(200, $status, "search='{$value}' must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(2, (int) ($body['downloads']['total'] ?? -1), "search='{$value}' must list every file");
        }

        foreach (['gamma', "%' OR 1=1 --"] as $value) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/downloads', ['search' => $value]);
            Assert::assertSame(200, $status, "search={$value} must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame([], (array) $body['downloads']['data'], "search={$value} must list no file");
            Assert::assertSame(0, (int) $body['downloads']['total'], "search={$value} must count no file");
        }
    }
}
