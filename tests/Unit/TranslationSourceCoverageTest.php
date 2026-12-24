<?php

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TMQ\Tests\Support\I18nCalls;
use TotalMailQueue\Build\PoCatalogue;

require_once __DIR__ . '/../../bin/po-catalogue.php';

/**
 * The code and the catalogue agree, both ways (#277).
 *
 * The .pot was edited by hand until #277, and the only guard compared the
 * .po with its compiled files, never with the code: ten email bodies built
 * by concatenation never reached the catalogue, so a pt_BR site sent them in
 * English, and 81 entries outlived the strings they translated.
 *
 * A: every source string has a translated, non-fuzzy entry in each .po and
 * an entry in the .pot. B: every .pot entry has a call site, or is one of
 * the plugin header fields WordPress translates. Both block at zero; the fix
 * is `bash bin/i18n.sh`, translating what it adds, and running it again.
 * Whether a .po agrees with its .mo and .l10n.php is
 * TranslationCatalogueAgreementTest's question.
 *
 * @covers \TMQ\Tests\Support\I18nCalls
 */
final class TranslationSourceCoverageTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	private const MAIN = 'total-mail-queue.php';

	private const HEADER_FIELDS = array( 'Plugin Name', 'Plugin URI', 'Description', 'Author', 'Author URI' );

	public function test_every_source_string_is_translated_in_every_catalogue(): void {
		$strings = $this->sourceStrings();
		$pot     = $this->ids( self::ROOT . '/languages/total-mail-queue.pot' );
		$pos     = glob( self::ROOT . '/languages/*.po' ) ?: array();
		self::assertNotEmpty( $pos, 'No .po file was found.' );

		$missing = array();
		foreach ( $strings as $string ) {
			if ( ! isset( $pot[ $string ] ) ) {
				$missing[] = ".pot has no entry for: {$string}";
			}
		}
		foreach ( $pos as $po ) {
			$translated = $this->ids( $po, true );
			foreach ( $strings as $string ) {
				if ( ! isset( $translated[ $string ] ) ) {
					$missing[] = basename( $po ) . " has no translation for: {$string}";
				}
			}
		}
		$plurals = $this->pluralsOf( self::ROOT . '/languages/total-mail-queue.pot' );
		foreach ( $this->sourcePlurals() as $pair ) {
			if ( isset( $plurals[ $pair[0] ] ) && $plurals[ $pair[0] ] !== $pair[1] ) {
				$missing[] = ".pot has another plural for: {$pair[0]}";
			}
		}
		self::assertSame( array(), $missing, 'Run `bash bin/i18n.sh`, translate the new entries, then run it again.' );
	}

	public function test_every_catalogue_entry_has_a_call_site(): void {
		$known = array_flip( array_merge( $this->sourceStrings(), $this->headerValues() ) );
		$stale = array();
		foreach ( array_merge( array( self::ROOT . '/languages/total-mail-queue.pot' ), glob( self::ROOT . '/languages/*.po' ) ?: array() ) as $file ) {
			foreach ( array_keys( $this->ids( $file ) ) as $id ) {
				if ( ! isset( $known[ $id ] ) ) {
					$stale[] = basename( $file ) . ": {$id}";
				}
			}
		}
		self::assertSame( array(), $stale, 'An entry no code uses: run `bash bin/i18n.sh`, which drops it.' );
	}

	public function test_every_call_has_a_readable_text_argument(): void {
		$unreadable = array();
		foreach ( $this->files() as $file ) {
			$scan       = I18nCalls::scan( (string) file_get_contents( $file ), $this->relative( $file ) );
			$unreadable = array_merge( $unreadable, $scan['unreadable'] );
		}
		self::assertSame( array(), $unreadable, 'xgettext cannot extract a text built at run time.' );
	}

	public function test_the_scan_reaches_the_sources(): void {
		$files = array_map( array( $this, 'relative' ), $this->files() );
		self::assertSame( $this->recount( self::ROOT . '/src' ), array_values( array_diff( $files, array( self::MAIN ) ) ), 'The recursive iterator and scandir disagree about the sources.' );
		self::assertContains( 'src/sources/core-templates.php', $files );

		$calls   = 0;
		$pattern = '/(?<![\w>:$\\\\])\\\\?(?:' . implode( '|', array_map( 'preg_quote', array_keys( I18nCalls::FUNCTIONS ) ) ) . ')\(/';
		$regex   = 0;
		foreach ( $this->files() as $file ) {
			$calls += I18nCalls::scan( (string) file_get_contents( $file ) )['calls'];
			$regex += preg_match_all( $pattern, php_strip_whitespace( $file ) );
		}
		self::assertGreaterThan( 0, $calls );
		self::assertSame( $regex, $calls, 'The token scan and a regex over comment-stripped code count different calls.' );
		self::assertCount( count( self::HEADER_FIELDS ), $this->headerValues(), 'A plugin header field could not be read.' );
	}

	public function test_the_scanner_reads_the_shapes_it_must(): void {
		$source = <<<'PHP'
<?php
echo __( 'Plain', 'total-mail-queue' );
echo esc_html__( "Line\n" . 'two', 'total-mail-queue' );
echo \_n( 'One item', '%d items', $n, 'total-mail-queue' );
echo $obj->__( 'Method, not a call', 'x' );
function _e( $text ) {}
echo __( $dynamic, 'total-mail-queue' );
echo __( 'Ends with ' . $dynamic, 'total-mail-queue' );
PHP;
		$scan = I18nCalls::scan( $source, 'canary' );
		self::assertSame( array( 'Plain', "Line\ntwo", 'One item' ), $scan['strings'] );
		self::assertSame( array( array( 'One item', '%d items' ) ), $scan['plurals'] );
		self::assertSame( 5, $scan['calls'] );
		self::assertSame( array( 'canary:7 __() argument 1', 'canary:8 __() argument 1' ), $scan['unreadable'] );
	}

	/**
	 * @return list<string>
	 */
	private function sourceStrings(): array {
		$strings = array();
		foreach ( $this->files() as $file ) {
			$strings = array_merge( $strings, I18nCalls::scan( (string) file_get_contents( $file ) )['strings'] );
		}
		self::assertNotEmpty( $strings, 'No source string was found.' );
		return array_values( array_unique( $strings ) );
	}

	/**
	 * @return list<array{0: string, 1: string}>
	 */
	private function sourcePlurals(): array {
		$pairs = array();
		foreach ( $this->files() as $file ) {
			$pairs = array_merge( $pairs, I18nCalls::scan( (string) file_get_contents( $file ) )['plurals'] );
		}
		self::assertNotEmpty( $pairs, 'No plural call was found.' );
		return $pairs;
	}

	/**
	 * @return array<string, string|null>
	 */
	private function pluralsOf( string $path ): array {
		$out = array();
		foreach ( PoCatalogue::read( $path ) as $entry ) {
			$out[ $entry['msgid'] ] = $entry['msgid_plural'];
		}
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private function headerValues(): array {
		$source = (string) file_get_contents( self::ROOT . '/' . self::MAIN );
		$values = array();
		foreach ( self::HEADER_FIELDS as $field ) {
			if ( preg_match( '/^\s*\*\s*' . preg_quote( $field, '/' ) . ':\s*(.+)$/m', $source, $m ) ) {
				$values[] = trim( $m[1] );
			}
		}
		return $values;
	}

	/**
	 * Entry ids of a catalogue (singular msgid), optionally translated ones only.
	 *
	 * @return array<string, true>
	 */
	private function ids( string $path, bool $translated_only = false ): array {
		$ids = array();
		foreach ( PoCatalogue::read( $path ) as $entry ) {
			if ( '' === $entry['msgid'] ) {
				continue;
			}
			if ( $translated_only && ( ! PoCatalogue::is_translated( $entry ) || $entry['fuzzy'] ) ) {
				continue;
			}
			$ids[ $entry['msgid'] ] = true;
		}
		return $ids;
	}

	/**
	 * @return list<string>
	 */
	private function files(): array {
		$files = array( self::ROOT . '/' . self::MAIN );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$found[] = $file->getPathname();
			}
		}
		sort( $found );
		return array_merge( $files, $found );
	}

	/**
	 * @return list<string>
	 */
	private function recount( string $dir ): array {
		$out = array();
		foreach ( scandir( $dir ) ?: array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) ) {
				$out = array_merge( $out, $this->recount( $path ) );
			} elseif ( str_ends_with( $name, '.php' ) ) {
				$out[] = $this->relative( $path );
			}
		}
		sort( $out );
		return $out;
	}

	private function relative( string $path ): string {
		return ltrim( substr( $path, strlen( self::ROOT ) ), '/' );
	}
}
