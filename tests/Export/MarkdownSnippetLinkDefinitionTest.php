<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A link definition that only snippet definitions refer to is left out with them.
 */
final class MarkdownSnippetLinkDefinitionTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'unused snippet' => ["{\$s}: [l][r]\n\nx\n\n[r]: /root\n", "x\n"],
            'image' => ["{\$s}: ![l][r]\n\nx\n\n[r]: /root\n", "x\n"],
            'nested' => ["{\$s}: *a [l][r]*\n\nx\n\n[r]: /root\n", "x\n"],
            'beside a used snippet' => ["{\$s}: [l][r]\n\n{\$t}: b\n\nx {{ \$t }}\n\n[r]: /root\n", "x b\n"],
            'a definition nothing refers to' => ["{\$s}: [l][r]\n\nx\n\n[r]: /root\n\n[q]: /q\n", "x\n\n[q]: /q\n"],
            'used in the text too' => ["{\$s}: [l][r]\n\nx [z][r]\n\n[r]: /root\n", "x [z](/root)\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTheDefinitionIsLeftOut(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
