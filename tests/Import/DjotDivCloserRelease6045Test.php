<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7402 (CC-2695 to CC-2699) replaces the carve-js#6045 reading: a block attribute group before a div fence
// closer stays in the div and is dropped there with one loss, past blank lines and comment-only lines too.
final class DjotDivCloserRelease6045Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int}>
     */
    public static function provider(): array
    {
        return [
            'CC-2695 paragraph' => ["::: box\n{.a}\n:::\n\nnext\n", "::: box\n\n:::\n\nnext\n", 1],
            'CC-2696 quote' => ["::: box\n{.a}\n:::\n\n> q\n", "::: box\n\n:::\n\n> q\n", 1],
            'CC-2697 after div content' => ["::: box\npara\n\n{.a}\n:::\n\nnext\n", "::: box\npara\n:::\n\nnext\n", 1],
            'CC-2698 past a comment' => ["::: box\n{.a}\n:::\n\n{% c %}\n\nnext\n", "::: box\n\n:::\n\nnext\n", 1],
            'CC-2699 blank line inside the div' => ["::: box\n{.a}\n\n:::\nnext\n", "::: box\n\n:::\n\nnext\n", 1],
            'longer closer' => [":::: box\n{.a}\n::::\n\nnext\n", "::: box\n\n:::\n\nnext\n", 1],
            'past two comments' => ["::: box\n{.a}\n:::\n\n{% c %}\n{% d %}\n\nnext\n", "::: box\n\n:::\n\nnext\n", 1],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected, int $losses): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $codes = array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics);
        $this->assertSame($losses, count(array_keys($codes, 'import-attribute-dropped', true)));
    }
}
