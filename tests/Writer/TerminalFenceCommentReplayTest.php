<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TerminalFenceCommentReplayTest extends TestCase
{
    public function testFenceBeforeSiblingCommentKeepsItsOpenForm(): void
    {
        $input = "- [^n]: %% c\n  -child\n\n  ```\n%%\n\ncode\n\n```\nafter [^n]\n```\n";
        $expected = "- [^n]: %% c\n  -child\n\n  ```\n%%\n\ncode\n\n```\nafter [^n]\n```\n";

        self::assertSame($expected, Carve::format($input));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testQuotedListKeepsTheCommentOutsideItsTerminalFence(): void
    {
        $source = "> - item %% c\n>   -child\n>\n>   ```\n> %% note\n>\n> after [^n]\n>\n> ```\n> after [^n]\n> ```\n";

        self::assertSame($source, Carve::format($source));
        self::assertSame($source, Carve::format(Carve::format($source)));
    }

    public function testNightlyPackSourceIsIdempotent(): void
    {
        $source = "- [^n]: %% c\n    -child\n    ```\n%%\n     code\n     ```\nafter [^n]\n";
        $expected = "- [^n]: %% c\n  -child\n\n  ```\n%%\n\ncode\n\n```\nafter [^n]\n```\n";

        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
