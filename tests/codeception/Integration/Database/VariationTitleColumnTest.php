<?php

namespace Tests\Integration\Database;

use FluentCart\App\Models\ProductVariation;
use FluentCart\Database\DBMigrator;
use FluentCart\Database\Migrations\ProductVariationMigrator;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * The product title limit is 255 and a simple product copies its title into
 * its variation. A column shorter than the limit fails that insert in strict
 * SQL mode, or silently cuts the title in permissive mode.
 */
class VariationTitleColumnTest extends DatabaseTestCase
{
    const OPTION = '_fluent_cart_variation_title_widened';

    private int $administratorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administratorId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->administratorId);
    }

    protected function tearDown(): void
    {
        // DDL commits outside the test transaction; put the column back for later tests
        if ($this->columnType() !== 'varchar(255)') {
            $this->setColumnType('VARCHAR(255)');
        }
        update_option(self::OPTION, 'yes', true);
        wp_set_current_user(0);
        wp_delete_user($this->administratorId);
        parent::tearDown();
    }

    private function columnType(): string
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SHOW COLUMNS FROM %i LIKE %s',
            $this->fullTableName('fct_product_variations'),
            'variation_title'
        ));

        return strtolower((string) $row->Type);
    }

    private function setColumnType(string $type): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query($wpdb->prepare("ALTER TABLE %i MODIFY COLUMN `variation_title` {$type} NOT NULL", $this->fullTableName('fct_product_variations')));
    }

    public function test_a_variation_keeps_a_255_character_title(): void
    {
        $title = str_repeat('a', 255);
        $product = (new ProductFactory())
            ->withVariantAttributes(['variation_title' => $title])
            ->create(['post_title' => $title]);

        $variation = ProductVariation::query()->where('post_id', $product->ID)->first();

        $this->assertSame($title, $variation->variation_title);
    }

    public function test_the_upgrade_widens_a_192_character_column(): void
    {
        $this->setColumnType('VARCHAR(192)');
        delete_option(self::OPTION);

        DBMigrator::maybeMigrateDBChanges();

        $this->assertSame('varchar(255)', $this->columnType());
        $this->assertSame('yes', get_option(self::OPTION));
    }

    public function test_a_failed_widen_keeps_the_upgrade_pending_for_retry(): void
    {
        $this->setColumnType('VARCHAR(192)');
        delete_option(self::OPTION);
        $table = $this->fullTableName('fct_product_variations');
        // The ALTER does nothing: a lock timeout or a killed request
        $fail = function ($query) use ($table) {
            if (stripos($query, 'ALTER TABLE') === 0 && strpos($query, $table) !== false) {
                return 'SELECT 1';
            }
            return $query;
        };

        add_filter('query', $fail);
        try {
            DBMigrator::maybeMigrateDBChanges();
        } finally {
            remove_filter('query', $fail);
        }
        $this->assertFalse(get_option(self::OPTION), 'a failed widen is not recorded as done');

        DBMigrator::maybeMigrateDBChanges();
        $this->assertSame('varchar(255)', $this->columnType(), 'the next request retries it');
    }

    public function test_a_column_already_wider_than_255_is_kept(): void
    {
        $this->setColumnType('VARCHAR(300)');
        delete_option(self::OPTION);

        DBMigrator::maybeMigrateDBChanges();

        $this->assertSame('varchar(300)', $this->columnType());
        $this->assertSame('yes', get_option(self::OPTION), 'otherwise it retries on every request');
    }

    public function test_a_shopper_request_does_not_alter_the_table(): void
    {
        $this->setColumnType('VARCHAR(192)');
        delete_option(self::OPTION);
        wp_set_current_user(0);

        DBMigrator::maybeMigrateDBChanges();

        $this->assertSame('varchar(192)', $this->columnType());
        $this->assertFalse(get_option(self::OPTION), 'left pending for the next admin request');
    }

    public function test_the_accepted_title_length_follows_the_column(): void
    {
        $this->setColumnType('VARCHAR(192)');
        delete_option(self::OPTION);
        $this->assertSame('maxLength:192,characters', ProductVariationMigrator::titleLengthRule(), 'no title the column cannot hold');

        DBMigrator::maybeMigrateDBChanges();

        $this->assertSame('maxLength:255,characters', ProductVariationMigrator::titleLengthRule());
    }
}
