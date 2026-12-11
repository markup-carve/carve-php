<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve#7853 (auto-ruled): a BBCode block tag in a cell stays a block (C2-A-091, C2-T-077), and the writer reports
 * the nodes the pipe table cannot spell (C2-W-117).
 */
final class BbcodeCellBlocks7853Test extends TestCase
{
    /**
     * @var string
     */
    private const CELL = '/children/0/children/0/children/0/children/0';

    public function testQuoteInACellStaysABlockAndIsReported(): void
    {
        $result = Carve::importDocument('[table][tr][td][quote]x[/quote][/td][/tr][/table]', ...Opts::import(['from' => 'bbcode']));

        $this->assertSame("| x |\n", $result->source);
        $this->assertStringContainsString('"type":"block_quote"', Carve::encodeTree($result->tree));
        $this->assertSame(
            [['structure-unspellable', self::CELL], ['structure-unspellable', self::CELL . '/children/0/children/0']],
            self::losses($result->diagnostics),
        );
    }

    public function testFormerBlocksOfACellAreSeparated(): void
    {
        $list = '[table][tr][td][list][*]a[*]b[/list][/td][/tr][/table]';
        $this->assertSame("| a b |\n", Carve::importDocument($list, ...Opts::import(['from' => 'bbcode']))->source);
        $around = '[table][tr][td]a[list][*]b[/list]c[/td][/tr][/table]';
        $this->assertSame("| a b c |\n", Carve::importDocument($around, ...Opts::import(['from' => 'bbcode']))->source);
    }

    public function testCodeInAHeaderCellIsReported(): void
    {
        $result = Carve::importDocument('[table][tr][th][code]x[/code][/th][/tr][/table]', ...Opts::import(['from' => 'bbcode']));

        $this->assertSame("|= x |\n", $result->source);
        $this->assertSame([['structure-unspellable', self::CELL]], self::losses($result->diagnostics));
    }

    public function testStrictLossesRefusesACellBlock(): void
    {
        $this->expectException(CarveRenderError::class);
        $options = Opts::import(['from' => 'bbcode', 'strictLosses' => true]);
        Carve::importDocument('[table][tr][td][quote]x[/quote][/td][/tr][/table]', ...$options);
    }

    public function testInlineOnlyCellHasNoLoss(): void
    {
        $result = Carve::importDocument('[table][tr][td][b]x[/b] [c]y[/c][/td][/tr][/table]', ...Opts::import(['from' => 'bbcode']));

        $this->assertSame("| *x* `y` |\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string|null}>
     */
    private static function losses(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): array => [$d->code->value, $d->path], $diagnostics);
    }
}
