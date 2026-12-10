<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve#7134: a nested endnotes section moves to the end with a report; one in a heading section stays top-level
 * (C2-H-026, C2-H-158, C2-M-082). Port of carve-js import/test/html-nested-endnotes-5839.test.ts and
 * html-heading-section-endnotes-7140.test.ts.
 */
final class NestedEndnotes7134Test extends TestCase
{
    /**
     * @var string
     */
    private const NOTE = '<section role="doc-endnotes"><ol><li id="fn1"><p>n</p></li></ol></section>';

    /**
     * @var string
     */
    private const REF = '<p>a<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>';

    /**
     * @return array{source: string, codes: array<string>}
     */
    private static function import(string $html): array
    {
        $result = Carve::importDocument($html);

        return ['source' => $result->source, 'codes' => $result->codes()];
    }

    public function testSectionInDivWithParagraphAfterIsReported(): void
    {
        self::assertSame(
            ['source' => ":::\na[^1]\n:::\n\nafter\n\n[^1]: n\n", 'codes' => ['import-structure-repaired']],
            self::import('<div>' . self::REF . self::NOTE . '</div><p>after</p>'),
        );
    }

    public function testNoNestedDirectiveIsWritten(): void
    {
        self::assertSame(
            ['source' => ":::\na[^1]\n\nx\n:::\n\n[^1]: n\n", 'codes' => ['import-structure-repaired']],
            self::import('<div>' . self::REF . self::NOTE . '<p>x</p></div>'),
        );
    }

    public function testTopLevelSectionStaysWithoutReport(): void
    {
        self::assertSame(
            ['source' => "a[^1]\n\n::: footnotes\n\n:::\n\nz\n\n[^1]: n\n", 'codes' => []],
            self::import(self::REF . self::NOTE . '<p>z</p>'),
        );
        // The libxml parser before PHP 8.4 also reports the document wrapper; only the move report matters here.
        $document = self::import('<html><body>' . self::REF . self::NOTE . '<p>z</p></body></html>');
        self::assertNotContains('import-structure-repaired', $document['codes']);
    }

    public function testRenderedHeadingSectionKeepsItsDirective(): void
    {
        $html = Carve::render("== H\n\na[^1]\n\n::: footnotes\n:::\n\nz\n\n[^1]: n\n");
        self::assertSame(
            ['source' => "{#H}\n== H\n\na[^1]\n\n::: footnotes\n\n:::\n\nz\n\n[^1]: n\n", 'codes' => []],
            self::import($html),
        );
    }

    public function testBlocksBehindTheHeadingSectionAreBehindTheNotes(): void
    {
        self::assertSame(
            ['source' => "{#H}\n== H\n\na[^1]\n\n::: footnotes\n\n:::\n\nz\n\n[^1]: n\n", 'codes' => []],
            self::import('<section id="H"><h2>H</h2>' . self::REF . self::NOTE . '</section><p>z</p>'),
        );
        $nested = '<section id="H"><h2>H</h2>' . self::REF . '<section id="S"><h3>S</h3>' . self::NOTE . '</section></section><p>z</p>';
        self::assertSame([], self::import($nested)['codes']);
    }

    public function testNotesEndingTheDocumentWriteNoDirective(): void
    {
        self::assertSame(
            ['source' => "{#H}\n== H\n\na[^1]\n\n[^1]: n\n", 'codes' => []],
            self::import('<section id="H"><h2>H</h2>' . self::REF . self::NOTE . '</section>'),
        );
    }

    public function testContainerInOrAroundHeadingSectionIsReported(): void
    {
        $inside = '<section id="H"><h2>H</h2>' . self::REF . '<div>' . self::NOTE . '</div><p>z</p></section>';
        self::assertSame(['import-structure-repaired'], self::import($inside)['codes']);
        $around = '<blockquote><section id="H"><h2>H</h2>' . self::REF . self::NOTE . '<p>z</p></section></blockquote>';
        self::assertSame(['import-structure-repaired'], self::import($around)['codes']);
        $plain = '<section>' . self::REF . self::NOTE . '<p>z</p></section>';
        self::assertContains('import-structure-repaired', self::import($plain)['codes']);
    }
}
