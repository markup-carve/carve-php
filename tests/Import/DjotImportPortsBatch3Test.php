<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports of carve-php 0.1.18 Djot importer tests (tests/TestCase/Converter/*).
final class DjotImportPortsBatch3Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function braceRuns(): array
    {
        return [
            'unindented continuation' => ["{#one\nkey=1}\nalpha\n", "{\\#one\nkey=1}\nalpha\n", "<p>{#one\nkey=1}\nalpha</p>"],
            'quoted' => [
                "> {#one\n> key=1}\n> alpha\n",
                "> {\\#one\n> > key=1}\n> alpha\n",
                "<blockquote><p>{#one\n&gt; key=1}\nalpha</p></blockquote>",
            ],
            'indented continuation is a run' => ["{#one\n key=1}\nalpha\n", "{#one key=1}\nalpha\n", '<p id="one" key="1">alpha</p>'],
        ];
    }

    /**
     * 0.1.18 ARefusedDjotBraceRunEscapesItsOpenerTest::testTheOpenerStaysText
     */
    #[DataProvider('braceRuns')]
    public function testARefusedBraceRunStaysText(string $djot, string $carve, string $html): void
    {
        $source = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame($carve, $source);
        $this->assertSame($html, Carve::render($source));
    }

    /**
     * 0.1.18 DjotReferenceLayoutTest::testClassOverridesKeepOtherInheritedAttributesShared
     */
    public function testALinksOwnClassReplacesTheDefinitionClass(): void
    {
        $source = Carve::importDocument(
            "{.base title=\"a|b\"}\n[r]: /u\n\n| [x][r] | [x][r]{.own} |\n",
            ...Opts::import(['from' => 'djot']),
        )->source;
        $this->assertSame("| [x](/u \"a\\|b\"){.base} | [x](/u \"a\\|b\"){.own} |\n", $source);
        $this->assertSame(
            "<table>\n  <tbody>\n    <tr><td><a href=\"/u\" title=\"a|b\" class=\"base\">x</a></td>"
            . "<td><a href=\"/u\" title=\"a|b\" class=\"own\">x</a></td></tr>\n  </tbody>\n</table>",
            Carve::render($source),
        );
    }

    /**
     * 0.1.18 DjotLossReportTest::testReferenceAttributesMergeWithTheLinksOwnKeys
     */
    public function testReferenceAttributesYieldToTheLinksOwnKeys(): void
    {
        $source = Carve::importDocument(
            "{title=foo .old}\n[ref]: /url\n\n[ref][]{title=bar .new}\n",
            ...Opts::import(['from' => 'djot']),
        )->source;
        $this->assertSame('<p><a href="/url" title="bar" class="new">ref</a></p>', Carve::render($source));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function imageDepths(): array
    {
        return ['at the depth guard' => [101], 'far past it' => [1600]];
    }

    /**
     * 0.1.18 DjotNestedImageDepthTest::testNestedImageLabelsKeepTheirTextAtDepth
     */
    #[DataProvider('imageDepths')]
    public function testNestedImageLabelsKeepTheirAltText(int $depth): void
    {
        $source = Carve::importDocument(
            str_repeat('![', $depth) . 'x' . str_repeat('](u)', $depth),
            ...Opts::import(['from' => 'djot']),
        )->source;
        $this->assertSame("![x](u)\n", $source);
        $this->assertSame('<img src="u" alt="x">', Carve::render($source));
    }

    /**
     * 0.1.18 DjotImageReferenceKeysTest::testFootnoteLabelsStayOutsideImageResolution
     */
    public function testAFootnoteReferenceAfterAnExclamationMarkStaysANote(): void
    {
        $source = Carve::importDocument("![^a][]\n\n[^a]: note\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("\\![^a][]\n\n[^a]: note\n", $source);
        $this->assertStringStartsWith(
            '<p>!<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>[]</p>',
            Carve::render($source),
        );
    }

    /**
     * 0.1.18 DjotReferenceLayoutTest::testBracketAndPipeLabelResolvesInsideItsTableCell
     */
    public function testAnEscapedReferenceLabelMatchesItsDefinition(): void
    {
        $source = Carve::importDocument("[a[b|c]: /u\n\n| [x][a\\[b\\|c] |\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("| [x](/u) |\n", $source);
        $this->assertSame(
            "<table>\n  <tbody>\n    <tr><td><a href=\"/u\">x</a></td></tr>\n  </tbody>\n</table>",
            Carve::render($source),
        );
    }

    /**
     * carve#7402: the `{.c}` that opens the note body is dropped at the note end, so the item keeps no class.
     *
     * @return array<string, array{string, string}>
     */
    public static function invisibleLeads(): array
    {
        return [
            'the ticket' => ["- r[^n]\n\n- [^n]: {.c}\n  foo\n", '<li><p>foo</p></li>'],
            'a third item' => ["- a\n\n- b\n\n- [^n]: {.c}\n  foo\n", '<li><p>foo</p></li>'],
            'an ordered list' => ["1. r[^n]\n\n2. [^n]: {.c}\n   foo\n", '<li><p>foo</p></li>'],
            'the invisible lead first' => ["- [^n]: {.c}\n  foo\n\n- r[^n]\n", '<li><p>foo</p></li>'],
            'after a paragraph' => ["p\n\n- r\n\n- [^n]: {.c}\n  foo\n\n[^n]: x\n", '<li><p>foo</p></li>'],
        ];
    }

    /**
     * 0.1.18 ADjotListWithAnInvisibleLeadStaysOneListTest::testTheListStaysOneLooseList
     */
    #[DataProvider('invisibleLeads')]
    public function testAnInvisibleLeadKeepsTheItemsClass(string $djot, string $item): void
    {
        $html = Carve::render(Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
        $this->assertStringContainsString($item, $html);
        $body = (string)preg_replace('~<section role="doc-endnotes".*~s', '', $html);
        $this->assertSame(1, substr_count($body, '<ul>') + substr_count($body, '<ol>'));
    }

    public function testTheTicketsListImportsWithTheClass(): void
    {
        $source = Carve::importDocument("- a\n\n- b\n\n- [^n]: {.c}\n  foo\n", ...Opts::import(['from' => 'djot']))->source;
        // carve-php#6347: the unreferenced note definition is now kept, as carve-js writes it; carve#7402 drops the
        // `{.c}` at the note end.
        $this->assertSame("- a\n\n- b\n\n- foo\n\n[^n]: %%\n", $source);
    }

    public function testACodeSpanPastTheDepthGuardKeepsItsBrackets(): void
    {
        $source = Carve::importDocument(
            str_repeat('![', 101) . '`[x](u)`' . str_repeat('](u)', 101),
            ...Opts::import(['from' => 'djot']),
        )->source;
        $this->assertSame("![[x](u)](u)\n", $source);
    }
}
