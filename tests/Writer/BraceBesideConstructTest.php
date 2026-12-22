<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125, case one: the brace that swallowed a node takes the backslash, whatever else stands on its line, and no
 * brace of a collapsed label takes one (carve 8435, 8440, 8441).
 */
final class BraceBesideConstructTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSources(): array
    {
        return [
            'tag before a pair' => ['\\{#a}*x*', '\\{#a}*x*'],
            'tag before a pair, closing brace escaped' => ['\\{#a\\}*x*', '\\{#a}*x*'],
            'tag before a pair in a quote' => ['> \\{#a}*x*', '> \\{#a}*x*'],
            'tag before a pair in an item' => ['- \\{#a}*x*', '- \\{#a}*x*'],
            'tag behind a pair' => ['*x* \\{#a}', '*x* \\{#a}'],
            'class and tag before a code span' => ['\\{.b #a}`c`', '\\{.b #a}`c`'],
            'two blocks before a pair' => ['\\{#a} \\{#b} *x*', '\\{#a} \\{#b} *x*'],
            'code span as a value' => ['\\{k=`a`}*x*', '\\{k=`a`}*x*'],
            'code span behind a dash' => ['--{k=\\[`}`', '--\\{k=[`}`'],
            'code span behind an ellipsis' => ['...{k=\\[`}`', '...\\{k=[`}`'],
            'code span behind a dash, asterisk' => ['--{k=\\*`}`', '--\\{k=*`}`'],
            'label behind a caret' => ['^ ^[\\][^[{,]][]', '\\^ ^[\\][^[{,]][]'],
            'label behind an escaped caret' => ['\\^ ^[\\][^[{,]][]', '\\^ ^[\\][^[{,]][]'],
            'label behind a double-star pair' => ['**x** ^[\\][^[{,]][]', '\\*\\*x** ^[\\][^[{,]][]'],
            'label behind a pipe' => ['|^[\\][^[{,]][]', '\\|^[\\][^[{,]][]'],
            'label with an open pair' => ['^ ^[\\][^[{*x]][]', '\\^ ^[\\][^[{*x]][]'],
            'label whose key holds the backslash' => ['^ ^[\\][^[\\{,]][]', '\\^ ^[\\][^[\\{,]][]'],
        ];
    }

    #[DataProvider('provideSources')]
    public function testFormat(string $source, string $expected): void
    {
        $this->assertSame($expected . "\n", Carve::format($source));
        $this->assertSame($expected . "\n", Carve::format($expected . "\n"));
    }

    public function testBlockOfManyTags(): void
    {
        $source = '\\{' . implode(' ', array_fill(0, 200, '#a')) . "}*x*\n";

        $this->assertSame($source, Carve::format($source));
    }
}
