<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-169, C2-W-117: a pipe in a verbatim value of a cell takes a backslash where it would split the row (carve#8671).
 */
final class CellPipes8671Test extends TestCase
{
    #[DataProvider('cells')]
    public function testKeepsTheRow(Node $node, string $cell, ?string $field): void
    {
        $row = new TableRow([
            new TableCell([new CellParagraph([$node])], false),
            new TableCell([new CellParagraph([new Text('x')])], false),
        ]);
        $written = Carve::writeWithDiagnostics(
            new Document([new Table([new TableBody([$row])], [new TableColumn(), new TableColumn()])]),
        );
        $path = '/children/0/children/0/children/0/children/0/children/0/children/0/';

        self::assertSame("| $cell | x |\n", $written->source);
        self::assertSame(
            $field === null ? [] : ['field-unspellable ' . $path . $field],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Ast\Node, string, string|null}>
     */
    public static function cells(): iterable
    {
        yield 'braced comment' => [new Comment(CommentForm::Braced, 'a|b'), '{% a\\|b %}', 'value'];
        yield 'line comment' => [new Comment(CommentForm::Line, 'a|b'), '%% a\\|b', 'value'];
        yield 'critic comment' => [new CriticComment('a|b'), '{#a\\|b#}', 'value'];
        yield 'autolink' => [new Autolink('http://a|b'), '<http://a\\|b>', 'href'];
        yield 'an escaped pipe' => [new Comment(CommentForm::Braced, 'a\\|b'), '{% a\\|b %}', null];
        yield 'a pipe between backticks' => [new Comment(CommentForm::Braced, '`a|b`'), '{% `a|b` %}', null];
        yield 'a code span' => [new Code('a|b'), '`a|b`', null];
    }
}
