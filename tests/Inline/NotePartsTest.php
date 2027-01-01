<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\NoteImages;
use MarkupCarve\Carve\Inline\NoteParts;
use MarkupCarve\Carve\Inline\NoteRecord;
use MarkupCarve\Carve\Inline\NoteScanners;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The reading in parts that may end in open notes, on inputs so short that a paragraph never asks for it (carve#8723).
 */
final class NotePartsTest extends TestCase
{
    /**
     * In the note `^[` the last opener is at the depth limit and so is text. Behind the note as text it fits, and an image is
     * open over the `%%`. That is text in each scan of the read, closes the note, and so is a comment (C2-I-074, C2-I-118).
     */
    #[TestWith(["]()\n[[[^]]]"])]
    #[TestWith(["[]]()\n[[[^]]]"])]
    public function testAPercentBehindAnOpenerWithoutRoomIsAComment(string $tail): void
    {
        self::assertSame(0, self::countImages('^[![' . str_repeat('[', 199) . str_repeat(']', 199) . ' %%' . $tail));
    }

    /**
     * With one opener less each has room, and the image forms.
     */
    public function testAnImageFormsWhereEachOpenerHasRoom(): void
    {
        self::assertSame(1, self::countImages('^[![' . str_repeat('[', 198) . str_repeat(']', 198) . " %%]()\n[[[^]]]"));
    }

    /**
     * The first `%%` stands in a code span only once the note is text.
     */
    public function testAPercentThatACodeSpanHidesIsAComment(): void
    {
        self::assertSame(0, self::countImages("x^[![[^[[`]`] %%]` %%[[\n]]()"));
    }

    /**
     * The bracket in the label counts unless a link or a reference closes in front of it (C2-I-077), so the note may close.
     */
    public function testALabelWithAnOpenerTellsOfNoOpenNote(): void
    {
        self::assertSame(0, self::countImages("^[![ %%]\n[^\n%%[]]()[\n%%[^\n!][[ %%]]"));
    }

    /**
     * Once the third `%%` is a comment, a footnote reference on the last line hides openers that were read before.
     */
    public function testAReferenceThatHidesOpenersTellsOfNoOpenNote(): void
    {
        self::assertSame(0, self::countImages("x^[![ %%]\n[^\ny %%[]]()[\ny %%[^\n!][^[[ %%]]"));
        self::assertSame(0, self::countImages("x^[![ %%]\n[^\ny %%[]]()[\ny %%[^\n!] %%^[[^]]"));
    }

    /**
     * The second part starts at the first `%%`. The scan with every caret pair open has no image open there, and the other
     * scans do. So it is text in each of them.
     */
    public function testAPartThatStartsAtAPercentKeepsIt(): void
    {
        self::assertSame(2, self::countImages("![^[[^](u)] %% [``]] %%[[[\n^[]``] %%]()\n![^[[^[][[``]] %%[[\n``] %%]()"));
    }

    private static function countImages(string $text): int
    {
        $spans = [];
        $at = 0;
        foreach (explode("\n", $text) as $line) {
            array_push($spans, $at, $at + strlen($line));
            $at += strlen($line) + 1;
        }
        $content = new Content($text, $spans);
        $context = new InlineContext();
        $scanners = new NoteScanners($content, $context, 0, 0, null, new NoteImages($content->t, false), new NoteRecord($content->t));
        $last = (new NoteParts($scanners, $content->t))->read();
        self::assertNotNull($last);

        return count($last->scanner->formed);
    }
}
