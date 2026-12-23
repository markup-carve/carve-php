<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-252 (carve#8476): a line of only spaces in an attached region is a blank line of the open block.
 */
final class AttachedFenceBlankLineTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function regions(): array
    {
        return [
            'CC-8462, EQ-81' => ["- a\n+\n```\n    \nx\n```\n", "- a\n\n  ```\n\n  x\n  ```\n"],
            'one space' => ["- a\n+\n```\n \nx\n```\n", "- a\n\n  ```\n\n  x\n  ```\n"],
            'tab' => ["- a\n+\n```\n\t\nx\n```\n", "- a\n\n  ```\n\n  x\n  ```\n"],
            'comment fence' => ["- a\n+\n%%%\n    \nx\n%%%\n", "- a\n\n  %%%\n\n  x\n  %%%\n"],
            'ordered item' => ["1. a\n+\n```\n    \nx\n```\n", "1. a\n\n   ```\n\n   x\n   ```\n"],
        ];
    }

    #[DataProvider('regions')]
    public function testBlankLineIsEmpty(string $attached, string $indented): void
    {
        self::assertSame(Carve::render($indented), Carve::render($attached));
        self::assertSame(Carve::format($indented), Carve::format($attached));
    }

    public function testQuoteMarkerKeepsTheSpacesBehindIt(): void
    {
        $attached = Carve::render("- a\n+\n> ```\n>     \n> x\n> ```\n");

        self::assertSame(Carve::render("- a\n\n  > ```\n  >     \n  > x\n  > ```\n"), $attached);
        self::assertStringContainsString("<code>    \nx", $attached);
    }
}
