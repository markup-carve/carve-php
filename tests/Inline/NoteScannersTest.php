<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\NoteImages;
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
}
