<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A heading reference beside an unused snippet definition is exported (carve-php#7851).
 */
final class MarkdownUnusedSnippet7851Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            ["{\$v}: unused\n\n= Head\n\nSee </#Head>.\n", "# Head\n\nSee [Head](#head).\n"],
            ["> {\$v}: *a*^[b]\n>\n> = H\n\n</#H>\n", "> {\$v}: **a**[^1]\n>\n> # H\n\n[H](#h)\n\n[^1]: b\n"],
            ["{\$v .c}: w[^n]\n\n= H\n\n</#H>\n\n[^n]: k\n", "# H\n\n[H](#h)\n\n[^n]: k\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTheReferenceIsExported(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
