<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-049: a mark that opens an item is fixed, also where the item then stands left of its list.
 */
final class UnevenPlusBulletTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int, int}> The source, the fixed source, the fixes and the uneven markers.
     */
    public static function lists(): array
    {
        return [
            'first line indented' => [" + a\n+ b\n+ c\n", " - a\n- b\n- c\n", 3, 1],
            'blank line between' => ["  + a\n\n+ b\n", "  - a\n\n- b\n", 2, 1],
            'each line further left' => ["   + a\n + b\n+ c\n", "   - a\n - b\n- c\n", 3, 2],
            'in a quote' => [">  + a\n> + b\n", ">  - a\n> - b\n", 2, 1],
            'above a dash' => ["  + a\n- b\n", "  - a\n- b\n", 1, 1],
            'with another fix' => [" + **a**\n+ b ~~c~~\n", " - *a*\n- b {~c~}\n", 2, 1],
            'long list' => [" + a\n" . str_repeat("+ b\n", 40), " - a\n" . str_repeat("- b\n", 40), 41, 1],
            'many lists' => [str_repeat(" + a\n+ b\n\nT\n\n", 40), str_repeat(" - a\n- b\n\nT\n\n", 40), 80, 40],
        ];
    }

    #[DataProvider('lists')]
    public function testEachMarkOfAnUnevenListIsFixed(string $source, string $fixed, int $count, int $uneven): void
    {
        $counts = [];
        self::assertSame($fixed, Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']], $counts));
        self::assertSame($count, $counts['djot-plus-bullet'] ?? 0);
        $columns = array_filter(
            Carve::lint($fixed),
            static fn (Diagnostic $entry): bool => $entry->code->value === 'uneven-list-indent',
        );
        self::assertCount($uneven, $columns);
    }

    public function testAnAlignedListInAQuoteOfAnItemIsFixed(): void
    {
        $options = ['rules' => ['djot-plus-bullet' => 'on']];
        self::assertSame("- > - a\n  > - b\n", Fixer::fix("- > + a\n  > + b\n", $options));
        self::assertSame("- > 1. - a\n  >    - b\n", Fixer::fix("- > 1. + a\n  >    + b\n", $options));
    }

    public function testAMarkThatShowsAnUnevenRowStaysAndHoldsBackNoOtherRule(): void
    {
        self::assertSame(
            "*y*\n\n+ | a | c |\n  | b |\n\n*z*\n",
            Fixer::fix("**y**\n\n+ | a | c |\n  | b |\n\n**z**\n", ['rules' => ['djot-plus-bullet' => 'on']]),
        );
    }
}
