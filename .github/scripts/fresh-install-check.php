<?php
/**
 * Fresh-install gate: activate into an empty database, seed, uninstall, and
 * prove nothing of the plugin's is left (#271).
 *
 * Free Form Certificate's and WaitCast's `fresh-install` jobs are the model
 * (rpgmem/ffcertificate#994, rpgmem/waitcast#625). The unit guard
 * `UninstallFootprintTest` compares lists with lists: every option the code
 * passes to `update_option()` is deleted by the uninstaller. It cannot see
 * what a real activation and a used site write (a transient whose key is
 * built at run time, a capability on a role, a scheduled event, a folder
 * under uploads), nor whether `Uninstaller::uninstall()` actually removes it
 * from a real database. This script runs against a throwaway WordPress the
 * workflow installed onto an empty database, so everything of Total Mail
 * Queue's it finds was made by this plugin.
 *
 * Here `uninstall.php` calls a class, so the manifest is not text to parse:
 * what the plugin owns is named by its prefixes (`wp_tmq_`, `tmq_`,
 * `total_mail_queue`), and the proof is the footprint, read the same way
 * before and after the uninstall.
 *
 * Phases, in the order the workflow runs them:
 *
 *   activate  The plugin was just activated. Its three tables exist and no
 *             other, every `dbDelta()` statement replays with no change on
 *             the MariaDB the job pins, and the reader sees the options
 *             activation wrote.
 *   seeded    The screenshot seed filled the site (queue rows, SMTP
 *             accounts, settings), and a capability is granted to a role
 *             the way Settings does it. The footprint is printed.
 *   plant     The plugin is deactivated. One object per kind the code can
 *             write and the seed does not reach goes in (an access-token
 *             transient, the updater's site transient, a file in the
 *             attachments folder), so the uninstall phase measures every
 *             kind; then the positive control: the reader must see each.
 *   uninstall The plugin was deleted. No table, option, transient, site
 *             transient, capability, user meta, scheduled event or uploads
 *             folder of the plugin's is left.
 *
 * Usage:
 *   php fresh-install-check.php <wp-root> <phase>
 *
 * The uninstall phase runs after WordPress deleted the plugin's folder, so
 * the workflow runs this file from the checkout, and copies the plugin into
 * the site rather than linking it: never delete the plugin from a symlinked
 * checkout, whose folder is the repository.
 *
 * Exit codes: 0 = pass, 1 = a check failed.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

// phpcs:ignoreFile -- CI tooling that never ships (.distignore drops .github/); it reads a throwaway site from the command line.

/**
 * The tables the plugin declares; the activate phase holds `Schema` to it.
 */
const TMQ_FRESH_TABLES = array( 'total_mail_queue', 'total_mail_queue_smtp', 'total_mail_queue_sources' );

/**
 * Print one result.
 *
 * @param bool   $ok     Whether the check passed.
 * @param string $label  Short name.
 * @param string $detail What was found.
 */
function tmq_fresh_check( bool $ok, string $label, string $detail = '' ): bool {
	printf( "  [%s] %-40s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail );
	return $ok;
}

/**
 * Whether a name belongs to the plugin: `wp_tmq_` and `tmq_`.
 *
 * @param string $name An option, transient, meta key, hook or capability.
 */
function tmq_fresh_owned( string $name ): bool {
	return 0 === strpos( $name, 'wp_tmq_' ) || 0 === strpos( $name, 'tmq_' );
}

/**
 * Every object of the plugin's in the database and under uploads, by kind.
 *
 * @return array<string, list<string>>
 */
function tmq_fresh_footprint(): array {
	global $wpdb;
	$sorted = static function ( array $values ): array {
		$values = array_values( array_unique( array_map( 'strval', $values ) ) );
		sort( $values );
		return $values;
	};

	$tables = array();
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'total_mail_queue' ) . '%' ) ) as $table ) {
		$tables[] = substr( (string) $table, strlen( $wpdb->prefix ) );
	}

	// `_` is a LIKE wildcard, so the query is wide and the PHP filter decides.
	$options         = array();
	$transients      = array();
	$site_transients = array();
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( 'tmq_' ) . '%', '%' . $wpdb->esc_like( 'total_mail_queue' ) . '%' ) ) as $name ) {
		$name = (string) $name;
		if ( preg_match( '/^_site_transient_(?:timeout_)?(.+)$/', $name, $m ) ) {
			if ( tmq_fresh_owned( $m[1] ) ) {
				$site_transients[] = $m[1];
			}
		} elseif ( preg_match( '/^_transient_(?:timeout_)?(.+)$/', $name, $m ) ) {
			if ( tmq_fresh_owned( $m[1] ) ) {
				$transients[] = $m[1];
			}
		} elseif ( tmq_fresh_owned( $name ) || 0 === strpos( $name, 'total_mail_queue' ) ) {
			$options[] = $name;
		}
	}

	$user_meta = array_filter( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, '%' . $wpdb->esc_like( 'tmq_' ) . '%' ) ) ), 'tmq_fresh_owned' );

	// Read from the stored option, never from has_cap(): a filter can grant
	// a capability without writing it.
	$caps = array();
	foreach ( (array) get_option( $wpdb->prefix . 'user_roles', array() ) as $slug => $role ) {
		foreach ( array_keys( (array) ( $role['capabilities'] ?? array() ) ) as $cap ) {
			if ( tmq_fresh_owned( (string) $cap ) ) {
				$caps[] = 'role ' . $slug . ': ' . $cap;
			}
		}
	}
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s', $wpdb->usermeta, $wpdb->prefix . 'capabilities' ) ) as $row ) {
		$granted = maybe_unserialize( (string) $row->meta_value );
		foreach ( array_keys( is_array( $granted ) ? $granted : array() ) as $cap ) {
			if ( tmq_fresh_owned( (string) $cap ) ) {
				$caps[] = 'user ' . (int) $row->user_id . ': ' . $cap;
			}
		}
	}

	$events = array();
	foreach ( (array) _get_cron_array() as $hooks ) {
		foreach ( array_keys( (array) $hooks ) as $hook ) {
			if ( tmq_fresh_owned( (string) $hook ) ) {
				$events[] = (string) $hook;
			}
		}
	}

	$uploads = array();
	$base    = (string) wp_upload_dir( null, false )['basedir'];
	foreach ( (array) scandir( $base ) as $entry ) {
		if ( is_string( $entry ) && 0 === strpos( $entry, 'tmq' ) ) {
			$uploads[] = $entry;
		}
	}

	return array(
		'tables'          => $sorted( $tables ),
		'options'         => $sorted( $options ),
		'transients'      => $sorted( $transients ),
		'site transients' => $sorted( $site_transients ),
		'user meta'       => $sorted( $user_meta ),
		'capabilities'    => $sorted( $caps ),
		'events'          => $sorted( $events ),
		'uploads'         => $sorted( $uploads ),
	);
}

/**
 * Print the footprint, one line per kind.
 *
 * @param array<string, list<string>> $found The footprint.
 */
function tmq_fresh_print( array $found ): void {
	foreach ( $found as $kind => $names ) {
		printf( "  [INFO] %-40s %s\n", $kind, count( $names ) . ( $names ? ': ' . implode( ', ', $names ) : '' ) );
	}
}

// ------------------------------------------------------------------ arguments

$tmq_root  = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$tmq_phase = (string) ( $argv[2] ?? '' );
if ( '' === $tmq_root || ! in_array( $tmq_phase, array( 'activate', 'seeded', 'plant', 'uninstall' ), true ) ) {
	fwrite( STDERR, "usage: fresh-install-check.php <wp-root> activate|seeded|plant|uninstall\n" );
	exit( 1 );
}

echo "Total Mail Queue fresh-install check ({$tmq_phase})\n";

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require_once $tmq_root . '/wp-load.php';

global $wpdb;
$ok    = true;
$found = tmq_fresh_footprint();

if ( 'activate' === $tmq_phase ) {
	printf( "  [INFO] %-40s %s\n", 'database server', (string) $wpdb->get_var( 'SELECT VERSION()' ) );
	$ok = tmq_fresh_check( in_array( 'total-mail-queue/total-mail-queue.php', (array) get_option( 'active_plugins', array() ), true ), 'plugin active' ) && $ok;
	$ok = tmq_fresh_check( class_exists( \TotalMailQueue\Database\Schema::class ), 'plugin loaded' ) && $ok;
	if ( ! $ok ) {
		echo "\nFRESH-INSTALL CHECK FAILED\n";
		exit( 1 );
	}
	tmq_fresh_print( $found );

	$declared = TMQ_FRESH_TABLES;
	sort( $declared );
	$ok = tmq_fresh_check( $declared === $found['tables'], 'the three tables, and no other', implode( ', ', $found['tables'] ) ) && $ok;
	$ok = tmq_fresh_check(
		array( \TotalMailQueue\Database\Schema::QUEUE_TABLE, \TotalMailQueue\Database\Schema::SMTP_TABLE, \TotalMailQueue\Database\Schema::SOURCES_TABLE ) === TMQ_FRESH_TABLES,
		'the list agrees with Schema'
	) && $ok;

	// A statement dbDelta() can never satisfy is ALTERed again on every
	// upgrade, in silence (rpgmem/ffcertificate#1087). Schema::install()
	// keeps dbDelta()'s answer to itself, so the ALTERs are read off the
	// queries it sends against the tables it just built.
	$alters = array();
	add_filter(
		'query',
		static function ( string $query ) use ( &$alters ): string {
			if ( preg_match( '/^\s*ALTER TABLE/i', $query ) ) {
				$alters[] = $query;
			}
			return $query;
		}
	);
	\TotalMailQueue\Database\Schema::install();
	$ok = tmq_fresh_check( array() === $alters, 'dbDelta replays with no change', array() === $alters ? 'no ALTER' : implode( ' | ', $alters ) ) && $ok;

	$ok = tmq_fresh_check( array() !== $found['options'], 'activation wrote options' ) && $ok;
} elseif ( 'seeded' === $tmq_phase ) {
	// Capabilities are granted from Settings, never on activation: grant one
	// the way that screen does, so the uninstall has a role to clean.
	$ok    = tmq_fresh_check( \TotalMailQueue\Admin\Access::setRole( 'editor', \TotalMailQueue\Admin\Access::VIEW, true ), 'a capability granted to editor' ) && $ok;
	$found = tmq_fresh_footprint();
	tmq_fresh_print( $found );
	$ok = tmq_fresh_check( count( $found['tables'] ) === count( TMQ_FRESH_TABLES ), 'the tables are still there' ) && $ok;
	$ok = tmq_fresh_check( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'total_mail_queue' ) ) > 0, 'the seed wrote queue rows' ) && $ok;
} elseif ( 'plant' === $tmq_phase ) {
	$ok = tmq_fresh_check( ! in_array( 'total-mail-queue/total-mail-queue.php', (array) get_option( 'active_plugins', array() ), true ), 'plugin deactivated' ) && $ok;

	// What the code writes and the seed does not reach: the M365 access
	// token cache, the updater's cache and an attachment awaiting send.
	set_transient( 'tmq_m365_token_' . md5( 'fresh-install' ), 'fake-token', HOUR_IN_SECONDS );
	set_site_transient( 'wp_tmq_github_update', array( 'fresh' => 1 ), HOUR_IN_SECONDS );
	$dir = trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . 'tmq-attachments/fresh';
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/fresh-install.txt', 'residue' );

	// The positive control: a reader that sees nothing would read the
	// uninstall phase's zeros as clean.
	$found = tmq_fresh_footprint();
	tmq_fresh_print( $found );
	foreach ( array( 'tables', 'options', 'transients', 'site transients', 'capabilities', 'uploads' ) as $kind ) {
		$ok = tmq_fresh_check( array() !== $found[ $kind ], 'the reader sees ' . $kind, count( $found[ $kind ] ) . ' found' ) && $ok;
	}
} else {
	foreach ( $found as $kind => $names ) {
		$ok = tmq_fresh_check( array() === $names, 'no ' . $kind . ' left', array() === $names ? '0 remaining' : implode( ', ', $names ) ) && $ok;
	}
}

echo "\n" . ( $ok ? "FRESH-INSTALL CHECK PASSED\n" : "FRESH-INSTALL CHECK FAILED\n" );
exit( $ok ? 0 : 1 );
