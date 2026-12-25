<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a group that keeps one lazy line as authored keeps the others, so no line gets a prefix and a backslash.
 */
final class LazyLinesKeptTogetherTest extends TestCase
{
    #[DataProvider('sources')]
    public function testKeepsEveryLazyLine(string $source): void
    {
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([$source, []], [$written->source, $written->diagnostics]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'div' => ["::: foo\n> - [\n- ][]\n- b\n:::\n"];
        yield 'quote' => ["> - [\n- ][]\n- b\n"];
        yield 'plain line' => ["> - [\n- ][]\nb\n"];
        yield 'two lines behind the reference' => ["> - [\n- ][]\n- b\n- c\n"];
    }
}
