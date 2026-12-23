<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PendingNotesAndLazyRows7662Test extends TestCase
{
    /**
     * CC-8453 and its neighbors: a line escape inside a pair keeps the pair bare.
     */
    public function testLineEscapeInsideAPairKeepsItBare(): void
    {
        $sources = [
            "[^a]: *a\n  \\- b*\n\n  | a\\|b |\n",
            "[^a]: *a\n  \\- b*\n\n  | \\ |\n  + *x* |\n  | a\\|b |\n",
            "[^a]: *a\n  \\- b*\n",
            "[^a]: /a\n  \\- b/\n\n  | a\\|b |\n",
        ];
        foreach ($sources as $source) {
            $this->assertFormats($source, $source);
        }
    }

    /**
     * CC-8451 and CC-8452: a plus form below lazy lines goes, and the lazy lines keep their columns.
     */
    #[DataProvider('lazyHeads')]
    public function testPlusFormGoesBelowLazyLines(string $head): void
    {
        $this->assertFormats("{$head}\n{*\n- (*\n\n  - x\n", "{$head}\n{*\n- (*\n\n  - +\nx\n");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lazyHeads(): array
    {
        return [
            'plain label' => ['[^a]: *a \\---->'],
            'label outside ASCII' => ['[^é]: *a \\---->'],
            'image on two lines' => ["[^a]: *a \\----> ![b\nc](u)"],
            'code on two lines' => ["[^é]: *a \\----> `b\nc`"],
        ];
    }

    public function testPlusFormGoesBelowLazyLinesOfALaterBlock(): void
    {
        $note = "[^é]: *a \\---->\n{*\n- (*\n\n  - ";
        foreach (["top\n\n", "[^b]: other\n\n", "- x\n- y\n\n"] as $before) {
            $this->assertFormats("{$before}{$note}x\n", "{$before}{$note}+\nx\n");
        }
    }

    /**
     * carve-php#7671 (C2-W-024): a paragraph that keeps its lines takes no trial from the lazy one behind it.
     */
    #[DataProvider('paragraphCounts')]
    public function testAnUnchangedParagraphIsNoLazyTrial(int $count): void
    {
        $lead = "[^a]: p\n\n" . str_repeat("  p\n  \\----> x\n\n", $count) . "  *a \\---->\n{*\n- (*\n\n  q\n";
        $this->assertFormats("{$lead}  \\----> r\n", "{$lead}\\----> r\n");
    }

    /**
     * @return array<string, array{int}>
     */
    public static function paragraphCounts(): array
    {
        return ['below the limit of trials' => [6], 'at the limit' => [7], 'above the limit' => [12]];
    }

    public function testLinesOfABracedCommentAreNotLazyLines(): void
    {
        $parsed = Carve::parseWithLayout("[^a]: *a {% hi\n there %}\n{*\n- (*\n", null, false);
        $source = Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout)->source;

        self::assertSame($source, Carve::format($source));
    }

    /**
     * CC-8454 and CC-8455 are the first two rows.
     */
    #[DataProvider('pendingNotes')]
    public function testCloserThatEndsAPendingNoteIsEscaped(string $source, string $expected): void
    {
        $tree = Carve::parse($source);
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($expected, $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertSame(Carve::render($source), Carve::render($expected));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pendingNotes(): array
    {
        return [
            'text pair' => ['^[[\\]*^*[^][^][]', "^[[]*^*\\[^\\][^][]\n"],
            'empty text pair behind a caret span' => ['^[*[\\^]{}[]\\[[^][]*', "^[*[\\^]{}\\[\\]\\[[^][]*\n"],
            'empty text pair' => ['^[*[]\\[[^][]*', "^[*\\[\\]\\[[^][]*\n"],
            'empty text pair behind text' => ['^[*x[]\\[[^][]*', "^[*x\\[\\]\\[[^][]*\n"],
            'second pending note' => ['^[*^[\\][^]\\[\\][^][]', "^[*^[\\]\\[^\\][][^][]\n"],
        ];
    }

    /**
     * The note rounds are the last resort: a tree an earlier fallback spells keeps that spelling.
     */
    public function testNoteRoundsLeaveASettledTreeAlone(): void
    {
        foreach (['^[\\]x ^[[^][^][]', '^[/*^[[^a][^]\\[[^][]'] as $source) {
            $written = Carve::writeWithDiagnostics(Carve::parse($source));

            self::assertSame($source . "\n", $written->source);
            self::assertSame([], $written->diagnostics);
        }
    }

    private function assertFormats(string $expected, string $source): void
    {
        foreach ([false, true] as $normalize) {
            $written = Carve::formatWithDiagnostics($source, new Options(normalize: $normalize));

            self::assertSame($expected, $written->source);
            self::assertSame([], $written->diagnostics);
        }
        self::assertSame($expected, Carve::format($expected));
    }
}
