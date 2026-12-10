<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTildeRaw6878Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'top level' => ["~~~ =html\n<b>\n~~~\n", "```=html\n<b>\n```\n"],
            'no space before format' => ["~~~=latex\n\\x\n~~~\n", "```=latex\n\\x\n```\n"],
            'quote' => ["> ~~~ =html\n> <b>\n> ~~~\n", "> ```=html\n> <b>\n> ```\n"],
            'list item' => ["- x\n\n  ~~~ =html\n  <b>\n  ~~~\n", "- x\n\n  ```=html\n  <b>\n  ```\n"],
            'backtick and short tilde lines stay content' => [
                "~~~~ =html\n<b>\n~~~\n```\n~~~~\n",
                "````=html\n<b>\n~~~\n```\n````\n",
            ],
            'closes on a longer tilde fence' => ["~~~ =html\n<b>\n```\nx\n~~~~~\n", "````=html\n<b>\n```\nx\n````\n"],
            'unclosed' => ["~~~ =html\n<b>\n", "```=html\n<b>\n```\n"],
            'blank lines at either end' => ["``` =html\n\n<b>\n\n```\n", "```=html\n\n<b>\n\n```\n"],
            'tilde with blank lines at either end' => ["~~~ =html\n\n<b>\n\n~~~\n", "```=html\n\n<b>\n\n```\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testTildeRawFenceImportsAsRawBlock(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
