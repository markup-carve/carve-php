<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074: the reading of an image does not depend on the number of lines with comments in front of it. A paragraph
 * that uses up the bound on its reads goes on in parts, each with a bound of its own (carve#8652).
 */
final class ImagePartsTest extends TestCase
{
    /**
     * @var string
     */
    private const FRONT = "x ![ %% ]\ny ]\n";

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function tails(): iterable
    {
        $counts = [0, 6, 32, 36, 48, 400, 3000];
        foreach ($counts as $count) {
            yield "A behind {$count} pairs (CC-8861)" => [
                str_repeat(self::FRONT, $count) . "x ![a %% [\ny %% ](u)\n",
                str_repeat("x ![\ny ]\n", $count),
                "x <img src=\"u\" alt=\"a %% [\ny %% \"></p>",
            ];

            yield "B behind {$count} pairs (CC-8862)" => [
                str_repeat(self::FRONT, $count) . "x ![a %% ]\ny ![b %% ]\n](u)\n",
                str_repeat("x ![\ny ]\n", $count),
                "x <img src=\"u\" alt=\"a %% ]\ny ![b %% ]\n\"></p>",
            ];
        }

        yield 'A behind pairs with a code span' => [
            str_repeat("x `c` ![ %% ]\ny ]\n", 80) . "x ![a %% [\ny %% ](u)\n",
            str_repeat("x <code>c</code> ![\ny ]\n", 80),
            "x <img src=\"u\" alt=\"a %% [\ny %% \"></p>",
        ];

        yield 'B behind pairs with a link' => [
            str_repeat("a [l](u) ![ %% ]\ny ]\n", 80) . "x ![a %% ]\ny ![b %% ]\n](u)\n",
            str_repeat("a <a href=\"u\">l</a> ![\ny ]\n", 80),
            "x <img src=\"u\" alt=\"a %% ]\ny ![b %% ]\n\"></p>",
        ];

        yield 'B behind pairs with a note' => [
            str_repeat("x ^[n] ![ %% ]\ny ]\n", 80) . "x ![a %% ]\ny ![b %% ]\n](u)\n",
            '',
            "x <img src=\"u\" alt=\"a %% ]\ny ![b %% ]\n\">",
        ];
    }

    #[DataProvider('tails')]
    public function testTheImageFormsWhateverStandsInFront(string $source, string $front, string $end): void
    {
        $html = Carve::render($source);

        $this->assertStringStartsWith('<p>' . $front, $html);
        $this->assertStringContainsString($end, $html);
        $this->assertSame(1, substr_count($html, '<img'));
    }
}
