<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Width;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-119: a cluster counts once, by Unicode 18.0.0 and not by the ICU of the host.
 */
final class ClusterWidthTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function widths(): array
    {
        return [
            'an emoji of two people parts' => ["\u{1F469}\u{200D}\u{1F4BB}", 2],
            'a family of four' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 2],
            'a skin tone' => ["\u{1F44D}\u{1F3FD}", 2],
            'a letter and its accent' => ["e\u{301}", 1],
            'Hangul parts' => ["\u{1112}\u{1161}\u{11AB}", 2],
            'two emoji side by side' => ["\u{1F600}\u{1F600}", 4],
            'a heart behind a joiner' => ["\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F468}", 2],
            'a letter, a joiner and an emoji' => ["a\u{200D}\u{1F600}", 3],
            'an emoji, a joiner and a sign' => ["\u{1F600}\u{200D}\u{2211}", 3],
            'an emoji, a joiner and a check mark' => ["\u{1F600}\u{200D}\u{2713}", 3],
            'two joiners' => ["\u{1F600}\u{200D}\u{200D}\u{1F600}", 4],
            'a heart on fire' => ["\u{2764}\u{FE0F}\u{200D}\u{1F525}", 2],
            'a pirate flag' => ["\u{1F3F4}\u{200D}\u{2620}\u{FE0F}", 2],
            'two flags' => ["\u{1F1E9}\u{1F1EA}\u{1F1EB}\u{1F1F7}", 2],
            'a wide sign of Unicode 16' => ["\u{2630}", 2],
            'an emoji of Unicode 16' => ["\u{1FAC6}", 2],
            'an Indic conjunct' => ["\u{915}\u{94D}\u{937}", 1],
            'a line ending' => ["\r\n", 1],
            'two wide letters' => ["\u{5024}\u{5024}", 4],
        ];
    }

    #[DataProvider('widths')]
    public function testAClusterCountsOnce(string $text, int $width): void
    {
        $this->assertSame($width, Width::of($text));
    }
}
