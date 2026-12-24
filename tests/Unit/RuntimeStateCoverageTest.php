<?php
/**
 * Every class that keeps per-request state in a static property is reset by
 * RuntimeState (#276).
 *
 * `RuntimeState::reset()` clears the plugin's per-request statics, between
 * phases of one request and between tests. A class that gained one without
 * joining it kept its value across tests: `M365Token::$last_error`, left by
 * a token request whose send did not then fail, was taken by the next
 * unrelated failure, which logged Microsoft's reason instead of its own, and
 * only when the suite ran in an order that put the two together.
 *
 * So the classes declaring a mutable static property are read from `src/`
 * and compared with the `::reset()` calls in `RuntimeState::reset()`. A class
 * that keeps its static for the whole process says why in `KEPT`.
 *
 * @package TotalMailQueue\Tests
 */

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class RuntimeStateCoverageTest extends TestCase {

	/**
	 * Classes whose statics live for the whole process, with the reason.
	 */
	private const KEPT = array(
		'TotalMailQueue\\Plugin'         => 'The container, set once at boot.',
		'TotalMailQueue\\Support\\Paths' => 'Memoized directory lookups, a bootstrap-time cache.',
	);

	/**
	 * Every class under src/ that declares a mutable static property.
	 *
	 * @return array<int, string> Fully qualified class names.
	 */
	private static function stateful(): array {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			if ( ! preg_match( '/^\s*(?:private|protected|public)\s+static\s+(?:\??[\w\\\\]+\s+)?\$\w+\s*[=;]/m', $source ) ) {
				continue;
			}
			preg_match( '/^namespace\s+([\w\\\\]+);/m', $source, $namespace );
			preg_match( '/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $source, $class );
			self::assertNotEmpty( $class, 'No class in ' . $file->getPathname() );
			$found[] = $namespace[1] . '\\' . $class[1];
		}
		sort( $found );
		return $found;
	}

	public function test_every_per_request_static_is_reset_by_runtime_state(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/support/runtime-state.php' );
		preg_match( '/function reset\(\): void \{(.*?)\n\t\}/s', $source, $body );
		self::assertNotEmpty( $body, 'RuntimeState::reset() was not found.' );
		$missing = array();
		foreach ( array_diff( self::stateful(), array_keys( self::KEPT ) ) as $class ) {
			$short = substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
			if ( false === strpos( $body[1], $short . '::reset()' ) ) {
				$missing[] = $class;
			}
		}
		self::assertSame( array(), $missing, 'Reset these in RuntimeState::reset(), or name them in KEPT with the reason.' );
	}

	public function test_every_kept_class_still_holds_a_static(): void {
		self::assertSame( array(), array_values( array_diff( array_keys( self::KEPT ), self::stateful() ) ), 'A KEPT entry no longer declares a static; remove it.' );
	}

	public function test_the_scan_reaches_the_classes_it_must(): void {
		// The two the incident involved, so a scan that collapses fails here.
		self::assertContains( 'TotalMailQueue\\Queue\\Tracker', self::stateful() );
		self::assertContains( 'TotalMailQueue\\Smtp\\M365Token', self::stateful() );
	}
}
