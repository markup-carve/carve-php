<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockCopyBudget7446Test extends TestCase
{
    /**
     * @var array
     */
    private const REPAIRED = ['import-structure-repaired'];

    protected function tearDown(): void
    {
        Expander::$testLimits = null;
    }

    /**
     * A copy of `<em title="T">` costs 32 + 8 (`emphasis`) + 5 (`title`) + 1 = 46 bytes; the first one written is free.
     *
     * @param int $budget
     * @param string $body
     * @param array<string> $codes
     */
    #[DataProvider('budgets')]
    public function testDrawsEachLaterCopyOnTheBudget(int $budget, string $body, array $codes): void
    {
        foreach (['' => '{', ' id="long-identifier"' => '{#long-identifier '] as $id => $open) {
            $result = self::read('<em' . $id . " title=\"T\">a\nb<br>c</em>", $budget);

            self::assertSame("::: |\n" . preg_replace('/\{/', $open, $body, 1) . "\n:::\n", $result->source);
            self::assertSame($codes, self::codes($result));
        }
    }

    /**
     * @return array<array{0: int, 1: string, 2: array<string>}>
     */
    public static function budgets(): array
    {
        return [
            [92, "/a/{title=T}\n/b/{title=T}\n/c/{title=T}", []],
            [91, "/a/{title=T}\n/b/{title=T}\nc", self::REPAIRED],
            [46, "/a/{title=T}\n/b/{title=T}\nc", self::REPAIRED],
            [45, "/a/{title=T}\nb\nc", self::REPAIRED],
            [0, "/a/{title=T}\nb\nc", self::REPAIRED],
        ];
    }

    #[DataProvider('orders')]
    public function testDrawsInLineOrderAfterTheInnerElements(string $html, int $budget, string $body): void
    {
        $result = self::read($html, $budget);

        self::assertSame("::: |\n" . $body . "\n:::\n", $result->source);
        self::assertSame(self::REPAIRED, self::codes($result));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function orders(): array
    {
        return [
            'an inner element draws before the outer one' => ["<em><strong>a\nb</strong></em>", 40, "/*a*/\n*b*"],
            'a later copy that fits is made' => ["<em title=\"long\">a\nb</em>\n<em>c\nd</em>", 40, "/a/{title=long}\nb\n/c/\n/d/"],
            'a link past the budget is its text' => ["<a href=\"/u\">a\nb <em>c</em></a>", 0, "[a](/u)\nb /c/"],
        ];
    }

    public function testTheStanzasOfAnImportShareOneBudgetWhichReportsOnce(): void
    {
        Expander::$testLimits = ['derivedTextBytes' => 40];
        $result = Carve::importDocument(self::stanza("<em>a\nb</em>") . self::stanza("<em>c\nd\ne</em>"));

        self::assertSame("::: |\n/a/\n/b/\n:::\n\n::: |\n/c/\nd\ne\n:::\n", $result->source);
        self::assertSame(self::REPAIRED, self::codes($result));
    }

    public function testACopyThatIsNotMadeDoesNotCountAgainstMaxNodes(): void
    {
        Expander::$testLimits = ['derivedTextBytes' => 0];
        $result = Carve::importDocument(self::stanza('<em>' . str_repeat("a\n", 50) . 'b</em>'), Opts::of(['maxNodes' => 20]));

        self::assertSame(self::REPAIRED, self::codes($result));
    }

    public function testBoundsTheOutputOfALongAttributeOverManyLines(): void
    {
        $long = str_repeat('x', 8000);
        foreach (['em title="' . $long . '"', 'a href="/' . $long . '"'] as $open) {
            $result = self::read('<' . $open . '>' . str_repeat("a\n", 4000) . 'b</' . strtok($open, ' ') . '>');

            self::assertLessThan(1_100_000, strlen($result->source));
            self::assertSame(self::REPAIRED, self::codes($result));
        }
    }

    public function testReadsTheBudgetFromTheImportedTextOfAnotherFormat(): void
    {
        $source = "{data-carve-line-block=\"\"}\n::: line-block\n_a\nb_\n:::\n";

        self::assertSame("::: |\n/a/\n/b/\n:::\n", Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source);
        Expander::$testLimits = ['derivedTextBytes' => 39];
        self::assertSame("::: |\n/a/\nb\n:::\n", Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source);
    }

    private static function read(string $html, ?int $budget = null): ImportResult
    {
        Expander::$testLimits = $budget === null ? null : ['derivedTextBytes' => $budget];

        return Carve::importDocument(self::stanza($html));
    }

    private static function stanza(string $html): string
    {
        return '<div class="line-block" data-carve-line-block=""><p>' . $html . '</p></div>';
    }

    /**
     * @return array<string>
     */
    private static function codes(ImportResult $result): array
    {
        return array_column($result->diagnostics, 'code');
    }
}
