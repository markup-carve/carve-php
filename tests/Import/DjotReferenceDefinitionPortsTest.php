<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotReferenceDefinitionPortsTest extends TestCase
{
    public function testGeneratedReferenceKeyWinsOverAuthoredCaseVariant(): void
    {
        $source = Carve::importDocument("[t][u]{DATA-CARVE-REF=evil}\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("[t][u]\n", $source);

        $source = Carve::importDocument("[t][u]{data-carve-ref=evil DATA-CARVE-REF=bad}\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("[t][u]\n", $source);

        $source = Carve::importDocument("[t][u]{DATA-CARVE-REF=bad data-carve-ref=evil}\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("[t][u]\n", $source);
    }

    public function testHeadingReferenceUsesTheFirstDuplicateId(): void
    {
        $source = Carve::importDocument("{#x ID=y}\n# T\n\n[t][T]\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("{#x}\n= T\n\n[t](#x)\n", $source);
    }

    public function testFirstEmptyIdFallsBackToGeneratedHeadingReference(): void
    {
        $source = Carve::importDocument("{id=\"\" ID=x}\n# T\n\n[t][T]\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("= T\n\n[t](#T)\n", $source);
    }

    public function testFirstNonemptyIdWinsOverLaterEmptyCaseVariant(): void
    {
        $source = Carve::importDocument("{id=x ID=\"\"}\n# T\n\n[t][T]\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("{#x}\n= T\n\n[t](#x)\n", $source);
    }

    /**
     * Port of carve-php 0.1.18 DjotLossReportTest::testAdjacentFootnotesRemainFootnotesBesideCaretReference (carve#7045).
     */
    public function testACaretLabelBeforeAColonIsADefinitionNotANoteReference(): void
    {
        $source = Carve::importDocument("[^n]:/u\n\n[^n][^n]\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("[^n][^n]\n\n[^n]: %%\n", $source);
        $html = Carve::render($source);
        $this->assertSame(2, substr_count($html, 'role="doc-noteref"'));
        $this->assertStringStartsWith('<p><a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a><a id="fnref1-2"', $html);
    }

    public function testANoteReferenceWithoutADefinitionGetsAnEmptyNote(): void
    {
        $this->assertSame("a[^n]\n\n[^n]: %%\n", Carve::importDocument("a[^n]\n", ...Opts::import(['from' => 'djot']))->source);
    }

    public function testADefinitionWithoutASpaceResolvesItsReference(): void
    {
        $this->assertSame("[x](/u)\n", Carve::importDocument("[a]:/u\n\n[x][a]\n", ...Opts::import(['from' => 'djot']))->source);
    }

    /**
     * Port of carve-rs 0.1.14 src/djot_migrate/attribute_list_tests.rs (carve#7047).
     *
     * @return array<string, array{string, string}>
     */
    public static function bracketLabels(): array
    {
        return [
            'paragraph' => ["[a[b]: /u\n\n[x][a\\[b]\n", "[x](/u)\n"],
            'table' => ["| [x][a\\[b] |\n\n[a[b]: /u\n", "| [x](/u) |\n"],
            'quote' => ["> [x][a\\[b]\n>\n> [a[b]: /u\n", "> [x](/u)\n"],
            'list' => ["- [x][a\\[b]\n\n[a[b]: /u\n", "- [x](/u)\n"],
            'other escaped punctuation' => ["[a*b]: /u\n\n[x][a\\*b]\n", "[x](/u)\n"],
        ];
    }

    #[DataProvider('bracketLabels')]
    public function testAnEscapedBracketInAReferenceMatchesItsDefinition(string $djot, string $source): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($source, $result->source);
        $this->assertStringContainsString('<a href="/u">x</a>', Carve::render($result->source));
    }
}
