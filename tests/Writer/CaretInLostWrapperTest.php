<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125 case five, C2-A-175: a caret at the start of a link takes its backslash also in a ruby or small caps, which
 * are written as their content.
 */
final class CaretInLostWrapperTest extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param string $label
     */
    #[DataProvider('labels')]
    public function testKeepsTheLink(array $nodes, string $label): void
    {
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph([new Link($nodes, '/u')])]));
        $read = Carve::parse($written->source)->children[0];

        self::assertSame('[' . $label . "](/u)\n", $written->source);
        self::assertInstanceOf(Paragraph::class, $read);
        self::assertInstanceOf(Link::class, $read->children[0]);
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string}>
     */
    public static function labels(): iterable
    {
        $ruby = static fn (Text|SmallCaps $base): Ruby => new Ruby([new RubyPair([$base], [new Text('y')])]);

        yield 'note opener in a ruby' => [[$ruby(new Text('^[n'))], '\^\[n(y)'];
        yield 'caret in a ruby' => [[$ruby(new Text('^a')), new Text(' z')], '\^a(y) z'];
        yield 'small caps in a ruby' => [[$ruby(new SmallCaps([new Text('^a')]))], '\^a(y)'];
        yield 'small caps' => [[new SmallCaps([new Text('^a')])], '\^a'];
        yield 'behind an empty text' => [[new Text(''), $ruby(new Text('^a'))], '\^a(y)'];
        yield 'caret behind other text' => [[$ruby(new Text('a^b'))], 'a^b(y)'];
    }
}
