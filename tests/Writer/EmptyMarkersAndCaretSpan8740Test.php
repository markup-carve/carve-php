<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two trees of carve#8740.
 */
final class EmptyMarkersAndCaretSpan8740Test extends TestCase
{
    /**
     * C2-W-117: a marker without content reads back as text, so a heading of soft breaks is lost as a whole.
     */
    public function testLosesAHeadingOfSoftBreaks(): void
    {
        $heading = new Heading([new SoftBreak(), new SoftBreak()], 1);
        $b = new Paragraph([new Text('*b*')]);

        self::assertSame(["\n", ['/children/0']], self::write(new Document([$heading])));
        self::assertSame(["\\*b*\n\n\\*b*\n", ['/children/1']], self::write(new Document([$b, $heading, $b])));
        self::assertSame(["> \\*b*\n", ['/children/0/children/0']], self::write(new Document([new BlockQuote([$heading, $b])])));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function carets(): array
    {
        return [
            'alone' => ['^[[a]', '^{t="^["}^[a]'],
            'behind text' => ['(u)^[[a]', '^{t="^["}^[a]'],
            'without the inner note' => ['^[[a]', '^b^[a]'],
        ];
    }

    /**
     * C2-W-088: a form that reads back has no loss.
     */
    #[DataProvider('carets')]
    public function testKeepsASpanThatStartsWithACaret(string $before, string $content): void
    {
        $tree = Carve::decodeTree((string)json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => $before],
                        [
                            'type' => 'span',
                            'attrs' => ['keyValues' => [['k', 'v']]],
                            'children' => [['type' => 'text', 'value' => $content]],
                        ],
                    ],
                ],
            ],
        ]));

        self::assertSame(["{$before}[{$content}]{k=v}\n", []], self::write($tree));
    }

    /**
     * @return array{string, list<string|null>}
     */
    private static function write(Document $tree): array
    {
        $written = Carve::writeWithDiagnostics($tree);

        return [$written->source, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics)];
    }
}
