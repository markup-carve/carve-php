<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use Dom\HTMLDocument;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\SourceLocations;
use PHPUnit\Framework\TestCase;

final class HtmlAdoptionRange7329Test extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(HTMLDocument::class)) {
            self::markTestSkipped('HTML5 source positions require Dom\\HTMLDocument');
        }
    }

    public function testAnchorCloneUsesItsLocatedParent(): void
    {
        $result = Carve::importDocument('<a onclick=x><div onclick=y>x</a>y</div>');
        self::assertSame(":::\nxy\n:::\n", $result->source);
        self::assertSame(
            [['a', 0, 33], ['div', 13, 40], ['a', 13, 40]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testFormattingCloneUsesDetachedCloser(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=a>x<td>n</td>y</i></tr></table>');
        self::assertSame(
            [['i', 11, 25], ['i', 11, 40]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testEnclosingParentDoesNotReplaceCloneOpeningRange(): void
    {
        $result = Carve::importDocument('<div><i><a onclick=z></i><span>');
        self::assertContains(['a', 8, 31], $this->attributes($result->diagnostics));
    }

    public function testImplicitParagraphCloseKeepsOriginalAnchorBoundary(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><p>');
        self::assertContains(['a', 3, 16], $this->attributes($result->diagnostics));
    }

    public function testFosteredFormattingCloneIncludesItsTrailingText(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y');
        self::assertSame(
            [['i', 11, 25], ['i', 11, 36]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testFosteredCloneStopsBeforeAnotherTable(): void
    {
        foreach (
            [
                '<table><tr><a onclick=x>x<td>n</td>y</tr></table><table><tr><a>z<td>m</td>w</a></tr></table>',
                '<table><tr><a onclick=x>x<td>n</td>y</tr></table><table><tr><td>z</td></tr></table>',
            ] as $html
        ) {
            $result = Carve::importDocument($html);
            self::assertSame([['a', 11, 25], ['a', 11, 36]], $this->attributes($result->diagnostics));
        }
    }

    public function testParagraphOwnedAnchorKeepsItsOwnClosingToken(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><div onclick=y>x</a>y</div><p>tail</p></a>');
        self::assertContains(['a', 3, 16], $this->attributes($result->diagnostics));
        self::assertContains(['a', 3, 36], $this->attributes($result->diagnostics));
    }

    public function testCommentedCloserDoesNotClaimAdoptedAnchor(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><div onclick=y>x<!-- </a> -->y</a>z</div>');
        self::assertContains(['a', 3, 50], $this->attributes($result->diagnostics));
    }

    public function testCommentedTableCloserDoesNotBoundFosteredClone(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y<!-- </table> --></tr></table>');
        self::assertContains(['i', 11, 36], $this->attributes($result->diagnostics));
    }

    public function testRawTextCloserDoesNotClaimAdoptedAnchor(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><div>foo<script>var s="</a>"</script>bar</a></div>');
        self::assertContains(['a', 3, 60], $this->attributes($result->diagnostics));
    }

    public function testForeignCdataCloserDoesNotClaimAdoptedAnchor(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><div>foo<svg><![CDATA[> </a>]]></svg>bar</a></div>');
        self::assertContains(['a', 3, 60], $this->attributes($result->diagnostics));
    }

    public function testIgnoredForeignEndTagDoesNotCloseFosteredClone(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y<svg></i></svg>z</tr></table>');
        self::assertContains(['i', 11, 51], $this->attributes($result->diagnostics));
    }

    public function testSelfClosingForeignScriptDoesNotHideLaterTable(): void
    {
        $result = Carve::importDocument('<svg><script/></svg><table><tr><i onclick=x>x<td>n</td>y</tr></table><p>z');
        self::assertSame(
            [['i', 31, 45], ['i', 31, 56], ['i', 31, 73]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testForeignScriptBreakoutKeepsFosteredTextRange(): void
    {
        $html = '<svg><script><table><tr><i onclick=x>x<td>n</td>y</tr></table><p>z</i>';
        $result = Carve::importDocument($html);
        self::assertSame(
            [['i', 24, 38], ['i', 24, 49], ['i', 24, 70]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testMathHtmlIntegrationKeepsFosteredTextSource(): void
    {
        $html = '<table><tr><math><annotation-xml encoding="text/html"><script></table></script>'
            . '</annotation-xml></math><td>foo</td>foo</tr></table>';
        $root = HtmlParser::parse($html);
        SourceLocations::assign($html, $root);
        $text = $root->children[1];
        self::assertTrue($text->isText());
        self::assertSame('foo', $text->name);
        self::assertSame([115, 118], [$text->sourceStart, $text->sourceEnd]);
    }

    public function testIgnoredEndTagBetweenFosteredTextSegments(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y</foo>z');
        self::assertSame([['i', 11, 25], ['i', 11, 43]], $this->attributes($result->diagnostics));
    }

    public function testHtmlContextCdataOpenerIsBogusComment(): void
    {
        foreach (
            [
                '<![CDATA[><table><tr><i onclick=x>x<td>n</td>y</tr></table><p>z</i>'
                    => [['i', 21, 35], ['i', 21, 46], ['i', 21, 67]],
                '<![CDATA[<table><table><tr><i onclick=x>x<td>n</td>y</tr></table><p>z</i>'
                    => [['i', 27, 41], ['i', 27, 52], ['i', 27, 73]],
            ] as $html => $ranges
        ) {
            self::assertSame($ranges, $this->attributes(Carve::importDocument($html)->diagnostics));
        }
    }

    public function testFosteredCloneStopsAtNextExplicitAnchor(): void
    {
        $result = Carve::importDocument('<table><tr><a onclick=x>x<td>n</td>y<a onclick=q>z</a></tr></table>');
        self::assertSame(
            [['a', 11, 25], ['a', 11, 36], ['a', 36, 54]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testNestedFormattingChildDoesNotCutOuterClone(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y<i onclick=y>z</i>w');
        self::assertSame(
            [['i', 11, 25], ['i', 11, 55], ['i', 36, 54]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testFosteredCloneCoversTextSplitByComment(): void
    {
        $result = Carve::importDocument('<table><tr><i onclick=x>x<td>n</td>y<!--c-->z');
        self::assertSame(
            [['i', 11, 25], ['i', 11, 45]],
            $this->attributes($result->diagnostics),
        );
    }

    public function testNestedTableCloseDoesNotReleaseOuterBoundary(): void
    {
        $result = Carve::importDocument('<table><td><table></table></td><i onclick=x>x<td>m</td>y</table><p>z</i>');
        self::assertContains(['i', 31, 56], $this->attributes($result->diagnostics));
    }

    public function testInlineParagraphAncestorsOwnOriginalAndClone(): void
    {
        foreach (['i' => [6, 19, 39], 'span' => [9, 22, 42]] as $tag => [$start, $originalEnd, $cloneEnd]) {
            $result = Carve::importDocument("<p><$tag><a onclick=x><div onclick=y>x</a>y</div>");
            self::assertContains(['a', $start, $originalEnd], $this->attributes($result->diagnostics));
            self::assertContains(['a', $start, $cloneEnd], $this->attributes($result->diagnostics));
        }
    }

    public function testAdoptedAnchorCoversOwnedDescendantsPastItsCloser(): void
    {
        $result = Carve::importDocument('<p><a onclick=x><div onclick=y><b><table>x</a>y</div>');
        self::assertContains(['a', 3, 53], $this->attributes($result->diagnostics));
    }

    public function testInlineDescendantDoesNotExtendClonePastCloser(): void
    {
        foreach (
            [
                '<span><p><a onclick=x><div onclick=y><b>x</a>y</div>' => ['a', 9, 45],
                '<p><a onclick=x><div onclick=y><span>x</a><div>y</div>' => ['a', 3, 42],
            ] as $html => $range
        ) {
            self::assertContains($range, $this->attributes(Carve::importDocument($html)->diagnostics));
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string, int|null, int|null}>
     */
    private function attributes(array $diagnostics): array
    {
        $ranges = [];
        foreach ($diagnostics as $entry) {
            if ($entry->code->value === 'import-attribute-dropped') {
                $ranges[] = [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset];
            }
        }

        return $ranges;
    }
}
