<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\ProseMirror\Kit;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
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

    public function testUnderlineCloserAfterTagDistinguishesLoneAndRepeatedPunctuation(): void
    {
        $marks = [['type' => 'underline']];
        $tag = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'tag', 'name' => 'tag']], 'marks' => $marks];
        foreach (['.' => true, '-' => true, '..' => false, '--' => false, '.word' => false] as $tail => $separate) {
            $content = [$tag, ['type' => 'text', 'text' => $tail, 'marks' => $marks]];
            $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
            $tree = (new ProseMirrorToCarve())->savedTree($doc)['tree'];
            $paragraph = Kit::nodes($tree['children'])[0];
            $underline = Kit::nodes($paragraph['children'])[0];
            $types = array_column(Kit::nodes($underline['children']), 'type');
            self::assertSame($separate ? ['tag', 'comment', 'text'] : ['tag', 'text'], $types, $tail);
        }
    }

    public function testUnderlinedNameBeforeSplitTextEscapesTheDot(): void
    {
        $bridge = new ProseMirrorToCarve();
        foreach (['#tag', '@tag'] as $source) {
            $doc = (new ProseMirrorRenderer())->renderSource($source);
            $paragraph = Kit::nodes($doc['content'])[0];
            $name = Kit::nodes($paragraph['content'])[0];
            $marks = [['type' => 'underline']];
            $data = ['type' => 'carveTextData', 'attrs' => ['carve' => ['id' => 'word']]];
            $paragraph['content'] = [
                $name + ['marks' => $marks],
                ['type' => 'text', 'text' => '.', 'marks' => $marks],
                ['type' => 'text', 'text' => 'word', 'marks' => [...$marks, $data]],
            ];
            $doc['content'] = [$paragraph];
            self::assertSame('{_' . $source . "\\.word_}\n", $bridge->convert($doc));
        }
    }

    public function testSplitCustomMarkKeepsOnlyTheFirstWrapperId(): void
    {
        $entry = MappingEntry::custom(toTree: static fn (): Span => new Span([], id: 'one'));
        $bridge = new ProseMirrorToCarve(['marks' => ['custom' => $entry]]);
        $text = ['type' => 'text', 'text' => "a\nb", 'marks' => [['type' => 'custom']]];
        $line = ['type' => 'carveLine', 'content' => [$text]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'carveLineBlock', 'content' => [$line]]]];
        $expected = new LineBlock([
            new Line([new Span([new Text('a')], id: 'one')]),
            new Line([new Span([new Text('b')])]),
        ]);
        self::assertEquals([$expected], $bridge->toTree($doc)->children);
    }

    public function testPassThroughBlockCanReturnADefinition(): void
    {
        $entry = MappingEntry::custom(toTree: static fn (array $pm, array $h): Node => $h['blocks']($pm['content'])[0]);
        $bridge = new ProseMirrorToCarve(['nodes' => ['host' => $entry]]);
        $doc = (new ProseMirrorRenderer())->renderSource("[key]: /url\n");
        $doc['content'] = [['type' => 'host', 'content' => $doc['content']]];
        $saved = $bridge->toTreeWithOrigins($doc);
        self::assertEquals([new LinkReferenceDefinition('/url', 'key', 'link')], $saved->tree->children);
        self::assertSame('/content/0/content/0', $saved->pointers['/children/0']);
    }

    public function testIncludeKeepsHelperOrderAfterHostParagraph(): void
    {
        $host = new Paragraph([new Text('host')]);
        $entry = MappingEntry::custom(toTree: static fn (array $pm, array $h): IncludeNode => new IncludeNode(
            'file.crv',
            file: 'file.crv',
            children: [$host, ...$h['blocks']($pm['content'])],
        ));
        $bridge = new ProseMirrorToCarve(['nodes' => ['file' => $entry]]);
        $doc = (new ProseMirrorRenderer())->renderSource("editor\n\n[key]: /url\n");
        $doc['content'] = [['type' => 'file', 'content' => $doc['content']]];
        $saved = $bridge->toTreeWithOrigins($doc);
        $include = $saved->tree->children[0];
        self::assertInstanceOf(IncludeNode::class, $include);
        $definition = new LinkReferenceDefinition('/url', 'key', 'link');
        self::assertEquals([$host, new Paragraph([new Text('editor')]), $definition], $include->children);
        self::assertSame('/content/0/content/1', $saved->pointers['/children/0/children/2']);
    }

    public function testTrimmedTextLeavesTheLegacyIdForTheFirstSurvivor(): void
    {
        $legacy = ['astVersion' => '2.0', 'extensions' => [['name' => 'carve.identity', 'version' => '1']]];
        $data = ['data' => ['carve.identity' => ['id' => 'one']]];
        $mark = ['type' => 'carveTextData', 'attrs' => ['carve' => $data]];
        $content = [
            ['type' => 'text', 'text' => ' ', 'marks' => [$mark]],
            ['type' => 'text', 'text' => 'word', 'marks' => [['type' => 'bold'], $mark]],
        ];
        $paragraph = ['type' => 'paragraph', 'content' => $content];
        $doc = ['type' => 'doc', 'attrs' => ['carve' => $legacy], 'content' => [$paragraph]];
        $expected = new Paragraph([new Strong([new Text('word', id: 'one')])]);
        self::assertEquals([$expected], (new ProseMirrorToCarve())->toTree($doc)->children);
    }

    public function testSaveKeepsSupportedMinorVersion(): void
    {
        $tree = new Document([new Paragraph([new Text('x')])], astVersion: '3.1');
        $doc = (new ProseMirrorRenderer())->render($tree);
        self::assertSame('3.1', (new ProseMirrorToCarve())->toTree($doc)->astVersion);
    }

    public function testSaveRejectsUnsupportedMajorVersion(): void
    {
        $doc = ['type' => 'doc', 'attrs' => ['carve' => ['astVersion' => '4.0']]];
        $this->expectException(CarveTreeError::class);
        (new ProseMirrorToCarve())->toTree($doc);
    }

    public function testHelperDefinitionsMoveOnlyFromReturnedNestedContent(): void
    {
        $entry = MappingEntry::custom(toTree: static function (array $pm, array $h): Div {
            [$first, $text, $last] = $h['blocks']($pm['content']);
            self::assertInstanceOf(LinkReferenceDefinition::class, $first);
            self::assertInstanceOf(LinkReferenceDefinition::class, $last);

            return new Div([new Div([$last, $text])]);
        });
        $bridge = new ProseMirrorToCarve(['nodes' => ['wrap' => $entry]]);
        $doc = (new ProseMirrorRenderer())->renderSource("[first]: /a\n\neditor\n\n[last]: /b\n");
        $doc['content'] = [['type' => 'wrap', 'content' => $doc['content']]];
        $saved = $bridge->toTreeWithOrigins($doc);
        $wrapper = new Div([new Div([new Paragraph([new Text('editor')])])]);
        self::assertEquals([$wrapper, new LinkReferenceDefinition('/b', 'last', 'link')], $saved->tree->children);
        self::assertSame([null, 2], $saved->origins);
        self::assertSame('/content/0/content/2', $saved->pointers['/children/1']);
        self::assertSame('/content/0/content/1', $saved->pointers['/children/0/children/0/children/0']);
    }

    public function testDefinitionPlacementIsDeferredOnlyForHelperObjectsDuringTheCallback(): void
    {
        $kept = null;
        $entry = MappingEntry::custom(toTree: static function (array $pm, array $h) use (&$kept): Div {
            $kept = $h['blocks']($pm['content'])[0];
            self::assertInstanceOf(LinkReferenceDefinition::class, $kept);
            try {
                new Div([clone $kept]);
                self::fail('Div accepted a copy of the helper definition.');
            } catch (CarveNodeError $error) {
                self::assertSame('children', $error->field);
            }

            return new Div([$kept]);
        });
        $doc = (new ProseMirrorRenderer())->renderSource("[key]: /url\n");
        $doc['content'] = [['type' => 'wrap', 'content' => $doc['content']]];
        (new ProseMirrorToCarve(['nodes' => ['wrap' => $entry]]))->toTree($doc);
        self::assertInstanceOf(LinkReferenceDefinition::class, $kept);
        $this->expectException(CarveNodeError::class);
        new Div([$kept]);
    }

    public function testTitleDropsBlankLastLinesButKeepsThemOnAnUntouchedTree(): void
    {
        $body = new Paragraph([new Text('body')]);
        $div = new Div([$body], title: [new Text('title '), new SoftBreak(), new Text(" \t"), new SoftBreak()]);
        $doc = (new ProseMirrorRenderer())->render(new Document([$div]));
        $block = Kit::nodes($doc['content'])[0];
        [$title, $paragraph] = Kit::nodes($block['content']);
        self::assertTrue(Kit::carveOf($title)['$loose']);
        $bridge = new ProseMirrorToCarve();
        self::assertEquals([$div], $bridge->toTree($doc)->children);

        unset($title['attrs']);
        $block['content'] = [$title, $paragraph];
        $doc['content'] = [$block];
        self::assertEquals([new Div([$body], title: [new Text('title')])], $bridge->toTree($doc)->children);
    }

    public function testLineCommentInsideAMarkTrimsOnlyTheTextBeforeIt(): void
    {
        $marks = [['type' => 'bold']];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'note'];
        $content = [
            ['type' => 'text', 'text' => 'a ', 'marks' => $marks],
            ['type' => 'text', 'text' => " \t", 'marks' => $marks],
            ['type' => 'carveInline', 'attrs' => ['carve' => $comment], 'marks' => $marks],
            ['type' => 'carveSoftBreak', 'marks' => $marks],
            ['type' => 'text', 'text' => 'b ', 'marks' => $marks],
            ['type' => 'carveInline', 'attrs' => ['carve' => $comment], 'marks' => $marks],
        ];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
        $strong = new Strong([
            new Text('a'), new Comment(CommentForm::Line, 'note'), new SoftBreak(),
            new Text('b '), new Comment(CommentForm::Braced, 'note'),
        ]);
        self::assertEquals([new Paragraph([$strong])], (new ProseMirrorToCarve())->toTree($doc)->children);
    }

    public function testLineCommentPreservesAnIdentifiedBlankAndHostText(): void
    {
        $entry = MappingEntry::custom(toTree: static fn (): Text => new Text('host '));
        $bridge = new ProseMirrorToCarve(['nodes' => ['host' => $entry]]);
        $comment = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'comment', 'form' => 'line', 'value' => 'c']]];
        $space = ['type' => 'text', 'text' => ' ', 'marks' => [['type' => 'carveTextData', 'attrs' => ['carve' => ['id' => 's']]]]];
        $content = [['type' => 'host'], $comment, ['type' => 'carveSoftBreak'], ['type' => 'text', 'text' => 'a'], $space, $comment];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
        $expected = new Paragraph([
            new Text('host '), new Comment(CommentForm::Line, 'c'), new SoftBreak(),
            new Text('a'), new Text(' ', id: 's'), new Comment(CommentForm::Braced, 'c'),
        ]);
        self::assertEquals([$expected], $bridge->toTree($doc)->children);
    }

    public function testQuotesRecognizeOnlyCarveWhitespace(): void
    {
        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_single_quote', 'source' => "'", 'glyph' => '‘'];
        foreach (["\u{00a0}" => 'left_single_quote', "\u{2003}" => 'right_single_quote'] as $space => $kind) {
            $content = [['type' => 'text', 'text' => 'a' . $space], ['type' => 'carveInline', 'attrs' => ['carve' => $quote]]];
            $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
            $tree = (new ProseMirrorToCarve())->savedTree($doc)['tree'];
            $paragraph = Kit::nodes($tree['children'])[0];
            self::assertSame($kind, Kit::nodes($paragraph['children'])[1]['kind']);
        }
    }

    public function testTitleClosesCommentBeforeAppendedText(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("::: note \"Title %% hi\"\nbody\n:::\n");
        $block = Kit::nodes($doc['content'])[0];
        $title = Kit::nodes($block['content'])[0];
        $title['content'] = [...Kit::nodes($title['content']), ['type' => 'text', 'text' => "new\nword"]];
        $block['content'] = [$title, Kit::nodes($block['content'])[1]];
        $doc['content'] = [$block];
        self::assertSame("::: note \"Title{% hi %}new word\"\nbody\n:::\n", (new ProseMirrorToCarve())->convert($doc));
    }

    public function testCustomMarkClosesCommentsAndDetachesDeletedReferences(): void
    {
        $mark = ['type' => 'custom'];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'hi'];
        $content = [
            ['type' => 'carveInline', 'attrs' => ['carve' => $comment], 'marks' => [$mark]],
            ['type' => 'text', 'text' => 'new', 'marks' => [$mark]],
        ];
        $entry = MappingEntry::custom(toTree: static fn (): Span => new Span([], lang: 'en'));
        $bridge = new ProseMirrorToCarve(['marks' => ['custom' => $entry]]);
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
        $span = new Span([new Comment(CommentForm::Braced, 'hi'), new Text('new')], lang: 'en');
        self::assertEquals([new Paragraph([$span])], $bridge->toTree($doc)->children);

        $link = ['href' => '/url', 'carve' => ['key' => 'key', 'namespace' => 'link', 'refForm' => 'full', '$defined' => true]];
        $text = ['type' => 'text', 'text' => 'x', 'marks' => [$mark, ['type' => 'link', 'attrs' => $link]]];
        $doc['content'][0]['content'] = [$text];
        self::assertStringContainsString('[x](/url)', $bridge->convert($doc));
    }

    public function testPlainMultilineDataCellsStayEditable(): void
    {
        foreach (['csv', 'tsv'] as $syntax) {
            $source = "{table}\n```$syntax\n\"hello\nworld\"\n```\n";
            $doc = (new ProseMirrorRenderer())->renderSource($source);
            $node = $doc;
            foreach (['table', 'tableRow', 'tableHeader', 'paragraph', 'text'] as $type) {
                $node = Kit::nodes($node['content'])[0];
                self::assertSame($type, $node['type']);
            }
            self::assertSame("hello\nworld", $node['text']);
            self::assertStringContainsString("\"hello\nworld\"", (new ProseMirrorToCarve())->convert($doc));
        }
    }

    public function testCommentPlacedAfterListCanBecomeMultiline(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("- a\n\n\n{.c}\n%% x\n- b\n");
        $blocks = Kit::nodes($doc['content']);
        self::assertTrue(Kit::carveOf($blocks[1])['$placed']);
        $bridge = new ProseMirrorToCarve();
        self::assertStringContainsString("%% x\n", $bridge->convert($doc));
        $blocks[1]['content'] = [['type' => 'text', 'text' => "x\ny"]];
        $doc['content'] = $blocks;
        self::assertStringContainsString("%%%\nx\ny\n%%%", $bridge->convert($doc));
    }

    public function testLegacyIdentityMigratesInsideCustomMark(): void
    {
        $legacy = ['astVersion' => '2.0', 'extensions' => [['name' => 'carve.identity', 'version' => '1']]];
        $data = ['data' => ['carve.identity' => ['id' => 'one']]];
        $marks = [['type' => 'custom'], ['type' => 'carveTextData', 'attrs' => ['carve' => $data]]];
        $text = ['type' => 'text', 'text' => "a\nb", 'marks' => $marks];
        $doc = ['type' => 'doc', 'attrs' => ['carve' => $legacy], 'content' => [['type' => 'paragraph', 'content' => [$text]]]];
        $entry = MappingEntry::custom(toTree: static fn (): Span => new Span([]));
        $bridge = new ProseMirrorToCarve(['marks' => ['custom' => $entry]]);
        $tree = $bridge->toTree($doc);
        self::assertSame(AstVersion::CURRENT, $tree->astVersion);
        self::assertNull($tree->extensions);
        $span = new Span([new Text('a', id: 'one'), new SoftBreak(), new Text('b')]);
        self::assertEquals([new Paragraph([$span])], $tree->children);
        self::assertSame("[a\nb]{}\n", $bridge->convert($doc));
    }

    public function testCoreIdOnFirstFragmentRetiresTheLegacyTextId(): void
    {
        $legacy = ['astVersion' => '2.0', 'extensions' => [['name' => 'carve.identity', 'version' => '1']]];
        $data = ['data' => ['carve.identity' => ['id' => 'old']]];
        $content = [];
        foreach (['a' => ['id' => 'new'] + $data, 'b' => $data] as $text => $fields) {
            $mark = ['type' => 'carveTextData', 'attrs' => ['carve' => $fields]];
            $content[] = ['type' => 'text', 'text' => $text, 'marks' => [$mark]];
        }
        $paragraph = ['type' => 'paragraph', 'content' => $content];
        $doc = ['type' => 'doc', 'attrs' => ['carve' => $legacy], 'content' => [$paragraph]];
        $expected = new Paragraph([new Text('a', id: 'new'), new Text('b')]);
        self::assertEquals([$expected], (new ProseMirrorToCarve())->toTree($doc)->children);
    }

    public function testHelperChildrenAreEditedAndCallbackChildrenStayLiteral(): void
    {
        $entry = MappingEntry::custom(toTree: static fn (array $pm, array $helpers): Span => new Span([
            new Code('a'), new Code('b'), ...$helpers['inlines']($pm['content']),
        ]));
        $tag = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'tag', 'name' => 'tag']]];
        $host = ['type' => 'host', 'content' => [$tag, ['type' => 'text', 'text' => 'word']]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$host]]]];
        $saved = (new ProseMirrorToCarve(['nodes' => ['host' => $entry]]))->savedTree($doc);
        $paragraph = Kit::nodes($saved['tree']['children'])[0];
        $span = Kit::nodes($paragraph['children'])[0];
        self::assertSame(['code', 'code', 'tag', 'comment', 'text'], array_column(Kit::nodes($span['children']), 'type'));
        self::assertSame('/content/0/content/0/content/1', $saved['pointers']['/children/0/children/0/children/4']);
    }

    public function testMappedBlocksHoistDefinitionsUnlessTheyBelongToAnInclude(): void
    {
        $nodes = [
            'declared' => MappingEntry::declared(Placement::Block, 'box', content: true),
            'custom' => MappingEntry::custom(toTree: static fn (array $pm, array $h): Div => new Div($h['blocks']($pm['content']))),
            'file' => MappingEntry::custom(toTree: static fn (array $pm, array $h): IncludeNode => new IncludeNode(
                'file.crv',
                file: 'file.crv',
                children: $h['blocks']($pm['content']),
            )),
        ];
        $bridge = new ProseMirrorToCarve(['nodes' => $nodes]);
        $doc = (new ProseMirrorRenderer())->renderSource("[x][key]\n\n[key]: /url\n");
        [$paragraph, $definition] = Kit::nodes($doc['content']);
        foreach (['declared', 'custom'] as $type) {
            $doc['content'] = [['type' => $type, 'content' => [$definition]]];
            $saved = $bridge->savedTree($doc);
            self::assertSame(['link_reference_definition'], array_column(Kit::nodes($saved['tree']['children']), 'type'));
            self::assertSame([1], $saved['origins']);
            self::assertSame('/content/0/content/0', $saved['pointers']['/children/0']);
        }
        $doc['content'] = [['type' => 'file', 'content' => [$paragraph, $definition]]];
        $saved = $bridge->savedTree($doc);
        $include = Kit::nodes($saved['tree']['children'])[0];
        self::assertSame(['paragraph', 'link_reference_definition'], array_column(Kit::nodes($include['children']), 'type'));
        self::assertSame('/content/0/content/1', $saved['pointers']['/children/0/children/1']);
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

    public function testSpaceBehindLineCommentKeepsHostIdentityWhereItHasAPlace(): void
    {
        $comment = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'comment', 'form' => 'line', 'value' => 'c']]];
        $space = ['type' => 'text', 'text' => ' ', 'marks' => [['type' => 'carveTextData', 'attrs' => ['carve' => ['id' => 't1']]]]];
        $line = [['type' => 'text', 'text' => 'One'], $comment, $space];
        $body = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'B']]];
        $title = ['type' => 'carveTitle', 'content' => $line];
        $note = ['type' => 'carveAdmonition', 'attrs' => ['kind' => 'note'], 'content' => [$title, $body]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $line], $note]];
        $blocks = Kit::nodes((new ProseMirrorToCarve())->savedTree($doc)['tree']['children']);
        self::assertSame('t1', Kit::nodes($blocks[0]['children'])[2]['id'] ?? null);
        self::assertSame(['text', 'comment'], array_column(Kit::nodes($blocks[1]['title']), 'type'));
        self::assertSame('line', Kit::nodes($blocks[1]['title'])[1]['form'] ?? null);
    }
}
