<?php
/**
 * The Playground demo's blueprint, held to the tree it names (#272).
 *
 * `docs/playground/blueprint.json` installs the plugin from `main` into
 * WordPress Playground, runs `.github/scripts/screenshots/seed.php` and lands
 * on the Log tab; the README links to it. Nothing runs it in CI, so a rename
 * of the seed, of the tab or of the blueprint itself would break the demo
 * with every gate green. This checks each name still points at something.
 *
 * What it does not see: whether Playground still runs it. That was measured
 * by hand when it was written (every tab opened with its rows and no PHP or
 * script error) and is not repeated here.
 *
 * @package TotalMailQueue\Tests
 */

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class PlaygroundBlueprintTest extends TestCase {

	private const BLUEPRINT = 'docs/playground/blueprint.json';

	/**
	 * The repository root.
	 */
	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * The blueprint, decoded.
	 *
	 * @return array<string, mixed>
	 */
	private static function blueprint(): array {
		$json = file_get_contents( self::root() . '/' . self::BLUEPRINT );
		self::assertIsString( $json, 'The blueprint is missing.' );
		$data = json_decode( $json, true );
		self::assertIsArray( $data, 'The blueprint is not valid JSON: ' . json_last_error_msg() );
		return $data;
	}

	/**
	 * The blueprint's steps of one kind.
	 *
	 * @param string $kind Step name.
	 * @return array<int, array<string, mixed>>
	 */
	private static function steps( string $kind ): array {
		return array_values(
			array_filter(
				self::blueprint()['steps'] ?? array(),
				static fn( $step ) => is_array( $step ) && ( $step['step'] ?? '' ) === $kind
			)
		);
	}

	public function test_it_installs_the_released_plugin_under_its_own_folder(): void {
		$install = self::steps( 'installPlugin' );
		$this->assertCount( 1, $install );
		$this->assertSame(
			array( 'resource' => 'git:directory', 'url' => 'https://github.com/rpgmem/total-mail-queue', 'ref' => 'main' ),
			$install[0]['pluginData'],
			'The demo shows what a site gets: the latest release, which is main.'
		);
		$this->assertSame( 'total-mail-queue', $install[0]['options']['targetFolderName'] ?? '' );
		$this->assertTrue( $install[0]['options']['activate'] ?? false );
	}

	public function test_every_plugin_file_it_requires_exists(): void {
		$prefix = '/wordpress/wp-content/plugins/total-mail-queue/';
		$found  = array();
		foreach ( self::steps( 'runPHP' ) as $step ) {
			preg_match_all( "#require '" . preg_quote( $prefix, '#' ) . "([^']+)'#", (string) $step['code'], $matches );
			$found = array_merge( $found, $matches[1] );
		}
		$this->assertContains( '.github/scripts/screenshots/seed.php', $found, 'The demo fills the screens with the screenshot seed.' );
		foreach ( $found as $path ) {
			$this->assertFileExists( self::root() . '/' . $path );
		}
	}

	public function test_it_lands_on_a_tab_the_plugin_registers(): void {
		$landing = (string) ( self::blueprint()['landingPage'] ?? '' );
		$this->assertMatchesRegularExpression( '#^/wp-admin/admin\.php\?page=([a-z0-9_-]+)$#', $landing );
		preg_match( '#page=([a-z0-9_-]+)#', $landing, $slug );
		$source = (string) file_get_contents( self::root() . '/src/admin/plugin-page.php' );
		$this->assertMatchesRegularExpression( "#public const TAB_[A-Z]+\s*=\s*'" . preg_quote( $slug[1], '#' ) . "';#", $source );
	}

	public function test_the_readme_opens_this_blueprint(): void {
		$readme = (string) file_get_contents( self::root() . '/README.md' );
		$this->assertStringContainsString(
			'https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/rpgmem/total-mail-queue/main/' . self::BLUEPRINT,
			$readme
		);
	}
}
