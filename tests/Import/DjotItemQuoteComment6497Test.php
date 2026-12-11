<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6497: a closed comment line in a quote in a list item leaves the quote markers below it alone
// (carve-js main output).
final class DjotItemQuoteComment6497Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{string, int|null, string}>}>
     */
    public static function provider(): array
    {
        return [
            'comment line in a quote in an item' => [
                "- > {% c %}\n  > para\n",
                "- > para\n",
                [],
            ],
            'two comment lines' => [
                "- > {% c %}\n  > {% c %}\n",
                "- >\n",
                [],
            ],
            'comment in an ordered item quote' => [
                "1. > {% c %}\n   > para\n",
                ". > para\n",
                [],
            ],
            'comment with text after it' => [
                "- > {% c %} y\n  > para\n",
                "- > {%%} y\n  > para\n",
                [],
            ],
            'unclosed comment keeps the quote marker' => [
                "- > {% c\n  > para\n",
                "- > {% c\n  > > para\n",
                [],
            ],
            'comment closed by a brace' => [
                "- > {% foo }\n  > para\n",
                "- > para\n",
                [],
            ],
            'bare comment opener closed by a brace' => [
                "- > {%}\n  > para\n",
                "- > para\n",
                [],
            ],
        ];
    }

    /**
     * @param string $djot
     * @param string $expected
     * @param array<array{string, int|null, string}> $diagnostics
     */
    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected, array $diagnostics): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $actual = array_map(
            static fn ($entry): array => [$entry->code->value, $entry->sourceLine, $entry->message],
            $result->diagnostics,
        );
        $this->assertSame($diagnostics, $actual);
    }
}
