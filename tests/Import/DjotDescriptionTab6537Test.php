<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotDescriptionTab6537Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'one term' => [":\tt\n\n  d\n", ":: t\n: d\n"],
            'two terms' => [":\tt\n\n  d\n\n:\tu\n\n  e\n", ":: t\n: d\n:: u\n: e\n"],
            'quote' => ["> :\tt\n>\n>   d\n", "> :: t\n> : d\n"],
            'list item' => ["- x\n\n  :\tt\n\n    d\n", "- x\n\n  :: t\n  : d\n"],
            'lazy term continuation' => [":\tt\nd\n", ":: t\n   d\n: %%\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testTabAfterDescriptionMarker(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ['from' => 'djot'])->source);
    }
}
