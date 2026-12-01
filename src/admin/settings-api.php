<?php
/**
 * Settings API registration + render callbacks for the Settings tab.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TotalMailQueue\Admin;

use TotalMailQueue\Settings\Options;
use TotalMailQueue\Settings\Sanitizer;
use TotalMailQueue\Smtp\Repository as SmtpRepository;

/**
 * Registers the `wp_tmq_settings` setting plus every field rendered on the
 * Settings tab. The Sanitizer enforces the canonical format on save; each
 * render method below renders one row using the live (already-normalised)
 * options array.
 */
final class SettingsApi {

	/**
	 * Settings group + page slug used by the Settings API.
	 */
	public const GROUP = 'wp_tmq_settings';
	public const PAGE  = 'wp_tmq_settings_page';

	/**
	 * Hook the registration onto admin_init.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'init' ) );
	}

	/**
	 * `admin_init` callback. Registers the option + every field.
	 */
	public static function init(): void {
		register_setting(
			self::GROUP,
			Options::OPTION_NAME,
			array(
				'sanitize_callback' => array( Sanitizer::class, 'sanitize' ),
			)
		);

		foreach ( self::sections() as $section_id => $section ) {
			add_settings_section(
				$section_id,
				Icons::tag( $section['icon'] ) . esc_html( $section['title'] ),
				static function (): void {},
				self::PAGE,
				array(
					// Each section is a card. These arguments exist from
					// WordPress 6.1; older versions render the same fields
					// without the box.
					'before_section' => '<div class="%s">',
					'after_section'  => '</div>',
					'section_class'  => 'tmq-box tmq-settings-card',
				)
			);
			foreach ( $section['fields'] as $id => $spec ) {
				$render = array( self::class, $spec[1] );
				if ( is_callable( $render ) ) {
					add_settings_field( $id, $spec[0], $render, self::PAGE, $section_id );
				}
			}
		}
	}

	/**
	 * The Settings tab, grouped by what an administrator comes to change.
	 *
	 * Field ids are unchanged from the single-section layout, so nothing that
	 * addresses a row moves.
	 *
	 * @return array<string,array{title:string,icon:string,fields:array<string,array{0:string,1:string}>}>
	 */
	public static function sections(): array {
		return array(
			'wp_tmq_section_sending'    => array(
				'title'  => __( 'Sending', 'total-mail-queue' ),
				'icon'   => 'send',
				'fields' => array(
					'wp_tmq_status'         => array( __( 'Operation Mode', 'total-mail-queue' ), 'renderStatus' ),
					'wp_tmq_block_password' => array( __( 'Password resets', 'total-mail-queue' ), 'renderBlockPasswordReset' ),
					'wp_tmq_queue'          => array( __( 'Queue', 'total-mail-queue' ), 'renderQueue' ),
					'wp_tmq_send_method'    => array( __( 'Send Method', 'total-mail-queue' ), 'renderSendMethod' ),
					'wp_tmq_retry'          => array( __( 'Auto-Retry', 'total-mail-queue' ), 'renderRetry' ),
					'wp_tmq_default_sender' => array( __( 'Default Sender', 'total-mail-queue' ), 'renderDefaultSender' ),
				),
			),
			'wp_tmq_section_log'        => array(
				'title'  => __( 'Log', 'total-mail-queue' ),
				'icon'   => 'history',
				'fields' => array(
					'wp_tmq_log'           => array( __( 'Log', 'total-mail-queue' ), 'renderLog' ),
					'wp_tmq_log_drop_body' => array( __( 'Message after sending', 'total-mail-queue' ), 'renderLogDropBody' ),
				),
			),
			'wp_tmq_section_alerts'     => array(
				'title'  => __( 'Alerts', 'total-mail-queue' ),
				'icon'   => 'bell',
				'fields' => array(
					'wp_tmq_alert_status' => array( __( 'Alert enabled', 'total-mail-queue' ), 'renderAlertStatus' ),
					'wp_tmq_sensitivity'  => array( __( 'Alert Sensitivity', 'total-mail-queue' ), 'renderSensitivity' ),
					'wp_tmq_auto_block'   => array( __( 'Block on alert', 'total-mail-queue' ), 'renderAutoBlock' ),
				),
			),
			'wp_tmq_section_advanced'   => array(
				'title'  => __( 'Advanced', 'total-mail-queue' ),
				'icon'   => 'advanced',
				'fields' => array(
					'wp_tmq_smtp_timeout'  => array( __( 'SMTP Timeout', 'total-mail-queue' ), 'renderSmtpTimeout' ),
					'wp_tmq_smtp_debug'    => array( __( 'SMTP Debug Log', 'total-mail-queue' ), 'renderSmtpDebug' ),
					'wp_tmq_cron_lock_ttl' => array( __( 'Cron Lock Timeout', 'total-mail-queue' ), 'renderCronLockTtl' ),
				),
			),
			'wp_tmq_section_appearance' => array(
				'title'  => __( 'Appearance', 'total-mail-queue' ),
				'icon'   => 'dark-mode',
				'fields' => array(
					'wp_tmq_dark_mode' => array( __( 'Dark Mode', 'total-mail-queue' ), 'renderDarkMode' ),
				),
			),
		);
	}

	/**
	 * Operation mode select (disabled / queue / block).
	 */
	public static function renderStatus(): void {
		$options = Options::get();
		$mode    = (string) $options['enabled'];
		echo '<select name="wp_tmq_settings[enabled]">';
		echo '<option value="0"' . selected( $mode, '0', false ) . '>' . esc_html__( 'Disabled — No interception, emails sent normally', 'total-mail-queue' ) . '</option>';
		echo '<option value="1"' . selected( $mode, '1', false ) . '>' . esc_html__( 'Queue — Retain emails and send via queue', 'total-mail-queue' ) . '</option>';
		echo '<option value="2"' . selected( $mode, '2', false ) . '>' . esc_html__( 'Block — Retain all emails, never send (block all outgoing)', 'total-mail-queue' ) . '</option>';
		echo '</select>';
		if ( '0' === $mode ) {
			echo ' <span class="tmq-warning">' . esc_html__( 'The plugin is currently disabled and has no effect.', 'total-mail-queue' ) . '</span>';
		} elseif ( '2' === $mode ) {
			echo ' <span class="tmq-warning">' . esc_html__( 'All outgoing emails are being blocked!', 'total-mail-queue' ) . '</span>';
		}
	}

	/**
	 * Alert-enabled toggle.
	 */
	public static function renderAlertStatus(): void {
		self::settingToggle( 'alert_enabled', __( 'Email me when the queue grows past the threshold below.', 'total-mail-queue' ) );
	}

	/**
	 * An on/off setting of `wp_tmq_settings` as a toggle that saves on flip.
	 *
	 * The hidden `0` keeps it a full field of the form: a checkbox posts
	 * nothing when off, and the form's save replaces the whole option, so
	 * without it the Save button would reset what autosave stored.
	 *
	 * @param string $key   Setting key, listed in {@see SettingsAutosave::KEYS}.
	 * @param string $label Text beside the switch.
	 */
	private static function settingToggle( string $key, string $label ): void {
		Toggle::render(
			array(
				'name'      => 'wp_tmq_settings[' . $key . ']',
				'id'        => 'wp_tmq_' . $key,
				'checked'   => '1' === (string) Options::get()[ $key ],
				'label'     => $label,
				'off_value' => '0',
				'autosave'  => 'settings:' . $key,
			)
		);
	}

	/**
	 * Block-on-alert toggle.
	 */
	public static function renderAutoBlock(): void {
		self::settingToggle( 'auto_block', __( 'Switch to Block mode when the alert fires.', 'total-mail-queue' ) );
		echo '<p class="description">' . esc_html__( 'Nothing more is sent until you set the Operation Mode back to Queue, which then sends what was held. Use it when a sudden flood is more likely an attack than real mail.', 'total-mail-queue' ) . '</p>';
	}

	/**
	 * Password resets in Block mode toggle. On by default.
	 */
	public static function renderBlockPasswordReset(): void {
		self::settingToggle( 'block_password_reset', __( 'Send password resets even in Block mode.', 'total-mail-queue' ) );
		echo '<p class="description">' . esc_html__( 'Otherwise a user who asks for a new password waits for as long as the block lasts. Disabling the Password reset source on the Sources tab still stops them.', 'total-mail-queue' ) . '</p>';
	}

	/**
	 * Queue throughput row — amount per interval + unit.
	 */
	public static function renderQueue(): void {
		$options = Options::get();
		if ( 'seconds' === $options['queue_interval_unit'] ) {
			$number = intval( $options['queue_interval'] );
		} else {
			$number = intval( $options['queue_interval'] ) / 60;
		}

		echo esc_html__( 'Send max.', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[queue_amount]" type="number" required min="1" value="' . esc_attr( (string) $options['queue_amount'] ) . '" /> ' .
			esc_html__( 'email(s) every', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[queue_interval]" type="number" required min="1" value="' . esc_attr( (string) $number ) . '" />';

		echo '<select name="wp_tmq_settings[queue_interval_unit]">';
		echo '<option value="minutes"' . selected( $options['queue_interval_unit'], 'minutes', false ) . '>' . esc_html__( 'minute(s)', 'total-mail-queue' ) . '</option>';
		echo '<option value="seconds"' . selected( $options['queue_interval_unit'], 'seconds', false ) . '>' . esc_html__( 'second(s)', 'total-mail-queue' ) . '</option>';
		echo '</select>';

		/* translators: %1$s: opening link tag, %2$s: closing link tag */
		echo ' ' . wp_kses_post( sprintf( __( 'by %1$sWP Cron%2$s.', 'total-mail-queue' ), '<i><a href="https://developer.wordpress.org/plugins/cron/" target="_blank">', '</a></i>' ) ) . ' ';

		// Warn when any SMTP account has a per-cycle bulk higher than the global queue amount.
		$global_amount = intval( $options['queue_amount'] );
		$exceeding     = SmtpRepository::accountsExceedingBulk( $global_amount );
		if ( ! empty( $exceeding ) ) {
			$names = array_map(
				static function ( $a ) {
					return '<strong>' . esc_html( $a['name'] ) . '</strong> (' . intval( $a['send_bulk'] ) . ')';
				},
				$exceeding
			);
			echo '<br /><span class="tmq-warning">' . wp_kses_post(
				sprintf(
					/* translators: %1$d: global email limit, %2$s: list of SMTP account names */
					__( 'Warning: The following SMTP account(s) have a per-cycle limit higher than the global limit of %1$d: %2$s. The global limit will be applied as the ceiling.', 'total-mail-queue' ),
					$global_amount,
					implode( ', ', $names )
				)
			) . '</span>';
		}
	}

	/**
	 * Log retention row (clear_queue + log_max_records).
	 */
	public static function renderLog(): void {
		$options = Options::get();
		echo esc_html__( 'Delete Log entries older than', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[clear_queue]" type="number" required min="1" value="' . esc_attr( (string) ( intval( $options['clear_queue'] ) / 24 ) ) . '" /> ' .
			esc_html__( 'days.', 'total-mail-queue' );
		echo '<br /><br />';
		echo esc_html__( 'Keep a maximum of', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[log_max_records]" type="number" required min="0" value="' . esc_attr( (string) intval( $options['log_max_records'] ) ) . '" /> ' .
			esc_html__( 'log records.', 'total-mail-queue' );
		echo ' <span class="description">' . esc_html__( '0 = unlimited', 'total-mail-queue' ) . '</span>';
	}

	/**
	 * Whether a sent email keeps its message in the Log (#180).
	 */
	public static function renderLogDropBody(): void {
		self::settingToggle( 'log_drop_body', __( 'Delete the message once the email is sent.', 'total-mail-queue' ) );
		echo '<p class="description">' . esc_html__( 'The Log then keeps the date, status, recipients and subject of a sent email, not its body, headers or attachment list. Emails that fail keep their message, so they can still be resent. Off by default; it applies to emails sent after it is turned on.', 'total-mail-queue' ) . '</p>';
	}

	/**
	 * Auto-retry count.
	 */
	public static function renderRetry(): void {
		$options = Options::get();
		echo esc_html__( 'If sending fails, retry up to', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[max_retries]" type="number" required min="0" value="' . esc_attr( (string) intval( $options['max_retries'] ) ) . '" /> ' .
			esc_html__( 'time(s) before marking as error.', 'total-mail-queue' );
		echo ' <span class="description">' . esc_html__( '0 = no retries, email is immediately marked as error', 'total-mail-queue' ) . '</span>';
	}

	/**
	 * Per-email SMTP timeout.
	 */
	public static function renderSmtpTimeout(): void {
		$options = Options::get();
		$timeout = intval( $options['smtp_timeout'] );
		echo '<input name="wp_tmq_settings[smtp_timeout]" type="number" required min="5" step="1" value="' . esc_attr( (string) $timeout ) . '" /> ' . esc_html__( 'seconds', 'total-mail-queue' );
		echo '<p class="description">';
		/* translators: %s: recommended value */
		echo wp_kses_post( sprintf( __( 'Maximum time to wait for a response from the SMTP server per email. If the server does not respond within this time, the email is marked as failed and the batch continues to the next email. Recommended: %s seconds. Minimum: 5 seconds.', 'total-mail-queue' ), '<strong>30</strong>' ) );
		echo '</p>';
	}

	/**
	 * SMTP debug logging toggle. When on, the full SMTP conversation for a
	 * send is captured and appended to that row's error log, which makes it
	 * possible to see exactly where a send failed (auth, TLS, greylisting…).
	 */
	public static function renderSmtpDebug(): void {
		self::settingToggle( 'smtp_debug', __( 'Record the full SMTP conversation for each send into its error log.', 'total-mail-queue' ) );
		echo '<p class="description">';
		echo esc_html__( 'Useful for diagnosing why sends fail (authentication, TLS, rejections). The transcript is stored in the Log entry and cleared automatically when an email later sends successfully. Leave off for normal operation — it adds detail to the log on every SMTP send.', 'total-mail-queue' );
		echo '</p>';
	}

	/**
	 * Cron lock TTL (advisory lock safety net).
	 */
	public static function renderCronLockTtl(): void {
		$options = Options::get();
		$ttl     = intval( $options['cron_lock_ttl'] );
		echo '<input name="wp_tmq_settings[cron_lock_ttl]" type="number" required min="30" step="1" value="' . esc_attr( (string) $ttl ) . '" /> ' . esc_html__( 'seconds', 'total-mail-queue' );
		echo '<p class="description">';
		/* translators: %s: recommended value */
		echo wp_kses_post( sprintf( __( 'Maximum time a cron batch can hold the processing lock. If the batch finishes normally, the lock is released immediately. This timeout is a safety net: if PHP crashes mid-batch, the lock expires after this period and the queue resumes automatically. Recommended: %s seconds (5 minutes). Minimum: 30 seconds.', 'total-mail-queue' ), '<strong>300</strong>' ) );
		echo '</p>';
		echo '<p class="description tmq-text-danger">';
		echo esc_html__( 'Too low: the lock may expire while a large batch is still sending, allowing overlapping batches (risk of duplicate emails). Too high: if the process crashes, the queue will be blocked until the timeout expires.', 'total-mail-queue' );
		echo '</p>';
	}

	/**
	 * Send-method selector (auto / smtp-only / php).
	 */
	public static function renderSendMethod(): void {
		$options = Options::get();
		$method  = isset( $options['send_method'] ) ? (string) $options['send_method'] : 'auto';
		echo '<select name="wp_tmq_settings[send_method]">';
		echo '<option value="auto"' . selected( $method, 'auto', false ) . '>' . esc_html__( 'Automatic — Use plugin SMTP if available, then captured config, then WordPress default', 'total-mail-queue' ) . '</option>';
		echo '<option value="smtp"' . selected( $method, 'smtp', false ) . '>' . esc_html__( 'Plugin SMTP only — Only send via SMTP accounts configured in this plugin (hold emails if none available)', 'total-mail-queue' ) . '</option>';
		echo '<option value="php"' . selected( $method, 'php', false ) . '>' . esc_html__( 'WordPress default — Ignore plugin SMTP accounts, send via standard wp_mail()', 'total-mail-queue' ) . '</option>';
		echo '</select>';
		if ( 'smtp' === $method ) {
			echo ' <span class="description">' . esc_html__( 'Emails will wait in the retention queue until an SMTP account with available limits is found.', 'total-mail-queue' ) . '</span>';
		}
	}

	/**
	 * Alert recipient + threshold.
	 */
	public static function renderSensitivity(): void {
		$options = Options::get();
		echo esc_html__( 'Send alert to', 'total-mail-queue' ) .
			' <input type="text" name="wp_tmq_settings[email]" value="' . esc_attr( sanitize_email( (string) $options['email'] ) ) . '" /> ' .
			esc_html__( 'if more than', 'total-mail-queue' ) .
			' <input name="wp_tmq_settings[email_amount]" type="number" required min="1" value="' . esc_attr( (string) intval( $options['email_amount'] ) ) . '" /> ' .
			wp_kses_post(
				sprintf(
					/* translators: %1$s: opening link tag, %2$s: closing link tag */
					__( 'email(s) in the %1$sQueue%2$s.', 'total-mail-queue' ),
					'<a href="admin.php?page=wp_tmq_mail_queue-tab-queue">',
					'</a>'
				)
			);
	}

	/**
	 * Default Sender — global from-address fallback used when no SMTP
	 * account is sending the email (e.g. Send Method = PHP mail, or no
	 * configured SMTP account is available).
	 *
	 * Precedence at delivery time:
	 *   1. SMTP account from_email/from_name (when an account is sending)
	 *   2. Default Sender configured here
	 *   3. WordPress default (admin_email + 'WordPress')
	 */
	public static function renderDefaultSender(): void {
		$options    = Options::get();
		$from_email = (string) ( $options['from_email'] ?? '' );
		$from_name  = (string) ( $options['from_name'] ?? '' );

		echo '<input type="email" id="wp_tmq_from_email" name="wp_tmq_settings[from_email]" value="' . esc_attr( $from_email ) . '" placeholder="' . esc_attr__( 'noreply@example.com', 'total-mail-queue' ) . '" class="regular-text" /> ';
		echo '<input type="text" id="wp_tmq_from_name" name="wp_tmq_settings[from_name]" value="' . esc_attr( $from_name ) . '" placeholder="' . esc_attr__( 'My Site', 'total-mail-queue' ) . '" class="regular-text" />';
		echo '<p class="description">' . esc_html__( 'From address + name used when no SMTP account is sending the email. Leave blank to keep WordPress\'s default ("admin_email" + "WordPress"). When an SMTP account sends the email, that account\'s From wins.', 'total-mail-queue' ) . '</p>';
	}

	/**
	 * Dark Mode select. Applies to this plugin's screens only; the rest of
	 * wp-admin follows WordPress's own colour scheme.
	 *
	 * With Free Form Certificate active the theme follows its setting
	 * ({@see Assets::darkMode()}), so the select shows that value, disabled.
	 * A disabled field posts nothing, and the form's save replaces the whole
	 * option, so a hidden input carries the stored local value: switching FFC
	 * off later brings back what was chosen here.
	 */
	public static function renderDarkMode(): void {
		$stored = (string) Options::get()['dark_mode'];
		$ffc    = Assets::ffcControlsDarkMode();
		$mode   = $ffc ? Assets::darkMode() : $stored;
		$labels = array(
			'off'  => __( 'Off', 'total-mail-queue' ),
			'on'   => __( 'On', 'total-mail-queue' ),
			'auto' => __( 'Follow the operating system', 'total-mail-queue' ),
		);
		if ( $ffc ) {
			echo '<input type="hidden" name="wp_tmq_settings[dark_mode]" value="' . esc_attr( $stored ) . '" />';
			echo '<select id="wp_tmq_dark_mode" disabled aria-describedby="wp_tmq_dark_mode_note">';
		} else {
			echo '<select id="wp_tmq_dark_mode" name="wp_tmq_settings[dark_mode]">';
		}
		foreach ( Options::DARK_MODES as $value ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $mode, $value, false ) . '>' . esc_html( $labels[ $value ] ) . '</option>';
		}
		echo '</select>';
		if ( $ffc ) {
			echo '<p class="description" id="wp_tmq_dark_mode_note">' . esc_html__( 'Controlled by Free Form Certificate', 'total-mail-queue' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Applies to the Total Mail Queue screens only.', 'total-mail-queue' ) . '</p>';
	}
}
