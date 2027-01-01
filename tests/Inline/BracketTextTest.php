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
     * Nested destinations share their text, and only the end of each counts (C2-I-066). So do the closers behind one long
     * label.
     */
    #[TestWith(['](\\\\\\\\', ')', ''])]
    #[TestWith(['](a)', '', '[^'])]
    #[TestWith([']{a=', 'a}', ''])]
    public function testTailsTakeLinearTime(string $tail, string $end, string $front): void
    {
        $text = static fn (int $count): string => $front . ($front === '' ? '' : str_repeat('a', 8 * $count))
            . str_repeat($tail, $count) . str_repeat($end, $count);
        $small = $text(1000);
        $large = $text(8000);
        $excess = Linearity::excess(static fn () => new BracketText($small), static fn () => new BracketText($large), 8);

        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * Closers in a destination with a brace behind that starts no attributes share a place.
     */
    public function testBracesThatStartNoAttributesTakeNoPlace(): void
    {
        $text = '](' . str_repeat(']{', 1000) . ')';

        self::assertLessThan(10, (new BracketText($text))->firstFrom(strlen($text)));
    }

    /**
     * Each run of equal brackets counts as one place, however many they are.
     */
    #[TestWith([1])]
    #[TestWith([126])]
    #[TestWith([127])]
    #[TestWith([128])]
    #[TestWith([70_000])]
    public function testARunOfBracketsIsOneStep(int $count): void
    {
        $brackets = new BracketText('a' . str_repeat('[', $count) . 'b ' . str_repeat(']', $count) . '[');

        self::assertSame([$count, -$count, 1], [$brackets->step(0), $brackets->step(1), $brackets->step(2)]);
        self::assertSame([1, $count + 3], [$brackets->offset(0), $brackets->offset(1)]);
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
