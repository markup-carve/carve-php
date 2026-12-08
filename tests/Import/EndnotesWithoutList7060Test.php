<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Port of the 0.1.18 AnUnreferencedEndnotesSectionKeepsItsTextTest.php assertion.
 */
final class EndnotesWithoutList7060Test extends TestCase
{
    public function testSectionWithoutListKeepsItsParagraph(): void
    {
        $result = Carve::importDocument('<section role="doc-endnotes"><p>x</p></section>');
        self::assertSame("x\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testBothMarkersReadBlocksInPlace(): void
    {
        foreach (['role="doc-endnotes"', 'class="footnotes"'] as $marker) {
            $html = '<p>before</p><section ' . $marker . '><p>one</p><p>two</p></section><p>after</p>';
            $result = Carve::importDocument($html);
            self::assertSame("before\n\none\n\ntwo\n\nafter\n", $result->source);
            self::assertSame([], $result->codes());
        }
    }

    public function testMeaningfulSectionAttributesSurvive(): void
    {
        $withId = Carve::importDocument('<section role="doc-endnotes" id="keep"><p>x</p></section>');
        self::assertSame("{#keep}\n:::\nx\n:::\n", $withId->source);
        self::assertSame([], $withId->codes());

        $withClass = Carve::importDocument('<section class="footnotes extra"><p>x</p></section>');
        self::assertSame("::: extra\nx\n:::\n", $withClass->source);
        self::assertSame([], $withClass->codes());
    }

    public function testHeadingCarrierOnASectionWithoutHeadingIsReported(): void
    {
        $result = Carve::importDocument('<section role="doc-endnotes" data-carve-explicit-id=""><p>x</p></section>');
        self::assertSame("x\n", $result->source);
        self::assertSame(['import-carrier-ignored'], $result->codes());
    }

    public function testTemplateInUnlistedSectionIsNotAHeadingSectionCarrier(): void
    {
        $html = '<section role="doc-endnotes" id="x">'
            . '<template data-carve-abbreviations>*[A]: Able</template><p>A</p></section>';
        $result = Carve::importDocument($html);
        self::assertSame("{#x}\n:::\nA\n:::\n", $result->source);
        self::assertSame(['import-carrier-ignored', 'import-element-dropped'], $result->codes());
    }

    public function testHeadingAndFirstOrderedListKeepTheirReadings(): void
    {
        $heading = Carve::importDocument('<section role="doc-endnotes" id="keep"><h2>Title</h2><p>x</p></section>');
        self::assertSame("{#keep}\n== Title\n\nx\n", $heading->source);
        self::assertNotContains('import-structure-repaired', $heading->codes());

        $html = '<p>a<a href="#fn1" role="doc-noteref">1</a></p>'
            . '<section role="doc-endnotes"><ol><li id="fn1"><p>note</p></li></ol></section>';
        $notes = Carve::importDocument($html);
        self::assertStringContainsString('[^1]: note', $notes->source);
        self::assertNotContains('import-structure-repaired', $notes->codes());
    }
}
