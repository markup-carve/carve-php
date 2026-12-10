<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageAltListMarker7523Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function markerCases(): array
    {
        return [
            'bullet in item' => ['<ul><li>x <img src="/o" alt="a\n- b"> y</li></ul>', "- x ![a\n  \\- b](/o) y\n"],
            'asterisk in item' => ['<ul><li>x <img src="/o" alt="a\n* b"> y</li></ul>', "- x ![a\n  \\* b](/o) y\n"],
            'decimal in item' => ['<ul><li>x <img src="/o" alt="a\n1. b"> y</li></ul>', "- x ![a\n  1\\. b](/o) y\n"],
            'letter in description' => ['<dl><dt>x</dt><dd><img src="/o" alt="a\na. b"></dd></dl>', ":: x\n: ![a\n  a\\. b](/o)\n"],
        ];
    }

    #[DataProvider('markerCases')]
    public function testContinuedAltLineEscapesListMarker(string $html, string $expected): void
    {
        $result = Carve::importDocument(str_replace('\\n', "\n", $html));
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
