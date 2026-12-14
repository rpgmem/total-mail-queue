<?php
/**
 * Every selector the plugin publishes names something the plugin owns.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use TMQ\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * The form is a guest in someone else's theme, and the settings screen in
 * WordPress's own document, so a rule like `.card { … }` or `select { … }`
 * reaches whatever the host draws under that name on the same page. Every
 * selector carries an `tmq-` (or `tmq_`) name, as a class, an id or an
 * attribute value, which nothing but this plugin prints; Free Form
 * Certificate's `CssNamespaceAnchorTest`, under this plugin's prefix.
 *
 * A compound counts once: `.tmq-settings .card` is anchored by its ancestor,
 * because it matches only inside this plugin's screen. A name that must be
 * unique in the document (an id) is renamed rather than anchored, because an
 * anchor does not stop a second element with the same id.
 *
 * What it does not see: inline styles, which `InlineStyleTest` holds to its
 * list.
 *
 * @coversNothing
 */
final class CssNamespaceAnchorTest extends TestCase {

	/**
	 * Unanchored selectors that stay, by sheet, with the reason.
	 *
	 * `:root` is how a custom property is declared; it is allowed only while
	 * every declaration in it is an `--tmq-*` property, which
	 * `test_a_root_block_declares_only_the_plugins_properties()` holds.
	 */
	private const ALLOWED = array(
		'admin.css' => array(
			':root' => 'the admin palette; every property is --tmq-*',
		),
	);

	/**
	 * Whether a selector names something of the plugin's.
	 *
	 * The prefix must start a name: `#tmq-x`, `.tmq-x`, `[class*="tmq-"]`
	 * and `[data-tmq-x]` are anchored, `.message-tmq-x` is not.
	 */
	private static function anchored( string $selector ): bool {
		return 1 === preg_match( '/(?:^|[^A-Za-z0-9-]|data-)tmq[-_]/', $selector );
	}

	/**
	 * Sheet => unanchored selector => how many times it appears.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function unanchored(): array {
		$out = array();
		foreach ( CssSelectors::sheets() as $path ) {
			foreach ( CssSelectors::of( (string) file_get_contents( $path ) ) as $selector ) {
				if ( ! self::anchored( $selector ) ) {
					$name                      = basename( $path );
					$out[ $name ][ $selector ] = ( $out[ $name ][ $selector ] ?? 0 ) + 1;
				}
			}
		}
		return $out;
	}

	public function test_every_selector_names_something_of_the_plugins(): void {
		$extra = array();
		foreach ( self::unanchored() as $sheet => $selectors ) {
			foreach ( array_keys( $selectors ) as $selector ) {
				if ( ! isset( self::ALLOWED[ $sheet ][ $selector ] ) ) {
					$extra[] = "{$sheet}: {$selector}";
				}
			}
		}

		self::assertSame( array(), $extra, 'Anchor the selector under a tmq- class, or rename the class to tmq-*.' );
	}

	public function test_every_allowed_selector_is_still_there(): void {
		$found = self::unanchored();
		foreach ( self::ALLOWED as $sheet => $selectors ) {
			foreach ( $selectors as $selector => $reason ) {
				self::assertNotSame( '', trim( $reason ), "{$sheet}: {$selector} needs a reason." );
				self::assertArrayHasKey( $selector, $found[ $sheet ] ?? array(), "{$sheet}: {$selector} is gone or anchored; drop it from ALLOWED." );
			}
		}
	}

	public function test_a_root_block_declares_only_the_plugins_properties(): void {
		$read = 0;
		foreach ( CssSelectors::sheets() as $path ) {
			foreach ( CssSelectors::rules( (string) file_get_contents( $path ) ) as $rule ) {
				if ( ':root' !== trim( $rule['selector'] ) ) {
					continue;
				}
				foreach ( CssSelectors::declarations( $rule['body'] ) as list( $property ) ) {
					++$read;
					self::assertStringStartsWith( '--tmq-', $property, basename( $path ) . ': :root reaches the whole document; declare only --tmq-* there.' );
				}
			}
		}
		self::assertGreaterThan( 0, $read, 'No :root declaration was read.' );
	}

	/**
	 * The scan's self-check: the selectors read are recounted by a second
	 * route, the rule openings in the sheet less its at-rules, so a parser
	 * that reads nothing fails rather than reports a clean sheet.
	 */
	public function test_the_scan_reads_every_rule_of_every_sheet(): void {
		$sheets = CssSelectors::sheets();
		$listed = (array) glob( dirname( __DIR__, 2 ) . '/assets/css/*.css' );
		$listed = array_values( array_filter( $listed, static fn( $path ): bool => ! str_ends_with( (string) $path, '.min.css' ) ) );

		self::assertNotEmpty( $sheets, 'No stylesheet was found.' );
		self::assertSame( $listed, $sheets );

		foreach ( $sheets as $path ) {
			$css      = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $path ) );
			$openings = substr_count( $css, '{' ) - (int) preg_match_all( '/@[\w-]+[^{;]*\{/', $css );

			self::assertGreaterThan( 0, $openings, basename( $path ) . ' has no rule.' );
			self::assertCount( $openings, CssSelectors::rules( $css ), basename( $path ) . ': the scan lost rules.' );
		}
	}

	public function test_the_anchor_rule(): void {
		foreach ( array( '.tmq-x', '.tmq-settings .card', '#tmq-x', '[data-tmq-x]', 'a[href^="#tmq-"]', ':root.tmq-dark-mode body', '.tmq_x' ) as $selector ) {
			self::assertTrue( self::anchored( $selector ), $selector );
		}
		foreach ( array( '.card', 'select', ':root', '.message-tmq-x', '.atmq-x', 'body.wp-admin .button' ) as $selector ) {
			self::assertFalse( self::anchored( $selector ), $selector );
		}
	}

	public function test_a_list_counts_each_selector_and_a_compound_once(): void {
		self::assertSame( array( '.a.b', '.c' ), CssSelectors::of( '.a.b, .c { color: red; }' ) );
		self::assertSame( array( '.a' ), CssSelectors::of( '@media (min-width: 1px) { .a { x: y; } } @keyframes k { from { x: y; } }' ) );
		self::assertSame( array( 'img[src^="data:a;b"]' ), CssSelectors::of( 'img[src^="data:a;b"] { x: y; }' ) );
	}
}
