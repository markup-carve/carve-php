<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The attributes of a Djot raw block stay in front of it (carve#8736).
 */
final class DjotRawBlockAttributes8736Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inputs(): array
    {
        return [
            'an id' => [
                "{#a}\n```=html\nx\n```\n",
                "{#a}\n```=html\nx\n```\n",
            ],
            'every kind' => [
                "{#a .b k=v lang=de title=\"q\"}\n``` =latex\n&x <\n```\n",
                "{#a .b :de k=v title=q}\n```=latex\n&x <\n```\n",
            ],
            'an item' => [
                "- a\n\n  {.b}\n  ``` =html\n  x\n  ```\n",
                "- a\n\n  {.b}\n  ```=html\n  x\n  ```\n",
            ],
            'a label for a code block' => [
                "{data-carve-label=foo .b}\n``` =html\nx\n```\n",
                "{.b}\n```=html\nx\n```\n",
            ],
            'no attributes' => [
                "``` =html\nx\n```\n",
                "```=html\nx\n```\n",
            ],
            'a code block that holds the mark of a raw block' => [
                "``` =html\nx\n```\n\n{.b}\n```\n<!--carve-hub-raw-0-->\n```\n",
                "```=html\nx\n```\n\n{.b}\n```\n<!--carve-hub-raw-0-->\n```\n",
            ],
        ];
    }

    #[DataProvider('inputs')]
    public function testTheAttributesAreKept(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
