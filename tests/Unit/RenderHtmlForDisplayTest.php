<?php

declare(strict_types=1);

namespace TMQ\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers \TotalMailQueue\Support\HtmlPreview
 */
final class RenderHtmlForDisplayTest extends TestCase {

    public function test_passes_through_html_without_base64_inline_data(): void {
        $html = '<p>Hello <strong>world</strong></p>';

        self::assertSame( $html, \TotalMailQueue\Support\HtmlPreview::redactBase64( $html ) );
    }

    public function test_redacts_inline_base64_image_data_in_double_quoted_src(): void {
        $html = '<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA"/>';

        $rendered = \TotalMailQueue\Support\HtmlPreview::redactBase64( $html );

        self::assertStringNotContainsString( 'iVBORw0KGgo', $rendered );
        self::assertStringContainsString( ';base64, [...] "', $rendered );
    }

    public function test_redacts_inline_base64_image_data_in_single_quoted_src(): void {
        $html = "<img src='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA'/>";

        $rendered = \TotalMailQueue\Support\HtmlPreview::redactBase64( $html );

        self::assertStringNotContainsString( 'iVBORw0KGgo', $rendered );
        self::assertStringContainsString( ";base64, [...] '", $rendered );
    }

    public function test_redacts_multiple_inline_payloads_independently(): void {
        $html  = '<img src="data:image/png;base64,AAAA"/>';
        $html .= '<img src="data:image/jpeg;base64,BBBB"/>';

        $rendered = \TotalMailQueue\Support\HtmlPreview::redactBase64( $html );

        self::assertStringNotContainsString( 'AAAA', $rendered );
        self::assertStringNotContainsString( 'BBBB', $rendered );
        self::assertSame( 2, substr_count( $rendered, '[...]' ) );
    }

    // The Text tab is drawn by the vendored html2text, loaded from the folder
    // named for its release (#218): a wrong path is a fatal error here.
    public function test_the_text_tab_converts_the_html_body_with_the_vendored_html2text(): void {
        $message = '<html><head><title>T</title></head><body><p>Hello <a href="https://example.test/a">the link</a></p></body></html>';

        $rendered = \TotalMailQueue\Support\HtmlPreview::renderListMessage( $message, true );

        self::assertSame( 1, preg_match( '#<pre class="tmq-email-plain-text">(.*?)</pre>#s', $rendered, $m ) );
        self::assertStringContainsString( 'Hello', $m[1] );
        self::assertStringContainsString( 'https://example.test/a', $m[1], 'html2text keeps the link target.' );
        self::assertStringNotContainsString( '&lt;p&gt;', $m[1], 'the tags are gone from the text.' );
        self::assertTrue( function_exists( 'convert_html_to_text' ) );
    }
}
