<?php
/**
 * Admin list table powering the Log and Retention tabs.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TotalMailQueue\Admin\Tables;

use TotalMailQueue\Admin\Access;
use TotalMailQueue\Admin\Button;
use TotalMailQueue\Queue\AttachmentStore;
use TotalMailQueue\Queue\ListFilter;
use TotalMailQueue\Queue\Priority;
use TotalMailQueue\Queue\QueueRepository;
use TotalMailQueue\Smtp\Repository as SmtpRepository;
use TotalMailQueue\Support\Serializer;
use WP_List_Table;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * `WP_List_Table` subclass that powers both the Log and the Retention tabs.
 *
 * Switches its row source between the queued/high-priority rows and the rest
 * of the log based on the {@see LogTable::MODE_LOG} / {@see LogTable::MODE_QUEUE}
 * mode passed to the constructor by the calling renderer, and exposes the
 * bulk actions delete / resend / force_resend.
 */
final class LogTable extends WP_List_Table {

	/**
	 * Render the "Log" tab — shows non-queued rows (sent / error / alert /
	 * blocked_by_source) plus the status + source filters and the SMTP
	 * column.
	 */
	public const MODE_LOG = 'log';

	/**
	 * Render the "Retention" tab — shows pending queued rows and hides the
	 * status filter + SMTP column.
	 */
	public const MODE_QUEUE = 'queue';

	/**
	 * Active rendering mode. Set in the constructor; replaces the
	 * pre-2.6.2 pattern of sniffing `$_GET['page']` from inside the
	 * table methods (which broke silently when the page slug changed).
	 *
	 * @var string
	 */
	private string $mode;

	/**
	 * Build the table for a given tab.
	 *
	 * @param string              $mode    One of self::MODE_LOG / self::MODE_QUEUE.
	 *                                     Defaults to MODE_LOG so legacy callers
	 *                                     that `new LogTable()` without arguments
	 *                                     keep working.
	 * @param array<string,mixed> $wp_args Forwarded to {@see WP_List_Table::__construct()}
	 *                                     for callers that need to override the
	 *                                     `singular` / `plural` / `screen` keys
	 *                                     (e.g. tests asserting the bulk-action
	 *                                     nonce against a known plural slug).
	 */
	public function __construct( string $mode = self::MODE_LOG, array $wp_args = array() ) {
		parent::__construct( $wp_args );
		$this->mode = self::MODE_QUEUE === $mode ? self::MODE_QUEUE : self::MODE_LOG;
	}

	/**
	 * Define the visible columns. SMTP column appears only on the log tab.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		$columns = self::columnsFor( $this->mode );
		// Row selection exists for the bulk actions, which need MANAGE.
		if ( ! Access::canManage() ) {
			unset( $columns['cb'] );
		}
		return $columns;
	}

	/**
	 * Columns of the table in a given mode.
	 *
	 * Static so the Screen Options panel can list them before the table
	 * exists: WordPress asks for the columns while it builds the screen.
	 *
	 * @param string $mode One of self::MODE_LOG / self::MODE_QUEUE.
	 * @return array<string,string>
	 */
	public static function columnsFor( string $mode ): array {
		$columns = array(
			'cb'              => '<label><span class="screen-reader-text">' . esc_html__( 'Select all', 'total-mail-queue' ) . '</span><input class="tmq-select-all" type="checkbox"></label>',
			'timestamp'       => __( 'Time', 'total-mail-queue' ),
			'status'          => __( 'Status', 'total-mail-queue' ),
			'source_key'      => __( 'Source', 'total-mail-queue' ),
			'smtp_account_id' => __( 'SMTP', 'total-mail-queue' ),
			'info'            => __( 'Info', 'total-mail-queue' ),
			'recipient'       => __( 'Recipient', 'total-mail-queue' ),
			'subject'         => __( 'Subject', 'total-mail-queue' ),
			'message'         => __( 'Message', 'total-mail-queue' ),
			'headers'         => __( 'Headers', 'total-mail-queue' ),
			'attachments'     => __( 'Attachments', 'total-mail-queue' ),
		);
		if ( self::MODE_LOG !== $mode ) {
			unset( $columns['smtp_account_id'] );
		}
		return $columns;
	}

	/**
	 * Id of the GET form the filters submit through. The table sits inside
	 * the POST form of the bulk actions, and forms cannot nest, so the
	 * filter fields name this form with the `form` attribute instead.
	 */
	public const FILTER_FORM = 'tmq-list-filter';

	/**
	 * Print the (empty) GET form the filter fields belong to. Call it
	 * outside the bulk-action form, before the table.
	 *
	 * Filtering through GET keeps the filters in the URL, so pagination and
	 * a bulk action, which posts back to the same URL, both keep them.
	 *
	 * @param string $page The admin page slug the form reloads.
	 */
	public static function renderFilterForm( string $page ): void {
		echo '<form id="' . esc_attr( self::FILTER_FORM ) . '" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $page ) . '" />';
		echo '</form>';
	}

	/**
	 * Render the filters on top of the list: status (Log only), a date
	 * range, and a search over recipient and subject.
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$filter = ListFilter::fromRequest();
		$form   = ' form="' . esc_attr( self::FILTER_FORM ) . '"';

		echo '<div class="alignleft actions tmq-list-filters">';
		if ( self::MODE_LOG === $this->mode ) {
			$statuses = array(
				''                  => __( 'All statuses', 'total-mail-queue' ),
				'sent'              => __( 'Sent', 'total-mail-queue' ),
				'error'             => __( 'Error', 'total-mail-queue' ),
				'alert'             => __( 'Alert', 'total-mail-queue' ),
				'blocked_by_source' => __( 'Blocked by source', 'total-mail-queue' ),
			);
			echo '<label class="screen-reader-text" for="tmq-status-filter">' . esc_html__( 'Filter by status', 'total-mail-queue' ) . '</label>';
			echo '<select name="status_filter" id="tmq-status-filter"' . $form . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $form is built from esc_attr() above.
			foreach ( $statuses as $value => $label ) {
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $value ),
					selected( $filter->status, $value, false ),
					esc_html( $label )
				);
			}
			echo '</select>';
		}

		printf(
			'<span class="tmq-list-filter-field"><label for="tmq-date-from">%1$s</label> <input type="date" name="date_from" id="tmq-date-from" value="%2$s"%4$s /></span> <span class="tmq-list-filter-field"><label for="tmq-date-to">%3$s</label> <input type="date" name="date_to" id="tmq-date-to" value="%5$s"%4$s /></span> ',
			esc_html__( 'From', 'total-mail-queue' ),
			esc_attr( $filter->from ),
			esc_html__( 'to', 'total-mail-queue' ),
			$form, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_attr() above.
			esc_attr( $filter->to )
		);
		printf(
			'<label class="screen-reader-text" for="tmq-list-search">%1$s</label><input type="search" name="s" id="tmq-list-search" value="%2$s" placeholder="%3$s"%4$s /> ',
			esc_html__( 'Search emails', 'total-mail-queue' ),
			esc_attr( $filter->search ),
			esc_attr__( 'Recipient or subject', 'total-mail-queue' ),
			$form // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_attr() above.
		);
		// A source filter arrives from a link on the Sources tab and has no
		// field of its own; carry it so filtering again doesn't drop it.
		if ( '' !== $filter->source ) {
			echo '<input type="hidden" name="source_filter" value="' . esc_attr( $filter->source ) . '"' . $form . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_attr() above.
		}
		Button::render(
			array(
				'label' => __( 'Filter', 'total-mail-queue' ),
				'icon'  => 'filter',
				'type'  => 'submit',
				'name'  => 'filter_action',
				'id'    => 'filter_action',
				'attrs' => array( 'form' => self::FILTER_FORM ),
			)
		);

		if ( '' !== $filter->source ) {
			echo ' <span class="tmq-status tmq-status-alert tmq-status-inline">' . esc_html(
				sprintf(
					/* translators: %s: source key */
					__( 'Source: %s', 'total-mail-queue' ),
					$filter->source
				)
			) . '</span>';
		}
		if ( $filter->isActive() ) {
			$page = self::MODE_LOG === $this->mode ? 'wp_tmq_mail_queue-tab-log' : 'wp_tmq_mail_queue-tab-queue';
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html__( 'Clear filters', 'total-mail-queue' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Populate {@see $items} based on the active tab.
	 */
	public function prepare_items(): void {
		$columns = $this->get_columns();
		// The user's own choice from Screen Options, or the defaults above.
		$hidden                = get_hidden_columns( $this->screen );
		$sortable              = array();
		$this->_column_headers = array( $columns, $hidden, $sortable );
		$this->process_bulk_action();

		$per_page    = 50;
		$offset      = ( $this->get_pagenum() - 1 ) * $per_page;
		$total_items = 0;
		$data        = array();

		$filter = ListFilter::fromRequest();
		if ( self::MODE_LOG === $this->mode ) {
			$total_items = QueueRepository::logCount( $filter );
			$data        = QueueRepository::logPage( $filter, $per_page, $offset );
		} else {
			$total_items = QueueRepository::queueCount( $filter );
			$data        = QueueRepository::queuePage( $filter, $per_page, $offset );
		}

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
			)
		);
		$this->items = $data;
	}

	/**
	 * Default column renderer.
	 *
	 * @param array<string,mixed> $item        Row data.
	 * @param string              $column_name Column id.
	 * @return string Rendered HTML for the cell.
	 */
	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'timestamp':
			case 'subject':
				return esc_html( Serializer::decode( $item[ $column_name ] ) );
			case 'info':
				return self::renderInfoColumn( $item );
			case 'recipient':
				// An address breaks before its @, never inside the name.
				$decoded = Serializer::decode( $item['recipient'] );
				$text    = is_array( $decoded ) ? esc_html( implode( ', ', $decoded ) ) : esc_html( $decoded );
				return str_replace( '@', '<wbr>@', $text );
			case 'headers':
				$decoded = Serializer::decode( $item[ $column_name ] );
				return is_array( $decoded ) ? esc_html( implode( ',', $decoded ) ) : esc_html( $decoded );
			case 'attachments':
				$decoded = Serializer::decode( $item[ $column_name ] );
				if ( is_array( $decoded ) ) {
					$names = array_map( 'basename', $decoded );
					return esc_html( implode( '<br />', $names ) );
				}
				return esc_html( basename( $decoded ) );
			case 'status':
				return self::renderStatusColumn( $item );
			case 'smtp_account_id':
				return self::renderSmtpAccountColumn( $item );
			case 'source_key':
				return self::renderSourceColumn( $item );
			case 'message':
				return self::renderMessageColumn( $item );
			default:
				return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
		}
	}

	/**
	 * "Info" cell with retry count + message.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	private static function renderInfoColumn( array $item ): string {
		$info        = isset( $item['info'] ) && $item['info'] ? $item['info'] : '';
		$retry_count = isset( $item['retry_count'] ) ? intval( $item['retry_count'] ) : 0;
		$error_log   = isset( $item['error_log'] ) ? (string) $item['error_log'] : '';
		$parts       = array();
		if ( $retry_count > 0 ) {
			/* translators: %d: number of retry attempts */
			$parts[] = '<strong>' . sprintf( esc_html__( 'Attempt #%d', 'total-mail-queue' ), $retry_count + 1 ) . '</strong>';
		}
		if ( $info ) {
			$parts[] = esc_html( $info );
		}
		if ( '' !== trim( $error_log ) ) {
			$parts[] = '<details class="tmq-error-log"><summary>' . esc_html__( 'Error details', 'total-mail-queue' ) . '</summary>'
				. '<pre class="tmq-error-log-text">'
				. esc_html( trim( $error_log ) ) . '</pre></details>';
		}
		return implode( '<br>', $parts );
	}

	/**
	 * "Status" cell with translated label.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	private static function renderStatusColumn( array $item ): string {
		$labels = array(
			'sent'              => __( 'Sent', 'total-mail-queue' ),
			'error'             => __( 'Error', 'total-mail-queue' ),
			'alert'             => __( 'Alert', 'total-mail-queue' ),
			'queue'             => __( 'Queue', 'total-mail-queue' ),
			'high'              => __( 'High', 'total-mail-queue' ),
			'blocked_by_source' => __( 'Blocked by source', 'total-mail-queue' ),
		);
		$raw    = $item['status'];
		$label  = $labels[ $raw ] ?? esc_html( $raw );
		$html   = '<span class="tmq-status tmq-status-' . sanitize_title( $raw ) . '">' . esc_html( $label ) . '</span>';

		// Surface elevated urgency on pending rows now that "High" rides the
		// numeric priority column instead of a distinct status.
		$priority = isset( $item['priority'] ) ? (int) $item['priority'] : Priority::NORMAL;
		if ( in_array( $raw, array( 'queue', 'high' ), true ) && $priority < Priority::NORMAL ) {
			$html .= ' <span class="tmq-status tmq-status-high" title="' . esc_attr(
				/* translators: %d: numeric priority value (lower = more urgent). */
				sprintf( __( 'Priority %d', 'total-mail-queue' ), $priority )
			) . '">' . esc_html__( 'High', 'total-mail-queue' ) . '</span>';
		}
		return $html;
	}

	/**
	 * "SMTP" cell — caches account names per request.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	private static function renderSmtpAccountColumn( array $item ): string {
		$acct_id = intval( $item['smtp_account_id'] ?? 0 );
		if ( 0 === $acct_id ) {
			return '<span class="description">—</span>';
		}
		static $smtp_names = null;
		if ( null === $smtp_names ) {
			$smtp_names = SmtpRepository::namesById();
		}
		$name = $smtp_names[ $acct_id ] ?? __( 'Deleted', 'total-mail-queue' );
		return '<span title="#' . esc_attr( (string) $acct_id ) . '">#' . esc_html( (string) $acct_id ) . ' ' . esc_html( (string) $name ) . '</span>';
	}

	/**
	 * "Source" cell — shows the source_key as a code chip with a link
	 * that filters the log by the same source.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	private static function renderSourceColumn( array $item ): string {
		$key = (string) ( $item['source_key'] ?? '' );
		if ( '' === $key ) {
			return '<span class="description">—</span>';
		}
		$url = admin_url( 'admin.php?page=wp_tmq_mail_queue-tab-log&source_filter=' . rawurlencode( $key ) );
		return '<a href="' . esc_url( $url ) . '" title="' . esc_attr__( 'Filter the log by this source', 'total-mail-queue' ) . '"><code>' . str_replace( array( ':', '_' ), array( ':<wbr>', '_<wbr>' ), esc_html( $key ) ) . '</code></a>';
	}

	/**
	 * "Message" cell — collapsible preview, body lazy-loaded via REST.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	private static function renderMessageColumn( array $item ): string {
		$message = $item['message'];
		if ( ! $message ) {
			return '<em>' . esc_html__( 'Empty', 'total-mail-queue' ) . '</em>';
		}
		if ( ! Access::canReadBody( (string) ( $item['source_key'] ?? '' ) ) ) {
			return '<em class="tmq-body-restricted">' . esc_html( self::restrictedBodyNotice( (string) ( $item['source_key'] ?? '' ) ) ) . '</em>';
		}
		$message_len = strlen( $message );
		$out         = '<details>';
		/* translators: %s: message size in bytes */
		$out .= '<summary class="tmq-view-source" data-tmq-list-message-toggle="' . esc_attr( $item['id'] ) . '">' . wp_kses_post( sprintf( __( 'View message %s', 'total-mail-queue' ), '<i>(' . esc_html( (string) $message_len ) . ' bytes)</i>' ) ) . '</summary>';
		$out .= '<div class="tmq-email-source" data-tmq-list-message-content>' . esc_html__( 'Loading...', 'total-mail-queue' ) . '</div>';
		$out .= '</details>';
		return $out;
	}

	/**
	 * Why the current user cannot read a message body.
	 *
	 * @param string $source_key The row's source.
	 */
	public static function restrictedBodyNotice( string $source_key ): string {
		if ( in_array( $source_key, Access::ADMIN_ONLY_BODIES, true ) && Access::canManage() ) {
			return __( 'This email carries a one-time account link, so its content is shown to administrators only.', 'total-mail-queue' );
		}
		return __( 'The content is shown to users who can manage the mail queue.', 'total-mail-queue' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item Row data.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="id[]" value="' . esc_attr( $item['id'] ) . '" />';
	}

	/**
	 * Bulk actions vary between Retention (delete only) and Log tabs.
	 *
	 * @return array<string,string>
	 */
	public function get_bulk_actions() {
		if ( ! Access::canManage() ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- admin page routing, not form processing
		if ( isset( $_GET['page'] ) && 'wp_tmq_mail_queue-tab-queue' === sanitize_key( $_GET['page'] ) ) {
			return array( 'delete' => __( 'Delete', 'total-mail-queue' ) );
		}
		return array(
			'delete'       => __( 'Delete', 'total-mail-queue' ),
			'resend'       => __( 'Resend', 'total-mail-queue' ),
			'force_resend' => __( 'Force Resend (ignore retry limit)', 'total-mail-queue' ),
		);
	}

	/**
	 * Dispatch the chosen bulk action.
	 */
	public function process_bulk_action(): void {
		if ( ! $this->current_action() || ! Access::canManage() ) {
			return;
		}

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_key( $_POST['_wpnonce'] ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'bulk-' . $this->_args['plural'] ) ) {
			wp_die( esc_html__( 'Security check failed!', 'total-mail-queue' ) );
		}

		$request_ids = isset( $_REQUEST['id'] ) ? wp_parse_id_list( wp_unslash( $_REQUEST['id'] ) ) : array();
		if ( empty( $request_ids ) ) {
			return;
		}

		switch ( $this->current_action() ) {
			case 'delete':
				$this->bulk_delete( $request_ids );
				break;
			case 'resend':
				$this->bulk_resend( $request_ids );
				break;
			case 'force_resend':
				$this->bulk_force_resend( $request_ids );
				break;
		}
	}

	/**
	 * Delete the supplied row ids.
	 *
	 * @param array<int,int> $ids Row ids.
	 */
	private function bulk_delete( array $ids ): void {
		foreach ( $ids as $id ) {
			// A queued row still owns its staged attachments; deleting it is
			// the last chance to remove them.
			$row = QueueRepository::findById( intval( $id ) );
			if ( null !== $row && ! empty( $row['attachments'] ) ) {
				AttachmentStore::releaseFor( Serializer::decode( (string) $row['attachments'] ) );
			}
			QueueRepository::delete( intval( $id ) );
		}
	}

	/**
	 * Re-queue errored rows.
	 *
	 * @param array<int,int> $ids Row ids.
	 */
	private function bulk_resend( array $ids ): void {
		$resend     = 0;
		$errors     = 0;
		$skip_sent  = 0;
		$skip_queue = 0;
		foreach ( $ids as $id ) {
			$row = QueueRepository::findById( intval( $id ) );
			if ( null === $row ) {
				continue;
			}
			if ( 'sent' === $row['status'] ) {
				++$skip_sent;
				continue;
			}
			if ( in_array( $row['status'], array( 'queue', 'high' ), true ) ) {
				++$skip_queue;
				continue;
			}
			if ( ! $row['attachments'] ) {
				++$resend;
				$data = array(
					'timestamp'   => current_time( 'mysql', false ),
					'recipient'   => $row['recipient'],
					'subject'     => $row['subject'],
					'message'     => $row['message'],
					'status'      => 'queue',
					'attachments' => '',
					'headers'     => $row['headers'],
					'source_key'  => $row['source_key'],
					'priority'    => $row['priority'],
				);
				QueueRepository::insert( $data );
				QueueRepository::delete( intval( $id ) );
			} else {
				++$errors;
				echo wp_kses_post( self::attachmentMissingNotice( (string) $row['recipient'] ) );
			}
		}
		self::renderSkipNotices( $skip_sent, $skip_queue );
		$has_skips = ( $errors > 0 || $skip_sent > 0 || $skip_queue > 0 );
		if ( ! $has_skips && $resend > 0 ) {
			wp_safe_redirect( 'admin.php?page=wp_tmq_mail_queue-tab-queue&resent=' . $resend );
			exit;
		}
		if ( $resend > 0 ) {
			$notice = '<div class="notice notice-success is-dismissible">';
			/* translators: %1$d: count, %2$s: link open, %3$s: link close */
			$notice .= '<p>' . sprintf( __( '%1$d email(s) have been put again into the %2$sQueue%3$s.', 'total-mail-queue' ), $resend, '<a href="admin.php?page=wp_tmq_mail_queue-tab-queue">', '</a>' ) . '</p>';
			$notice .= '</div>';
			echo wp_kses_post( $notice );
		}
	}

	/**
	 * Re-queue errored rows ignoring the retry limit.
	 *
	 * @param array<int,int> $ids Row ids.
	 */
	private function bulk_force_resend( array $ids ): void {
		$count      = 0;
		$errors     = 0;
		$skip_sent  = 0;
		$skip_queue = 0;
		foreach ( $ids as $id ) {
			$row = QueueRepository::findById( intval( $id ) );
			if ( null === $row ) {
				continue;
			}
			if ( 'sent' === $row['status'] ) {
				++$skip_sent;
				continue;
			}
			if ( in_array( $row['status'], array( 'queue', 'high' ), true ) ) {
				++$skip_queue;
				continue;
			}
			if ( 'error' !== $row['status'] ) {
				++$errors;
				continue;
			}
			if ( ! $row['attachments'] ) {
				++$count;
				$data = array(
					'timestamp'   => current_time( 'mysql', false ),
					'recipient'   => $row['recipient'],
					'subject'     => $row['subject'],
					'message'     => $row['message'],
					'status'      => 'queue',
					'attachments' => '',
					'headers'     => $row['headers'],
					'source_key'  => $row['source_key'],
					'priority'    => $row['priority'],
					'retry_count' => 0,
					/* translators: %s: original error info */
					'info'        => sprintf( __( 'Force resent — Original: %s', 'total-mail-queue' ), $row['info'] ),
				);
				QueueRepository::insert( $data );
				QueueRepository::delete( intval( $id ) );
			} else {
				++$errors;
				echo wp_kses_post( self::attachmentMissingNotice( (string) $row['recipient'] ) );
			}
		}
		self::renderSkipNotices( $skip_sent, $skip_queue );
		$has_skips = ( $errors > 0 || $skip_sent > 0 || $skip_queue > 0 );
		if ( ! $has_skips && $count > 0 ) {
			wp_safe_redirect( 'admin.php?page=wp_tmq_mail_queue-tab-queue&resent=' . $count );
			exit;
		}
		if ( $count > 0 ) {
			$notice = '<div class="notice notice-success is-dismissible">';
			/* translators: %1$d: number of emails resent, %2$s: link open, %3$s: link close */
			$notice .= '<p>' . sprintf( __( '%1$d email(s) have been force-resent to the %2$sRetention%3$s queue.', 'total-mail-queue' ), $count, '<a href="admin.php?page=wp_tmq_mail_queue-tab-queue">', '</a>' ) . '</p>';
			$notice .= '</div>';
			echo wp_kses_post( $notice );
		}
	}

	/**
	 * Build the notice shown when a row's attachments are no longer available.
	 *
	 * @param string $recipient Encoded recipient.
	 */
	private static function attachmentMissingNotice( string $recipient ): string {
		$notice = '<div class="notice notice-error is-dismissible">';
		/* translators: %s: recipient email address */
		$notice .= '<p><b>' . sprintf( __( 'Sorry, your email to %s can\'t be sent again.', 'total-mail-queue' ), esc_html( $recipient ) ) . '</b></p>';
		$notice .= '<p>' . esc_html__( 'The email used to have attachments, which are not available anymore. Only emails without attachments can be resent.', 'total-mail-queue' ) . '</p>';
		$notice .= '</div>';
		return $notice;
	}

	/**
	 * Echo "skipped because already sent / already in queue" warnings when
	 * the user clicked Resend on rows that don't qualify.
	 *
	 * @param int $skip_sent  Count of skipped rows that were already sent.
	 * @param int $skip_queue Count of skipped rows already pending in the queue.
	 */
	private static function renderSkipNotices( int $skip_sent, int $skip_queue ): void {
		if ( $skip_sent > 0 ) {
			$notice = '<div class="notice notice-warning is-dismissible">';
			/* translators: %d: number of skipped emails */
			$notice .= '<p>' . sprintf( __( '%d email(s) were skipped because they have already been sent successfully. Sent emails cannot be re-queued.', 'total-mail-queue' ), $skip_sent ) . '</p>';
			$notice .= '</div>';
			echo wp_kses_post( $notice );
		}
		if ( $skip_queue > 0 ) {
			$notice = '<div class="notice notice-warning is-dismissible">';
			/* translators: %d: number of skipped emails */
			$notice .= '<p>' . sprintf( __( '%d email(s) were skipped because they are already in the queue waiting to be sent.', 'total-mail-queue' ), $skip_queue ) . '</p>';
			$notice .= '</div>';
			echo wp_kses_post( $notice );
		}
	}
}
