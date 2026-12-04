<?php

declare(strict_types=1);

namespace TMQ\Tests\Functional;

use TotalMailQueue\Admin\Tables\LogTable;
use TotalMailQueue\Admin\Tables\SourcesTable;

/**
 * The list tables give a long value a place to break, so a narrow column
 * wraps it between words instead of one letter at a time.
 *
 * @covers \TotalMailQueue\Admin\Tables\LogTable
 * @covers \TotalMailQueue\Admin\Tables\SourcesTable
 */
final class ListCellBreaksTest extends FunctionalTestCase {

    protected function setUp(): void {
        parent::setUp();
        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
    }

    public function test_a_recipient_breaks_before_its_at_sign(): void {
        $table = new LogTable( LogTable::MODE_LOG, array( 'plural' => 'tmq_items' ) );

        $cell = $table->column_default( array( 'recipient' => (string) wp_json_encode( array( 'ana.ribeiro@example.com', 'b<x>@example.org' ) ) ), 'recipient' );

        self::assertSame( 'ana.ribeiro<wbr>@example.com, b&lt;x&gt;<wbr>@example.org', $cell );
    }

    public function test_a_log_source_key_breaks_after_its_colon_and_underscores(): void {
        $table = new LogTable( LogTable::MODE_LOG, array( 'plural' => 'tmq_items' ) );

        $cell = $table->column_default( array( 'source_key' => 'wp_core:comment_moderation' ), 'source_key' );

        self::assertStringContainsString( '<code>wp_<wbr>core:<wbr>comment_<wbr>moderation</code>', $cell );
    }

    public function test_a_sources_key_breaks_the_same_way_and_stays_escaped(): void {
        $table = new SourcesTable();

        $cell = $table->column_default( array( 'source_key' => 'plugin:a<b>_c' ), 'source_key' );

        self::assertSame( '<code>plugin:<wbr>a&lt;b&gt;_<wbr>c</code>', $cell );
    }
}
