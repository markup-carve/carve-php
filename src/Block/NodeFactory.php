<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use function count;
use function in_array;
use function is_string;
use function strlen;

/**
 * Makes the tree node of an open or closed block frame.
 *
 * @internal
 */
final class NodeFactory
{
    private TypedNodeBuilder $builder;

    public function __construct(private string $source)
    {
        $this->builder = new TypedNodeBuilder();
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param string $source
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function make(Frame $f, string $source): Node
    {
        return (new self($source))->create($f);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    public function create(Frame $f): Node
    {
        if ($f->kind === Frame::ITEM && $f->attrs === null) {
            $node = $this->builder->container(NodeType::ListItem);
            $node->start = $f->start;
            $node->end = $f->end;

            return $node;
        }
        if ($f->kind === Frame::PARAGRAPH && $f->attrs === null && $f->role === null) {
            $node = $this->builder->leaf(NodeType::Paragraph, $f->start, $f->end);
            $node->lines = $f->spans;

            return $node;
        }
        $node = $this->build($f);
        if (
            $f->attrs !== null && $f->kind !== Frame::DIV && $f->kind !== Frame::TABLE && $f->kind !== Frame::CODE
            && $f->kind !== Frame::LIST
        ) {
            $f->attrs->applyTo($node);
        }

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function build(Frame $f): Node
    {
        switch ($f->kind) {
            case Frame::DOCUMENT:
                $node = $this->builder->container(NodeType::Document);
                $node->start = 0;

                return $node;
            case Frame::QUOTE:
                $node = $this->container(NodeType::BlockQuote, $f);
                // C2-L-017
                $node->layout['fenced'] = false;

                return $node;
            case Frame::LIST:
                return $this->listNode($f);
            case Frame::ITEM:
                return $this->container(NodeType::ListItem, $f);
            case Frame::DLIST:
                return $this->container(NodeType::DefinitionList, $f);
            case Frame::DESC:
                return $this->container(NodeType::DefinitionDescription, $f);
            case Frame::FOOTNOTE:
                $node = $this->container(NodeType::Footnote, $f);
                $node->ownStart = $f->own;
                $node->f['key'] = self::v($f->value);
                $node->f['namespace'] = 'footnote';

                return $node;
            case Frame::DIV:
                return $this->div($f);
        }

        return $this->leaf($f);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function leaf(Frame $f): Node
    {
        switch ($f->kind) {
            case Frame::PARAGRAPH:
            case Frame::ATTR_PARAGRAPH:
                $node = $this->builder->leaf(NodeType::Paragraph, $f->start, $f->end);
                $node->lines = $f->spans;
                if ($f->role !== null) {
                    $node->f['role'] = $f->role;
                }

                return $node;
            case Frame::HEADING:
                $node = $this->builder->leaf(NodeType::Heading, $f->start, $f->end);
                $node->f['level'] = $f->level;
                $node->lines = $f->spans;

                return $node;
            case Frame::TERM:
                $node = $this->builder->leaf(NodeType::DefinitionTerm, $f->start, $f->end);
                $node->lines = $f->spans;

                return $node;
            case Frame::CODE:
                return $this->code($f);
            case Frame::COMMENT_BLOCK:
                return $this->commentBlock($f);
            case Frame::TABLE:
                return TableBuilder::pipe($f);
            case Frame::THEMATIC:
                return $this->builder->leaf(NodeType::ThematicBreak, $f->start, $f->end);
            case Frame::LINE_BLOCK:
                return $this->lineBlock($f);
            case Frame::FRONTMATTER:
                $node = $this->builder->leaf(NodeType::Frontmatter, $f->start, $f->end);
                $node->f['format'] = $f->value;
                $node->f['value'] = self::v($this->body($f->spans));

                return $node;
        }

        return $this->oneLine($f);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function oneLine(Frame $f): Node
    {
        switch ($f->kind) {
            case Frame::LINK_DEF:
                $node = $this->builder->leaf(NodeType::LinkReferenceDefinition, $f->start, $f->end);
                $node->f['key'] = self::v($f->value);
                $node->f['namespace'] = 'link';
                $node->f['href'] = self::v($f->href);
                if ($f->tooltip !== null) {
                    $node->f['tooltip'] = self::v($f->tooltip);
                }

                return $node;
            case Frame::ABBR_DEF:
                $node = $this->builder->leaf(NodeType::AbbreviationDef, $f->start, $f->end);
                $node->f['key'] = $f->value;
                $node->f['namespace'] = 'abbr';
                $node->f['expansion'] = self::v($f->href);

                return $node;
            case Frame::INCLUDE:
                $node = $this->builder->leaf(NodeType::IncludeNode, $f->start, $f->end);
                foreach ($f->include as $key => $value) {
                    if ($key === "\0spelling") {
                        $node->layout['optionSpelling'] = $value;

                        continue;
                    }
                    $node->f[$key] = is_string($value) ? self::v($value) : $value;
                }

                return $node;
            case Frame::SNIPPET_DEF:
                $node = $this->builder->leaf(NodeType::SnippetDefinition, $f->start, $f->end);
                $node->f['name'] = $f->value;
                $node->lines = $f->spans;

                return $node;
            case Frame::SNIPPET_USE:
                $node = $this->builder->leaf(NodeType::SnippetUse, $f->start, $f->end);
                $node->f['name'] = $f->value;
                $node->f['mode'] = 'block';

                return $node;
            case Frame::LEAF_EXTENSION:
                $node = $this->builder->leaf(NodeType::LeafExtension, $f->start, $f->end);
                $node->f['name'] = $f->value;
                $node->lines = $f->spans;

                return $node;
            case Frame::COMMENT_LINE:
                $node = $this->builder->leaf(NodeType::Comment, $f->start, $f->end);
                $node->f['form'] = 'line';
                $node->f['value'] = self::v($f->value);

                return $node;
        }

        return $this->builder->leaf(NodeType::Paragraph, $f->start, $f->end);
    }

    /**
     * C2-B-218: a U+0000 is read as U+FFFD in every value.
     *
     * @param string $v
     *
     * @return string
     */
    public static function v(string $v): string
    {
        return strpos($v, "\0") === false ? $v : str_replace("\0", "\u{FFFD}", $v);
    }

    /**
     * Sets the facts known when a container closes (C2-B-191).
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    public static function finish(Node $node, Frame $f): void
    {
        $node->end = $f->end;
        if ($f->kind === Frame::LIST) {
            $node->f['spacing'] = $f->loose ? 'loose' : 'tight';
        } elseif ($f->kind === Frame::ITEM && $f->task !== null) {
            // A merged marker can acquire its box after the item opened (C2-B-245).
            $node->f['task'] = ['mark' => $f->task];
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function container(NodeType $type, Frame $f): Node
    {
        $node = $this->builder->container($type);
        $node->start = $f->start;
        $node->end = $f->end;

        return $node;
    }

    /**
     * C2-B-045, C2-B-219: the `start` attribute of an ordered list.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function listNode(Frame $f): Node
    {
        $node = $this->container(NodeType::ListNode, $f);
        $m = $f->marker;
        assert($m !== null);
        if (!$m->ordered) {
            $node->f['marker'] = ['kind' => 'bullet', 'char' => $m->char];
            $f->attrs?->applyTo($node);

            return $node;
        }
        $start = $m->value < 0 ? 1 : $m->value;
        $attrs = $f->attrs;
        $written = $attrs?->get('start');
        if (
            $attrs !== null && $written !== null && $written !== '' && strlen($written) <= 9 && ctype_digit($written)
            && ($m->style === '1' || (int)$written >= 1)
        ) {
            $start = (int)$written;
            $attrs->remove('start');
        }
        $marker = ['kind' => 'ordered', 'style' => $m->style, 'delimiter' => $m->delimiter];
        // C2-L-016: the form of the first marker.
        $node->layout['bare'] = $m->value < 0;
        if ($start !== 1) {
            $marker['start'] = $start;
        }
        $node->f['marker'] = $marker;
        $attrs?->applyTo($node);

        return $node;
    }

    /**
     * C2-B-127, C2-B-128: the node type and the classes of a div.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function div(Frame $f): Node
    {
        $node = $this->container(NodeType::from($f->node), $f);
        if ($f->divKind !== '') {
            $node->f['kind'] = $f->divKind;
        }
        $this->titleField($node, $f);
        $attrs = new Attrs();
        if ($f->nameClass !== '') {
            $node->sourceName = $f->nameClass;
            $attrs->classes[] = $f->nameClass;
        }
        if ($f->attrs !== null) {
            $attrs->merge($f->attrs);
        }
        if ($f->sigilClass !== '') {
            $attrs->classes[] = $f->sigilClass;
        }
        $attrs->applyTo($node);
        // C2-L-017, C2-L-018
        if ($f->node === 'block_quote') {
            $node->layout['fenced'] = true;
        } elseif (in_array('hardbreaks', $attrs->classes, true)) {
            $node->layout['hardBreakOpener'] = $f->sigilClass === 'hardbreaks';
        }

        return $node;
    }

    /**
     * The quoted title (an inline list, left as line spans for the inline pass) and the bracket label.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function titleField(Node $node, Frame $f): void
    {
        if ($f->title !== null) {
            [$a, $b] = $f->title;
            $title = Node::at('title', $a, $b);
            $title->lines = [$a, $b];
            $node->f['title'] = $title;
        }
        if ($f->label !== null) {
            $node->f['groupLabel'] = self::v($f->label);
        }
    }

    /**
     * Lines joined, each followed by a line feed (C2-B-222, C2-A-045, C2-A-049).
     *
     * @param array<int> $spans
     *
     * @return string
     */
    private function body(array $spans): string
    {
        $parts = [];
        $n = count($spans);
        for ($k = 0; $k < $n; $k += 2) {
            $parts[] = substr($this->source, $spans[$k], $spans[$k + 1] - $spans[$k]);
        }

        return $parts === [] ? '' : implode("\n", $parts) . "\n";
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function code(Frame $f): Node
    {
        $value = $this->body($f->spans);
        if ($f->delimited !== '') {
            return TableBuilder::delimited($f, self::v($value), $f->delimited);
        }
        if ($f->raw !== null) {
            $node = $this->builder->leaf(NodeType::RawBlock, $f->start, $f->end);
            $node->f['format'] = $f->raw;
            $node->f['value'] = self::v($value);
            $f->attrs?->applyTo($node);

            return $node;
        }
        $node = $this->builder->leaf(NodeType::CodeBlock, $f->start, $f->end);
        $node->f['value'] = self::v($value);
        if ($f->syntax !== '') {
            $node->f['syntax'] = $f->syntax;
        }
        $this->titleField($node, $f);
        $f->attrs?->applyTo($node);

        return $node;
    }

    /**
     * C2-A-074: the body with a line break between two lines and none after the last.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function commentBlock(Frame $f): Node
    {
        $node = $this->builder->leaf(NodeType::Comment, $f->start, $f->end);
        $node->f['form'] = 'block';
        $body = $this->body($f->spans);
        $node->f['value'] = self::v($body === '' ? '' : substr($body, 0, -1));

        return $node;
    }

    /**
     * C2-A-069: one `line` per body line; an empty line has no children and ends a stanza.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function lineBlock(Frame $f): Node
    {
        $node = $this->builder->leaf(NodeType::LineBlock, $f->start, $f->end);
        $node->children = [];
        $comments = $f->hiddenComments;
        if ($f->lineComment !== null) {
            $comments[] = $f->lineComment;
        }
        $commentIndex = 0;
        $n = count($f->spans);
        for ($k = 0; $k < $n; $k += 2) {
            while (isset($comments[$commentIndex]) && $comments[$commentIndex]->start < $f->spans[$k]) {
                $node->children[] = $this->commentBlock($comments[$commentIndex++]);
            }
            $line = $this->builder->leaf(NodeType::Line, $f->spans[$k], $f->spans[$k + 1]);
            $line->lines = $f->spans[$k + 1] > $f->spans[$k] ? [$f->spans[$k], $f->spans[$k + 1]] : [];
            if (isset($f->lazyLineComments[$k])) {
                $line->layout['lazyComments'] = $f->lazyLineComments[$k];
                $last = $f->lazyLineComments[$k][count($f->lazyLineComments[$k]) - 1];
                $line->end = $last[1];
            }
            $node->children[] = $line;
        }
        while (isset($comments[$commentIndex])) {
            $node->children[] = $this->commentBlock($comments[$commentIndex++]);
        }
        $attrs = new Attrs();
        if ($f->attrs !== null) {
            $attrs->merge($f->attrs);
        }
        $f->attrs = null;
        $attrs->applyTo($node);

        return $node;
    }
}
