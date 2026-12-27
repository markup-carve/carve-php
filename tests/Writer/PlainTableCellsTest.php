<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: one cell that needs a repair is found behind cells that need none.
 */
final class PlainTableCellsTest extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     * @param string $source
     * @param list<string> $losses The paths below the content of the cell.
     */
    #[DataProvider('cells')]
    public function testTheLastCellIsRepaired(array $content, string $source, array $losses): void
    {
        $cells = [self::cell([new Code('x')]), self::cell($content)];
        $table = new Table([new TableBody([new TableRow($cells)])], [new TableColumn(), new TableColumn()]);
        $written = Carve::writeWithDiagnostics(new Document([$table], srcByteLength: 0));

        $this->assertSame($source, $written->source);
        $this->assertSame(
            array_map(static fn (string $at): string => '/children/0/children/0/children/0/children/1/children/0/children' . $at, $losses),
            array_map(static fn (Diagnostic $loss): ?string => $loss->path, $written->diagnostics),
        );
    }

    /**
     * @return array<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<string>}>
     */
    public static function cells(): array
    {
        $a = new Text('a');
        $b = new Text('b');

        return [
            'nothing to repair' => [[new Strong([$a])], "| `x` | *a* |\n", []],
            'leading blank' => [[new Text(' a'), new Strong([$b])], "| `x` |  a{*b*} |\n", ['/0/value']],
            'soft break in a mark' => [[new Strong([$a, new SoftBreak(), $b])], "| `x` | *a b* |\n", ['/0/children/1']],
            'hard break in a mark' => [[new Strong([$a, new HardBreak(), $b])], "| `x` | *a*\\ |\n+ | *b* |\n", ['/0']],
            'blank in small caps' => [[new SmallCaps([new Text(' a')]), $b], "| `x` |  ab |\n", ['/0', '/0/children/0/value']],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     */
    private static function cell(array $content): Node
    {
        return new TableCell([new CellParagraph($content)], false);
    }
}
