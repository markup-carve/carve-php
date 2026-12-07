<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Empty Djot headings disappear in the HTML bridge, so the hub must report them before that handoff.
 */
final class DjotEmptyHeadingLoss6525Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function headings(): iterable
    {
        yield 'between blocks' => ["# H\n\n##\n\nA\n", "= H\n\nA\n", 1];
        yield 'before a referenced heading' => ["#\n\n{#s-1}\n# x\n\n[x][]\n", "{#s-1}\n= x\n\n[x](#s-1)\n", 1];
        yield 'attributed empty heading' => ["{#x}\n#\n\nA\n", "A\n", 1];
        yield 'inside quote' => ["> ##\n", ">\n", 0];
        yield 'inside div' => ["::: note\n###\n:::\n", "{.note}\n:::\n\n:::\n", 0];
        yield 'two empty headings' => ["#\n\n##\n", "\n", 2];
        yield 'nonempty heading' => ["# H\n", "= H\n", 0];
    }

    #[DataProvider('headings')]
    public function testReportsEachDroppedHeading(string $input, string $source, int $losses): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($source, $result->source);
        self::assertSame(array_fill(0, $losses, 'structure-unspellable'), $result->codes());
        foreach ($result->diagnostics as $diagnostic) {
            self::assertSame('render-loss', $diagnostic->channel->value);
            self::assertSame('djot', $diagnostic->foreignType);
        }
    }

    public function testNestedAttributedHeadingKeepsHtmlImportReport(): void
    {
        $result = Carve::importDocument("> {#x}\n> #\n", ...Opts::import(['from' => 'djot']));

        self::assertSame(">\n", $result->source);
        self::assertSame(['import-structure-repaired'], $result->codes());
    }
}
