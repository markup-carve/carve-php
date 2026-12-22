<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockOutline;
use MarkupCarve\Carve\Block\OutlineSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658: the block outline the writer reads holds the blocks, in the order and nesting, of the typed parse.
 */
final class OutlineSinkTest extends TestCase
{
    /**
     * Blocks whose children are blocks in both readings.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const CONTAINERS = [
        NodeType::Document, NodeType::ListNode, NodeType::ListItem, NodeType::BlockQuote, NodeType::Footnote,
        NodeType::DefinitionList, NodeType::DefinitionDescription, NodeType::Admonition, NodeType::Div,
        NodeType::FigureGroup,
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'paragraphs' => ["a\nb\n\nc\n"],
            'nested lists' => ["- a\n  - b\n\n    > c\n1. d\n"],
            'quote with heading' => ["> # h\n> p\n"],
            'definition list' => ["t\n: d\n\n  more\n"],
            'footnote' => ["x[^n]\n\n[^n]: note\n\n    para\n"],
            'admonition and figure' => ["::: note\nx\n:::\n\n::: figure\n![](i)\n:::\n%% c\n^ Cap\n"],
            'table with caption comment' => ["|a|\n%% note\n^ Cap\n"],
            'closed quotes with caption comment' => ["> ```\n%% k\n^ c\n\n::: >\nx\n:::\n%% k\n^ c\n"],
            'attribute line across a comment' => ["{#i}\n%% c\npara\n"],
            'leaves' => ["---\nt: 1\n---\n***\n```\nc\n```\n%% c\n[k]: /u\n*[A]: b\n::: |\nl\n:::\n"],
            'task item' => ["- [ ] t\n- [x] u\n"],
            'raw and delimited table' => ["```=html\n<b>\n```\n\n```table\na,b\n```\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testBlocksMatchTheTypedParse(string $source): void
    {
        [$outline] = OutlineSink::read($source);

        $this->assertSame($this->typed(Carve::parse($source), new NodeRead()), $this->outline($outline));
    }

    public function testPlusEventsAndIncludes(): void
    {
        [, $events, $include] = OutlineSink::read("- +\n  a\n");
        $this->assertCount(1, $events);
        $this->assertFalse($include);
        $this->assertTrue(OutlineSink::read("{{ f.crv }}\n")[2]);
    }

    public function testFirstIsParagraph(): void
    {
        $this->assertTrue(OutlineSink::read("- > a\n")[0]->firstIsParagraph(['list', 'list_item', 'block_quote']));
        $this->assertFalse(OutlineSink::read("- > a\n")[0]->firstIsParagraph(['list', 'list_item']));
        $this->assertFalse(OutlineSink::read("# a\n")[0]->firstIsParagraph([]));
    }

    private function outline(BlockOutline $node): string
    {
        if (!in_array($node->type, self::CONTAINERS, true)) {
            return $node->type->value;
        }

        return $node->type->value . '(' . implode(' ', array_map($this->outline(...), $node->children)) . ')';
    }

    private function typed(Node $node, NodeRead $read): string
    {
        $type = $node->type();
        if (!in_array($type, self::CONTAINERS, true)) {
            return $type->value;
        }
        $children = [];
        foreach ($read->childList($node) as $child) {
            if ($child instanceof Node) {
                $children[] = $this->typed($child, $read);
            }
        }

        return $type->value . '(' . implode(' ', $children) . ')';
    }
}
