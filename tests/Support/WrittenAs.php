<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use PHPUnit\Framework\Assert;

/**
 * Compares a written source with the one a test states under C2-W-166: a repair may take other backslashes.
 */
final class WrittenAs
{
    public static function assert(string $expected, string $written, string $message = ''): void
    {
        $sameEnd = str_ends_with($expected, "\n") === str_ends_with($written, "\n");
        if ($sameEnd && WrittenSource::ofEngine()->conforms(self::ended($expected), self::ended($written), true)) {
            Assert::assertNotSame('', $written, $message);

            return;
        }
        Assert::assertSame($expected, $written, $message);
    }

    private static function ended(string $source): string
    {
        return str_ends_with($source, "\n") ? $source : $source . "\n";
    }
}
