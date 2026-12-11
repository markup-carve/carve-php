<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Ast;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NodeWalkerAllTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'table with caption' => ["|= a |= b |\n| *x* | [l](u) |\n^ Cap /e/\n\nText.\n"],
            'nested lists and quote' => ["- a\n  - b *c*\n\n    > q [d][r]\n- e\n\n[r]: https://example.com\n"],
            'notes and code' => ["Claim[^n].\n\n[^n]: Note with `code`.\n\n```js\nx\n```\n"],
            'headings and breaks' => ["= T\n\n== S {#s}\n\n***\n\nText \\\nline.\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testAllYieldsTheWalkOrder(string $source): void
    {
        $walker = new NodeWalker(Carve::parse($source));

        self::assertSame(iterator_to_array($walker->walk(), false), $walker->all());
    }

    public function testAllWalksDeclaredExtensionSlots(): void
    {
        $inner = new Paragraph([new Text('kept')]);
        $extension = new BlockExtension(
            children: [],
            name: 'example.card',
            fallback: [],
            version: '1',
            slots: new NodeSlots(['body' => [$inner]]),
        );
        $document = new Document(
            children: [$extension],
            astVersion: '3.0',
            extensions: [new DocumentExtensionsItem('example.card', false, '1', ['body'])],
        );
        $walker = new NodeWalker($document);

        self::assertSame(iterator_to_array($walker->walk(), false), $walker->all());
        self::assertContains($inner, $walker->all());
    }

    public function testAllRefusesAnUndeclaredExtensionSlot(): void
    {
        $extension = new BlockExtension(
            children: [],
            name: 'example.card',
            fallback: [],
            version: '1',
            slots: new NodeSlots(['declared' => [], 'extra' => [new Paragraph([new Text('lost')])]]),
        );
        $document = new Document(
            children: [$extension],
            astVersion: '3.0',
            extensions: [new DocumentExtensionsItem('example.card', false, '1', ['declared'])],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Undeclared extension slot example.card/extra');
        (new NodeWalker($document))->all();
    }
}
