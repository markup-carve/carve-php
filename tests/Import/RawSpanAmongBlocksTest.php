<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-012, C2-H-186: a raw span is inline content, so a run of raw spans among blocks is a paragraph, not a raw block.
 */
final class RawSpanAmongBlocksTest extends TestCase
{
    /**
     * @var string
     */
    private const LATEX = '<span data-carve-raw="latex">\\x</span>';

    /**
     * @var string
     */
    private const HTML = '<span data-carve-raw="html">&lt;b></span>';

    /**
     * @return array<string, array{string, string}>
     */
    public static function kept(): array
    {
        return [
            'between paragraphs' => ['<p>a</p>' . self::LATEX . '<p>b</p>', "a\n\n`\\x`{=latex}\n\nb\n"],
            'alone' => [self::LATEX, "`\\x`{=latex}\n"],
            'two beside each other' => [self::LATEX . self::HTML, "`\\x`{=latex}`<b>`{=html}\n"],
            'in a div' => ['<div>' . self::HTML . '</div>', ":::\n`<b>`{=html}\n:::\n"],
            'in a description' => ['<dl><dt>t<dd>' . self::LATEX . '</dl>', ":: t\n: `\\x`{=latex}\n"],
            'beside a comment' => ['<!--c-->' . self::LATEX, "`<!--c-->`{=html}`\\x`{=latex}\n"],
            'a comment alone' => ['<p>a</p><!--c--><p>b</p>', "a\n\n```=html\n<!--c-->\n```\n\nb\n"],
        ];
    }

    #[DataProvider('kept')]
    public function testRunOfRawSpansIsParagraph(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['rawHtml' => true]));

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testRunOfRawSpansIsDroppedWithRawHtmlOff(): void
    {
        $result = Carve::importDocument('<p>a</p>' . self::LATEX . '<p>b</p>', ...Opts::import([]));

        self::assertSame("a\n\nb\n", $result->source);
        self::assertSame(
            ['import-element-dropped'],
            array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    /**
     * C2-H-186: a run that reads as a paragraph contradicts `data-carve-loose`.
     */
    public function testBareRawSpanContradictsLooseCarrier(): void
    {
        $result = Carve::importDocument(
            '<ul data-carve-loose><li>' . self::LATEX . '</li><li><p>b</p></li></ul>',
            ...Opts::import(['rawHtml' => true]),
        );

        self::assertSame(
            ['import-carrier-ignored'],
            array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testDroppedRawSpanBesideTaskBodyKeepsLooseCarrier(): void
    {
        $result = Carve::importDocument(
            '<ul data-carve-loose><li><label><input type=checkbox></label><div><p>a</p></div>' . self::HTML
                . '</li><li><div>b</div></li></ul>',
            ...Opts::import([]),
        );

        self::assertSame("- [ ] a\n\n- :::\n  b\n  :::\n", $result->source);
        self::assertSame(
            ['import-element-dropped'],
            array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    /**
     * C2-M-065: the spaces before a backlink of a note go, but raw HTML stays as it is.
     */
    public function testRawHtmlInNoteKeepsSpacesBeforeBacklink(): void
    {
        $result = Carve::importDocument(
            '<section class=footnotes><ol><li id=x><object>a <a data-footnote-backref>r</a>b</object></ol></section>',
            ...Opts::import(['rawHtml' => true]),
        );

        self::assertStringContainsString('<object>a <a data-footnote-backref="">', $result->source);
    }
}
