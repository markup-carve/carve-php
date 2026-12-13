<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\AltSpelling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageAltFence8189Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function markers(): array
    {
        return ['div' => [':::'], 'comment' => ['%%%']];
    }

    #[DataProvider('markers')]
    public function testContinuedAltFence(string $marker): void
    {
        $result = Carve::importDocument("<p><img src=\"u\" alt=\"a\n{$marker} c\"></p>", ...Opts::import(['from' => 'html']));
        self::assertSame("![a\n\\{$marker} c](u)\n", $result->source);
        self::assertNotContains(
            'structure-unspellable',
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testOneThousandFenceAltSpellings(): void
    {
        for ($index = 0; $index < 1000; $index++) {
            $mark = str_repeat($index % 2 === 0 ? ':' : '%', 3 + $index % 5);
            $alt = "a{$index}\n{$mark} c";
            self::assertSame("a{$index}\n\\{$mark} c", AltSpelling::spell($alt));
            $result = Carve::importDocument("<p><img src=\"u\" alt=\"{$alt}\"></p>", ...Opts::import(['from' => 'html']));
            self::assertSame("![a{$index}\n\\{$mark} c](u)\n", $result->source);
        }
    }

    public function testTwoPercentNearMissStaysBare(): void
    {
        $result = Carve::importDocument("<p><img src=\"u\" alt=\"a\n%% c\"></p>", ...Opts::import(['from' => 'html']));
        self::assertSame("![a\n%% c](u)\n", $result->source);
    }

    public function testFinalColonRunNearMissStaysBare(): void
    {
        $html = "<p>p</p><img src=\"/o\" alt=\"a\n:::\" data-carve-ref=\"r\">";
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));
        self::assertSame("p\n\n![a\n:::][r]\n\n[r]: /o\n", $result->source);
    }
}
