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

    private static function countImages(string $text): int
    {
        $middle = (int)strpos($text, "\n");
        $content = new Content($text, [0, $middle, $middle + 1, strlen($text)]);
        $context = new InlineContext();
        $scanners = new NoteScanners($content, $context, 0, 0, null, new NoteImages($content->t, false), new NoteRecord($content->t));
        $last = (new NoteParts($scanners, $content->t))->read();
        self::assertNotNull($last);

        return count($last->scanner->formed);
    }
}
