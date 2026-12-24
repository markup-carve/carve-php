<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125 case eight, C2-I-089: a text `^[` keeps the caret pair of a collapsed reference behind it (carve#8716).
 */
final class CaretLabelNotes8716Test extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param string $expected
     */
    #[DataProvider('leaves')]
    public function testEscapesTheBracketsAroundTheNote(array $nodes, string $expected): void
    {
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph($nodes)]));

        self::assertSame([$expected . "\n", []], [$written->source, $written->diagnostics]);
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string}>
     */
    public static function leaves(): iterable
    {
        $link = new Link([new Text('^a')], 'u');
        $copy = static fn (string $lead): array => [
            new Text($lead . '^[[^'), self::reference('^[]'), new Text('^[]'), $link, new Text('^[a]'),
        ];

        yield 'one copy' => [$copy(''), '^[[^[^[]][]^\[\][\^a](u)^\[a\]'];
        yield 'reference between two notes' => [
            [new Text('^[a] [x] '), self::reference('^[b]'), new Text('[^[a]')],
            '^[a\] \[x\] [^[b]][]\[^\[a\]',
        ];

        yield 'openers without a closer stay bare' => [
            [
                new Text('^['), new Link([new Text('z')], 'u'), $link, new Text('[^'),
                self::reference('^[]'), self::reference('^[]'), new Text('^[^['),
            ],
            '^[[z](u)[^a](u)\[^[^[]][][^[]][]^[^[',
        ];
    }

    private static function reference(string $key): Link
    {
        return new Link([new Text($key)], key: $key, namespace: 'link', refForm: RefForm::Collapsed);
    }
}
