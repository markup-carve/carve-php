<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InlineBoundaryPair8203Test extends TestCase
{
    /**
     * A bare pair in text after an inline node still needs C2-W-146's opener escape.
     *
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'tag then highlight' => ["#d=k=\n", "#d\\=k=\n"],
            'tag then underline inside word' => ["#d_u_\n", "#d_u_\n"],
            'tag then strike' => ["#d~s~\n", "#d\\~s~\n"],
            'tag then strong' => ["#d**b**\n", "#d\\*\\*b**\n"],
            'pair before another paragraph' => ["#d=k=\n\nnext\n", "#d\\=k=\n\nnext\n"],
            'pair after another paragraph' => ["title\n\n#d=k=\n", "title\n\n#d\\=k=\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testPairAfterInlineNode(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
    }
}
