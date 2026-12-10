<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 tests/TestCase/Parser/BelowColumnCommentInChildContainerTest.php to 0.2 C2-W-123 formatting.
 */
final class OpenNestedFenceBeforeCommentTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function terminalFences(): iterable
    {
        yield 'line block and comment fence' => [
            "- x\n  - ::: |\n    %%%\n%% c\n",
            "- x\n  - ::: |\n    %%%\n  %% c\n",
        ];

        yield 'div and comment fence from 0.1' => [
            "- ::: box\n  %%%%\n%% j\n  x\n",
            "- ::: box\n  %%%\n%% j\n\nx\n",
        ];
    }

    #[DataProvider('terminalFences')]
    public function testTerminalFenceChainStaysOpenBeforeComment(string $input, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics($input);

        self::assertSame($expected, $formatted->source);
        self::assertSame($expected, Carve::format($input));
        self::assertSame([], array_values(array_filter(
            $formatted->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->channel->value === 'writer-loss',
        )));
    }
}
