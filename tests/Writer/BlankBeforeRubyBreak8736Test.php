<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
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
}
