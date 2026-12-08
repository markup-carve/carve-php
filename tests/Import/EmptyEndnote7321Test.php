<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-063, CC-2791 to CC-2794: a note left without blocks uses the spellable empty-comment paragraph.
 */
final class EmptyEndnote7321Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function renderedNotes(): array
    {
        return [
            'backlink only' => ["a[^1]\n\n[^1]: %% n\n", "a[^1]\n\n[^1]: {%%}\n"],
            'empty inline note' => ["x ^[]\n", "x [^1]\n\n[^1]: {%%}\n"],
            'reference in list' => ["- a[^1]\n\n[^1]: %% n\n", "- a[^1]\n\n[^1]: {%%}\n"],
            'one empty and one filled note' => [
                "a[^1] b[^2]\n\n[^1]: %% n\n\n[^2]: two\n",
                "a[^1] b[^2]\n\n[^1]: {%%}\n\n[^2]: two\n",
            ],
        ];
    }

    #[DataProvider('renderedNotes')]
    public function testRenderedNoteReachesFixedPoint(string $input, string $expected): void
    {
        $html = Carve::render($input);
        $first = Carve::importDocument($html);

        self::assertSame($expected, $first->source);
        self::assertSame([], $first->codes());
        self::assertSame($html, Carve::render($first->source));
        self::assertSame($expected, Carve::importDocument(Carve::render($first->source))->source);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyEndnotes(): array
    {
        return [
            'empty item' => [
                '<p>a<a href="#fn1" role="doc-noteref">1</a></p>'
                . '<section role="doc-endnotes"><ol><li id="fn1"></li></ol></section>',
            ],
            'empty paragraph' => [
                '<p>a<a href="#fn1" role="doc-noteref">1</a></p>'
                . '<section role="doc-endnotes"><ol><li id="fn1"><p></p></li></ol></section>',
            ],
        ];
    }

    #[DataProvider('emptyEndnotes')]
    public function testEmptyEndnoteItem(string $html): void
    {
        $result = Carve::importDocument($html);
        self::assertSame("a[^1]\n\n[^1]: {%%}\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testRoundtripPreservesEmptyInlineNote(): void
    {
        $html = Carve::render("x ^[]\n", ...Opts::render(['roundtrip' => true]));
        self::assertSame("x ^[]\n", Carve::importDocument($html)->source);
    }

    public function testNoteWithContentIsLeftAlone(): void
    {
        $source = "a[^1]\n\n[^1]: n\n";
        self::assertSame($source, Carve::importDocument(Carve::render($source))->source);
    }

    public function testEmptyCommentDefinitionFormatsUnchanged(): void
    {
        $source = "a[^1]\n\n[^1]: {%%}\n";
        self::assertSame($source, Carve::format($source));
    }
}
