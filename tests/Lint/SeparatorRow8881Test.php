<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use LogicException;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\LintSummary;
use MarkupCarve\Carve\Cli\LintSummaryFinding;
use MarkupCarve\Carve\Lint\SpecLintData;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\LintCaseAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-106, C2-W-156: the separator row of a Markdown table (carve#8881). The cases are newer than the pin; they leave
 * `spec/ahead` with its rules.
 */
final class SeparatorRow8881Test extends TestCase
{
    use LintCaseAssertions;

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::file('ahead/lint-cases.json')['cases'] as $case) {
            $out[$case['id']] = [$case];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testCaseAheadOfThePin(array $case): void
    {
        self::assertSame('lint', $case['kind']);
        self::assertNotEquals($case, Corpus::clauseCases()[$case['id']] ?? null, 'the pin already states this case');
        $this->checkLintCase($case);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function joinedRows(): array
    {
        return [
            'at the top' => ["| é |\n%% c\n+ b |\n"],
            'in an item' => ["- | é |\n  %% c\n  + b |\n"],
            'in an ordered item in a quote' => ["> 1. | é |\n>    %% c\n>    + b |\n"],
            'in an item of an item' => ["- - | é |\n    %% c\n    + b |\n"],
            'in a description' => [":: t\n: | é |\n  %% c\n  + b |\n"],
            'in a footnote' => ["x[^1]\n\n[^1]: | é |\n  %% c\n  + b |\n"],
        ];
    }

    #[DataProvider('joinedRows')]
    public function testC2B175CommentBetweenTheLinesOfARow(string $source): void
    {
        self::assertSame([['comment-splits-table-row', '%% c']], self::found($source));
    }

    public function testTheFirstRowIsReadWithoutTheListMarker(): void
    {
        self::assertSame([['markdown-table-separator-row', '|---|']], self::found("- | a |\n  + b |\n  |---|\n"));
        self::assertSame([], self::found("- | - |\n  + |\n  |---|\n", new Options(upgrade: true)));
    }

    public function testAWideRowOfHyphensTakesLinearTime(): void
    {
        $row = '|' . str_repeat('--|', 20000);
        self::assertSame([], self::found("| a |\n" . $row . "x|\n", new Options(upgrade: true), 'deprecated-separator-row'));
        self::assertCount(1, self::found("| a |\n" . $row . "\n", new Options(upgrade: true), 'deprecated-separator-row'));
    }

    public function testTheSummaryNamesTheFix(): void
    {
        $summary = (new LintSummary())->summary([new LintSummaryFinding('markdown-table-separator-row', 2, 1, null)]);
        self::assertStringContainsString('[C2-B-166, C2-B-171]', $summary);
        self::assertStringContainsString('Fix: Mark the header cells with `|=` and delete the separator row.', $summary);
    }

    public function testARuleThePinAlreadyStatesIsRefused(): void
    {
        $root = sys_get_temp_dir() . '/carve-spec-ahead-' . bin2hex(random_bytes(6));
        foreach (['data', 'ahead'] as $directory) {
            mkdir($root . '/spec/' . $directory, 0777, true);
            foreach (['lint-model', 'lint-rules'] as $name) {
                file_put_contents($root . '/spec/' . $directory . '/' . $name . '.json', '{"rules": [{"id": "b", "over": "block"}]}');
            }
        }
        $data = new SpecLintData($root);
        $refused = 0;
        foreach ([$data->model(...), $data->catalog(...)] as $read) {
            try {
                $read();
            } catch (LogicException) {
                $refused++;
            }
        }
        self::assertSame(2, $refused);
        file_put_contents($root . '/spec/ahead/lint-model.json', '{"rules": [{"id": "c", "over": "line"}, {"id": "a", "over": "line"}, '
            . '{"id": "b", "over": "line"}, {"id": "b", "over": "block", "types": ["table"]}]}');
        self::assertSame([
            ['id' => 'a', 'over' => 'line'],
            ['id' => 'b', 'over' => 'block', 'types' => ['table']],
            ['id' => 'b', 'over' => 'line'],
            ['id' => 'c', 'over' => 'line'],
        ], $data->model()['rules']);
    }

    /**
     * @return list<array{string, string}> The code and the source of each finding, of one rule where `$only` names it.
     */
    private static function found(string $source, ?Options $options = null, ?string $only = null): array
    {
        $found = [];
        foreach (Carve::lint($source, $options ?? new Options()) as $finding) {
            if ($finding->range !== null && ($only === null || $finding->code->value === $only)) {
                $range = $finding->range;
                $found[] = [$finding->code->value, substr($source, $range->startOffset, $range->endOffset - $range->startOffset)];
            }
        }

        return $found;
    }
}
