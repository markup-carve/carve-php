<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Inline\BracketText;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BracketTextTest extends TestCase
{
    /**
     * Each of the openers looks for the same end of its label (C2-I-087).
     */
    #[TestWith([''])]
    #[TestWith([']'])]
    public function testOpenersOfOneLabelTakeLinearTime(string $end): void
    {
        $small = str_repeat('[^', 5000) . $end;
        $large = str_repeat('[^', 40000) . $end;
        $excess = Linearity::excess(static fn () => new BracketText($small), static fn () => new BracketText($large), 8);

        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * A reference hides the openers in its own label, or else its own, and one behind an escaped bracket is in the label.
     */
    public function testALabelEndsAtItsOwnBracket(): void
    {
        self::assertSame([1, 1], self::hidden('[^a] [^b]'));
        self::assertSame([1, 1], self::hidden('[^a\\]b] [^c]'));
        self::assertSame([1, 2], self::hidden('[^a\\]] [^b[[]'));
        self::assertSame([1, 1], self::hidden('[^a] [^b\\]'));
    }

    /**
     * @return array<int>
     */
    private static function hidden(string $text): array
    {
        return array_values((new BracketText($text))->hidden);
    }
}
