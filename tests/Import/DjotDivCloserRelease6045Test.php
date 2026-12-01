<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-js#6045 (CC-2695 to CC-2699): a block attribute group before a div fence closer applies to the block after
// the div, past blank lines and comment-only lines; a blank line directly after the group still drops it.
final class DjotDivCloserRelease6045Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provider(): array
    {
        return [
            'CC-2695 paragraph' => ["::: box\n{.a}\n:::\n\nnext\n", "::: box\n\n:::\n\n{.a}\nnext\n"],
            'CC-2696 quote' => ["::: box\n{.a}\n:::\n\n> q\n", "::: box\n\n:::\n\n{.a}\n> q\n"],
            'CC-2697 after div content' => ["::: box\npara\n\n{.a}\n:::\n\nnext\n", "::: box\npara\n:::\n\n{.a}\nnext\n"],
            'CC-2698 past a comment' => ["::: box\n{.a}\n:::\n\n{% c %}\n\nnext\n", "::: box\n\n:::\n\n{.a}\nnext\n"],
            'CC-2699 blank line inside the div' => ["::: box\n{.a}\n\n:::\nnext\n", "::: box\n\n:::\n\nnext\n"],
            'longer closer' => [":::: box\n{.a}\n::::\n\nnext\n", "::: box\n\n:::\n\n{.a}\nnext\n"],
            'past two comments' => ["::: box\n{.a}\n:::\n\n{% c %}\n{% d %}\n\nnext\n", "::: box\n\n:::\n\n{.a}\nnext\n"],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($djot, ['from' => 'djot'])->source);
    }
}
