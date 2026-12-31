<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markdown export of shapes that generated input found.
 */
final class GeneratedMarkdown7806Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documents(): iterable
    {
        yield 'vertical tab at the end' => ["a\u{b}\n", "a\u{b}\n"];
        yield 'link definition of an unused snippet' => ["{\$s}: [l][r]\n\nx\n\n[r]: /root\n", "x\n"];
        yield 'link definition nothing uses' => ["x\n\n[r]: /root\n", "x\n\n[r]: /root\n"];
        yield 'note key of an unused snippet' => ["{\$s}: x[^1]\n\na^[in]\n", "a[^2]\n\n[^2]: in\n"];
        yield 'unused snippet beside a used one' => [
            "{\$s}: x[^1] [q][r]\n\n{\$t}: z\n\na^[in] {{ \$t }}\n\n[r]: /root\n", "a[^2] z\n\n[^2]: in\n",
        ];
    }

    #[DataProvider('documents')]
    public function testTheExport(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
