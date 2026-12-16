<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\ProseMirror\Kit;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorEditsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function edits(): iterable
    {
        $path = dirname(__DIR__) . '/fixtures/prosemirror/editor-edits.json';
        $rows = Kit::nodes(Kit::decode((string)file_get_contents($path)));
        self::assertNotEmpty($rows);
        foreach ($rows as $at => $row) {
            yield $at . ' ' . Kit::str($row['name']) => [Kit::map($row['doc']), Kit::map($row['tree']), Kit::str($row['carve'])];
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $tree
     * @param string $source
     */
    #[DataProvider('edits')]
    public function testSave(array $doc, array $tree, string $source): void
    {
        $bridge = new ProseMirrorToCarve();
        self::assertEquals($tree, $bridge->savedTree($doc)['tree']);
        self::assertSame($source, $bridge->convert($doc));
    }

    public function testMovedBlocksKeepTheirPointersAndLoadedOrigins(): void
    {
        $text = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'text']]];
        $note = ['type' => 'carveFootnote', 'attrs' => ['carve' => ['key' => 'n', 'namespace' => 'footnote']], 'content' => [$text]];
        $front = ['type' => 'carveFrontmatter', 'attrs' => ['carve' => ['format' => 'yaml', '$index' => 0]]];
        $quote = ['type' => 'blockquote', 'attrs' => ['carve' => ['$index' => 1]], 'content' => [$text, $note, $front]];
        $saved = (new ProseMirrorToCarve())->toTreeWithOrigins(['type' => 'doc', 'content' => [$quote]]);
        self::assertSame([0, 1, null], $saved->origins);
        self::assertSame('/content/0/content/2', $saved->pointers['/children/0']);
        self::assertSame('/content/0', $saved->pointers['/children/1']);
        self::assertSame('/content/0/content/1', $saved->pointers['/children/2']);
        self::assertSame('/content/0/content/1/content/0', $saved->pointers['/children/2/children/0']);
    }

    public function testInsertedCommentHasNoPointer(): void
    {
        $tag = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'tag', 'name' => 'tag']]];
        $paragraph = ['type' => 'paragraph', 'content' => [$tag, ['type' => 'text', 'text' => 'next']]];
        $saved = (new ProseMirrorToCarve())->toTreeWithOrigins(['type' => 'doc', 'content' => [$paragraph]]);
        self::assertArrayNotHasKey('/children/0/children/1', $saved->pointers);
        self::assertSame('/content/0/content/1', $saved->pointers['/children/0/children/2']);
    }

    public function testUnspellableContentSurvivesLoadingAndSaving(): void
    {
        $tree = new Document([
            new Paragraph([], id: 'empty'),
            new Paragraph([new Text('  leading'), new Code('one'), new Code('two')]),
            new Comment(CommentForm::Line, "a\nb "),
            new RawBlock('html', 'no newline'),
        ]);
        $doc = (new ProseMirrorRenderer())->render($tree);
        $blocks = Kit::nodes($doc['content']);
        self::assertTrue(Kit::carveOf($blocks[0])['$empty']);
        self::assertTrue(Kit::carveOf($blocks[1])['$loose']);
        self::assertTrue(Kit::carveOf($blocks[2])['$loose']);
        self::assertFalse(Kit::carveOf($blocks[3])['$newline']);
        self::assertEquals($tree->children, (new ProseMirrorToCarve())->toTree($doc)->children);
    }

    public function testLineBreakInsideAMarkPreservesPrecedingSpacesAndPointers(): void
    {
        $leaf = ['type' => 'hardBreak', 'marks' => [['type' => 'italic']]];
        $line = ['type' => 'carveLine', 'content' => [['type' => 'text', 'text' => 'a '], $leaf]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'carveLineBlock', 'content' => [$line]]]];
        $saved = (new ProseMirrorToCarve())->savedTree($doc);
        $block = Kit::nodes($saved['tree']['children'])[0];
        $lines = Kit::nodes($block['children']);
        self::assertCount(2, $lines);
        self::assertSame(['text', 'hard_break'], array_column(Kit::nodes($lines[0]['children']), 'type'));
        self::assertSame('/content/0/content/0/content/1', $saved['pointers']['/children/0/children/0/children/1']);
        self::assertSame('/content/0/content/0', $saved['pointers']['/children/0/children/1']);
    }

    public function testAQuoteBetweenLettersBecomesAnApostrophe(): void
    {
        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_single_quote', 'source' => "'", 'glyph' => '‘'];
        $content = [
            ['type' => 'text', 'text' => 'don'],
            ['type' => 'carveInline', 'attrs' => ['carve' => $quote]],
            ['type' => 'text', 'text' => 't'],
        ];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
        $tree = (new ProseMirrorToCarve())->savedTree($doc)['tree'];
        $paragraph = Kit::nodes($tree['children'])[0];
        $saved = Kit::nodes($paragraph['children'])[1];
        self::assertSame('apostrophe', $saved['kind']);
        self::assertSame('’', $saved['glyph']);
    }

    public function testCallbackContentIsLeftAlone(): void
    {
        $host = new Paragraph([new Text('  keep'), new Code('a'), new Code('b')]);
        $entry = MappingEntry::custom(toTree: static fn (): Paragraph => $host);
        $inline = MappingEntry::custom(toTree: static fn (): Text => new Text('  keep'));
        $bridge = new ProseMirrorToCarve(['nodes' => ['host' => $entry, 'token' => $inline]]);
        $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'token']]];
        $saved = $bridge->toTree(['type' => 'doc', 'content' => [['type' => 'host'], $paragraph]]);
        self::assertEquals([$host, new Paragraph([new Text('  keep')])], $saved->children);
    }
}
