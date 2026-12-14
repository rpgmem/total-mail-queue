<?php
/**
 * The dark palette overrides colours only, and every painted pair reads.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use TMQ\Tests\Support\CssPalette;
use PHPUnit\Framework\TestCase;

/**
 * Free Form Certificate's `DarkModeCssTest`, under this plugin's prefix:
 *
 * - Dark is light overridden: each dark block redefines colour tokens only,
 *   and every light colour.
 * - Every rule that paints a text colour and a ground in the same rule meets
 *   4.5:1 (WCAG AA for body text) in the light theme and in the dark.
 *
 * Measured only where both colours resolve to opaque hex values. A pair that
 * inheritance creates (a text token over its container's ground) is not seen;
 * a render with the real screen is what confirms one.
 *
 * Reads the sheets as text; no WordPress needed.
 *
 * @coversNothing
 */
final class DarkModeCssTest extends TestCase {

	/**
	 * Text token => ground token, for pairs inheritance creates: a text
	 * colour set on a container and a ground set on a child, which no single
	 * rule paints together and the scan below cannot see. Kept from
	 * ColorTokensTest, which this test replaces.
	 */
	private const PAIRS = array(
		array( '--tmq-text', '--tmq-bg' ),
		array( '--tmq-text', '--tmq-bg-alt' ),
		array( '--tmq-text', '--tmq-bg-card' ),
		array( '--tmq-text', '--tmq-bg-input' ),
		array( '--tmq-text-muted', '--tmq-bg-card' ),
		array( '--tmq-text-muted', '--tmq-bg-alt' ),
		array( '--tmq-primary', '--tmq-bg-card' ),
		array( '--tmq-primary', '--tmq-primary-light' ),
		array( '--tmq-text-on-primary', '--tmq-primary' ),
		array( '--tmq-text-on-primary', '--tmq-primary-hover' ),
		array( '--tmq-danger-text', '--tmq-bg-card' ),
		array( '--tmq-text-on-signal', '--tmq-success' ),
		array( '--tmq-text-on-signal', '--tmq-danger' ),
		array( '--tmq-success-text', '--tmq-success-bg' ),
		array( '--tmq-warning-text', '--tmq-warning-bg' ),
		array( '--tmq-danger-badge-text', '--tmq-danger-bg' ),
		array( '--tmq-info-text', '--tmq-info-bg' ),
		array( '--tmq-neutral-text', '--tmq-neutral-bg' ),
		array( '--tmq-inverse-text', '--tmq-inverse-bg' ),
		array( '--tmq-code-block-text', '--tmq-code-block-bg' ),
	);

	private const MIN_RATIO = 4.5;

	/**
	 * Measure every rule that paints a text colour on a ground.
	 *
	 * @param string                $css     The sheet's text.
	 * @param array<string, string> $palette Token => hex.
	 * @return array{0: int, 1: array<int, string>} How many pairs were measured, and the failing ones.
	 */
	private static function measure( string $css, array $palette ): array {
		$measured = 0;
		$failing  = array();
		foreach ( CssPalette::rules( $css ) as list( $selector, $decls ) ) {
			$map = array();
			foreach ( $decls as list( $property, $value ) ) {
				$map[ $property ] = $value;
			}
			$local   = array_filter( $map, array( CssPalette::class, 'isHex' ) );
			$resolve = static function ( string $value ) use ( $palette, $local ): ?string {
				if ( preg_match( '/^var\((--[\w-]+)\)$/', $value, $token ) ) {
					$value = $local[ $token[1] ] ?? $palette[ $token[1] ] ?? '';
				}
				return CssPalette::isHex( $value ) ? $value : null;
			};
			$ground  = $map['background-color'] ?? $map['background'] ?? null;
			if ( ! isset( $map['color'] ) || null === $ground ) {
				continue;
			}
			$fg = $resolve( $map['color'] );
			$bg = $resolve( $ground );
			if ( null === $fg || null === $bg ) {
				continue;
			}
			++$measured;
			$ratio = CssPalette::contrast( $fg, $bg );
			if ( $ratio < self::MIN_RATIO ) {
				$failing[] = sprintf( '%s — %s on %s: %.2f:1', $selector, $map['color'], $ground, $ratio );
			}
		}
		return array( $measured, $failing );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function darkBlocks(): array {
		$out = array();
		foreach ( CssPalette::DARK as $sheet => $blocks ) {
			foreach ( $blocks as $light => $dark ) {
				$out[ "{$sheet} {$dark}" ] = array( $sheet, $light, $dark );
			}
		}
		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function themes(): array {
		$out = array();
		foreach ( array_keys( CssPalette::SHEETS ) as $sheet ) {
			$out[ "{$sheet} light" ] = array( $sheet, 'light' );
			$out[ "{$sheet} dark" ]  = array( $sheet, 'dark' );
		}
		return $out;
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function bothThemes(): array {
		return array(
			'light' => array( 'light' ),
			'dark'  => array( 'dark' ),
		);
	}

	/**
	 * @dataProvider bothThemes
	 */
	public function test_every_listed_pair_meets_aa( string $theme ): void {
		$overrides = 'dark' === $theme ? CssPalette::darkOverrides( 'admin.css' ) : array();
		$palette   = CssPalette::palette( CssPalette::css( 'admin.css' ), $overrides );
		$failing   = array();

		foreach ( self::PAIRS as list( $fg, $bg ) ) {
			self::assertArrayHasKey( $fg, $palette, "{$fg} is not declared as a colour." );
			self::assertArrayHasKey( $bg, $palette, "{$bg} is not declared as a colour." );
			$ratio = CssPalette::contrast( $palette[ $fg ], $palette[ $bg ] );
			if ( $ratio < self::MIN_RATIO ) {
				$failing[] = sprintf( '%s on %s: %.2f:1', $fg, $bg, $ratio );
			}
		}

		self::assertSame( array(), $failing );
	}

	/**
	 * @dataProvider darkBlocks
	 */
	public function test_the_dark_block_redefines_every_light_colour_and_colours_only( string $sheet, string $light_selector, string $dark_selector ): void {
		$css   = CssPalette::css( $sheet );
		$light = CssPalette::block( $css, $light_selector );
		$dark  = CssPalette::block( $css, $dark_selector );

		self::assertNotEmpty( $light, "{$sheet}: the light block {$light_selector} was not found." );
		self::assertNotEmpty( $dark, "{$sheet}: the dark block {$dark_selector} was not found." );

		foreach ( $dark as $name => $value ) {
			if ( 0 !== strpos( $name, '--' ) ) {
				continue; // A property the block paints with (`color-scheme`), not a token.
			}
			self::assertArrayHasKey( $name, $light, "{$name} is dark only; the dark block overrides the light tokens." );
			self::assertTrue( CssPalette::isColour( $value ) || str_starts_with( $value, 'url(' ), "{$name} is not a colour; the dark block overrides colours only." );
		}
		$colours = array_keys( array_filter( $light, array( CssPalette::class, 'isColour' ) ) );
		$missing = array_values( array_diff( $colours, array_keys( $dark ) ) );
		self::assertSame( array(), $missing, 'A light colour the dark theme would inherit.' );
	}

	/**
	 * @dataProvider themes
	 */
	public function test_every_painted_pair_meets_aa( string $sheet, string $theme ): void {
		$failing = array();
		foreach ( CssPalette::contexts( $sheet ) as $label => list( $text, $dark ) ) {
			$palette           = CssPalette::palette( $text, 'dark' === $theme ? $dark : array() );
			list( , $found )   = self::measure( CssPalette::css( $sheet ), $palette );
			foreach ( $found as $pair ) {
				$failing[] = "{$label}: {$pair}";
			}
		}

		self::assertSame( array(), $failing );
	}

	/**
	 * The pair scan's self-check: across the sheets it measures something in
	 * each theme, so a reader that resolves nothing fails rather than passes.
	 */
	public function test_the_pair_scan_measures_in_both_themes(): void {
		$counts = array(
			'light' => 0,
			'dark'  => 0,
		);
		foreach ( array_keys( CssPalette::SHEETS ) as $sheet ) {
			foreach ( array_keys( $counts ) as $theme ) {
				foreach ( CssPalette::contexts( $sheet ) as list( $text, $dark ) ) {
					list( $count )      = self::measure( CssPalette::css( $sheet ), CssPalette::palette( $text, 'dark' === $theme ? $dark : array() ) );
					$counts[ $theme ] += $count;
				}
			}
		}

		self::assertGreaterThan( 0, $counts['light'], 'The light pair scan measured nothing.' );
		self::assertGreaterThan( 0, $counts['dark'], 'The dark pair scan measured nothing.' );
	}

	public function test_a_pair_below_aa_fails_in_either_theme(): void {
		$css = ':root { --tmq-ink: #777777; --tmq-ground: #888888; } .a { color: var(--tmq-ink); background: var(--tmq-ground); }';
		list( $count, $failing ) = self::measure( $css, CssPalette::palette( $css ) );
		self::assertSame( 1, $count );
		self::assertCount( 1, $failing, 'A light pair below 4.5:1 must fail.' );

		$ok = ':root { --tmq-ink: #000000; --tmq-ground: #ffffff; } .a { color: var(--tmq-ink); background: var(--tmq-ground); }';
		list( , $failing ) = self::measure( $ok, CssPalette::palette( $ok ) );
		self::assertSame( array(), $failing );

		$dark = $ok . ' :root.d { --tmq-ink: #eeeeee; }';
		list( , $failing ) = self::measure( $ok, CssPalette::palette( $ok, CssPalette::block( $dark, ':root.d' ) ) );
		self::assertCount( 1, $failing, 'A dark pair below 4.5:1 must fail.' );
	}
}
