<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class BbcodeReparent8173Test extends TestCase
{
    public function testUnclosedInlineParentLeavesTheCodeAsABlock(): void
    {
        $result = Carve::importDocument(
            '[quote][b][code]x[/code][/quote]',
            ...Opts::import(['from' => 'bbcode', 'strictLosses' => true]),
        );

        $this->assertSame("> [b]\n>\n> ```\n> x\n> ```\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testUnclosedBlockParentLeavesTheCodeInsideTheInlineHost(): void
    {
        $input = '[b][quote][code]x[/code][/b]';
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'bbcode']));

        $this->assertSame("*[quote]x*\n", $result->source);
        $this->assertSame([['import-element-mapped', 'bbcode:code', 10, 16]], self::mapped($result->diagnostics));

        $this->expectException(CarveRenderError::class);
        Carve::importDocument($input, ...Opts::import(['from' => 'bbcode', 'strictLosses' => true]));
    }

    public function testDetachedListKeepsItsItemDelimiterLiteral(): void
    {
        $result = Carve::importDocument('[b][list][*]x[/b]', ...Opts::import(['from' => 'bbcode']));

        $this->assertSame("{*\\[list]\\[*]x*}\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testEarlierLossKeepsItsPlaceUnderALossCap(): void
    {
        $result = Carve::importDocument(
            '[foo]x[/foo] [b][quote]y[/quote][/b]',
            ...Opts::import(['from' => 'bbcode', 'maxLosses' => 1]),
        );

        $this->assertSame([['import-element-mapped', 'bbcode:foo', null, null]], self::mapped($result->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string|null, int|null, int|null}>
     */
    private static function mapped(array $diagnostics): array
    {
        return array_map(
            static fn (Diagnostic $diagnostic): array => [
                $diagnostic->code->value,
                $diagnostic->foreignType,
                $diagnostic->range?->startOffset,
                $diagnostic->range?->endOffset,
            ],
            $diagnostics,
        );
    }
}
