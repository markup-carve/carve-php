<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-006, C2-X-023: an extension source that the whole output does not give back is written as its fallback (carve#8609).
 */
final class UnreadSources8609Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $children
     * @param string $source
     * @param array<string> $lost
     */
    #[DataProvider('paragraphs')]
    public function testParagraph(array $children, string $source, array $lost): void
    {
        $this->assertWrites(['type' => 'paragraph', 'children' => $children], $source, $lost);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function paragraphs(): iterable
    {
        yield 'a pipe outside a cell' => [[self::wiki('a|b')], ":wiki[a|b]\n", []];
        yield 'a note in a note' => [
            [['type' => 'inline_footnote', 'children' => [self::wiki('Page^[abc]', 'Page')]]],
            "^[Page]\n",
            ['/children/0/children/0/children/0'],
        ];

        yield 'a backtick that a code span closes' => [
            [self::wiki('`a'), ['type' => 'code', 'value' => 'c'], ['type' => 'text', 'value' => ' '], self::wiki('d')],
            "f`c` :wiki[d]\n",
            ['/children/0/children/0'],
        ];

        $lines = $lost = [];
        for ($i = 0; $i < 9; $i++) {
            $lines = [...$lines, ...($i > 0 ? [['type' => 'soft_break']] : []), self::wiki('`a'), ['type' => 'code', 'value' => 'c']];
            $lost[] = '/children/0/children/' . 3 * $i;
        }

        yield 'one such source on each of nine lines' => [$lines, str_repeat("f`c`\n", 9), $lost];
    }

    public function testNodesThatShareASourceRecordKeepTheirOwnFallbacks(): void
    {
        $one = new InlineExtension(
            children: [],
            name: 'x.wiki',
            version: '1',
            fallback: [new Text('one')],
            source: new InlineExtensionSource(InlineExtensionForm::Inline, 'wiki', '`a'),
        );
        $written = Carve::writeWithDiagnostics(new Document(
            [new Paragraph([$one, new Code('c')]), new Paragraph([$one->withFallback([new Text('two')]), new Code('c')])],
            extensions: [new DocumentExtensionsItem('x.wiki', false, '1', [])],
        ));

        $this->assertSame("one`c`\n\ntwo`c`\n", $written->source);
    }

    #[DataProvider('cells')]
    public function testCell(string $body, string $source): void
    {
        $cell = [

            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [self::wiki($body)]],
            ],
        ];
        $row = ['type' => 'table_row', 'children' => [$cell]];

        $this->assertWrites(
            [
                'type' => 'table',
                'columns' => [['type' => 'table_column']],
                'children' => [['type' => 'table_body', 'children' => [$row]]],
            ],
            $source,
            [],
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cells(): iterable
    {
        yield 'a pipe' => ['a|b', "| :wiki[a\\|b] |\n"];
        yield 'a pipe in a code span' => ['`a|b`|c', "| :wiki[`a|b`\\|c] |\n"];
    }

    /**
     * @param array<string, mixed> $block
     * @param string $source
     * @param array<string> $lost
     */
    private function assertWrites(array $block, string $source, array $lost): void
    {
        $written = Carve::writeWithDiagnostics(Opts::doc([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [$block],
            'extensions' => [['name' => 'x.wiki', 'version' => '1', 'required' => false, 'slots' => []]],
        ]), Opts::of([]));

        $this->assertSame($source, $written->source);
        $this->assertSame(
            array_map(static fn (string $path): string => 'structure-unspellable ' . $path, $lost),
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function wiki(string $body, string $fallback = 'f'): array
    {
        return [
            'type' => 'inline_extension',
            'name' => 'x.wiki',
            'version' => '1',
            'children' => [],
            'fallback' => [['type' => 'text', 'value' => $fallback]],
            'source' => ['form' => 'inline', 'name' => 'wiki', 'body' => $body],
        ];
    }
}
