<?php
/**
 * Cron worker that drains the queue.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TotalMailQueue\Cron;

use TotalMailQueue\Queue\AttachmentStore;
use TotalMailQueue\Queue\QueueRepository;
use TotalMailQueue\Queue\Tracker;
use TotalMailQueue\Retention\LogPruner;
use TotalMailQueue\Retention\SentBody;
use TotalMailQueue\Settings\Options;
use TotalMailQueue\Smtp\Configurator;
use TotalMailQueue\Smtp\Repository as SmtpRepository;
use TotalMailQueue\Sources\CoreTemplates;
use TotalMailQueue\Sources\Repository as SourcesRepository;
use TotalMailQueue\Support\DebugCapture;
use TotalMailQueue\Support\Encryption;
use TotalMailQueue\Support\Serializer;

/**
 * Drains the queue and sends pending emails.
 *
 * Hooked onto {@see Scheduler::HOOK} by the scheduler. Runs once per cron
 * tick, processes up to `queue_amount` rows, applies retention sweeps at
 * the end, and persists a {@see Diagnostics} snapshot.
 *
 * Most of the orchestration is read top-to-bottom in {@see BatchProcessor::run()};
 * the per-row loop is delegated to {@see BatchProcessor::sendOne()} for
 * readability.
 */
final class BatchProcessor {

	/**
	 * Counts how many times the cron hook fires within a single PHP request.
	 * Multiple add_actions for the same hook would otherwise drain the queue
	 * twice — so we early-out from the second invocation onwards.
	 *
	 * @var int
	 */
	private static int $invocation_count = 0;

	/**
	 * True while {@see BatchProcessor::run()} is iterating the queue.
	 * Read by {@see \TotalMailQueue\Queue\MailInterceptor::handle()} so it
	 * doesn't re-queue messages we are already sending — mirrors the
	 * `pre_wp_mail` filter teardown that {@see dispatchOnce()} performs,
	 * but covers paths that call `wp_mail()` outside dispatchOnce too
	 * (e.g. {@see AlertSender::maybeAlert()}).
	 *
	 * @var bool
	 */
	private static bool $is_draining = false;

	/**
	 * Shortest time a row's send claim lasts, in seconds (#258). It outlives
	 * any send the SMTP timeout lets finish, so a slow send is never picked up
	 * by a later batch; a row left by a process that died waits this long
	 * before it is sent again.
	 */
	private const CLAIM_SECONDS = 900;

	/**
	 * Reset the in-process re-entrancy guard. Tests call this between cases;
	 * production code never does.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$invocation_count = 0;
		self::$is_draining      = false;
	}

	/**
	 * Whether the cron drainer is currently sending queued rows.
	 *
	 * Used by {@see \TotalMailQueue\Queue\MailInterceptor} to short-circuit
	 * its own filter so the drainer's `wp_mail()` calls are not re-queued.
	 */
	public static function isDraining(): bool {
		return self::$is_draining;
	}

	/**
	 * Cron entry point. Idempotent re-entrancy guard at the top.
	 */
	public static function run(): void {
		$diag = new Diagnostics( array( 'time' => current_time( 'mysql', false ) ) );

		$options = Options::get();
		if ( '1' !== $options['enabled'] ) {
			$diag->set( 'result', 'skipped: plugin not in queue mode (enabled=' . $options['enabled'] . ')' );
			$diag->save();
			return;
		}

		++self::$invocation_count;
		if ( self::$invocation_count > 1 ) {
			$diag->set( 'result', 'skipped: duplicate trigger' );
			$diag->save();
			return;
		}

		if ( ! CronLock::acquire( (int) $options['cron_lock_ttl'] ) ) {
			$diag->set( 'result', 'skipped: another batch is still running' );
			$diag->save();
			return;
		}

		// Mark the drain in progress so MailInterceptor knows to leave our
		// own wp_mail() calls alone. Wrapped in try / finally so a fatal
		// (or `wp_die()`) inside the loop doesn't strand the flag at true.
		self::$is_draining = true;
		try {
			$pending_total = QueueRepository::pendingCount();
			$pending_ids   = QueueRepository::pendingIds( (int) $options['queue_amount'] );
			$batch_size    = count( $pending_ids );

			// The alert may switch the plugin to Block mode; then nothing in
			// this batch goes out either.
			if ( AlertSender::maybeAlert( $pending_total, $batch_size ) ) {
				$diag->set( 'result', 'stopped: alert switched to block mode' );
				$pending_ids = array();
			}

			// Reset SMTP counters once per cron run, then snapshot the available accounts.
			SmtpRepository::resetCounters();
			$smtp_accounts = SmtpRepository::available();

			$diag->set( 'queue_total', $pending_total );
			$diag->set( 'queue_batch', $batch_size );
			$diag->set( 'smtp_accounts', count( $smtp_accounts ) );
			$diag->set( 'send_method', $options['send_method'] );
			$diag->set( 'sent', 0 );
			$diag->set( 'errors', 0 );

			$lock_ttl = (int) $options['cron_lock_ttl'];
			foreach ( $pending_ids as $mail_id ) {
				// Extend our hold while we make progress, and stop if a newer
				// batch took the lock (ours lapsed because a send hung) — that
				// batch now owns these rows, so continuing would double-send.
				if ( ! CronLock::keepalive( $lock_ttl ) ) {
					$diag->set( 'result', 'aborted: lock taken over by a newer batch' );
					break;
				}
				$loop_result = self::sendOne( $mail_id, $options, $smtp_accounts, $diag );
				if ( 'smtp_unavailable' === $loop_result ) {
					$diag->set( 'result', 'smtp_unavailable' );
					break;
				}
			}

			LogPruner::pruneByAge();
			LogPruner::pruneByCount();
		} finally {
			self::$is_draining = false;
			CronLock::release();
		}

		// Adapt the schedule to what's left: sleep if the queue drained empty,
		// defer to the next cycle/quota window if SMTP-only work is stuck with
		// every account capped, or keep the normal cadence otherwise. Out of
		// queue mode (the alert blocked sending) the worker stops altogether.
		if ( '1' === (string) Options::get()['enabled'] ) {
			Scheduler::adjustSchedule( $options );
		} else {
			Scheduler::syncSchedule();
		}

		if ( ! $diag->has( 'result' ) ) {
			$diag->set( 'result', 'ok' );
		}
		$diag->save();
	}

	/**
	 * Send one queued email. Returns 'smtp_unavailable' to signal the caller
	 * to abort the rest of the batch (smtp-only mode without an account),
	 * 'sent' on success, 'failed' on failure, or 'skipped' when the row
	 * disappeared, was sent, or is being sent by another batch since the
	 * SELECT (#258).
	 *
	 * @param int                       $mail_id       Row id.
	 * @param array<string,mixed>       $options       Plugin options snapshot.
	 * @param list<array<string,mixed>> $smtp_accounts Snapshot of available SMTP accounts (modified in place by `bumpMemoryCounter` on success).
	 * @param Diagnostics               $diag          Diagnostics accumulator.
	 * @return string Loop control token.
	 */
	private static function sendOne( int $mail_id, array $options, array &$smtp_accounts, Diagnostics $diag ): string {
		$now = time();
		if ( ! QueueRepository::claim( $mail_id, $now + max( (int) $options['cron_lock_ttl'], self::CLAIM_SECONDS ), $now ) ) {
			return 'skipped';
		}
		try {
			return self::sendClaimed( $mail_id, $options, $smtp_accounts, $diag );
		} finally {
			QueueRepository::unclaim( $mail_id );
		}
	}

	/**
	 * Send one row this batch has claimed; see {@see sendOne()}.
	 *
	 * @param int                       $mail_id       Row id.
	 * @param array<string,mixed>       $options       Plugin options snapshot.
	 * @param list<array<string,mixed>> $smtp_accounts Snapshot of available SMTP accounts.
	 * @param Diagnostics               $diag          Diagnostics accumulator.
	 * @return string Loop control token.
	 */
	private static function sendClaimed( int $mail_id, array $options, array &$smtp_accounts, Diagnostics $diag ): string {
		$item = QueueRepository::findById( $mail_id );
		if ( null === $item ) {
			return 'skipped';
		}

		$to      = ! empty( $item['recipient'] ) ? Serializer::decode( $item['recipient'] ) : $options['email'];
		$subject = $item['subject'];
		if ( empty( $item['recipient'] ) ) {
			$subject = __( 'ERROR', 'total-mail-queue' ) . ' // ' . $subject;
		}
		$headers     = ! empty( $item['headers'] ) ? Serializer::decode( $item['headers'] ) : '';
		$attachments = ! empty( $item['attachments'] ) ? Serializer::decode( $item['attachments'] ) : '';

		Tracker::set( $mail_id );

		// Start each send with a clean SMTP debug buffer so a failure logs only
		// this row's transcript (a no-op when smtp_debug is off).
		DebugCapture::reset();

		// Strip any X-TMQ-PHPMailer-Config header and decode it.
		$captured = self::extractCapturedConfig( $headers );

		$send_method = $options['send_method'];
		$smtp_to_use = null;
		if ( 'php' !== $send_method && ! empty( $smtp_accounts ) ) {
			// Honour the source's preferred SMTP account when it is enabled and
			// still has quota; otherwise fall back to the normal round-robin.
			$preferred_id = SourcesRepository::preferredAccountFor( (string) ( $item['source_key'] ?? '' ) );
			$smtp_to_use  = SmtpRepository::pickPreferredOrAvailable( $smtp_accounts, $preferred_id );
		}

		if ( 'smtp' === $send_method && ! $smtp_to_use ) {
			QueueRepository::update(
				$mail_id,
				array( 'info' => SmtpRepository::blockSummary( (int) $options['queue_interval'] ) ),
				array( '%s' )
			);
			return 'smtp_unavailable';
		}

		$phpmailer_hook = self::installPhpMailerHook( $smtp_to_use, $captured, $send_method );

		// Honor the per-source `skip_template_wrap` flag at drain time. The
		// Engine on the `wp_mail` filter @100 would otherwise re-wrap rows
		// that MailInterceptor intentionally left raw at intercept time.
		$skip_engine_for_this_send = self::skipsTemplateWrap( (string) ( $item['source_key'] ?? '' ) );
		if ( $skip_engine_for_this_send ) {
			add_filter( 'wp_tmq_template_skip', '__return_true', 1 );
		}

		$send_status = self::dispatchOnce( $to, $subject, $item['message'], $headers, $attachments );

		if ( $skip_engine_for_this_send ) {
			remove_filter( 'wp_tmq_template_skip', '__return_true', 1 );
		}

		if ( null !== $phpmailer_hook ) {
			remove_action( 'phpmailer_init', $phpmailer_hook, 999999 );
		}

		if ( $send_status ) {
			$sent_smtp_id = $smtp_to_use ? (int) $smtp_to_use['id'] : 0;
			QueueRepository::update(
				$mail_id,
				array(
					'timestamp'       => current_time( 'mysql', false ),
					'status'          => 'sent',
					'info'            => '',
					'error_log'       => '',
					'smtp_account_id' => $sent_smtp_id,
				),
				array( '%s', '%s', '%s', '%s', '%d' )
			);
			SentBody::afterSent( $mail_id );
			if ( $smtp_to_use ) {
				SmtpRepository::incrementCounter( $smtp_to_use['id'] );
				SmtpRepository::bumpMemoryCounter( $smtp_accounts, $smtp_to_use['id'] );
			}
			Diagnostics::recordSend();
			$diag->increment( 'sent' );
		} else {
			$diag->increment( 'errors' );
			// If wp_mail_failed didn't already write an info, leave a fallback.
			if ( '' === QueueRepository::infoFor( $mail_id ) ) {
				QueueRepository::update(
					$mail_id,
					array( 'info' => __( 'wp_mail() returned false. Check for conflicting email plugins or server mail configuration.', 'total-mail-queue' ) ),
					array( '%s' )
				);
			}
		}

		// Rotate the account we just used to the back of the in-memory list
		// (success or failure) so the next row in this batch reaches for a
		// different account — this is what turns the priority-ordered snapshot
		// into round-robin delivery and keeps a flaky account from being
		// retried for every row.
		if ( $smtp_to_use ) {
			SmtpRepository::markUsed( $smtp_accounts, $smtp_to_use['id'] );
		}

		// Staged files go only when the row is done with them. A failure that
		// MailFailedHandler sent back to the queue for a retry still needs
		// them: without the files the retry would go out without attachments,
		// since wp_mail() skips an attachment it cannot read.
		if ( $send_status || 'queue' !== QueueRepository::statusFor( $mail_id ) ) {
			AttachmentStore::releaseFor( $attachments );
		}
		return $send_status ? 'sent' : 'failed';
	}

	/**
	 * Whether the source row carries `skip_template_wrap = 1` and so the
	 * Engine wrapper must be skipped for this send. Returns false fast
	 * when the source isn't one of the wp_core templates we ship overrides
	 * for (the column doesn't apply otherwise).
	 *
	 * @param string $source_key Canonical source key from the queued row.
	 */
	private static function skipsTemplateWrap( string $source_key ): bool {
		if ( '' === $source_key ) {
			return false;
		}
		if ( ! CoreTemplates::isCoreTemplate( $source_key ) ) {
			return false;
		}
		$row = SourcesRepository::findByKey( $source_key );
		if ( null === $row ) {
			return false;
		}
		return ! empty( $row['skip_template_wrap'] );
	}

	/**
	 * Find and remove the X-TMQ-PHPMailer-Config header, returning its
	 * decoded payload (or null when absent).
	 *
	 * @param mixed $headers Reference; modified in place when a match is found.
	 * @return array<string,mixed>|null
	 */
	private static function extractCapturedConfig( &$headers ): ?array {
		if ( ! is_array( $headers ) ) {
			return null;
		}
		foreach ( $headers as $idx => $hval ) {
			if ( preg_match( '/^X-TMQ-PHPMailer-Config: (.+)$/i', $hval, $matches ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading the encoded payload our own MailInterceptor wrote
				$decoded = Serializer::decode( base64_decode( trim( $matches[1] ) ) );
				array_splice( $headers, $idx, 1 );
				return is_array( $decoded ) ? $decoded : null;
			}
		}
		return null;
	}

	/**
	 * Build the temporary `phpmailer_init` callback that configures the
	 * outgoing PHPMailer for this row. Returns the callable so the caller
	 * can remove it after wp_mail() returns.
	 *
	 * @param array<string,mixed>|null $smtp_to_use Account chosen by pickAvailable, or null.
	 * @param array<string,mixed>|null $captured    Replayed third-party config, or null.
	 * @param string                   $send_method `auto` / `smtp` / `php`.
	 * @return callable|null
	 */
	private static function installPhpMailerHook( ?array $smtp_to_use, ?array $captured, string $send_method ) {
		if ( $smtp_to_use ) {
			$cb = static function ( $phpmailer ) use ( $smtp_to_use ): void {
				Configurator::apply( $phpmailer, $smtp_to_use );
			};
			add_action( 'phpmailer_init', $cb, 999999 );
			return $cb;
		}
		if ( 'auto' === $send_method && $captured ) {
			$cb = static function ( $phpmailer ) use ( $captured ): void {
				if ( is_object( $phpmailer ) && method_exists( $phpmailer, 'smtpClose' ) ) {
					$phpmailer->smtpClose();
				}
				foreach ( $captured as $prop => $val ) {
					if ( ! property_exists( $phpmailer, $prop ) ) {
						continue;
					}
					if ( 'Password' === $prop ) {
						$val = Encryption::decrypt( $val );
					}
					$phpmailer->$prop = $val;
				}
				$timeout = (int) Options::get()['smtp_timeout'];
				if ( $timeout > 0 ) {
					$phpmailer->Timeout = $timeout;
				}
			};
			add_action( 'phpmailer_init', $cb, 999999 );
			return $cb;
		}
		return null;
	}

	/**
	 * Send via wp_mail() once, with all pre_wp_mail filters temporarily
	 * removed so neither the plugin's own interceptor nor any third-party
	 * blocker re-enters. Belt-and-suspenders: {@see $is_draining} also
	 * makes {@see \TotalMailQueue\Queue\MailInterceptor::handle()} bail
	 * immediately, but stripping the filter chain protects against other
	 * mail plugins that filter `pre_wp_mail` for routing/short-circuit.
	 *
	 * @param mixed               $to          Recipient(s).
	 * @param string              $subject     Subject.
	 * @param string              $message     Body.
	 * @param mixed               $headers     Headers as decoded from the queue row.
	 * @param string|list<string> $attachments Staged attachment paths.
	 */
	private static function dispatchOnce( $to, string $subject, string $message, $headers, $attachments ): bool {
		global $wp_filter;
		$saved = isset( $wp_filter['pre_wp_mail'] ) ? clone $wp_filter['pre_wp_mail'] : null;
		remove_all_filters( 'pre_wp_mail' );
		try {
			return (bool) wp_mail( $to, $subject, $message, $headers, $attachments );
		} finally {
			if ( $saved ) {
				$wp_filter['pre_wp_mail'] = $saved;
			}
		}
	}
}
