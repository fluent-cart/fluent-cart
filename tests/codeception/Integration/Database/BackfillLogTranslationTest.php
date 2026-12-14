<?php

namespace Tests\Integration\Database;

use FluentCart\App\Models\Activity;
use FluentCart\Database\DataBackfills;
use Tests\Support\DatabaseTestCase;

/**
 * Backfill titles and log entries are stored as rendered text, so they must be
 * translated when written (card 24025).
 */
class BackfillLogTranslationTest extends DatabaseTestCase
{
    private const SLUG = 'refund_totals_repair';

    private array $german = [
        'Refund Totals Repair'        => 'Erstattungssummen-Reparatur',
        '%1$s completed'              => '%1$s abgeschlossen',
        'Data backfill has no runner' => 'Datenbereinigung ohne Ausführung',
        'Backfill "%1$s" is registered but has no runner. Marked completed to unblock the queue.'
            => 'Datenbereinigung "%1$s" ist registriert, hat aber keine Ausführung. Sie wurde als erledigt markiert.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetBackfillState();
        add_filter('gettext', [$this, 'translate'], 10, 3);
    }

    protected function tearDown(): void
    {
        remove_filter('gettext', [$this, 'translate'], 10);
        $this->resetBackfillState();
        parent::tearDown();
    }

    public function translate($translation, $text, $domain)
    {
        if ($domain === 'fluent-cart' && isset($this->german[$text])) {
            return $this->german[$text];
        }

        return $translation;
    }

    public function test_completed_log_uses_the_translated_backfill_title(): void
    {
        $this->callPrivate('markCompleted', self::SLUG);

        $log = $this->latestLog();

        $this->assertSame('Erstattungssummen-Reparatur abgeschlossen', $log->title);
    }

    public function test_no_runner_log_title_and_message_are_translated(): void
    {
        $this->callPrivate('runBackfill', 'no_such_backfill');

        $log = $this->latestLog();

        $this->assertSame('Datenbereinigung ohne Ausführung', $log->title);
        $this->assertSame(
            'Datenbereinigung "no_such_backfill" ist registriert, hat aber keine Ausführung. Sie wurde als erledigt markiert.',
            $log->content
        );
    }

    private function latestLog(): Activity
    {
        $log = Activity::query()->orderBy('id', 'DESC')->first();
        $this->assertNotNull($log);

        return $log;
    }

    private function callPrivate(string $method, string $slug): void
    {
        $reflection = new \ReflectionMethod(DataBackfills::class, $method);
        $reflection->setAccessible(true);
        $reflection->invoke(null, $slug);
    }

    private function resetBackfillState(): void
    {
        $option = (array) fluent_cart_get_option('_db_migrations', [], false);
        unset($option['backfills'][self::SLUG]);
        fluent_cart_update_option('_db_migrations', $option);
    }
}
