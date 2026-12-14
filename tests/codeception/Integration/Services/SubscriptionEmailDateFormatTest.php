<?php

namespace Tests\Integration\Services;

use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Services\Translations\TransStrings;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Traits\BuildsSubscriptions;

/**
 * Board 23279: the billing-period-skipped and upcoming-charge emails print their
 * date through the store's date formatter, so the admin's date format and
 * timezone settings decide the text, like in every other subscription email.
 */
class SubscriptionEmailDateFormatTest extends DatabaseTestCase
{
    use BuildsSubscriptions;

    private $originalLocale;

    private $originalDateFormat;

    private $originalTimezone;

    private $originalStoreSettings;

    public function setUp(): void
    {
        parent::setUp();

        // Stands in for a Dutch language pack: March is "maart" ("mrt" short).
        global $wp_locale;
        $this->originalLocale = $wp_locale;
        $wp_locale = clone $wp_locale;
        $wp_locale->month['03'] = 'maart';
        $wp_locale->month_abbrev['maart'] = 'mrt';

        $this->originalDateFormat = get_option('date_format');
        $this->originalTimezone = get_option('timezone_string');
        $this->originalStoreSettings = get_option('fluent_cart_store_settings', []);
    }

    public function tearDown(): void
    {
        $GLOBALS['wp_locale'] = $this->originalLocale;
        update_option('date_format', $this->originalDateFormat);
        update_option('timezone_string', $this->originalTimezone);
        update_option('fluent_cart_store_settings', $this->originalStoreSettings);
        StoreSettings::clearCache();
        TransStrings::dateTimeStrings(true);

        parent::tearDown();
    }

    /**
     * Every case uses 2026-03-05 20:00 UTC, which is already 6 March in Dhaka.
     * Columns: view, date format source, timezone source, checkout timezone of
     * the first order, WordPress site timezone, expected date text.
     */
    public static function emailDates(): array
    {
        $skipped = 'emails.subscription.period_skipped.customer';
        $upcoming = 'emails.subscription.upcoming_charge.customer';

        return [
            'skipped, month in the site language'       => [$skipped, 'wordpress', 'fluent_cart', '', 'UTC', '5 maart 2026'],
            'upcoming, month in the site language'      => [$upcoming, 'wordpress', 'fluent_cart', '', 'UTC', '5 maart 2026'],
            'skipped, store date format'                => [$skipped, 'fluent_cart', 'fluent_cart', '', 'UTC', 'mrt 5, 2026'],
            'upcoming, store date format'               => [$upcoming, 'fluent_cart', 'fluent_cart', '', 'UTC', 'mrt 5, 2026'],
            'skipped, checkout timezone'                => [$skipped, 'wordpress', 'fluent_cart', 'Asia/Dhaka', 'UTC', '6 maart 2026'],
            'upcoming, checkout timezone of first order' => [$upcoming, 'wordpress', 'fluent_cart', 'Asia/Dhaka', 'UTC', '6 maart 2026'],
            'skipped, WordPress timezone'               => [$skipped, 'wordpress', 'wordpress', 'Pacific/Honolulu', 'Asia/Dhaka', '6 maart 2026'],
            'upcoming, WordPress timezone'              => [$upcoming, 'wordpress', 'wordpress', 'Pacific/Honolulu', 'Asia/Dhaka', '6 maart 2026'],
        ];
    }

    /** @dataProvider emailDates */
    public function test_the_email_date_follows_the_admin_date_settings(
        string $view,
        string $formatSource,
        string $timezoneSource,
        string $checkoutTimezone,
        string $siteTimezone,
        string $expected
    ): void {
        $settings = is_array($this->originalStoreSettings) ? $this->originalStoreSettings : [];
        $settings['date_time_format_source'] = $formatSource;
        $settings['timezone_source'] = $timezoneSource;
        update_option('date_format', 'j F Y');
        update_option('timezone_string', $siteTimezone);
        update_option('fluent_cart_store_settings', $settings);
        StoreSettings::clearCache();
        TransStrings::dateTimeStrings(true);

        $dueAt = '2026-03-05 20:00:00';
        [$customer, , $firstOrder, $subscription] = $this->buildSubscriptionChain(
            ['next_billing_date' => $dueAt],
            [],
            ['type' => 'subscription', 'config' => ['user_tz' => $checkoutTimezone]]
        );
        // A renewal order never stores the checkout timezone.
        $renewalOrder = (new OrderFactory())->create([
            'customer_id' => $customer->id,
            'type'        => 'renewal',
            'parent_id'   => $firstOrder->id,
        ]);
        $renewalOrder->updateMeta('due_date', $dueAt);

        $html = (string) App::make('view')->make($view, [
            'subscription' => $subscription,
            'order'        => strpos($view, 'upcoming_charge') !== false ? $renewalOrder : $firstOrder,
        ]);

        $this->assertStringContainsString('<strong>' . $expected . '</strong>', $html);
    }
}
