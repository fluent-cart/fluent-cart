<?php

namespace Tests\Functional\Rest\Settings;

use FluentCart\Api\StoreSettings;
use PHPUnit\Framework\Assert;
use Tests\Support\FunctionalTester;

class ConfirmationSettingsCest
{
    /**
     * "Saving confirmation settings without a confirmation page keeps the store receipt page."
     */
    public function savingConfirmationSettingsWithoutPageKeepsReceiptPage(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $pageId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Receipt']);
        (new StoreSettings())->set('receipt_page_id', $pageId);

        [$status, $body] = $I->post('/fluent-cart/v2/settings/confirmation', [
            'settings' => ['message_to_show' => 'Thank you'],
        ]);

        Assert::assertSame(200, $status, 'Saving confirmation settings must succeed. Body: ' . wp_json_encode($body));
        $stored = get_option('fluent_cart_store_settings', []);
        Assert::assertEquals($pageId, $stored['receipt_page_id'] ?? null, 'A request without confirmation_page_id must not clear the receipt page');
    }

    /**
     * "Saving confirmation settings with a confirmation page changes the store receipt page."
     */
    public function savingConfirmationSettingsWithPageChangesReceiptPage(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $oldPageId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Old receipt']);
        $newPageId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'New receipt']);
        (new StoreSettings())->set('receipt_page_id', $oldPageId);

        [$status, $body] = $I->post('/fluent-cart/v2/settings/confirmation', [
            'settings' => ['confirmation_page_id' => $newPageId],
        ]);

        Assert::assertSame(200, $status, 'Saving confirmation settings must succeed. Body: ' . wp_json_encode($body));
        $stored = get_option('fluent_cart_store_settings', []);
        Assert::assertEquals($newPageId, $stored['receipt_page_id'] ?? null, 'The receipt page must change to the page in the request. Body: ' . wp_json_encode($body));
    }

    /**
     * "Saving confirmation settings keeps the saved settings that the request leaves out."
     */
    public function savingConfirmationSettingsKeepsSettingsLeftOut(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $pageId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Receipt']);

        $I->post('/fluent-cart/v2/settings/confirmation', [
            'settings' => ['confirmation_type' => 'custom_page', 'message_to_show' => 'Thank you'],
        ]);
        [$status, $body] = $I->post('/fluent-cart/v2/settings/confirmation', [
            'settings' => ['confirmation_page_id' => $pageId],
        ]);

        Assert::assertSame(200, $status, 'Saving confirmation settings must succeed. Body: ' . wp_json_encode($body));
        $saved = fluent_cart_get_option('fluent_cart_confirmation_settings', [], false);
        Assert::assertSame('Thank you', $saved['message_to_show'] ?? null, 'A setting left out of the request must keep its saved value');
        Assert::assertSame('custom_page', $saved['confirmation_type'] ?? null, 'A setting left out of the request must keep its saved value');
    }

    /**
     * "Saving confirmation settings without a settings object is rejected."
     */
    public function savingConfirmationSettingsWithoutSettingsIsRejected(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();

        [$status, $body] = $I->post('/fluent-cart/v2/settings/confirmation', []);

        Assert::assertSame(422, $status, 'A request without settings must get a validation error. Body: ' . wp_json_encode($body));
    }
}
