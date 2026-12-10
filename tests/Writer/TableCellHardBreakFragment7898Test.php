<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-067, C2-I-102 (carve#7898): a hard break that ends a continuation fragment keeps the recorded rows, adds no
 * empty continuation row, and `fmt` writes the result again unchanged (C2-W-003).
 */
final class TableCellHardBreakFragment7898Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function formatted(): array
    {
        return [
            'ticket input' => ["|= a |\n+ | ba|= a |\n+ | ba\\  \\  |\n", "|= a |= |= |\n+ | ba | = a |\n+ | ba\\  \\  | |\n"],
            'terminal break in a continuation fragment' => ["|= a |\n+ | ba\\  |\n", "|= a |= |\n+ | ba\\  |\n"],
            'terminal break below another fragment' => ["| a | |\n+ | c |\n+ | d\\ |\n", "| a | |\n+ | c |\n+ | d\\  |\n"],
            'break before another fragment' => ["| a | b |\n+ | c\\ |\n+ | d |\n", "| a | b |\n+ | c\\ |\n+ | d |\n"],
            'fragment of only a break' => ["| a | b |\n+ | \\ |\n+ | d |\n", "| a | b |\n+ | \\ |\n+ | d |\n"],
            'cell of only a break' => ["|= | < a | < |\n+ \\ | | c |\n", "|= \\  | < a | < |\n+ | | c |\n"],
            'in a quote' => ["> | a | b |\n> +  z\\  \\  |\n> + ba |\n", "> | a | b |\n> + z\\  \\ | |\n> + ba | |\n"],
        ];
    }

    #[DataProvider('formatted')]
    public function testFormat(string $source, string $expected): void
    {
        $written = Carve::format($source);

        self::assertSame($expected, $written);
        self::assertSame(Carve::format($written), $written);
        self::assertSame(self::tree($source), self::tree($written));
    }

    private static function tree(string $source): string
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);

        return json_encode(self::withoutPositions($tree), JSON_THROW_ON_ERROR);
    }

    private static function withoutPositions(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        unset($node['pos'], $node['srcByteLength']);

        return array_map(self::withoutPositions(...), $node);
    }
}
