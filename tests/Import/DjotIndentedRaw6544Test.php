<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotIndentedRaw6544Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'top level' => ["  ``` =html\n  <b>x</b>\n  ```\n", "```=html\n<b>x</b>\n```\n"],
            'list item' => ["- x\n\n  ``` =html\n  <b>x</b>\n  ```\n", "- x\n\n  ```=html\n  <b>x</b>\n  ```\n"],
            'quote' => ["> ``` =html\n> <b>x</b>\n> ```\n", "> ```=html\n> <b>x</b>\n> ```\n"],
            'deeper indent' => ["    ``` =html\n    <i>y</i>\n    ```\n", "```=html\n<i>y</i>\n```\n"],
            'after a heading' => ["# h\n  ``` =html\n  <b>x</b>\n  ```\n", "= h\n\n```=html\n<b>x</b>\n```\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testIndentedRawFenceKeepsItsFormatAndPayload(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
