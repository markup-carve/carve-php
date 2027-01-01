<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CommonMark counts a tab from the column behind the marker, so a tab can be narrow enough to leave a closing fence.
 */
final class MarkdownListFence8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hosts(): iterable
    {
        yield 'a bullet item' => ['- ', "\t```\nx\n", "- ````\n  \t```\n  x\n  ````\n"];
        yield 'a bullet item, longer run' => ['- ', " \t````\nx\n", "- `````\n   \t````\n  x\n  `````\n"];
        yield 'a tab past the column' => ['- ', "  \t```\nx\n", "- ```\n    \t```\n  x\n  ```\n"];
        yield 'an ordered item' => ['1. ', "\t```\nx\n", "1. ````\n   \t```\n   x\n   ````\n"];
        yield 'a marker of four columns' => ['10. ', "\t```\nx\n", "10. ```\n    \t```\n    x\n    ```\n"];
        yield 'no marker' => ['', "\t```\nx\n", "```\n\t```\nx\n```\n"];
    }

    #[DataProvider('hosts')]
    public function testFence(string $marker, string $code, string $expected): void
    {
        $pad = str_repeat(' ', strlen($marker));
        $lines = explode("\n", "`````````\n" . $code . '`````````');
        $source = $marker . implode("\n" . $pad, $lines) . "\n";

        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testQuote(): void
    {
        $tree = new Document([new BlockQuote([new CodeBlock("\t```\nx\n")])]);

        self::assertSame("> ````\n> \t```\n> x\n> ````\n", Carve::writeTo('markdown', $tree));
    }
}
