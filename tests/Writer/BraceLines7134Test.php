<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BraceLines7134Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lines(): iterable
    {
        yield 'top level' => ["{#i}\n\\{.f}\n\\{.g}\n", "{#i}\n{\\.f}\n{.g}\n"];
        yield 'quote' => ["> {#i}\n> \\{.f}\n> \\{.g}\n", "> {#i}\n> {\\.f}\n> {.g}\n"];
        yield 'list item' => ["- {#i}\n  \\{.f}\n  \\{.g}\n", "- {#i}\n  {\\.f}\n  {.g}\n"];
        yield 'caret after brace lines' => ["{#i}\n\\{.f}\n\\{.g}\n^ x\n", "{#i}\n{\\.f}\n{.g}\n\\^ x\n"];
    }

    #[DataProvider('lines')]
    public function testEscapedBraceLinesTakeTheWriterRounds(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::format($input));
        $this->assertSame($expected, Carve::format($expected));
    }
}
