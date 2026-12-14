<?php

declare(strict_types=1);

namespace TMQ\Tests\Functional;

use TotalMailQueue\Cron\BatchProcessor;
use TotalMailQueue\Cron\CronLock;
use TotalMailQueue\Queue\QueueRepository;

/**
 * Two batches at the same moment (#258): the built-in scheduler and a server
 * cron firing together. Each test plays the other process's write at the
 * exact point it would land, through the `query` filter, which runs just
 * before a statement reaches the database.
 *
 * @covers \TotalMailQueue\Cron\CronLock
 * @covers \TotalMailQueue\Cron\BatchProcessor
 * @covers \TotalMailQueue\Queue\QueueRepository
 */
final class ConcurrentBatchTest extends FunctionalTestCase {

    protected function setUp(): void {
        parent::setUp();
        reset_phpmailer_instance();
        CronLock::reset();
        delete_option( CronLock::OPTION );
        $this->setPluginOptions( array( 'enabled' => '1', 'queue_amount' => 5 ) );
    }

    protected function tearDown(): void {
        remove_all_filters( 'query' );
        remove_all_actions( 'phpmailer_init' );
        CronLock::reset();
        delete_option( CronLock::OPTION );
        parent::tearDown();
    }

    /**
     * Run `$other` once, right before the first statement that writes the
     * lock row.
     */
    private function beforeLockWrite( callable $other ): void {
        $done = false;
        add_filter(
            'query',
            static function ( string $sql ) use ( &$done, $other ): string {
                if ( ! $done && false !== strpos( $sql, CronLock::OPTION ) && 1 === preg_match( '/^\s*(INSERT|UPDATE|REPLACE)/i', $sql ) ) {
                    $done = true;
                    $other();
                }
                return $sql;
            }
        );
    }

    private function storeLock( string $value ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", CronLock::OPTION, $value ) );
    }

    private function storedLock(): string {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CronLock::OPTION ) );
    }

    private function claimedUntil( int $id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT claimed_until FROM `{$this->queueTable()}` WHERE id = %d", $id ) );
    }

    public function test_a_lock_taken_between_our_read_and_our_write_is_not_ours(): void {
        $other = 'other|' . ( time() + 600 );
        $this->beforeLockWrite( fn() => $this->storeLock( $other ) );

        self::assertFalse( CronLock::acquire( 300 ), 'Two claimers that both read a free lock cannot both win it.' );
        self::assertSame( $other, $this->storedLock() );
    }

    public function test_an_expired_lock_taken_over_by_another_process_first_is_not_ours(): void {
        $this->storeLock( 'old|' . ( time() - 10 ) );
        $other = 'other|' . ( time() + 600 );
        $this->beforeLockWrite( fn() => $this->storeLock( $other ) );

        self::assertFalse( CronLock::acquire( 300 ), 'Two claimers that both read the same expired lock cannot both take it over.' );
        self::assertSame( $other, $this->storedLock() );
    }

    public function test_a_free_lock_and_an_expired_one_are_taken(): void {
        self::assertTrue( CronLock::acquire( 300 ) );
        self::assertStringStartsWith( 'tmq', $this->storedLock() );
        self::assertSame( $this->storedLock(), get_option( CronLock::OPTION ), 'The options cache agrees with the row.' );
        CronLock::release();
        self::assertSame( '', $this->storedLock() );

        $this->storeLock( 'old|' . ( time() - 10 ) );
        self::assertTrue( CronLock::acquire( 300 ) );
        CronLock::release();

        $this->storeLock( 'garbage' );
        self::assertTrue( CronLock::acquire( 300 ), 'A malformed value is no holder.' );
    }

    public function test_a_row_another_batch_is_sending_is_skipped(): void {
        $id = $this->insertQueueItem();
        global $wpdb;
        $wpdb->update( $this->queueTable(), array( 'claimed_until' => time() + 600 ), array( 'id' => $id ) );

        BatchProcessor::run();

        self::assertSame( '', tests_retrieve_phpmailer_instance()->get_sent()->to[0][0] ?? '' );
        self::assertSame( 'queue', QueueRepository::statusFor( $id ) );
    }

    public function test_a_row_is_claimed_while_it_sends_and_released_after(): void {
        $id    = $this->insertQueueItem();
        $other = null;
        add_action(
            'phpmailer_init',
            static function () use ( $id, &$other ): void {
                $other = QueueRepository::claim( $id, time() + 600, time() );
            }
        );

        BatchProcessor::run();

        self::assertFalse( $other, 'A second batch cannot claim the row this one is sending.' );
        self::assertSame( 'sent', QueueRepository::statusFor( $id ) );
        self::assertSame( 0, $this->claimedUntil( $id ) );
    }

    public function test_a_row_left_by_a_dead_batch_is_sent_once_its_claim_lapses(): void {
        $id = $this->insertQueueItem();
        global $wpdb;
        $wpdb->update( $this->queueTable(), array( 'claimed_until' => time() - 1 ), array( 'id' => $id ) );

        BatchProcessor::run();

        self::assertSame( 'sent', QueueRepository::statusFor( $id ) );
    }

    public function test_a_sent_row_cannot_be_claimed(): void {
        $id = $this->insertQueueItem( array( 'status' => 'sent' ) );

        self::assertFalse( QueueRepository::claim( $id, time() + 600, time() ) );
    }

    public function test_a_failed_send_releases_the_claim_for_the_next_batch(): void {
        $id                   = $this->insertQueueItem();
        $GLOBALS['phpmailer'] = new class() extends \MockPHPMailer {
            public function send() {
                return false;
            }
        };

        BatchProcessor::run();

        self::assertNotSame( 'sent', QueueRepository::statusFor( $id ) );
        self::assertSame( 0, $this->claimedUntil( $id ) );
    }
}
