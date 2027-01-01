<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source blocks that the HTML bridge drops do not move a later note definition.
 */
final class DjotNotePlacement7576Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function droppedBlocks(): iterable
    {
        yield 'empty heading' => ["#\n", ['structure-unspellable']];
        yield 'level-two heading' => ["##\n", ['structure-unspellable']];
        yield 'attributed heading' => ["{#x}\n#\n", ['structure-unspellable']];
        yield 'empty span paragraph' => ["[]{}\n", []];
        yield 'empty math paragraph' => ["$``\n", []];
        yield 'empty display math paragraph' => ["$$``\n", []];
        yield 'empty math with an id' => ["[\\\\(\\\\)]{.math .inline #x}\n", ['import-structure-repaired']];
        yield 'empty math in a heading' => ["# $``\n", ['import-structure-repaired']];
        yield 'empty span before empty math' => ["[]{}$``\n", []];
        yield 'two empty blocks' => ["#\n\n[]{}\n", ['structure-unspellable']];
    }

    #[DataProvider('droppedBlocks')]
    public function testDefinitionKeepsItsSourcePosition(string $dropped, array $codes): void
    {
        $input = "b[^q]\n\n[^q]: two\n\n" . $dropped . "\na[^1]\n\np\n\n[^1]: one\n\nlast\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame("b[^q]\n\n[^q]: two\n\na[^1]\n\np\n\n[^1]: one\n\nlast\n", $result->source);
        self::assertSame($codes, $result->codes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function survivingBlocks(): iterable
    {
        yield 'nonempty span' => ['[x]{}'];
        yield 'empty attributed span' => ['[]{#x}'];
        yield 'empty link' => ['[](u)'];
        yield 'whitespace code' => ['` `'];
        yield 'whitespace math' => ['$` `'];
        yield 'text in the delimiters of math' => ['\\\(\\\)'];
        yield 'a span of these delimiters' => ['[\\\(\\\)]{}'];
    }

    #[DataProvider('survivingBlocks')]
    public function testSurvivingParagraphStillCountsBeforeDefinition(string $block): void
    {
        $result = Carve::importDocument("a[^1]\n\n" . $block . "\n\n[^1]: one\n\nlast\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("a[^1]\n\n" . $block . "\n\n[^1]: one\n\nlast\n", $result->source);
    }
}
