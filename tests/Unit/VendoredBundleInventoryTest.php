<?php

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TotalMailQueue\Support\HtmlPreview;

/**
 * What `lib/` holds, frozen (#218).
 *
 * The plugin ships one third-party library, html2text, in a folder named for
 * its release, so the version is readable off the tree and a bump has to
 * rename the folder. A new library, a new file in this one, or a constant
 * that no longer matches the folder fails here and has to be stated.
 *
 * @covers \TotalMailQueue\Support\HtmlPreview
 */
final class VendoredBundleInventoryTest extends TestCase {

    private const ROOT = __DIR__ . '/../..';

    /**
     * Everything the html2text folder is allowed to contain.
     *
     * @var list<string>
     */
    private const HTML2TEXT_FILES = array(
        'LICENSE.md',
        'html2text.php',
        'src/Html2Text.php',
        'src/Html2TextException.php',
    );

    public function test_lib_holds_only_the_versioned_html2text_folder(): void {
        $entries = array_values( array_diff( (array) scandir( self::ROOT . '/lib' ), array( '.', '..' ) ) );

        self::assertSame(
            array( 'html2text-' . HtmlPreview::HTML2TEXT_VERSION ),
            $entries,
            'lib/ holds one folder, named for the release HtmlPreview::HTML2TEXT_VERSION declares. Renaming it is part of a bump.'
        );
    }

    public function test_the_html2text_folder_holds_its_files_and_licence(): void {
        $dir   = HtmlPreview::html2textDir();
        $files = array();
        $iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iter as $file ) {
            $files[] = ltrim( str_replace( '\\', '/', substr( (string) $file, strlen( $dir ) ) ), '/' );
        }
        sort( $files );

        self::assertSame( self::HTML2TEXT_FILES, $files, 'The vendored html2text changed shape; state the change here.' );
        self::assertStringStartsWith( 'MIT License', (string) file_get_contents( $dir . '/LICENSE.md' ) );
    }

    public function test_the_folder_path_is_the_one_the_preview_loads(): void {
        self::assertSame(
            realpath( self::ROOT . '/lib/html2text-' . HtmlPreview::HTML2TEXT_VERSION ),
            realpath( HtmlPreview::html2textDir() )
        );
        self::assertFileExists( HtmlPreview::html2textDir() . '/html2text.php' );
    }
}
