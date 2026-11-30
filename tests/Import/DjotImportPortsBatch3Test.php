<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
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
            'quoted' => ["> {#one\n> key=1}\n> alpha\n", "> {\\#one\n> key=1}\n> alpha\n", "<blockquote><p>{#one\nkey=1}\nalpha</p></blockquote>"],
            'indented continuation is a run' => ["{#one\n key=1}\nalpha\n", "{#one key=1}\nalpha\n", '<p id="one" key="1">alpha</p>'],
        ];
    }

    // ARefusedDjotBraceRunEscapesItsOpenerTest::testTheOpenerStaysText
    #[DataProvider('braceRuns')]
    public function testARefusedBraceRunStaysText(string $djot, string $carve, string $html): void
    {
        $source = Carve::importDocument($djot, ['from' => 'djot'])->source;
        $this->assertSame($carve, $source);
        $this->assertSame($html, Carve::render($source));
    }

    // DjotReferenceLayoutTest::testClassOverridesKeepOtherInheritedAttributesShared
    public function testALinksOwnClassReplacesTheDefinitionClass(): void
    {
        $source = Carve::importDocument("{.base title=\"a|b\"}\n[r]: /u\n\n| [x][r] | [x][r]{.own} |\n", ['from' => 'djot'])->source;
        $this->assertSame("| [x](/u \"a\\|b\"){.base} | [x](/u \"a\\|b\"){.own} |\n", $source);
        $this->assertSame(
            "<table>\n  <tbody>\n    <tr><td><a href=\"/u\" title=\"a|b\" class=\"base\">x</a></td>"
            . "<td><a href=\"/u\" title=\"a|b\" class=\"own\">x</a></td></tr>\n  </tbody>\n</table>",
            Carve::render($source),
        );
    }

    // DjotLossReportTest::testReferenceAttributesMergeWithTheLinksOwnKeys
    public function testReferenceAttributesYieldToTheLinksOwnKeys(): void
    {
        $source = Carve::importDocument("{title=foo .old}\n[ref]: /url\n\n[ref][]{title=bar .new}\n", ['from' => 'djot'])->source;
        $this->assertSame('<p><a href="/url" title="bar" class="new">ref</a></p>', Carve::render($source));
    }
}
