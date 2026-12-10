<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Enum\AdmonitionKind;
use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Enum\TableVerticalAlign;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use PHPUnit\Framework\TestCase;

final class TypedTreeSinkTest extends TestCase
{
    public function testBlockPassBuildsReadonlyDocumentWithoutLegacyNodes(): void
    {
        $source = "***\n***\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertSame('3.0', $sink->root->astVersion);
        self::assertCount(2, $sink->root->children);
        self::assertInstanceOf(ThematicBreak::class, $sink->root->children[0]);
        self::assertInstanceOf(ThematicBreak::class, $sink->root->children[1]);
        self::assertSame(0, $sink->root->children[0]->pos?->startOffset);
        self::assertSame(7, $sink->root->children[1]->pos?->endOffset);
    }

    public function testTokenizedInlineClosesThroughThePairingPass(): void
    {
        $source = "hello [world](https://example.test) and _x_\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $paragraph = $sink->root->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $link = $paragraph->children[1];
        self::assertInstanceOf(Link::class, $link);
        self::assertSame('https://example.test', $link->href);
        self::assertSame('world', $link->children[0]->value);
        self::assertSame(6, $link->pos?->startOffset);
    }

    public function testLaterDefinitionsReachEarlierInlineContent(): void
    {
        $source = "See [a][r] and HTML.\n\n[r]: /r\n*[HTML]: Hypertext\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $paragraph = $sink->root->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $types = array_map(static fn ($node): string => $node->type()->value, $paragraph->children);
        self::assertSame(['text', 'link', 'text', 'abbreviation', 'text'], $types);
        $link = $paragraph->children[1];
        self::assertInstanceOf(Link::class, $link);
        self::assertSame('r', $link->key);
    }

    public function testTableCellsAndCaptionsCloseAfterLaterDefinitions(): void
    {
        $source = "| [guide] | b |\n^ See [guide]\n\n[guide]: /guide\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        $cellLink = $table->children[0]->children[0]->children[0]->children[0]->children[0];
        self::assertInstanceOf(Link::class, $cellLink);
        self::assertSame('guide', $cellLink->key);
        $captionLink = $table->caption?->children[0]->children[1];
        self::assertInstanceOf(Link::class, $captionLink);
    }

    public function testFootnotesNumberBodyFirstThenNotesInOrder(): void
    {
        $source = "a [^b] ^[in [^c]] [^c] [^b]\n\n[^b]: B\n\n[^c]: C\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $numbers = [];
        foreach ((new NodeWalker($sink->root))->walk() as $node) {
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $numbers[] = $node->number;
            }
        }
        self::assertSame([1, 2, 3, 1], $numbers);
    }

    public function testNumberedFigureCaptionsReachPanelCrossReferences(): void
    {
        $source = "{#t}\n::: figure\n{#t-a}\n| a |\n^ (a) One\n:::\n^ Table #: Both\n\nSee </#t-a>.";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $numbers = [];
        $hrefs = [];
        foreach ((new NodeWalker($sink->root))->walk() as $node) {
            if ($node instanceof CaptionNumber) {
                $numbers[] = $node->n;
            } elseif ($node instanceof Xref) {
                $hrefs[] = $node->href;
            }
        }
        self::assertSame([1], $numbers);
        self::assertSame(['#t-a'], $hrefs);
    }

    public function testMalformedInputIsRepairedBeforeResolution(): void
    {
        $source = "[^n\0] text\n\n# H\xff\n\n[^n\0]: note\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $paragraph = $sink->root->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $ref = $paragraph->children[0];
        self::assertInstanceOf(FootnoteRef::class, $ref);
        self::assertSame(1, $ref->number);
        $heading = $sink->root->children[1];
        self::assertInstanceOf(Heading::class, $heading);
        self::assertSame("H\u{FFFD}", $heading->generatedId);
    }

    public function testAttributeParagraphKeepsItsSourcePlaceBeforeAComment(): void
    {
        $source = "{.c}\n%% x\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertSame(['paragraph', 'comment'], array_map(
            static fn ($node): string => $node->type()->value,
            $sink->root->children,
        ));
    }

    public function testInlineAuthoredIdIsReservedBeforeHeadingIds(): void
    {
        $source = "[x][y]{#i}\n\n# i\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $heading = $sink->root->children[1];
        self::assertInstanceOf(Heading::class, $heading);
        self::assertSame('i-2', $heading->generatedId);
    }

    public function testPlainParagraphClosesToReadonlyTextAfterBlockPass(): void
    {
        $source = "hello world\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $paragraph = $sink->root->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        self::assertSame('hello world', $paragraph->children[0]->value);
        self::assertSame(0, $paragraph->children[0]->pos?->startOffset);
        self::assertSame(11, $paragraph->children[0]->pos?->endOffset);
    }

    public function testHeadingIdsAreAssignedBeforeReadonlyClosure(): void
    {
        foreach (['keep-case' => ['Alpha', 'Alpha-2'], 'lower' => ['alpha', 'alpha-2'], 'off' => [null, null]] as $policy => $expected) {
            $source = "# Alpha\n# Alpha\n";
            $sink = new TypedTreeSink($source, true, HeadingIds::from($policy));
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            self::assertSame($expected[0], $sink->root->children[0]->generatedId);
            self::assertSame($expected[1], $sink->root->children[1]->generatedId);
        }
    }

    public function testNestedPlainParagraphFinalizesInsideList(): void
    {
        $source = "- hello\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $list = $sink->root->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        self::assertSame('hello', $list->children[0]->children[0]->children[0]->value);
    }

    public function testMultilineParagraphBuildsReadonlySoftBreak(): void
    {
        $source = "one  \ntwo\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $children = $sink->root->children[0]->children;
        self::assertSame('one', $children[0]->value);
        self::assertSame('soft_break', $children[1]->type()->value);
        self::assertSame(3, $children[1]->pos?->startOffset);
        self::assertSame(6, $children[1]->pos?->endOffset);
        self::assertSame('two', $children[2]->value);
    }

    public function testExplicitMultilineHardBreakClosesWithItsSourceRange(): void
    {
        $source = "a\\\n  b\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $children = $sink->root->children[0]->children;
        self::assertSame('a', $children[0]->value);
        self::assertSame('hard_break', $children[1]->type()->value);
        self::assertSame(1, $children[1]->pos?->startOffset);
        self::assertSame(5, $children[1]->pos?->endOffset);
        self::assertSame('b', $children[2]->value);
    }

    public function testMultilineHardBreakKeepsPrecedingSpaceAndDoesNotDuplicate(): void
    {
        foreach (["a \\\nb\n" => ['a ', 2], "\\ \nb\n" => [null, 0]] as $source => [$value, $start]) {
            $sink = new TypedTreeSink($source);
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            $children = $sink->root->children[0]->children;
            $break = $value === null ? $children[0] : $children[1];
            if ($value !== null) {
                self::assertSame($value, $children[0]->value);
            }
            self::assertCount($value === null ? 2 : 3, $children);
            self::assertSame('hard_break', $break->type()->value);
            self::assertSame($start, $break->pos?->startOffset);
        }
    }

    public function testDelimitedTableRowsCloseDirectlyWithoutSourcePositions(): void
    {
        $source = "{table}\n```csv\nName,Value\n\"A,B\",2\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('Name', $table->children[0]->children[0]->children[0]->children[0]->children[0]->value);
        self::assertSame('A,B', $table->children[1]->children[0]->children[0]->children[0]->children[0]->value);
        self::assertNull($table->children[1]->children[0]->pos);
        self::assertCount(2, $table->columns);
    }

    public function testDelimitedTableCaptionKeepsFollowingCommentsAsSiblings(): void
    {
        $source = "{table}\n```csv\na,b\n```\n%% source\n^ Caption\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertCount(2, $sink->root->children);
        self::assertInstanceOf(Table::class, $sink->root->children[0]);
        self::assertSame('Caption', $sink->root->children[0]->caption?->children[0]->children[0]->value);
        self::assertSame('comment', $sink->root->children[1]->type()->value);
    }

    public function testPipeTableContinuationJoinsReadonlyCellText(): void
    {
        $source = "| a | b |\n+ c | d |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        $row = $table->children[0]->children[0];
        self::assertNull($row->pos);
        self::assertSame('a c', $row->children[0]->children[0]->children[0]->value);
        self::assertSame('b d', $row->children[1]->children[0]->children[0]->value);
        self::assertSame(strlen($source) - 1, $table->children[0]->pos?->endOffset);
    }

    public function testPipeTableContinuationKeepsInlineAtoms(): void
    {
        $source = "| a *bold* |\n+ /more/ x |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        $children = $table->children[0]->children[0]->children[0]->children[0]->children;
        self::assertSame(['text', 'strong', 'text', 'emphasis', 'text'], array_map(
            static fn ($node): string => $node->type()->value,
            $children,
        ));
        self::assertSame('a ', $children[0]->value);
        self::assertSame(' ', $children[2]->value);
    }

    public function testHardBreakModeFlowsThroughNestedTypedFrames(): void
    {
        $source = "::: \\\n> a\n> b\n:::\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $paragraph = $sink->root->children[0]->children[0]->children[0];
        self::assertSame('hard_break', $paragraph->children[1]->type()->value);
        self::assertSame(9, $paragraph->children[1]->pos?->startOffset);
    }

    public function testWholeInlineAtomsCloseWithTypedChildrenAndPositions(): void
    {
        foreach (['*hello*' => 'strong', '/hello/' => 'emphasis', '`hello`' => 'code'] as $source => $kind) {
            $sink = new TypedTreeSink($source);
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            $atom = $sink->root->children[0]->children[0];
            self::assertSame($kind, $atom->type()->value);
            self::assertSame(0, $atom->pos?->startOffset);
            self::assertSame(strlen($source), $atom->pos?->endOffset);
        }
    }

    public function testPlainTextAroundWholeAtomsClosesDirectly(): void
    {
        $source = "See *strong* and /emphasis/, then `code`.\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $children = $sink->root->children[0]->children;
        self::assertSame(['text', 'strong', 'text', 'emphasis', 'text', 'code', 'text'], array_map(
            static fn ($node): string => $node->type()->value,
            $children,
        ));
        self::assertSame('See ', $children[0]->value);
        self::assertSame('strong', $children[1]->children[0]->value);
        self::assertSame(4, $children[1]->pos?->startOffset);
        self::assertSame('emphasis', $children[3]->children[0]->value);
        self::assertSame('code', $children[5]->value);
        self::assertSame('.', $children[6]->value);
    }

    public function testEscapedPunctuationAndSpacesCloseAsReadonlyInlines(): void
    {
        $source = 'a \\* b\\ c';
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $children = $sink->root->children[0]->children;
        self::assertSame('a * b', $children[0]->value);
        self::assertSame('non_breaking_space', $children[1]->type()->value);
        self::assertSame('c', $children[2]->value);

        $source = '\\ ';
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);
        self::assertNotNull($sink->root);
        self::assertSame('hard_break', $sink->root->children[0]->children[0]->type()->value);
        self::assertSame(2, $sink->root->children[0]->children[0]->pos?->endOffset);
    }

    public function testNestedQuoteClosesIntoItsParent(): void
    {
        $source = "> ***\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertCount(1, $sink->root->children);
        $quote = $sink->root->children[0];
        self::assertInstanceOf(BlockQuote::class, $quote);
        self::assertInstanceOf(ThematicBreak::class, $quote->children[0]);
    }

    public function testOrderedListClosesReadonlyChildrenAndMarker(): void
    {
        $source = "3. ***\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $list = $sink->root->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        self::assertInstanceOf(ListNodeMarkerOrdered::class, $list->marker);
        self::assertSame(3, $list->marker->start);
        self::assertInstanceOf(ListItem::class, $list->children[0]);
        self::assertInstanceOf(ThematicBreak::class, $list->children[0]->children[0]);
    }

    public function testCodeFenceClosesToReadonlyCodeBlock(): void
    {
        $source = "```php\nx\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0];
        self::assertInstanceOf(CodeBlock::class, $block);
        self::assertSame('php', $block->syntax);
        self::assertSame("x\n", $block->value);
    }

    public function testCodeFenceKeepsGroupLabel(): void
    {
        $source = "```php [example]\nx\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0];
        self::assertInstanceOf(CodeBlock::class, $block);
        self::assertSame('example', $block->groupLabel);
    }

    public function testCodeFenceBuildsReadonlyPlainTitle(): void
    {
        $source = "```js \"Remember\"\nx\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0];
        self::assertInstanceOf(CodeBlock::class, $block);
        self::assertSame('Remember', $block->title[0]->value);
        self::assertSame(7, $block->title[0]->pos?->startOffset);
    }

    public function testNamedFenceClosesToTypedAdmonition(): void
    {
        $source = "::: note\n***\n:::\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $admonition = $sink->root->children[0];
        self::assertInstanceOf(Admonition::class, $admonition);
        self::assertSame(AdmonitionKind::Note, $admonition->kind);
        self::assertInstanceOf(ThematicBreak::class, $admonition->children[0]);
    }

    public function testTypedFenceFieldsRepairNulWithoutMovingPositions(): void
    {
        $source = "```js \"A\0B\"\nx\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);
        self::assertNotNull($sink->root);
        $code = $sink->root->children[0];
        self::assertInstanceOf(CodeBlock::class, $code);
        self::assertSame('A�B', $code->title[0]->value);
        self::assertSame(7, $code->title[0]->pos?->startOffset);

        $source = "::: note [a\0b]\n***\n:::\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);
        self::assertNotNull($sink->root);
        $admonition = $sink->root->children[0];
        self::assertInstanceOf(Admonition::class, $admonition);
        self::assertSame('a�b', $admonition->groupLabel);
    }

    public function testLinkDefinitionClosesWithTypedFields(): void
    {
        $source = "[guide]: https://example.test/\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $definition = $sink->root->children[0];
        self::assertInstanceOf(LinkReferenceDefinition::class, $definition);
        self::assertSame('guide', $definition->key);
        self::assertSame('https://example.test/', $definition->href);
    }

    public function testIncludeClosesWithTypedOptionFields(): void
    {
        $source = "{{ chapter.crv #intro @lines:2-4 @code:php }}\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $include = $sink->root->children[0];
        self::assertInstanceOf(IncludeNode::class, $include);
        self::assertSame('chapter.crv', $include->path);
        self::assertSame('intro', $include->section);
        self::assertSame('2-4', $include->options?->lines);
        self::assertSame('php', $include->options?->code);
        self::assertTrue($sink->hasInclude);
    }

    public function testIncludeColumnNamesRepairNulBeforeTypedClosure(): void
    {
        $source = "{{ file.txt @cols:\"a\0b\" }}\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $include = $sink->root->children[0];
        self::assertInstanceOf(IncludeNode::class, $include);
        self::assertSame(['a�b'], $include->options?->cols);
    }

    public function testSnippetDefinitionClosesWithTypedInlineChild(): void
    {
        $source = '{$term .short}: hello';
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $snippet = $sink->root->children[0];
        self::assertInstanceOf(SnippetDefinition::class, $snippet);
        self::assertSame('term', $snippet->name);
        self::assertSame(['short'], $snippet->attrs?->classes);
        self::assertSame('hello', $snippet->children[0]->value);
        self::assertTrue($sink->hasSnippetDefinition);
    }

    public function testSnippetSemanticAttributeVariantsMergeAtClosure(): void
    {
        $source = '{$x abbr=a Abbr=b}: text';
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $snippet = $sink->root->children[0];
        self::assertInstanceOf(SnippetDefinition::class, $snippet);
        self::assertSame([['abbr', 'b']], $snippet->attrs?->keyValues);
    }

    public function testLeafExtensionClosesWithTypedInlineChild(): void
    {
        $source = '::kbd[hello]';
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $extension = $sink->root->children[0];
        self::assertInstanceOf(LeafExtension::class, $extension);
        self::assertSame('kbd', $extension->name);
        self::assertSame('hello', $extension->children[0]->value);
    }

    public function testLineBlockClosesLinesAndBlankStanzaDirectly(): void
    {
        $source = "::: |\na\n\nb\n:::\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0];
        self::assertInstanceOf(LineBlock::class, $block);
        self::assertCount(3, $block->children);
        self::assertInstanceOf(Line::class, $block->children[0]);
        self::assertSame('a', $block->children[0]->children[0]->value);
        self::assertSame([], $block->children[1]->children);
        self::assertNull($block->children[1]->pos);
        self::assertSame('b', $block->children[2]->children[0]->value);
    }

    public function testLineBlockLazyCommentClosesInsideItsLine(): void
    {
        $source = "> ::: |\n> x\n%% c\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0]->children[0];
        self::assertInstanceOf(LineBlock::class, $block);
        $line = $block->children[0];
        self::assertInstanceOf(Line::class, $line);
        self::assertSame('comment', $line->children[1]->type()->value);
        self::assertSame('c', $line->children[1]->value);
        self::assertSame(strlen($source) - 1, $line->pos?->endOffset);
    }

    public function testCommentsBetweenTableRowsStayInThePreviousGroup(): void
    {
        $source = "|= H |\n%% head\n| a |\n%% body\n| b |\n%% tail\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertInstanceOf(TableHead::class, $table->children[0]);
        self::assertSame('head', $table->children[0]->children[1]->value);
        self::assertInstanceOf(TableBody::class, $table->children[1]);
        self::assertSame('body', $table->children[1]->children[1]->value);
        self::assertSame('tail', $table->children[2]->value);
    }

    public function testTableRowAndCellAttributesCloseDirectly(): void
    {
        $source = "|={.head} Name |={>} Qty |\n|{.item} Ada |{?v} 3 |{.row}\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['row'], $table->children[1]->children[0]->attrs?->classes);
        self::assertSame(['item'], $table->children[1]->children[0]->children[0]->attrs?->classes);
        self::assertSame(TableVerticalAlign::Bottom, $table->children[1]->children[0]->children[1]->valign);
        self::assertSame(TableAlign::Right, $table->children[0]->children[0]->children[1]->align);
    }

    public function testTypedTableColumnsConsumeOnlyValidDeclarations(): void
    {
        $source = "{aligns=left,right widths=40,60 .x}\n|= A |= B |\n| a | b |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['x'], $table->attrs?->classes);
        self::assertSame(TableAlign::Left, $table->columns[0]->align);
        self::assertSame(TableAlign::Right, $table->columns[1]->align);
        self::assertSame(TableAlign::Left, $table->columns[0]->resolvedAlign);
        self::assertSame(TableAlign::Right, $table->columns[1]->resolvedAlign);
        self::assertSame(0.4, $table->columns[0]->width);
        self::assertSame(0.6, $table->columns[1]->width);

        $invalid = "{aligns=oops}\n| a |\n";
        $sink = new TypedTreeSink($invalid);
        (new BlockParser($sink))->parse($invalid);
        self::assertNotNull($sink->root);
        self::assertSame('aligns', $sink->root->children[0]->attrs?->keyValues[0][0]);
    }

    public function testTypedHeaderMarksResolveColumnAlignment(): void
    {
        $source = "|={>^} Qty |={?v} Note |\n| 1 |{<~} a |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(TableAlign::Right, $table->columns[0]->resolvedAlign);
        self::assertSame(TableVerticalAlign::Top, $table->columns[0]->resolvedValign);
        self::assertSame(TableVerticalAlign::Bottom, $table->columns[1]->resolvedValign);
    }

    public function testTypedTableSpanMarksUpdateTheCoveredCells(): void
    {
        $source = "| a | < |\n| b | c |\n| ^ | d |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        $rows = $table->children[0]->children;
        self::assertSame(2, $rows[0]->children[0]->colspan);
        self::assertSame(TableCellSpan::Colspan, $rows[0]->children[1]->span);
        self::assertSame(2, $rows[1]->children[0]->rowspan);
        self::assertSame(TableCellSpan::Rowspan, $rows[2]->children[0]->span);
    }

    public function testHeaderSpanRowsStayInTheTypedHeadGroup(): void
    {
        $source = "|= a |= b |\n|= x | < |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertInstanceOf(TableHead::class, $table->children[0]);
        self::assertCount(2, $table->children[0]->children);
        self::assertSame(2, $table->children[0]->children[1]->children[0]->colspan);
    }

    public function testExplicitTableCountsBuildHeadBodyAndFoot(): void
    {
        $source = "{header-rows=1 footer-rows=1}\n| a |\n| b |\n| c |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertInstanceOf(TableHead::class, $table->children[0]);
        self::assertInstanceOf(TableBody::class, $table->children[1]);
        self::assertInstanceOf(TableFoot::class, $table->children[2]);
        self::assertNull($table->attrs);
    }

    public function testTypedBodyPlanSplitsRowsAndMarksSectionHeaders(): void
    {
        $source = "{body-rows=2,1 body-header-rows=1,0 body-header-cols=1,0}\n| a |\n| b |\n| c |\n| d |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertCount(2, $table->children);
        self::assertSame(1, $table->children[0]->rowHeadColumns);
        self::assertTrue($table->children[0]->children[0]->children[0]->header);
        self::assertSame(0, $table->children[1]->rowHeadColumns);
        self::assertNull($table->attrs);
    }

    public function testEmptyBodyPlanLeavesTheDeclaredFooterOutsideTheHead(): void
    {
        $source = "{footer-rows=2 body-rows}\n|= H |\n|= F |\n|= G |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertInstanceOf(TableHead::class, $table->children[0]);
        self::assertInstanceOf(TableFoot::class, $table->children[1]);
        self::assertCount(1, $table->children[0]->children);
        self::assertCount(2, $table->children[1]->children);
    }

    public function testCaptionCopiesClosedCodeBlockWithReadonlyContent(): void
    {
        $source = "```js\nx\n```\n^ Example\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $code = $sink->root->children[0];
        self::assertInstanceOf(CodeBlock::class, $code);
        self::assertSame('Example', $code->caption?->children[0]->children[0]->value);
        self::assertSame(21, $code->pos?->endOffset);
        self::assertSame(12, $code->caption?->pos?->startOffset);
    }

    public function testCaptionCopiesClosedFigureGroup(): void
    {
        $source = "::: figure\n***\n:::\n^ Caption\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $figure = $sink->root->children[0];
        self::assertInstanceOf(FigureGroup::class, $figure);
        self::assertSame('Caption', $figure->caption?->children[0]->children[0]->value);
        self::assertSame(28, $figure->pos?->endOffset);
    }

    public function testFigureCaptionTakesInterveningComment(): void
    {
        $source = "::: figure\n***\n:::\n%% c\n^ Caption\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertCount(1, $sink->root->children);
        $figure = $sink->root->children[0];
        self::assertInstanceOf(FigureGroup::class, $figure);
        self::assertSame('comment', $figure->children[1]->type()->value);
        self::assertSame('c', $figure->children[1]->value);
    }

    public function testPendingFigureCaptionTakesInterveningComment(): void
    {
        $source = "::: figure\nhello\n:::\n%% c\n^ Caption\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertCount(1, $sink->root->children);
        $figure = $sink->root->children[0];
        self::assertInstanceOf(FigureGroup::class, $figure);
        self::assertSame('hello', $figure->children[0]->children[0]->value);
        self::assertSame('comment', $figure->children[1]->type()->value);
        self::assertSame('c', $figure->children[1]->value);
        self::assertSame('Caption', $figure->caption?->children[0]->children[0]->value);
    }

    public function testPlainPipeTableClosesWithTypedRowsCellsAndColumns(): void
    {
        $source = "|= Name |= Qty |\n| Apples | 3 |\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertCount(2, $table->columns);
        self::assertInstanceOf(TableHead::class, $table->children[0]);
        self::assertInstanceOf(TableBody::class, $table->children[1]);
        self::assertSame('Name', $table->children[0]->children[0]->children[0]->children[0]->children[0]->value);
        self::assertTrue($table->children[0]->children[0]->children[0]->header);
        self::assertSame('Apples', $table->children[1]->children[0]->children[0]->children[0]->children[0]->value);
    }

    public function testCaptionedPipeTableTakesInterveningComment(): void
    {
        $source = "|= Name |\n%% c\n^ Caption\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertCount(1, $sink->root->children);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('Caption', $table->caption?->children[0]->children[0]->value);
        self::assertSame('comment', $table->children[1]->type()->value);
    }

    public function testCommentBeforeTableContinuationStaysInItsRowGroup(): void
    {
        foreach (["|= a |\n%% c\n+ b |\n", "| a |\n%% c\n+ b |\n"] as $source) {
            $sink = new TypedTreeSink($source);
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            $table = $sink->root->children[0];
            self::assertInstanceOf(Table::class, $table);
            $group = $table->children[0];
            self::assertCount(2, $group->children);
            self::assertSame('comment', $group->children[1]->type()->value);
            self::assertSame('c', $group->children[1]->value);
            self::assertSame(strlen($source) - 1, $group->pos?->endOffset);
        }
    }

    public function testMalformedDelimitedQuoteStillClosesReadonlyTable(): void
    {
        $source = "{table}\n```csv\na,\"b\nc\n```\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame("b\nc", $table->children[0]->children[0]->children[1]->children[0]->children[0]->value);
    }

    public function testWhitespaceOnlyLineBlockLineHasNoPosition(): void
    {
        $source = "::: |\na\n  \nb\n:::\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $block = $sink->root->children[0];
        self::assertInstanceOf(LineBlock::class, $block);
        self::assertNull($block->children[1]->pos);
        self::assertSame([], $block->children[1]->children);
    }

    public function testFencedTitleClosesToReadonlyInlineChildren(): void
    {
        $cases = ['::: note "A"\nx\n:::\n' => Admonition::class, '::: "T"\nx\n:::\n' => Div::class];
        foreach ($cases as $input => $kind) {
            $source = str_replace('\\n', "\n", $input);
            $sink = new TypedTreeSink($source);
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            $block = $sink->root->children[0];
            self::assertInstanceOf($kind, $block);
            self::assertSame($kind === Admonition::class ? 'A' : 'T', $block->title[0]->value);
        }
    }

    public function testTrailingTableCommentPrecedesDeclaredEmptyBody(): void
    {
        $source = "{body-rows=0}\n|= H |\n%% c\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        $table = $sink->root->children[0];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['table_head', 'comment', 'table_body'], array_map(
            static fn ($node): string => $node->type()->value,
            $table->children,
        ));
    }

    public function testOrdinaryAndFencedQuoteCaptionsCloseReadonly(): void
    {
        foreach (["> quote\n^ Cap\n", "::: >\nquote\n:::\n^ Cap\n"] as $source) {
            $sink = new TypedTreeSink($source);
            (new BlockParser($sink))->parse($source);

            self::assertNotNull($sink->root);
            $quote = $sink->root->children[0];
            self::assertInstanceOf(BlockQuote::class, $quote);
            self::assertSame('Cap', $quote->caption?->children[0]->children[0]->value);
        }
    }
}
