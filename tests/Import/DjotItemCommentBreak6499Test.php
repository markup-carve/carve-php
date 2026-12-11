<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6499: a comment line below paragraph text in an item is paragraph text, so the soft break before it is
// removed and reported (carve-js main output).
final class DjotItemCommentBreak6499Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{string, int|null, string}>}>
     */
    public static function provider(): array
    {
        return [
            'comment below item content' => [
                "- para\n  {% c %}\n",
                "- para\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'comment below div content in an item' => [
                "- ::: w\n  para\n  {% c %}\n  :::\n",
                "- ::: w\n  para\n  :::\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'comment in an ordered item' => [
                "1. para\n   {% c %}\n",
                ". para\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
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
