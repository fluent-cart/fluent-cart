<?php

namespace Tests\Integration\Services;

use FluentCart\App\App;
use FluentCart\App\Services\Email\EmailPreviewService;
use FluentCart\App\Services\Payments\SubscriptionHelper;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;

/**
 * Board 24148 / 23924: subscription emails show the billing interval as a
 * translatable label, not the stored slug such as "monthly".
 */
class SubscriptionEmailIntervalLabelTest extends DatabaseTestCase
{
    /** @var callable */
    private $translator;

    public function setUp(): void
    {
        parent::setUp();

        // Stands in for a German translation file.
        $this->translator = function ($translation, $text, $domain) {
            return ($domain === 'fluent-cart' && $text === 'Monthly') ? 'Monatlich' : $translation;
        };
        add_filter('gettext', $this->translator, 10, 3);
    }

    public function tearDown(): void
    {
        remove_filter('gettext', $this->translator, 10);
        parent::tearDown();
    }

    public static function emailViews(): array
    {
        return [
            'renewal summary'          => ['emails.parts.subscription_item'],
            'canceled, customer'       => ['emails.subscription.canceled.customer'],
            'canceled, admin'          => ['emails.subscription.canceled.admin'],
            'renewal reminder, customer' => ['emails.subscription.reminder.customer'],
            'renewal reminder, admin'  => ['emails.subscription.reminder.admin'],
            'trial ending, customer'   => ['emails.subscription.trial_end.customer'],
            'trial ending, admin'      => ['emails.subscription.trial_end.admin'],
        ];
    }

    /** @dataProvider emailViews */
    public function test_interval_is_translated(string $view): void
    {
        $html = $this->render($view, $this->makeSubscriptionData());

        $this->assertStringContainsString('(Monatlich)', $html);
        $this->assertStringNotContainsString('(monthly)', $html);
    }

    public function test_every_two_weeks_schedule_is_not_called_weekly(): void
    {
        $data = $this->makeSubscriptionData([
            'billing_interval' => 'weekly',
            'config'           => ['billing_schedule' => ['period' => 'week', 'interval' => 2]],
        ]);

        $html = $this->render('emails.subscription.canceled.customer', $data);

        $this->assertStringContainsString('(per 2 weeks)', $html);
    }

    public function test_unknown_or_empty_interval_is_left_as_is(): void
    {
        $this->assertSame('every_fortnight', SubscriptionHelper::getIntervalLabel((object) ['billing_interval' => 'every_fortnight']));
        $this->assertSame('', SubscriptionHelper::getIntervalLabel((object) ['billing_interval' => '']));
    }

    public static function previewTemplates(): array
    {
        return [
            'renewal, customer'          => ['subscription.renewal.customer'],
            'canceled, customer'         => ['subscription.canceled.customer'],
            'canceled, admin'            => ['subscription.canceled.admin'],
            'renewal reminder, customer' => ['subscription.reminder.customer'],
            'renewal reminder, admin'    => ['subscription.reminder.admin'],
            'trial ending, customer'     => ['subscription.trial_end.customer'],
            'trial ending, admin'        => ['subscription.trial_end.admin'],
        ];
    }

    /**
     * The admin preview passes a stand-in object, not a Subscription model.
     *
     * @dataProvider previewTemplates
     */
    public function test_admin_preview_still_renders(string $template): void
    {
        $data = (new EmailPreviewService())->getPreviewData($template);

        $html = $this->render('emails.' . $template, $data);

        $this->assertStringContainsString('(Yearly)', $html);
    }

    private function render(string $view, array $data): string
    {
        return (string) App::make('view')->make($view, $data);
    }

    private function makeSubscriptionData(array $subscriptionOverrides = []): array
    {
        $customer = (new CustomerFactory())->create();
        $product = (new ProductFactory())
            ->withVariantAttributes(['payment_type' => 'subscription'])
            ->create();
        $order = (new OrderFactory())->create([
            'customer_id' => $customer->id,
            'type'        => 'subscription',
        ]);
        $transaction = (new OrderTransactionFactory())->create($order->id);

        $subscription = (new SubscriptionFactory())->create(array_merge([
            'customer_id'     => $customer->id,
            'parent_order_id' => $order->id,
            'product_id'      => $product->ID,
            'variation_id'    => $product->variants->first()->id,
        ], $subscriptionOverrides));

        return [
            'subscription' => $subscription,
            'order'        => $order,
            'transaction'  => $transaction,
            'reason'       => '',
        ];
    }
}
