<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\NulReplacer;

/**
 * C2-W-078: a smart punctuation node with a run character beside it is written as its source only where the leaf reads
 * back with it (C2-I-104 to C2-I-117). The leaf is read back and aligned with its children as the carve-js repair
 * compares them (`compareList` in write-check.ts), so each difference is reported at the same path.
 *
 * @internal
 */
final class SmartReadBack
{
    private function __construct(private NodeRead $read)
    {
    }

    /**
     * Reads back a leaf written as `text`, its final spelling, in which a smart punctuation node has a run character
     * beside it (`State::takeSmartRun()`). The host is of the leaf's own kind, which keeps the line start, a caption
     * number and the indent of a line; a leaf that does not read back as one such leaf is not judged.
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<mixed> $inlines
     * @param string $text
     * @param string $path The path of the leaf.
     * @param string $host `paragraph`, `heading`, `definition_term`, `caption` for the paragraph of a caption, `line` for
     *   a line of a line block, `cell` for a paragraph of a table cell, or `title` for the title of a block opener.
     * @param string $mark The marker before the first line of a heading or a term.
     * @param string $indent The indent of its later lines.
     *
     * @return void
     */
    public static function leafReadBack(
        State $w,
        array $inlines,
        string $text,
        string $path,
        string $host,
        string $mark = '',
        string $indent = '',
    ): void {
        $source = match ($host) {
            'caption' => "![](x)\n^ " . str_replace("\n", "\n  ", $text) . "\n",
            'line' => "::: |\n" . $text . "\n:::\n",
            // C2-L-020: a wrapped cell goes on in a continuation line.
            'cell' => '| ' . str_replace("\n", " |\n+ ", $text) . " |\n",
            'title' => '::: note "' . $text . "\"\n:::\n",
            default => $mark . str_replace("\n", "\n" . $indent, $text) . "\n",
        };
        (new self($w->read))->check($inlines, $source, $path, $host, $w);
    }

    /**
     * Reads `source`, the written leaf, back and reports the children that do not read back as themselves.
     *
     * @param array<mixed> $children
     * @param string $source
     * @param string $path The path of the leaf.
     * @param string $type The type of the leaf.
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function check(array $children, string $source, string $path, string $type, State $w): void
    {
        $w->chargeRepair($path, 'smart-run', $source);
        $parsed = $this->leaf($this->parse($source, $this->context($children, new InlineContext())), $type);
        if ($parsed === null) {
            return;
        }
        $list = $type === 'title' ? $path . '/title' : $path . '/children';
        $this->compareList(array_values($children), $parsed->children ?? [], $list, $path, $parsed->type, $w);
    }

    /**
     * The block and inline stages of `Engine::parse`: the later stages do not touch smart punctuation.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function parse(string $source, InlineContext $ctx): Node
    {
        $sink = new TreeSink($source);
        (new BlockParser($sink))->parse($source, true);
        $doc = $sink->root;
        assert($doc !== null);
        InlineRunner::run($doc, $source, $ctx);
        if (str_contains($source, "\0") || !mb_check_encoding($source, 'UTF-8')) {
            NulReplacer::apply($doc);
        }

        return $doc;
    }

    /**
     * The definitions elsewhere in the document that the nodes of the leaf use, so they read back as those nodes.
     *
     * @param array<mixed> $nodes
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     *
     * @return \MarkupCarve\Carve\Inline\InlineContext
     */
    private function context(array $nodes, InlineContext $ctx): InlineContext
    {
        foreach ($nodes as $node) {
            if (!$node instanceof AstNode && !is_array($node)) {
                continue;
            }
            $key = $this->read->string($node, 'key');
            if ($key !== null) {
                $folded = Chars::fold($key);
                $type = $this->read->kind($node);
                if ($type === NodeType::Abbreviation) {
                    $ctx->abbreviations[$folded] ??= $this->read->str($node, 'expansion');
                } elseif ($type === NodeType::FootnoteRef) {
                    $ctx->footnoteKeys[$folded] = true;
                } elseif ($type === NodeType::Link || $type === NodeType::Image) {
                    $ctx->linkKeys[$folded] = true;
                }
            }
            $this->context($this->read->childList($node), $ctx);
        }

        return $ctx;
    }

    /**
     * The leaf of the read-back document, where it is the only one in the host the writer read it in.
     *
     * @param \MarkupCarve\Carve\Node $document
     * @param string $host
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private function leaf(Node $document, string $host): ?Node
    {
        $block = $this->only($document, 'document');
        $caption = $block?->f['caption'] ?? null;
        $title = $block?->f['title'] ?? null;
        $title = is_array($title) ? new Node('title', array_values(array_filter($title, $this->isNode(...)))) : null;
        [$leaf, $type] = match ($host) {
            'definition_term' => [$this->path($block, ['definition_list']), $host],
            'caption' => [$caption instanceof Node ? $this->only($caption, 'caption') : null, 'paragraph'],
            'line' => [$this->path($block, ['line_block']), $host],
            'cell' => [$this->path($block, ['table', 'table_body', 'table_row', 'table_cell']), 'cell_paragraph'],
            'title' => [$title, $host],
            default => [$block, $host],
        };

        return $leaf !== null && $leaf->type === $type ? $leaf : null;
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Node $node
     *
     * @param mixed $node
     *
     * @return bool
     */
    private function isNode(mixed $node): bool
    {
        return $node instanceof Node;
    }

    /**
     * The node below `node` through only children of the types `types`.
     *
     * @param \MarkupCarve\Carve\Node|null $node
     * @param array<string> $types
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private function path(?Node $node, array $types): ?Node
    {
        foreach ($types as $type) {
            $node = $node === null ? null : $this->only($node, $type);
        }

        return $node;
    }

    /**
     * The only child of `node`, where it has the type `type`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $type
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private function only(Node $node, string $type): ?Node
    {
        $children = $node->children ?? [];

        return $node->type === $type && count($children) === 1 ? $children[0] : null;
    }

    /**
     * Returns false where the lists cannot be compared further.
     *
     * @param array<mixed> $expected
     * @param array<\MarkupCarve\Carve\Node> $read
     * @param string $path The path of the list `expected`.
     * @param string $ownerPath
     * @param string $ownerType
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return bool
     */
    private function compareList(array $expected, array $read, string $path, string $ownerPath, string $ownerType, State $w): bool
    {
        $j = 0;
        $offset = 0;
        foreach ($expected as $i => $e) {
            if (!$e instanceof AstNode && !is_array($e)) {
                continue;
            }
            $type = $this->read->kind($e);
            $a = $read[$j] ?? null;
            if ($type === NodeType::Text) {
                if (!$this->compareText($e, $read, $j, $offset)) {
                    // A text cut short by a node of another type is that node's deviation, which the repair rounds
                    // judge (C2-W-088), as when the node stands first.
                    if ($this->cutByOtherNode($e, $read, $j, $offset)) {
                        return false;
                    }
                    if ($a === null || $a->type === 'text' || $a->type === 'smart_punctuation') {
                        $w->lose($path . '/' . $i, 'text', 'value');
                    }

                    return false;
                }

                continue;
            }
            // A node behind part of a read text stands inside that text.
            if (!$this->compareNode($e, $type, $offset > 0 ? null : $a, $path . '/' . $i, $w)) {
                return false;
            }
            $j++;
        }
        if ($j < count($read)) {
            $w->lose($ownerPath, $ownerType, null);

            return false;
        }

        return true;
    }

    /**
     * Returns false where the lists cannot be compared further.
     *
     * @param array<mixed> $e
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param \MarkupCarve\Carve\Node|null $a
     * @param string $at The path of `e`.
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return bool
     */
    private function compareNode(AstNode|array $e, ?NodeType $type, ?Node $a, string $at, State $w): bool
    {
        // C2-A-068: a bare line break reads as a hard break only inside its hard-break container.
        if ($a !== null && $type === NodeType::HardBreak && $a->type === 'soft_break') {
            return true;
        }
        if ($a === null || $type === null || $a->type !== $type->value) {
            // The leaf is read without the definitions of its document, so only a run can be judged here.
            if ($type === NodeType::SmartPunctuation) {
                $w->lose($at, $type->value, null);
            }

            return false;
        }
        $field = $type === NodeType::SmartPunctuation ? $this->differingField($e, $a->f) : null;
        if ($field !== null) {
            $w->lose($at, $type->value, $field);
        }
        // The children of an inline extension come from its registry, which the read-back does not apply.
        $children = $this->read->children($e);
        if ($children === null || $a->children === null || $type === NodeType::InlineExtension) {
            return true;
        }

        return $this->compareList(array_values($children), $a->children, $at . '/children', $at, $type->value, $w);
    }

    /**
     * Text reads back as the next characters of the read text, which may hold several text nodes of the tree.
     *
     * @param array<mixed> $e
     * @param array<\MarkupCarve\Carve\Node> $read
     * @param int $j The read node, moved past the text when it is used up.
     * @param int $offset The bytes of that node already matched.
     *
     * @return bool
     */
    private function compareText(AstNode|array $e, array $read, int &$j, int &$offset): bool
    {
        $value = $this->read->value($e);
        if ($value === '') {
            return true;
        }
        $a = $read[$j] ?? null;
        $readValue = $a !== null && $a->type === 'text' && is_string($a->f['value'] ?? null) ? $a->f['value'] : null;
        $length = strlen($value);
        if ($readValue === null || strlen($readValue) - $offset < $length || substr_compare($readValue, $value, $offset, $length) !== 0) {
            return false;
        }
        $offset += $length;
        if ($offset === strlen($readValue)) {
            $j++;
            $offset = 0;
        }

        return true;
    }

    /**
     * Whether the read text at `j` holds only the start of the rest of `e` and a node of another type than text and
     * smart punctuation follows it.
     *
     * @param array<mixed> $e
     * @param array<\MarkupCarve\Carve\Node> $read
     * @param int $j
     * @param int $offset
     *
     * @return bool
     */
    private function cutByOtherNode(AstNode|array $e, array $read, int $j, int $offset): bool
    {
        $a = $read[$j] ?? null;
        $after = $read[$j + 1] ?? null;
        $value = $this->read->value($e);
        $readValue = $a !== null && $a->type === 'text' && is_string($a->f['value'] ?? null) ? $a->f['value'] : null;
        if ($readValue === null || $after === null || $after->type === 'text' || $after->type === 'smart_punctuation') {
            return false;
        }
        $rest = substr($readValue, $offset);

        return strlen($rest) < strlen($value) && str_starts_with($value, $rest);
    }

    /**
     * The first field, in the order of the node, in which the two differ. Positions are no content (C2-A-188).
     *
     * @param array<mixed> $e
     * @param array<string, mixed> $a
     *
     * @return string|null
     */
    private function differingField(AstNode|array $e, array $a): ?string
    {
        if ($e instanceof AstNode) {
            $e = (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->fields($e);
        }
        foreach ($e as $name => $value) {
            if ($name !== 'type' && $name !== 'pos' && (!array_key_exists($name, $a) || $a[$name] !== $value)) {
                return (string)$name;
            }
        }
        foreach (array_keys($a) as $name) {
            if ($name !== 'pos' && !array_key_exists($name, $e)) {
                return $name;
            }
        }

        return null;
    }
}
