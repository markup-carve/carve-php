<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8736, C2-W-151: a blank before a ruby whose base starts with a soft break ends its line, which is no loss.
 */
final class BlankBeforeRubyBreak8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function texts(): iterable
    {
        yield 'a space' => ['b ', "b\nx(r)\n", ['/children/0/children/1']];

        yield 'a tab and a space' => ["b\t ", "b\nx(r)\n", ['/children/0/children/1']];

        yield 'no blank' => ['b', "b\nx(r)\n", ['/children/0/children/1']];
    }

    /**
     * @param string $text
     * @param string $source
     * @param array<string> $paths
     */
    #[DataProvider('texts')]
    public function testSourceAndLosses(string $text, string $source, array $paths): void
    {
        $ruby = new Ruby([new RubyPair([new SoftBreak(), new Text('x')], [new Text('r')])]);
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph([new Text($text), $ruby])]));

        self::assertSame($source, $written->source);
        self::assertSame($paths, array_column($written->diagnostics, 'path'));
        self::assertSame($source, Carve::format($source));
    }

    /**
     * C2-W-159: a snippet value is one line, so the break is a space there and the blank before it ends no line.
     */
    public function testABlankInASnippetValueStays(): void
    {
        $ruby = new Ruby([new RubyPair([new SoftBreak(), new Text('x')], [new Text('r')])]);
        $written = static fn (Node ...$value): string => Carve::writeWithDiagnostics(
            new Document([new SnippetDefinition('s', array_values($value))]),
        )->source;

        self::assertSame("{\$s}: b  x(r)\n", $written(new Text('b '), $ruby));
        self::assertSame("{\$s}: b  x(r)*t*\n", $written(new Text('b '), $ruby, new Strong([new Text('t')])));
        self::assertSame("{\$s}: *b  x(r)z*\n", $written(new Strong([new Text('b '), $ruby, new Text('z')])));
    }

    public function testABlankInATableCellStays(): void
    {
        $ruby = new Ruby([new RubyPair([new SoftBreak(), new Text('x')], [new Text('r')])]);
        $fill = static fn (array $nodes): array => $nodes[0] instanceof Text && $nodes[0]->value === 'b' ? [new Text('b '), $ruby] : $nodes;
        $tree = (new ChildListRewriter($fill))->rewrite(Carve::parse("|= a |\n| b |\n"));

        self::assertInstanceOf(Document::class, $tree);
        self::assertSame("|= a |\n| b  x(r) |\n", Carve::writeWithDiagnostics($tree)->source);
    }
}
