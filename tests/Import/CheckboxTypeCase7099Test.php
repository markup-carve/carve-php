<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7099: HTML import compares the `checkbox` type keyword without ASCII case (C2-M-032).
 *
 * Ports 0.1.18 tests/TestCase/Converter/AConsumedCheckboxIsNotReportedAsDroppedTest.php.
 */
final class CheckboxTypeCase7099Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function spellings(): array
    {
        return [
            'lowercase' => ['checkbox'],
            'uppercase' => ['CHECKBOX'],
            'capitalized' => ['Checkbox'],
            'mixed case' => ['chEckBox'],
            'mixed case the other way' => ['cHECKBOx'],
        ];
    }

    #[DataProvider('spellings')]
    public function testAConsumedCheckboxReportsNothing(string $spelling): void
    {
        self::assertSame(['- [ ] a' . "\n", []], self::import('<ul><li><input type="' . $spelling . '"> a</li></ul>'));
        self::assertSame(['- [x] a' . "\n", []], self::import('<ul><li><input type="' . $spelling . '" checked> a</li></ul>'));
    }

    #[DataProvider('spellings')]
    public function testALabelWrappedCheckboxGivesTheLowercaseResult(string $spelling): void
    {
        $html = '<ul data-type="taskList"><li data-checked="false"><label><input type="%s"></label><div>a</div></li></ul>';

        self::assertSame(self::import(sprintf($html, 'checkbox')), self::import(sprintf($html, $spelling)));
    }

    public function testTheSecondCheckboxInAnItemIsTheOneReported(): void
    {
        $html = '<ul><li><input type="CHECKBOX"><input type="checkbox"> a</li></ul>';
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        self::assertSame("- [ ] a\n", $result->source);
        $dropped = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code->value === 'import-element-dropped'));
        self::assertSame([strpos($html, '<input type="checkbox">')], array_map(static fn ($d): int => $d->range?->startOffset, $dropped));
    }

    public function testEverySpellingGivesTheLowercaseResult(): void
    {
        $shapes = [
            '<ul><li><input type="%s"> a</li></ul>',
            '<ol><li><input type="%s" checked><p>a</p><p>b</p></li></ol>',
        ];
        $checked = 0;
        foreach ($shapes as $shape) {
            $expected = self::import(sprintf($shape, 'checkbox'));
            for ($mask = 0; $mask < 256; $mask++) {
                $spelling = '';
                foreach (str_split('checkbox') as $at => $ch) {
                    $spelling .= ($mask >> $at) & 1 ? strtoupper($ch) : $ch;
                }
                self::assertSame($expected, self::import(sprintf($shape, $spelling)), $spelling);
                $checked++;
            }
        }
        self::assertSame(512, $checked);
    }

    public function testATypeThatIsNotTheKeywordStaysRaw(): void
    {
        foreach (['checkboxx', ' checkbox', 'check box', 'radio'] as $type) {
            self::assertSame("- a\n", self::import('<ul><li><input type="' . $type . '"> a</li></ul>')[0], $type);
        }
    }

    /**
     * @return array{string, list<string>}
     */
    private static function import(string $html): array
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $codes = array_map(static fn ($d): string => $d->code->value . '@' . $d->range?->startOffset, $result->diagnostics);

        return [$result->source, array_values($codes)];
    }
}
