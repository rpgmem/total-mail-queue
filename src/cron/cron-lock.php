<?php
/**
 * Cross-process queue lock with a real, self-expiring TTL.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TotalMailQueue\Cron;

/**
 * Serializes the cron batch across processes using a timestamped option.
 *
 * Two cron processes can fire concurrently (the built-in scheduler plus an
 * external server cron / uptime probe). The previous implementation used a
 * MySQL `GET_LOCK()`, which is bound to the database connection: it releases
 * automatically when a process *dies*, but a process that merely *hangs*
 * mid-batch — e.g. blocked on a slow SMTP socket — keeps the connection, and
 * therefore the lock, indefinitely. The whole queue then freezes until that
 * process is killed.
 *
 * This version stores `<token>|<expires>` in an option instead, so the lock
 * carries a wall-clock deadline:
 *
 * - {@see acquire()} claims it in one statement: an `INSERT` that the unique
 *   option name refuses when the lock exists, or an `UPDATE` that matches
 *   only the expired value it read. Exactly one of two simultaneous claimers
 *   changes the row, so only one proceeds (#258). Writing and then reading the
 *   value back did not serialise them: a claimer that read before the first
 *   one wrote could still write and read its own token after it.
 * - {@see keepalive()} is called once per drained row: it extends the
 *   deadline while the batch is making progress, and reports the lock lost
 *   when a newer batch has taken over. A hung send stops calling it, so the
 *   deadline lapses and the next cron run reclaims the lock — the queue
 *   recovers on its own after at most `cron_lock_ttl` seconds.
 * - {@see release()} clears it on clean finish (and via a shutdown hook on
 *   fatal), but only when the token still matches, so a process that already
 *   lost the lock never deletes the new holder's claim.
 */
final class CronLock {

	/**
	 * Option name holding the `<token>|<expires>` lock value.
	 */
	public const OPTION = 'wp_tmq_cron_lock';

	/**
	 * Hard floor for the lock TTL (seconds). Enforced even if the user sets a
	 * shorter `cron_lock_ttl`, so the lock can't expire before a realistic
	 * batch makes any progress.
	 */
	private const MIN_TTL = 30;

	/**
	 * Our claim token for the current process, or '' when we hold no lock.
	 *
	 * @var string
	 */
	private static string $token = '';

	/**
	 * Wall-clock deadline (unix) of our current claim — cached so the per-row
	 * {@see keepalive()} can short-circuit without a query while the window is
	 * still comfortably valid.
	 *
	 * @var int
	 */
	private static int $expires = 0;

	/**
	 * Try to acquire the lock. Returns true on success, false when another
	 * process holds a live (unexpired) claim or wins a simultaneous race.
	 *
	 * @param int $ttl Configured lock TTL (`cron_lock_ttl`); clamped to MIN_TTL.
	 */
	public static function acquire( int $ttl ): bool {
		$ttl = max( $ttl, self::MIN_TTL );
		$now = time();

		// Clean up a leftover transient lock written by very old versions.
		delete_transient( self::OPTION );

		$token   = uniqid( 'tmq', true );
		$expires = $now + $ttl;
		$value   = $token . '|' . $expires;

		$current = self::raw();
		if ( null === $current ) {
			$won = self::insert( $value );
		} else {
			$parsed = self::parse( $current );
			if ( null !== $parsed && $parsed['expires'] > $now ) {
				return false;
			}
			$won = self::replace( $current, $value );
		}
		if ( ! $won ) {
			return false;
		}

		self::$token   = $token;
		self::$expires = $expires;
		register_shutdown_function( array( self::class, 'release' ) );
		return true;
	}

	/**
	 * Per-row keepalive: extend our deadline while the batch is progressing,
	 * and report whether we still hold the lock.
	 *
	 * Returns false once a newer batch has taken the lock (because ours
	 * lapsed while a send hung) — the caller should stop draining so it can't
	 * double-send rows the new batch is now handling.
	 *
	 * @param int $ttl Configured lock TTL (`cron_lock_ttl`); clamped to MIN_TTL.
	 */
	public static function keepalive( int $ttl ): bool {
		if ( '' === self::$token ) {
			return false;
		}
		$ttl = max( $ttl, self::MIN_TTL );
		$now = time();

		// Still comfortably inside our window — nothing to do, no query.
		if ( $now < self::$expires - (int) ( $ttl / 2 ) ) {
			return true;
		}

		// Back half of the window (or past it): extend only while the stored
		// value is still exactly ours; anything else means we lost it.
		$expires = $now + $ttl;
		if ( ! self::replace( self::$token . '|' . self::$expires, self::$token . '|' . $expires ) ) {
			self::$token   = '';
			self::$expires = 0;
			return false;
		}

		self::$expires = $expires;
		return true;
	}

	/**
	 * Release the lock — but only when the stored token is still ours, so a
	 * process that already lost the lock can't wipe the new holder's claim.
	 * Safe to call when not held.
	 */
	public static function release(): void {
		if ( '' === self::$token ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deletes the lock only while it is still ours, in one statement; the options cache is cleared below
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, self::$token . '|' . self::$expires ) );
		self::forget();
		self::$token   = '';
		self::$expires = 0;
	}

	/**
	 * Reset the in-process claim state. Tests call this between cases;
	 * production code never does.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$token   = '';
		self::$expires = 0;
	}

	/**
	 * The stored lock value, read past the options cache so another process's
	 * claim is visible at once.
	 *
	 * @return string|null The raw value, or null when there is no lock row.
	 */
	private static function raw(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads past the options cache, which would hide a lock another process just took
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * Parse a stored `<token>|<expires>` value.
	 *
	 * @param string $raw The stored value.
	 * @return array{token:string,expires:int}|null Parsed lock, or null when malformed.
	 */
	private static function parse( string $raw ): ?array {
		if ( false === strpos( $raw, '|' ) ) {
			return null;
		}
		list( $token, $expires ) = explode( '|', $raw, 2 );
		return array(
			'token'   => $token,
			'expires' => (int) $expires,
		);
	}

	/**
	 * Create the lock row; the unique option name refuses a second one.
	 *
	 * @param string $value The value to store.
	 * @return bool Whether this call created it.
	 */
	private static function insert( string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an INSERT the unique option name refuses is the atomic claim; add_option() overwrites on a duplicate key
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::OPTION, $value ) );
		$won = 1 === (int) $wpdb->rows_affected;
		self::forget();
		return $won;
	}

	/**
	 * Swap the lock value only while it still holds the value expected.
	 *
	 * @param string $expected The value read or written before.
	 * @param string $value    The value to store.
	 * @return bool Whether this call changed it.
	 */
	private static function replace( string $expected, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-swap in one statement is the atomic claim; the options cache is cleared below
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION, $expected ) );
		$won = 1 === (int) $wpdb->rows_affected;
		self::forget();
		return $won;
	}

	/**
	 * Drop the option from the object cache, so get_option() reads what the
	 * statements above wrote.
	 */
	private static function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ self::OPTION ] ) ) {
			unset( $missing[ self::OPTION ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}
}
