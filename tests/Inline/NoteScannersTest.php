<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\NoteImages;
use MarkupCarve\Carve\Inline\NoteRecord;
use MarkupCarve\Carve\Inline\NoteScanners;
use MarkupCarve\Carve\Inline\ScanMark;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * What one short part of a long content may cost, where a part can end behind every token.
 */
final class NoteScannersTest extends TestCase
{
    /**
     * Each part hands the next one what it has to know of the comments in front of it: where their run starts (C2-I-026).
     */
    public function testPartsCopyNoCommentsInFront(): void
    {
        $scanners = self::scanners(str_repeat('{%%%%}', 1000) . '*a*');
        $mark = new ScanMark();
        $entries = 0;
        while ($mark->at < 6000) {
            $scan = $scanners->scan($mark, null, $mark->at + 1, PHP_INT_MAX);
            $mark = $scan->scanner->mark ?? new ScanMark($scan->end());
            $entries += count($mark->commentStart);
        }

        self::assertSame(1000, $entries);
        self::assertSame([6000 => 0], $mark->commentStart);
    }

    /**
     * The text in front of a part is not built again at its end.
     */
    public function testPartsBuildNoTextInFront(): void
    {
        $scanners = self::scanners(str_repeat('%x', 1000));
        $mark = new ScanMark();
        $bytes = 0;
        while ($mark->at < 2000) {
            $scan = $scanners->scan($mark, null, $mark->at + 1, PHP_INT_MAX);
            foreach ($scan->tokens->list as $token) {
                $bytes += is_string($token[1]) ? strlen($token[1]) : 0;
            }
            $mark = $scan->scanner->mark ?? new ScanMark($scan->end());
        }

        self::assertSame(2000, $bytes);
    }

    /**
     * Each part asks for the next `%%` behind it, which may stand far off or nowhere.
     */
    #[TestWith([''])]
    #[TestWith([' %%'])]
    public function testPartsSearchForAPercentOnce(string $end): void
    {
        $search = static function (int $count) use ($end): int {
            $text = str_repeat('%x', $count) . $end;
            $images = new NoteImages($text, false);
            $last = new Scanner(new Content($text, [0, strlen($text)]), new InlineContext(), 0, 0, $images);
            $hidden = 0;
            for ($at = 0; $at < 2 * $count; $at += 2) {
                $last->end = $at + 2;
                $hidden += count($images->hidden($last));
                $images->endPart($at + 2);
            }

            return $hidden;
        };
        self::assertSame(0, $search(100));
        $excess = Linearity::excess(static fn () => $search(4000), static fn () => $search(32000), 8);

        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    private static function scanners(string $text): NoteScanners
    {
        return new NoteScanners(
            new Content($text, [0, strlen($text)]),
            new InlineContext(),
            0,
            0,
            null,
            new NoteImages($text, false),
            new NoteRecord($text),
        );
    }
}
