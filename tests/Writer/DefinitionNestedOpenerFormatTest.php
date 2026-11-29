<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Extends the 0.1.18 formatter assertions in tests/TestCase/Renderer/CarveFormatterTest.php to 0.2 C2-W-088.
 */
final class DefinitionNestedOpenerFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function descriptions(): iterable
    {
        yield 'CC-1866' => [
            " :: term\n: | A | B |\n  | x | y |\n",
            ":: term\n\n\\: \\| A | B |\n\n| x | y |\n",
        ];

        yield 'one table cell' => [
            " :: term\n: | A |\n",
            ":: term\n\n\\: \\| A |\n",
        ];
    }

    #[DataProvider('descriptions')]
    public function testEveryNestedOpenerIsRepaired(string $input, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }
}
