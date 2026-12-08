<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportLimitOption;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-js#5846: ports the 0.1.17 assertions `test/code-block-child-markup.test.ts:26` and
 * `test/code-span-child-markup.test.ts:54,59,60`, which bounded HTML import with the caller limits `maxNodes` and
 * `maxDepth`. The ruling restores `maxDepth` next to the `maxNodes` of C2-M-114, as carve-js
 * `test/html-import-max-depth-5846.test.ts` does.
 */
final class HtmlImportMaxDepth5846Test extends TestCase
{
    /**
     * @return array<string, array{\Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult}>
     */
    public static function entries(): array
    {
        return [
            'importDocument' => [
                static fn (
                string $html,
                array $options,
                ) => Carve::importDocument($html, ...Opts::import(['from' => 'html'] + $options)),
            ],
            'importDocument, HTML by default' => [
                static fn (string $html, array $options) => Carve::importDocument($html, ...Opts::import($options)),
            ],
        ];
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     */
    #[DataProvider('entries')]
    public function testRefusesAnElementNestedPastMaxDepth(Closure $run): void
    {
        $input = '<p><code><template><b>x</b></template>word</code></p>';
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $input, ['maxDepth' => 3]));
        self::assertSame(ImportLimitOption::MaxNodes, self::limitOf($run, $input, ['maxNodes' => 5]));
        self::assertSame("`word`\n", $run($input, ['maxNodes' => 6, 'maxDepth' => 4])->source);
        self::assertSame("`word`\n", $run($input, [])->source);
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     */
    #[DataProvider('entries')]
    public function testCountsElementsOnlyFromTheBodysTopLevel(Closure $run): void
    {
        $spans = '<pre><code>' . str_repeat('<span>x</span>', 10) . '</code></pre>';
        self::assertSame(ImportLimitOption::MaxNodes, self::limitOf($run, $spans, ['maxNodes' => 10]));
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $spans, ['maxDepth' => 2]));
        self::assertSame($run($spans, [])->source, $run($spans, ['maxDepth' => 3])->source);
        $full = '<!doctype html><html><head><title>t</title></head><body><p>a<b>b</b></p></body></html>';
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $full, ['maxDepth' => 1]));
        self::assertSame($run($full, [])->source, $run($full, ['maxDepth' => 2])->source);
        self::assertNull(self::limitOf($run, 'text only', ['maxDepth' => 0]));
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     */
    #[DataProvider('entries')]
    public function testChecksTheCallerBudgetsBeforeTheEngineDepthGuard(Closure $run): void
    {
        $deep = str_repeat('<div>', 1000) . 'x' . str_repeat('</div>', 1000);
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $deep, ['maxDepth' => 1]));
        self::assertSame(ImportLimitOption::MaxNodes, self::limitOf($run, $deep, ['maxNodes' => 10]));
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $deep, ['maxDepth' => 1, 'maxNodes' => 10_000]));
        self::assertSame(ImportLimitOption::MaxNodes, self::limitOf($run, $deep, ['maxDepth' => 500, 'maxNodes' => 10]));
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     */
    #[DataProvider('entries')]
    public function testRefusesADeepPrefixUnderOneBudgetWithoutParsingIt(Closure $run): void
    {
        $deep = str_repeat('<div>', 20_000) . 'x';
        self::assertSame(ImportLimitOption::MaxDepth, self::limitOf($run, $deep, ['maxDepth' => 1]));
        self::assertSame(ImportLimitOption::MaxNodes, self::limitOf($run, $deep, ['maxNodes' => 200]));
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     */
    #[DataProvider('entries')]
    public function testRefusesAMaxDepthThatIsNotACount(Closure $run): void
    {
        foreach ([-1, 1.5, '3', null] as $value) {
            try {
                $run('<p>x</p>', ['maxDepth' => $value]);
                self::fail('maxDepth ' . var_export($value, true) . ' must be refused');
            } catch (CarveOptionError $error) {
                self::assertSame('option maxDepth: not a count', $error->getMessage());
            }
        }
    }

    public function testRefusesMaxDepthForAFormatOtherThanHtml(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('option maxDepth: HTML only');
        Carve::importDocument("# x\n", ...Opts::import(['from' => 'gfm', 'maxDepth' => 3]));
    }

    /**
     * @param \Closure(string, array<string, mixed>): \MarkupCarve\Carve\Import\ImportResult $run
     * @param string $input
     * @param array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Import\ImportLimitOption|null The budget the import exceeded, null when it was read.
     */
    private static function limitOf(Closure $run, string $input, array $options): ?ImportLimitOption
    {
        try {
            $run($input, $options);
        } catch (ImportLimitError $error) {
            self::assertSame($options[$error->option->value] ?? null, $error->limit);

            return $error->option;
        }

        return null;
    }
}
