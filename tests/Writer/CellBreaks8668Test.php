<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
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
 * C2-W-117: every break of a pipe table cell that does not read back is reported at its own path (carve#8668).
 */
final class CellBreaks8668Test extends TestCase
{
    /**
     * @param list<list<\MarkupCarve\Carve\Ast\InlineContent>> $cells
     * @param string $source
     * @param list<string> $losses Each code by its first letter, and the path below the row.
     */
    #[DataProvider('rows')]
    public function testReportsEachBreak(array $cells, string $source, array $losses): void
    {
        $row = new TableRow(array_map(
            static fn (array $nodes): TableCell => new TableCell([new CellParagraph($nodes)], false),
            $cells,
        ));
        $columns = array_map(static fn (): TableColumn => new TableColumn(), $cells);
        $written = Carve::writeWithDiagnostics(new Document([new Table([new TableBody([$row])], $columns)]));
        $prefix = '/children/0/children/0/children/0/children/';
        $found = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value[0] . ' '
                . str_replace('/children/', '/', substr((string)$entry->path, strlen($prefix))),
            $written->diagnostics,
        );

        self::assertSame([$source, $losses], [$written->source, $found]);
    }

    /**
     * @return iterable<string, array{list<list<\MarkupCarve\Carve\Ast\InlineContent>>, string, list<string>}>
     */
    public static function rows(): iterable
    {
        [$a, $b, $c, $soft, $hard] = [new Text('a'), new Text('b'), new Text('c'), new SoftBreak(), new HardBreak()];
        $comment = new Comment(CommentForm::Line, 'x');

        yield 'two soft breaks' => [[[$a, $soft, $b, $soft, $c]], "| a b c |\n", ['s 0/0/1', 's 0/0/3']];
        yield 'soft and hard' => [[[$a, $soft, $b, $hard, $c]], "| a b\\ c |\n", ['s 0/0/1', 's 0/0/3']];
        yield 'around code' => [
            [[$a, $soft, new Code('b'), $soft, $c, $soft, new Text('d')]],
            "| a `b` c d |\n",
            ['s 0/0/1', 's 0/0/3', 's 0/0/5'],
        ];

        yield 'two cells' => [[[$a, $soft, $b], [$a, $soft, $b, $soft, $c]], "| a b | a b c |\n", ['s 0/0/1', 's 1/0/1', 's 1/0/3']];
        yield 'behind a comment' => [[[$comment, $soft, $b]], "| %% x b |\n", ['f 0/0/0/value', 's 0/0/1', 'f 0/0/2/value']];
        yield 'behind a comment in two cells' => [
            [[$a, $soft, $comment, $soft, $b], [$a, $soft, $comment, $soft, $b]],
            "| a %% x b | a %% x b |\n",
            [
                's 0/0/1', 'f 0/0/2/value', 's 0/0/3', 'f 0/0/4/value',
                's 1/0/1', 'f 1/0/2/value', 's 1/0/3', 'f 1/0/4/value',
            ],
        ];

        yield 'in a strong' => [
            [[$a, new Strong([$b, $soft, $c]), $soft, new Text('d')]],
            "| a{*b c*} d |\n",
            ['s 0/0/1/1', 's 0/0/2'],
        ];

        yield 'one hard break node at two places' => [[[$a, $hard, $soft, $b, $hard]], "| a\\  b\\  |\n", ['s 0/0/1', 's 0/0/2']];
        yield 'a hard break at the end reads back' => [[[$a, $soft, $b, $hard]], "| a b\\  |\n", ['s 0/0/1']];
    }
}
