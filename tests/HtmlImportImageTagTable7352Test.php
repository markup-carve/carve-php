<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use Dom\HTMLDocument;
use MarkupCarve\Carve\Import\HtmlImageTableTokens;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\TestCase;

/**
 * An `image` start tag stands for `img` in the HTML Standard, also directly in a table, where PHP's parser drops it.
 */
final class HtmlImportImageTagTable7352Test extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(HTMLDocument::class)) {
            self::markTestSkipped('PHP before 8.4 parses HTML with libxml, where the element is not dropped.');
        }
    }

    public function testAnImageTagDirectlyInATableKeepsItsPicture(): void
    {
        $html = '<table><tr><td>x</td></tr><image src=b alt=k></table>';

        self::assertSame("![k](b)\n\n| x |\n", HtmlImporter::import($html)->source);
    }

    public function testAnImageTagInsideACellStillKeepsItsPicture(): void
    {
        $html = '<table><tr><td><image src=b alt=k></td></tr></table>';

        self::assertSame("| ![k](b) |\n", HtmlImporter::import($html)->source);
    }

    public function testAnImageTagInARawTextElementIsNotRewritten(): void
    {
        $html = '<script>var s = "<image src=b>";</script><p>x</p>';

        self::assertSame("x\n", HtmlImporter::import($html)->source);
    }

    public function testSvgImageAndOpaqueTokensRemainUntouched(): void
    {
        $html = '<table><!-- <image src=c> --><tr><td title="<image x">x</td></tr>'
            . '<svg><image href="a.png"/></svg><script>"<image src=d>"</script><image src=b></table>';

        self::assertSame(
            str_replace('<image src=b>', '<img   src=b>', $html),
            (new HtmlImageTableTokens())->normalize($html),
        );
    }

    public function testRawTextNeedsAnExactClosingTag(): void
    {
        $html = '<table><textarea></textareax><image src=b></textarea><image src=c></table>';

        self::assertSame(
            '<table><textarea></textareax><image src=b></textarea><img   src=c></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
    }

    public function testHtmlTokenBoundariesAndForeignBreakout(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame('<table/><img   src=b></table>', $tokens->normalize('<table/><image src=b></table>'));
        self::assertSame('<table><plaintext><image src=b>', $tokens->normalize('<table><plaintext><image src=b>'));
        self::assertSame(
            '<table>< image src=a><img   src=b></table>',
            $tokens->normalize('<table>< image src=a><image src=b></table>'),
        );
        self::assertSame(
            '<table><svg><p></p><img   src=b></table>',
            $tokens->normalize('<table><svg><p></p><image src=b></table>'),
        );
    }

    public function testShortCommentsScriptEscapesAndFontBreakout(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame('<table><!--><img   src=b></table>', $tokens->normalize('<table><!--><image src=b></table>'));
        self::assertSame('<table><!---><img   src=b></table>', $tokens->normalize('<table><!---><image src=b></table>'));
        self::assertSame(
            '<table><script><!--<script></script></table></script><img   src=b></table>',
            $tokens->normalize('<table><script><!--<script></script></table></script><image src=b></table>'),
        );
        self::assertSame(
            '<table><svg><font color=red><img   src=b></font></svg></table>',
            $tokens->normalize('<table><svg><font color=red><image src=b></font></svg></table>'),
        );
    }
}
