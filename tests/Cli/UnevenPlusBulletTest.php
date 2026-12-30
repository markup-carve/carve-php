<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-049: a mark that opens an item is fixed, also where the columns of the list are uneven.
 */
final class UnevenPlusBulletTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int, array<string, int>}> The source, the fixed source, the fixes and what is left.
     */
    public static function lists(): array
    {
        return [
            'first line indented' => [" + a\n+ b\n+ c\n", " - a\n- b\n- c\n", 3, ['uneven-list-indent' => 1]],
            'blank line between' => ["  + a\n\n+ b\n", "  - a\n\n- b\n", 2, ['uneven-list-indent' => 1]],
            'each line further left' => ["   + a\n + b\n+ c\n", "   - a\n - b\n- c\n", 3, ['uneven-list-indent' => 2]],
            'in a quote' => [">  + a\n> + b\n", ">  - a\n> - b\n", 2, ['uneven-list-indent' => 1]],
            'above a dash' => ["  + a\n- b\n", "  - a\n- b\n", 1, ['uneven-list-indent' => 1]],
            'with another fix' => [" + **a**\n+ b ~~c~~\n", " - *a*\n- b {~c~}\n", 2, ['uneven-list-indent' => 1]],
            'long list' => [" + a\n" . str_repeat("+ b\n", 40), " - a\n" . str_repeat("- b\n", 40), 41, ['uneven-list-indent' => 1]],
            'one space deeper' => ["+ a\n + b\n", "- a\n - b\n", 2, ['list-item-body-below-content-column' => 1]],
            'below a number' => ["1. a\n  + b\n  + c\n", "1. a\n  - b\n  - c\n", 2, ['list-item-body-below-content-column' => 1]],
            'below a paragraph of the item' => [
                "+ a\n\n  t\n\n + b\n",
                "- a\n\n  t\n\n - b\n",
                2,
                ['list-item-body-below-content-column' => 1],
            ],
            'between two lists' => ["+ a\n\n    + b\n\n  + c\n", "- a\n\n    - b\n\n  - c\n", 3, ['list-marker-below-content-column' => 1]],
            'many lists' => [str_repeat(" + a\n+ b\n\nT\n\n", 40), str_repeat(" - a\n- b\n\nT\n\n", 40), 80, ['uneven-list-indent' => 40]],
        ];
    }

    /**
     * @param string $source
     * @param string $fixed
     * @param int $count
     * @param array<string, int> $left
     */
    #[DataProvider('lists')]
    public function testEachMarkOfAnUnevenListIsFixed(string $source, string $fixed, int $count, array $left): void
    {
        $counts = [];
        self::assertSame($fixed, Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']], $counts));
        self::assertSame($count, $counts['djot-plus-bullet'] ?? 0);
        $codes = array_map(static fn (Diagnostic $entry): string => $entry->code->value, Carve::lint($fixed));
        self::assertSame($left, array_count_values($codes));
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
