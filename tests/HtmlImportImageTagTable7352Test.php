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

    public function testIntegrationPointsQuotedValuesAndCommentEndings(): void
    {
        $tokens = new HtmlImageTableTokens();
        $svg = '<table><tr><td><svg><foreignObject><p>x</p></foreignObject>'
            . '<image href="a.png"/></svg></td></tr></table>';
        self::assertSame($svg, $tokens->normalize($svg));
        self::assertSame(
            '<table data=x"y><img   src=b></table>',
            $tokens->normalize('<table data=x"y><image src=b></table>'),
        );
        self::assertSame(
            '<table><!--x--!><img   src=b></table>',
            $tokens->normalize('<table><!--x--!><image src=b></table>'),
        );
        $raw = "<table><xmp></xmp\x0b><image src=b></xmp></table>";
        self::assertSame($raw, $tokens->normalize($raw));
    }

    public function testIntegrationPointsBelongToTheirNamespace(): void
    {
        $tokens = new HtmlImageTableTokens();
        $math = '<table><math><desc><image src=b></desc></math></table>';
        $svg = '<table><svg><mtext><image src=b></mtext></svg></table>';
        self::assertSame($math, $tokens->normalize($math));
        self::assertSame($svg, $tokens->normalize($svg));
        self::assertSame(
            '<table data=x"y><img   src=b title="foo"></table>',
            $tokens->normalize('<table data=x"y><image src=b title="foo"></table>'),
        );
    }

    public function testFontAttributeTextDoesNotCauseForeignBreakout(): void
    {
        $html = '<table><svg><font title=" color=red"><image src=b></font></svg></table>';

        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
    }

    public function testSlashSpacingForeignEndAndCdataTokens(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame(
            '<table><img   src=b / ></table>',
            $tokens->normalize('<table><image src=b / ></table>'),
        );
        self::assertSame(
            '<table><svg></p><img   src=b></table>',
            $tokens->normalize('<table><svg></p><image src=b></table>'),
        );
        $cdata = '<table><svg><![CDATA[</svg>]]><image href=b /></svg></table>';
        self::assertSame($cdata, $tokens->normalize($cdata));
    }

    public function testRecoverableSlashAndBogusComment(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame(
            '<table a/b><img   src=b alt=k></table>',
            $tokens->normalize('<table a/b><image src=b alt=k></table>'),
        );
        self::assertSame(
            '<table><![CDATA[<script>]]><img   src=b alt=k></table>',
            $tokens->normalize('<table><![CDATA[<script>]]><image src=b alt=k></table>'),
        );
    }

    public function testNormalizerCanBeReused(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame('<table><img   src=a>', $tokens->normalize('<table><image src=a>'));
        self::assertSame('<image src=b>', $tokens->normalize('<image src=b>'));
    }

    public function testForeignImageOwnershipAndSourceRanges(): void
    {
        $foreign = '<table><svg><image><foreignObject></image><image src=b alt=k></svg></table>';
        self::assertSame($foreign, (new HtmlImageTableTokens())->normalize($foreign));

        $image = HtmlImporter::import('<table><image src=b alt=k>a </table>');
        $img = HtmlImporter::import('<table><img   src=b alt=k>a </table>');
        self::assertSame($img->source, $image->source);
        self::assertSame(
            [$img->diagnostics[0]->range?->startOffset, $img->diagnostics[0]->range?->endOffset],
            [$image->diagnostics[0]->range?->startOffset, $image->diagnostics[0]->range?->endOffset],
        );
    }

    public function testIgnoredTableEndDoesNotCloseForeignImage(): void
    {
        $html = '<table><tr><td><tr><svg></td><image src=x>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertSame("| |\n||\n", HtmlImporter::import($html)->source);
    }

    public function testSlashSeparatedAttributesRespectRawText(): void
    {
        $tokens = new HtmlImageTableTokens();
        $raw = '<table><xmp/foo><image src=b></xmp></table>';
        self::assertSame($raw, $tokens->normalize($raw));
        self::assertSame(
            '<table><img  /src=b></table>',
            $tokens->normalize('<table><image/src=b></table>'),
        );
    }

    public function testScriptEscapeEndAndSlashFontBreakout(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame(
            '<table><script><!--<script>--></script><img   src=b alt=k></table>',
            $tokens->normalize('<table><script><!--<script>--></script><image src=b alt=k></table>'),
        );
        self::assertSame(
            '<table><svg><font/color=red><img   src=b alt=k></font></svg></table>',
            $tokens->normalize('<table><svg><font/color=red><image src=b alt=k></font></svg></table>'),
        );
    }

    public function testNestedForeignImagesRemainForeign(): void
    {
        $tokens = new HtmlImageTableTokens();
        $svgMath = '<table><svg><math><mi><image src=b alt=k>';
        $mathSvg = '<table><math><svg><foreignObject><image src=b alt=k>';
        self::assertSame($svgMath, $tokens->normalize($svgMath));
        self::assertSame($mathSvg, $tokens->normalize($mathSvg));
    }

    public function testHtmlTableInsideSvgForeignObjectUsesHtmlImageRule(): void
    {
        $html = '<table><svg><foreignObject><table><image src=x alt=y></table></foreignObject></svg></table>';
        self::assertSame(
            '<table><svg><foreignObject><table><img   src=x alt=y></table></foreignObject></svg></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import(str_replace('<image ', '<img   ', $html))->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testTemplateDoesNotCloseItsParentTable(): void
    {
        $html = '<table><template></table></template><image src=x alt=y>';
        self::assertSame(
            '<table><template></table></template><img   src=x alt=y>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import(str_replace('<image ', '<img   ', $html))->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testIgnoredHtmlEndTagDoesNotCloseSvg(): void
    {
        $html = '<table><form><svg></form><image href="x"></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![', HtmlImporter::import($html)->source);
    }

    public function testForeignObjectEndTagDoesNotCloseSvgAncestor(): void
    {
        $html = '<table><p><svg><foreignObject></p></foreignObject><image src=x></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![', HtmlImporter::import($html)->source);
    }

    public function testForeignObjectClosesAcrossNestedMath(): void
    {
        $html = '<table><svg><foreignObject><math></foreignObject></math><image src=x></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![', HtmlImporter::import($html)->source);
    }

    public function testIgnoredAncestorEndDoesNotCloseTable(): void
    {
        $html = '<p><table></p><image src=b alt=k></table>';
        self::assertSame(
            '<p><table></p><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import(str_replace('<image ', '<img   ', $html))->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testNestedForeignBreakoutAndAdjacentQuotedAttributes(): void
    {
        $tokens = new HtmlImageTableTokens();
        self::assertSame(
            '<table><svg><svg><p><img   src=x alt=y></table>',
            $tokens->normalize('<table><svg><svg><p><image src=x alt=y></table>'),
        );
        $html = '<table a="x"b="> </table>"><image src=x alt=y></table>';
        self::assertSame(
            '<table a="x"b="> </table>"><img   src=x alt=y></table>',
            $tokens->normalize($html),
        );
    }

    public function testUnmatchedForeignObjectEndStaysWithinSvg(): void
    {
        $html = '<table><foreignObject><div><svg></foreignObject><image src=b alt=k></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testUnmatchedEndTagsDoNotRescanDeepStack(): void
    {
        $tokens = new HtmlImageTableTokens();
        $input = '<table>' . str_repeat('<x>', 4000) . str_repeat('</y>', 4000) . '<image src=b>';
        self::assertSame(
            str_replace('<image src=b>', '<img   src=b>', $input),
            $tokens->normalize($input),
        );
    }

    public function testEqualsPrefixedAttributeKeepsTagContext(): void
    {
        $tokens = new HtmlImageTableTokens();
        $raw = '<table><xmp =foo><image src=b></xmp></table>';
        self::assertSame($raw, $tokens->normalize($raw));
        $table = '<table =foo><image src=b alt=k></table>';
        self::assertSame(
            '<table =foo><img   src=b alt=k></table>',
            $tokens->normalize($table),
        );
        self::assertSame(
            HtmlImporter::import('<table =foo><img   src=b alt=k></table>')->source,
            HtmlImporter::import($table)->source,
        );
        $doubleEquals = '<table ==x><image src=b alt=k></table>';
        self::assertSame(
            '<table ==x><img   src=b alt=k></table>',
            $tokens->normalize($doubleEquals),
        );
        self::assertSame(
            HtmlImporter::import('<table ==x><img   src=b alt=k></table>')->source,
            HtmlImporter::import($doubleEquals)->source,
        );
        $raw = '<table><script =><image src=b></script></table>';
        self::assertSame($raw, $tokens->normalize($raw));
        $slashRaw = '<table><textarea/ /><image src=b></textarea></table>';
        self::assertSame($slashRaw, $tokens->normalize($slashRaw));
    }

    public function testMathTextIntegrationKeepsMathRoot(): void
    {
        $html = '<table><math><mtext><p>x</p></mtext><image src=b alt=k></math></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
        $inside = '<table><math><mtext><image src=b alt=k></mtext></math></table>';
        self::assertSame(
            '<table><math><mtext><img   src=b alt=k></mtext></math></table>',
            (new HtmlImageTableTokens())->normalize($inside),
        );
    }

    public function testNestedForeignMathTextIntegration(): void
    {
        $html = '<table><svg><foreignObject><math><mtext><image src=b alt=k></mtext></math></foreignObject></svg></table>';
        $normalized = '<table><svg><foreignObject><math><mtext><img   src=b alt=k></mtext></math></foreignObject></svg></table>';
        self::assertSame($normalized, (new HtmlImageTableTokens())->normalize($html));
        self::assertSame(
            HtmlImporter::import($normalized, ['rawHtml' => true])->source,
            HtmlImporter::import($html, ['rawHtml' => true])->source,
        );
    }

    public function testForeignTagNameKeepsInheritedNamespace(): void
    {
        $tokens = new HtmlImageTableTokens();
        $mathSvg = '<table><math><svg><foreignObject><image src=b></foreignObject></svg></math></table>';
        self::assertSame($mathSvg, $tokens->normalize($mathSvg));
        self::assertStringNotContainsString('![](b)', HtmlImporter::import($mathSvg)->source);
        $unquotedSlash = '<table><svg><svg a=x/></svg><image src=b></svg></table>';
        self::assertSame($unquotedSlash, $tokens->normalize($unquotedSlash));
        self::assertStringNotContainsString('![](b)', HtmlImporter::import($unquotedSlash)->source);
    }

    public function testFosteredHtmlEndClosesSvg(): void
    {
        $html = '<table><div><svg></div><image src=b alt=k></table>';
        self::assertSame(
            '<table><div><svg></div><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><div><svg></div><img   src=b alt=k></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testRowStartClosesImplicitCellBeforeSvg(): void
    {
        $html = '<table><td><tr><svg></td><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testParagraphEndExitsNestedForeignRoots(): void
    {
        $html = '<table><svg><svg></p><image src=b alt=k>';
        self::assertSame(
            '<table><svg><svg></p><img   src=b alt=k>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><svg><svg></p><img   src=b alt=k>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testImplicitRowClosesMathAtRowEnd(): void
    {
        $html = '<table><td><math></tr><image src=b alt=k>';
        self::assertSame(
            '<table><td><math></tr><img   src=b alt=k>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><td><math></tr><img   src=b alt=k>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testIgnoredDescEndKeepsSvgInsideCell(): void
    {
        $html = '<table><td><desc><div><svg></desc><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testLongTableStartTagKeepsImage(): void
    {
        $html = '<table ' . str_repeat('a ', 3000) . '><image src=b alt=k></table>';
        self::assertSame(
            str_replace('<image src=b alt=k>', '<img   src=b alt=k>', $html),
            (new HtmlImageTableTokens())->normalize($html),
        );
    }

    public function testFosteredSectionEndClosesSvg(): void
    {
        $html = '<table><section><svg></section><image src=b alt=k>';
        self::assertSame(
            '<table><section><svg></section><img   src=b alt=k>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><section><svg></section><img   src=b alt=k>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testFosteredAncestorEndDoesNotCloseCaptionSvg(): void
    {
        $html = '<table><div><caption><svg></div><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testSectionStartClosesPreviousRow(): void
    {
        $html = '<table><tr><tbody><svg></tr><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testFosteredCustomEndClosesMath(): void
    {
        $html = '<table><x-thing><math></x-thing><image src=b alt=k>';
        self::assertSame(
            '<table><x-thing><math></x-thing><img   src=b alt=k>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><x-thing><math></x-thing><img   src=b alt=k>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testClosingParagraphBreaksOnlyInnermostForeignRoot(): void
    {
        $html = '<table><svg><math><desc></p></math><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testTemplateEndClosesForeignDescendant(): void
    {
        $html = '<table><template><svg></template><image src=b alt=k></table>';
        self::assertSame(
            '<table><template><svg></template><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><template><svg></template><img   src=b alt=k></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testAdjacentFontColorAttributeBreaksOutOfSvg(): void
    {
        $html = '<table><svg><font title=""color=red><image src=b alt=k></font></svg></table>';
        self::assertSame(
            '<table><svg><font title=""color=red><img   src=b alt=k></font></svg></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><svg><font title=""color=red><img   src=b alt=k></font></svg></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testRowEndClosesFosteredSvg(): void
    {
        $html = '<table><tr><svg></tr><image src=b alt=k></table>';
        self::assertSame(
            '<table><tr><svg></tr><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><tr><svg></tr><img   src=b alt=k></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testSectionEndClosesFosteredSvg(): void
    {
        $html = '<table><tr><svg></tbody><image src=b alt=k></table>';
        self::assertSame(
            '<table><tr><svg></tbody><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><tr><svg></tbody><img   src=b alt=k></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testRowEndInsideCaptionKeepsSvg(): void
    {
        $html = '<table><tr><caption><svg></tr><image src=b alt=k></svg></caption></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testSvgTitleScriptKeepsRawImageText(): void
    {
        $html = '<table><svg><title><script><font color=red><image src=b></script></title></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![](b)', HtmlImporter::import($html)->source);
    }

    public function testSvgTitleCanContainHtmlTable(): void
    {
        $html = '<table><svg><title><table><image src=b alt=k></table></title></svg></table>';
        self::assertSame(
            '<table><svg><title><table><img   src=b alt=k></table></title></svg></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><svg><title><table><img   src=b alt=k></table></title></svg></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testTemplateBlocksRowCloseInsideMath(): void
    {
        $html = '<table><tr><template><math></tr><image src=b></template></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![](b)', HtmlImporter::import($html)->source);
    }

    public function testSectionEndClosesRowBeforeSvgStarts(): void
    {
        $html = '<table><tr></tbody><svg></tr><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testMathEndInsideIntegrationChildIsIgnored(): void
    {
        $html = '<table><math><mtext><span></math></span></mtext><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testCellAndCaptionEndsCloseFosteredSvg(): void
    {
        $tokens = new HtmlImageTableTokens();
        foreach (['<table><caption><svg></caption>', '<table><tr><td><svg></td>'] as $prefix) {
            $html = $prefix . '<image src=b alt=k></table>';
            self::assertSame(
                $prefix . '<img   src=b alt=k></table>',
                $tokens->normalize($html),
            );
            self::assertSame(
                HtmlImporter::import($prefix . '<img   src=b alt=k></table>')->source,
                HtmlImporter::import($html)->source,
            );
        }
    }

    public function testCaptionEndAfterRowKeepsSvg(): void
    {
        $html = '<table><caption><tr><svg></caption><image src=b alt=k></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testBlockedEndTagDoesNotRescanDeepStack(): void
    {
        $html = '<p><table>' . str_repeat('<div>', 2000) . str_repeat('</p>', 2000) . '<image src=b>';
        self::assertSame(
            str_replace('<image src=b>', '<img   src=b>', $html),
            (new HtmlImageTableTokens())->normalize($html),
        );
    }

    public function testSelectInTableDoesNotTurnIgnoredImageIntoImg(): void
    {
        $html = '<table><select><image src=b alt=k></select></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertSame(
            "```=html\n<select></select>\n```\n\n{table}\n```csv\n```\n",
            HtmlImporter::import($html, ['rawHtml' => true])->source,
        );
    }

    public function testRowStartInterruptsSelectInTable(): void
    {
        $html = '<table><select><tr><image src=b alt=k></table>';
        self::assertSame(
            '<table><select><tr><img   src=b alt=k></table>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><select><tr><img   src=b alt=k></table>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testForeignObjectEndClosesNestedSvgBeforeImage(): void
    {
        $html = '<table><svg><foreignObject><svg><title></foreignObject><image src=b alt=k></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testSvgEndClosesNestedForeignIntegrationBeforeImage(): void
    {
        $html = '<table><svg><svg><math><title></svg><image src=b alt=k></svg></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html, ['rawHtml' => true])->source);
    }

    public function testForeignCellTagDoesNotInterruptSelect(): void
    {
        $html = '<table><td><select><mtext><svg><td><image src=x>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![](x)', HtmlImporter::import($html)->source);
    }

    public function testMathAnnotationHtmlIntegrationReturnsToMathAfterClose(): void
    {
        $html = '<table><tr><td><math><annotation-xml encoding="text/html"><table></table>'
            . '</annotation-xml><image src=x></math></td></tr></table>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![](x)', HtmlImporter::import($html)->source);
    }

    public function testMathTextForeignExceptionsPreserveImages(): void
    {
        foreach (['mglyph', 'malignmark'] as $element) {
            $html = '<table><math><mtext><' . $element . '><image src=x></' . $element . '></mtext></math></table>';
            self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        }
    }

    public function testColgroupEndInsideMathDoesNotExposeForeignImage(): void
    {
        $html = '<table><colgroup><math></colgroup><image src=x alt=y>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
    }

    public function testCellEndOutsideCaptionDoesNotCloseMathInsideCaption(): void
    {
        $html = '<table><th><caption><math></th><image src=x alt=y>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![y](x)', HtmlImporter::import($html)->source);
    }

    public function testRowStartExitsForeignObjectAfterForeignRow(): void
    {
        $html = '<table><svg><tr><foreignObject><tr><image src=x alt=y>';
        self::assertSame(
            '<table><svg><tr><foreignObject><tr><img   src=x alt=y>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><svg><tr><foreignObject><tr><img   src=x alt=y>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testSectionEndInsideColgroupKeepsForeignImage(): void
    {
        $html = '<table><tr><colgroup><svg></tbody><image src=b alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](b)', HtmlImporter::import($html)->source);
    }

    public function testMathEndClosesNestedSvgBeforeTableImage(): void
    {
        $short = '<table><math><svg></math><image src=x>';
        self::assertSame(
            '<table><math><svg></math><img   src=x>',
            (new HtmlImageTableTokens())->normalize($short),
        );
        $html = '<table><math><svg></math></svg><image src=x>';
        self::assertSame(
            '<table><math><svg></math></svg><img   src=x>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><math><svg></math></svg><img   src=x>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testForeignTreeCheckRejectsAmbiguousRewrite(): void
    {
        $html = '<table><svg><title><math><mtext></title><image src=x>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        $mixed = '<table><svg><image href="icon.png"/></svg><image src=x alt=y></table>';
        self::assertSame(
            '<table><svg><image href="icon.png"/></svg><img   src=x alt=y></table>',
            (new HtmlImageTableTokens())->normalize($mixed),
        );
        $independent = '<table><image src=good></table>' . $html;
        self::assertSame(
            '<table><img   src=good></table>' . $html,
            (new HtmlImageTableTokens())->normalize($independent),
        );
    }

    public function testTemplateScopeSurvivesNestedRowStart(): void
    {
        $html = '<table><tr><template><tr></table></template><image src=b alt=k>';
        self::assertSame(
            '<table><tr><template><tr></table></template><img   src=b alt=k>',
            (new HtmlImageTableTokens())->normalize($html),
        );
        self::assertSame(
            HtmlImporter::import('<table><tr><template><tr></table></template><img   src=b alt=k>')->source,
            HtmlImporter::import($html)->source,
        );
    }

    public function testIgnoredCaptionEndKeepsMathContext(): void
    {
        $html = '<table><caption><td><math></caption><image src=new alt=k>';
        self::assertSame($html, (new HtmlImageTableTokens())->normalize($html));
        self::assertStringNotContainsString('![k](new)', HtmlImporter::import($html)->source);
    }
}
