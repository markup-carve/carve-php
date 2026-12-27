<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-022, C2-W-117: a break that opens a heading and a no-break space that ends a line have no spelling. Neither may
 * change the block or become a hard break.
 */
final class LineEdgeLossesTest extends TestCase
{
    /**
     * @var string
     */
    private const SPACE = '{"type":"non_breaking_space"}';

    /**
     * @return iterable<string, array{string, string, list<string>}> The children of a heading, its source and its losses.
     */
    public static function headings(): iterable
    {
        yield 'a soft break' => ['{"type":"soft_break"},{"type":"text","value":"x"}', "= x\n", ['structure-unspellable /0']];
        yield 'a tab and two soft breaks' => [
            '{"type":"text","value":"\t"},{"type":"soft_break"},{"type":"soft_break"},{"type":"text","value":"x"}',
            "= x\n",
            ['structure-unspellable /1', 'structure-unspellable /2'],
        ];

        yield 'a soft break before a span' => [
            '{"type":"soft_break"},{"type":"span","attrs":{"classes":["c"]},"children":[{"type":"text","value":"^{t=\"^[\"}^[a]"}]}',
            "= [\\^\\{t\\=\\\"\\^\\[\\\"\\}\\^\\[a\\]]{.c}\n",
            ['structure-unspellable /0'],
        ];

        yield 'a line feed in a text' => ['{"type":"text","value":"\n \nx"}', "= x\n", ['field-unspellable /0/value']];
        yield 'a break behind the content' => [
            '{"type":"text","value":"x"},{"type":"soft_break"},{"type":"text","value":"y"}',
            "= x\n  y\n",
            [],
        ];
    }

    /**
     * @param string $children
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('headings')]
    public function testABreakThatOpensAHeadingIsLeftOut(string $children, string $source, array $losses): void
    {
        $this->assertWrite('{"type":"heading","level":1,"children":[' . $children . ']}', '/children/0/children', $source, $losses);
        self::assertStringContainsString('<h1', Carve::render($source));
    }

    public function testABreakThatOpensALaterHeadingOfAnItemIsLeftOut(): void
    {
        $heading = '{"type":"heading","level":2,"children":[{"type":"soft_break"},{"type":"text","value":"x"}]}';
        $list = '{"type":"list","marker":{"char":"-","kind":"bullet"},"spacing":"tight","children":[{"type":"list_item","children":['
            . $heading . ',' . $heading . ']}]}';
        $this->assertWrite($list, '/children/0/children/0/children', "- == x\n\n  == x\n", [
            'structure-unspellable /0/children/0',
            'structure-unspellable /1/children/0',
        ]);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}> What stands behind `a` and a no-break space.
     */
    public static function lineEnds(): iterable
    {
        yield 'CR and line feed' => ['{"type":"text","value":"\r\nb"}', "a\u{A0}\r\nb\n", ['field-unspellable /2/value']];
        yield 'CR, a blank and line feed' => ['{"type":"text","value":"\r \nb"}', "a\u{A0}\r\nb\n", ['field-unspellable /2/value']];
        yield 'an empty text before them' => [
            '{"type":"text","value":""},{"type":"text","value":"\r\nb"}',
            "a\u{A0}\r\nb\n",
            ['field-unspellable /3/value'],
        ];

        yield 'two texts' => [
            '{"type":"text","value":"\r"},{"type":"text","value":"\nb"}',
            "a\u{A0}\nb\n",
            ['field-unspellable /2/value', 'field-unspellable /3/value'],
        ];

        yield 'small caps' => [
            '{"type":"small_caps","children":[{"type":"text","value":"\r\nb"}]}',
            "a\u{A0}\r\nb\n",
            ['structure-unspellable /2', 'field-unspellable /2/children/0/value'],
        ];
    }

    /**
     * @param string $behind
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('lineEnds')]
    public function testANoBreakSpaceBeforeALineEndingIsWrittenAsTheCharacter(string $behind, string $source, array $losses): void
    {
        $paragraph = '{"type":"paragraph","children":[{"type":"text","value":"a"},' . self::SPACE . ',' . $behind . ']}';
        $this->assertWrite($paragraph, '/children/0/children', $source, ['structure-unspellable /1', ...$losses]);
        self::assertStringNotContainsString('<br>', Carve::render($source));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}> The children of a cell behind `x`.
     */
    public static function cells(): iterable
    {
        yield 'the last node' => [self::SPACE, "| x\u{A0} |\n", ['structure-unspellable /1']];
        yield 'two of them' => [self::SPACE . ',' . self::SPACE, "| x\\ \u{A0} |\n", ['structure-unspellable /2']];
        yield 'before an empty text in a strong' => [
            '{"type":"strong","children":[{"type":"text","value":"a"},' . self::SPACE . ',{"type":"text","value":""}]}',
            "| x{*a\\ *} |\n",
            ['structure-unspellable /1'],
        ];

        yield 'before a text' => [self::SPACE . ',{"type":"text","value":"y"}', "| x\\ y |\n", []];
        yield 'before a soft break' => [
            self::SPACE . ',{"type":"soft_break"},{"type":"text","value":"y"}',
            "| x\\  y |\n",
            ['structure-unspellable /2'],
        ];
    }

    /**
     * @param string $behind
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('cells')]
    public function testANoBreakSpaceAtTheEndOfACellIsWrittenAsTheCharacter(string $behind, string $source, array $losses): void
    {
        $table = '{"type":"table","columns":[{"type":"table_column"}],"children":[{"type":"table_body","children":['
            . '{"type":"table_row","children":[{"type":"table_cell","header":false,"children":[{"type":"cell_paragraph","children":['
            . '{"type":"text","value":"x"},' . $behind . ']}]}]}]}]}';
        $this->assertWrite($table, '/children/0/children/0/children/0/children/0/children/0/children', $source, $losses);
        self::assertStringNotContainsString('<br>', Carve::render($source));
    }

    /**
     * @param string $block
     * @param string $below The path that the losses start from.
     * @param string $source
     * @param list<string> $losses
     */
    private function assertWrite(string $block, string $below, string $source, array $losses): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $block . ']}');
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame($source, $result->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . substr((string)$entry->path, strlen($below)),
            $result->diagnostics,
        ));
    }
}
