<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterBraceGroups7999Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function braceGroups(): array
    {
        return [
            'last brace line' => ["\\{.d #x}\n\\{.f}\n\nAfter.\n", "\\{.d #x}\n{.f}\n\nAfter.\n"],
            'tag line above' => ["\\{#i}\n\\{.d #x}\n\\{.f}\n\nAfter.\n", "\\{#i}\n\\{.d #x}\n{.f}\n\nAfter.\n"],
            'inline brace' => ["\\{#i}\n\\{.d #x}\nx \\{.y}\n\nAfter.\n", "\\{#i}\n\\{.d #x}\nx {.y}\n\nAfter.\n"],
            'quote' => ["> \\{.d #x}\n> \\{.f}\n\nAfter.\n", "> \\{.d #x}\n> {.f}\n\nAfter.\n"],
        ];
    }

    #[DataProvider('braceGroups')]
    public function testBraceGroupUsesCanonicalEscapes(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
