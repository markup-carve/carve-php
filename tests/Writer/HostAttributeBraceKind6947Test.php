<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-125 case six (carve-php#6947): the backslash of a brace text that would read as the attribute block
 * of the node before it gives no kind, so the other braces of the leaf stay bare.
 */
final class HostAttributeBraceKind6947Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'ticket reproduction' => ['[\\{e}](u)\\{e}', '[{e}](u)\\{e}'],
            'class block' => ['[\\{.c}](u)\\{.c}', '[{.c}](u)\\{.c}'],
            'other key behind the link' => ['[\\{e}](u)\\{x}', '[{e}](u)\\{x}'],
            'brace inside the link text' => ['[a\\{e}](u)\\{e}', '[a{e}](u)\\{e}'],
            'brace before more link text' => ['[\\{e} a](u)\\{e}', '[{e} a](u)\\{e}'],
            'strong host' => ['*\\{e}*\\{e}', '*{e}*\\{e}'],
            'code span host, later brace text' => ['`a`\\{e} \\{f}', '`a`\\{e} {f}'],
            'braced opener in the link keeps its backslash' => ['[\\{/a/}](u)\\{e}', '[\\{/a/}](u)\\{e}'],
        ];
    }

    #[DataProvider('sources')]
    public function testFormat(string $source, string $expected): void
    {
        $written = Carve::format($source . "\n");
        self::assertSame($expected . "\n", $written);
        self::assertSame($written, Carve::format($written));
        $tree = WriterTree::of(Carve::parse($source . "\n", null, false));
        self::assertTrue(TreeEquality::equal($tree, WriterTree::of(Carve::parse($written, null, false))));
    }

    #[DataProvider('sources')]
    public function testTreeWrite(string $source, string $expected): void
    {
        $tree = WriterTree::of(Carve::parse($source . "\n", null, false));
        self::assertSame($expected . "\n", Writer::writeWithDiagnostics($tree)->source);
    }
}
