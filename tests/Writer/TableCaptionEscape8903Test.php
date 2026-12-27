<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a comment in front of the rows does not keep the caption from its escapes (carve#8903).
 */
final class TableCaptionEscape8903Test extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $caption
     * @param string $line
     * @param list<string> $losses The paths below the caption.
     */
    #[DataProvider('captions')]
    public function testEscapesTheCaptionBehindAComment(array $caption, string $line, array $losses): void
    {
        $written = self::write(self::table([self::comment('c'), self::body()], $caption));

        self::assertSame("%% c\n| a |\n^ " . $line . "\n\n[k]: /u\n", $written->source);
        self::assertSame([
            'structure-unspellable /children/0/children/0',
            ...array_map(static fn (string $path): string => 'structure-unspellable /children/0/caption/children/0' . $path, $losses),
        ], self::losses($written));
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\Node>, string, list<string>}>
     */
    public static function captions(): iterable
    {
        $link = new Link([new Text('p')], href: 'a b');

        // CC-9434
        yield 'collapsed reference' => [[new Text('[k][] '), $link], '\[k][] [p](a b)', ['/children/1']];
        yield 'shortcut reference' => [[new Text('[k] '), $link], '\[k] [p](a b)', ['/children/1']];
        yield 'behind the lost link' => [[$link, new Text(' [k][]')], '[p](a b) \[k][]', ['/children/0']];
        yield 'two references' => [[new Text('[k][] [k][] '), $link], '\[k][] \[k][] [p](a b)', ['/children/1']];
        yield 'inline link' => [[new Text('[z](y) '), $link], '\[z](y) [p](a b)', ['/children/1']];
        yield 'strong' => [[new Text('*z* x '), $link], '\*z* x [p](a b)', ['/children/1']];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param string $source
     */
    #[DataProvider('places')]
    public function testEscapesTheCaptionForEachPlaceOfTheComment(array $children, string $source): void
    {
        $caption = [new Text('[k][] '), new Link([new Text('p')], href: 'a b')];
        $written = self::write(self::table($children, $caption));
        self::assertSame($source . "^ \\[k][] [p](a b)\n\n[k]: /u\n", $written->source);

        $quoted = self::write(new BlockQuote([self::table($children, $caption)]));
        self::assertSame(
            preg_replace('/^/m', '> ', $source . '^ \\[k][] [p](a b)') . "\n\n[k]: /u\n",
            $quoted->source,
        );
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\Node>, string}>
     */
    public static function places(): iterable
    {
        $c = self::comment('c');

        yield 'in the first group' => [[self::body($c)], "%% c\n| a |\n"];
        yield 'two comments' => [[$c, self::body(self::comment('d'))], "%% c\n%% d\n| a |\n"];
        yield 'one behind the rows too' => [[$c, self::body(), self::comment('z')], "%% c\n| a |\n%% z\n"];
        yield 'a blank at its end' => [[self::comment('c '), self::body()], "%% c\n| a |\n"];
        yield 'one between the groups too' => [
            [$c, self::body(), self::comment('m'), self::body()],
            "{body-rows=1,1}\n%% c\n| a |\n%% m\n| a |\n",
        ];
    }

    /**
     * A paragraph that the source does not hold moves the table to another place of the comparison.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\Text> $empty
     */
    #[TestWith([[]])]
    #[TestWith([[new Text('')]])]
    public function testEscapesTheCaptionBehindAnEmptyParagraph(array $empty): void
    {
        $caption = [new Text('[k][] '), new Link([new Text('p')], href: 'a b')];
        foreach ([[self::body()], [self::comment('c'), self::body()]] as $children) {
            $written = self::write(new BlockQuote([new Paragraph($empty), self::table($children, $caption)]));

            self::assertStringContainsString("> ^ \\[k][] [p](a b)\n", $written->source);
            self::assertContains('structure-unspellable /children/0/children/0', self::losses($written));
        }
    }

    /**
     * The report of a text that the caption of the source does not have ended the write with an error.
     */
    public function testWritesACaptionThatStartsWithALostBreak(): void
    {
        $caption = [new SoftBreak(new Attributes(classes: ['x'])), new Text(' [k][]')];
        $written = self::write(self::table([self::comment('c'), self::body()], $caption));

        self::assertStringContainsString('\[k][]', $written->source);
        self::assertContains('structure-unspellable /children/0/caption/children/0/children/0', self::losses($written));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param list<\MarkupCarve\Carve\Ast\Node> $caption
     */
    private static function table(array $children, array $caption): Table
    {
        return new Table($children, [new TableColumn()], caption: new Caption([new Paragraph($caption)]));
    }

    private static function body(Comment ...$comments): TableBody
    {
        return new TableBody([...$comments, new TableRow([new TableCell([new CellParagraph([new Text('a')])], false)])]);
    }

    private static function comment(string $value): Comment
    {
        return new Comment(CommentForm::Line, $value);
    }

    private static function write(Table|BlockQuote $block): WriteResult
    {
        return Carve::writeWithDiagnostics(new Document([
            $block,
            new LinkReferenceDefinition('/u', 'k', 'link'),
        ]));
    }

    /**
     * @return list<string>
     */
    private static function losses(WriteResult $written): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );
    }
}
