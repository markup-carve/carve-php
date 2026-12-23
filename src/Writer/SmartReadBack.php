<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-W-078: a smart punctuation node with a run character beside it is written as its source only where the leaf reads
 * back with it (C2-I-104 to C2-I-117). The leaf is read back and aligned with its children as the carve-js repair
 * compares them (`compareList` in write-check.ts), so each difference is reported at the same path.
 *
 * @internal
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $source
     * @param string $path The path of the leaf.
     * @param string $type The type of the leaf.
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function check(array $children, string $source, string $path, string $type, State $w): void
    {
        if (str_starts_with($source, "\u{FEFF}")) {
            $source = "\n" . $source;
        }
        $w->chargeRepair($path, 'smart-run', $source);
        $linkKeys = [];
        $abbreviations = [];
        $this->definitionsOf($children, $linkKeys, $abbreviations);
        $scope = new ReadbackScope($linkKeys, $abbreviations, true);
        $document = (new TypedParse(Options::from([], ['parse', 'resolve'])))->parse($source, false, scope: $scope)->tree;
        $read = $this->leaf($document, $type);
        if ($read === null) {
            return;
        }
        $list = $type === 'title' ? $path . '/title' : $path . '/children';
        $owner = match ($type) {
            'caption' => 'paragraph',
            'cell' => 'cell_paragraph',
            default => $type,
        };
        $this->compareList(array_values($children), $read, $list, $path, $owner, $w);
    }

    /**
     * The definitions elsewhere in the document that the nodes of the leaf use, so they read back as those nodes. The
     * scanner reads link keys and abbreviations only.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<string, true> $linkKeys
     * @param array<string, string> $abbreviations
     *
     * @return void
     */
    private function definitionsOf(array $nodes, array &$linkKeys, array &$abbreviations): void
    {
        foreach ($nodes as $node) {
            $key = $this->read->string($node, 'key');
            if ($key !== null) {
                $folded = Chars::fold($key);
                $type = $this->read->kind($node);
                if ($type === NodeType::Abbreviation) {
                    $abbreviations[$folded] ??= $this->read->str($node, 'expansion');
                } elseif ($type === NodeType::Link || $type === NodeType::Image) {
                    $linkKeys[$folded] = true;
                }
            }
            $this->definitionsOf($this->read->childList($node), $linkKeys, $abbreviations);
        }
    }

    /**
     * The children of the leaf of the read-back document, where it is the only one in the host the writer read it in.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function leaf(Document $document, string $host): ?array
    {
        $block = $this->only($document, NodeType::Document);
        [$leaf, $type] = match ($host) {
            'definition_term' => [$this->path($block, [NodeType::DefinitionList]), NodeType::DefinitionTerm],
            'caption' => [$this->only($this->captionOf($block), NodeType::Caption), NodeType::Paragraph],
            'line' => [$this->path($block, [NodeType::LineBlock]), NodeType::Line],
            'cell' => [
                $this->path($block, [NodeType::Table, NodeType::TableBody, NodeType::TableRow, NodeType::TableCell]),
                NodeType::CellParagraph,
            ],
            'title' => [null, null],
            default => [$block, NodeType::tryFrom($host)],
        };
        if ($host === 'title') {
            return $block === null ? null : $this->nodesOnly($this->read->nodes($block, 'title'));
        }
        if (!$leaf instanceof AstNode || $type === null || $this->read->kind($leaf) !== $type) {
            return null;
        }

        return $this->nodesOnly($this->read->childList($leaf));
    }

    /**
     * The node below `node` through only children of the types `types`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param array<\MarkupCarve\Carve\Ast\NodeType> $types
     */
    private function path(?AstNode $node, array $types): ?AstNode
    {
        foreach ($types as $type) {
            $node = $this->only($node, $type);
        }

        return $node;
    }

    private function captionOf(?AstNode $block): ?AstNode
    {
        $caption = $block === null ? null : $this->read->node($block, 'caption');

        return $caption instanceof AstNode ? $caption : null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node>|null $list
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function nodesOnly(?array $list): ?array
    {
        return $list === null ? null : array_values($list);
    }

    /**
     * The only child of `node`, where it has the type `type`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     */
    private function only(?AstNode $node, NodeType $type): ?AstNode
    {
        if (!$node instanceof AstNode || $this->read->kind($node) !== $type) {
            return null;
        }
        $children = $this->read->childList($node);

        return count($children) === 1 ? $children[0] : null;
    }

    /**
     * Returns false where the lists cannot be compared further.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $expected
     * @param array<\MarkupCarve\Carve\Ast\Node> $read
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
            $type = $this->read->kind($e);
            $a = $read[$j] ?? null;
            if ($type === NodeType::Text) {
                if (!$this->compareText($e, $read, $j, $offset)) {
                    // A text cut short by a node of another type is that node's deviation, which the repair rounds
                    // judge (C2-W-088), as when the node stands first.
                    if ($this->cutByOtherNode($e, $read, $j, $offset)) {
                        return false;
                    }
                    if ($a === null || $a->type() === NodeType::Text || $a->type() === NodeType::SmartPunctuation) {
                        $w->lose($path . '/' . $i, 'text', 'value');
                    }

                    return false;
                }

                continue;
            }
            // C2-W-090: text that joins the sign behind it takes a backslash in the repair rounds.
            if ($type === NodeType::SmartPunctuation && ($offset > 0 || $a instanceof Text) && $this->besideJoiningText($expected, $i)) {
                return false;
            }
            // A node behind part of a read text stands inside that text.
            if (!$this->compareNode($e, $type, $offset > 0 ? null : $a, $path . '/' . $i, $w)) {
                // A literal run can consume two adjacent smart nodes. Report both missing nodes.
                $following = $expected[$i + 1] ?? null;
                if (
                    $type === NodeType::SmartPunctuation && $following !== null
                    && $this->read->kind($following) === NodeType::SmartPunctuation
                    && $a !== null && $a->type() === NodeType::Text
                ) {
                    $w->lose($path . '/' . ($i + 1), 'smart_punctuation', null);
                }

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
     * Whether the text before the sign at `i`, or the text between its run of signs and the next sign, can join the two.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $i
     */
    private function besideJoiningText(array $nodes, int $i): bool
    {
        $before = $nodes[$i - 1] ?? null;
        if ($before instanceof Text && preg_match('/[-=<]\z/', $before->value) === 1) {
            return true;
        }
        while (($nodes[$i] ?? null) instanceof SmartPunctuation) {
            $i++;
        }
        $behind = $nodes[$i] ?? null;

        return $behind instanceof Text && ($nodes[$i + 1] ?? null) instanceof SmartPunctuation
            && preg_match('/^[-=<]+\z/', $behind->value) === 1;
    }

    /**
     * Returns false where the lists cannot be compared further.
     *
     * @param \MarkupCarve\Carve\Ast\Node $e
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param \MarkupCarve\Carve\Ast\Node|null $a
     * @param string $at The path of `e`.
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return bool
     */
    private function compareNode(AstNode $e, ?NodeType $type, ?AstNode $a, string $at, State $w): bool
    {
        // C2-A-068: a bare line break reads as a hard break only inside its hard-break container.
        if ($a !== null && $type === NodeType::HardBreak && $a->type() === NodeType::SoftBreak) {
            return true;
        }
        if ($a === null || $type === null || $a->type() !== $type) {
            // The leaf is read without the definitions of its document, so only a run can be judged here.
            if ($type === NodeType::SmartPunctuation) {
                $w->lose($at, $type->value, null);
            }

            return false;
        }
        $field = $type === NodeType::SmartPunctuation ? $this->differingField($e, $a) : null;
        if ($field !== null) {
            $w->lose($at, $type->value, $field);
        }
        // The children of an inline extension come from its registry, which the read-back does not apply.
        $children = $this->read->children($e);
        $readChildren = $this->nodesOnly($this->read->children($a));
        if ($children === null || $readChildren === null || $type === NodeType::InlineExtension) {
            return true;
        }

        return $this->compareList(array_values($children), $readChildren, $at . '/children', $at, $type->value, $w);
    }

    /**
     * Text reads back as the next characters of the read text, which may hold several text nodes of the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Node $e
     * @param array<\MarkupCarve\Carve\Ast\Node> $read
     * @param int $j The read node, moved past the text when it is used up.
     * @param int $offset The bytes of that node already matched.
     *
     * @return bool
     */
    private function compareText(AstNode $e, array $read, int &$j, int &$offset): bool
    {
        $value = $this->read->value($e);
        if ($value === '') {
            return true;
        }
        $a = $read[$j] ?? null;
        $readValue = $a instanceof Text ? $a->value : null;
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
     * @param \MarkupCarve\Carve\Ast\Node $e
     * @param array<\MarkupCarve\Carve\Ast\Node> $read
     * @param int $j
     * @param int $offset
     *
     * @return bool
     */
    private function cutByOtherNode(AstNode $e, array $read, int $j, int $offset): bool
    {
        $a = $read[$j] ?? null;
        $after = $read[$j + 1] ?? null;
        $value = $this->read->value($e);
        $readValue = $a instanceof Text ? $a->value : null;
        if ($readValue === null || $after === null || $after->type() === NodeType::Text || $after->type() === NodeType::SmartPunctuation) {
            return false;
        }
        $rest = substr($readValue, $offset);

        return strlen($rest) < strlen($value) && str_starts_with($value, $rest);
    }

    /**
     * The first field, in the order of the node, in which the two differ. Positions are no content (C2-A-188).
     *
     * @param \MarkupCarve\Carve\Ast\Node $e
     * @param \MarkupCarve\Carve\Ast\Node $read
     *
     * @return string|null
     */
    private function differingField(AstNode $e, AstNode $read): ?string
    {
        $input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
        $e = $input->fields($e);
        $a = $input->fields($read);
        foreach ($e as $name => $value) {
            if ($name !== 'type' && $name !== 'pos' && (!array_key_exists($name, $a) || $a[$name] !== $value)) {
                return (string)$name;
            }
        }
        foreach (array_keys($a) as $name) {
            if ($name !== 'pos' && !array_key_exists($name, $e)) {
                return (string)$name;
            }
        }

        return null;
    }
}
