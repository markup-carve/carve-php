<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * Field reads of `NodeRead` for the writer's inline and text.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadInline
{
    /**
     * A string field, empty where the node has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    public function str(?Node $node, string $field): string
    {
        $value = $node->{$field} ?? null;

        return is_string($value) ? $value : ($value instanceof BackedEnum ? (string)$value->value : '');
    }

    public function isLineComment(Node $node): bool
    {
        return $node instanceof Comment && $node->form === CommentForm::Line;
    }

    /**
     * Whether the children of a node of `$kind` are inline nodes (carve-js `isInlineParent`).
     */
    public function holdsInlines(?NodeType $kind): bool
    {
        return match ($kind) {
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition, NodeType::Emphasis, NodeType::Strong, NodeType::Underline, NodeType::Strike,
            NodeType::Highlight, NodeType::Superscript, NodeType::Subscript, NodeType::Insert, NodeType::Delete,
            NodeType::Span, NodeType::Link, NodeType::InlineFootnote, NodeType::InlineExtension, NodeType::LeafExtension,
            NodeType::SmallCaps => true,
            default => false,
        };
    }

    /**
     * Whether the node is a text with its value and no other field.
     */
    public function bareText(?Node $node): bool
    {
        return $node instanceof Text && $node->attrs === null && $node->data === null && $node->pos === null
            && $node->segments === null && $node->metadata === null && $node->dir === null && $node->lang === null;
    }

    /**
     * The inline spelling `:name[body]` an inline extension was read from, null where it was not read inline.
     */
    public function inlineSourceText(?Node $node): ?string
    {
        $source = $node instanceof InlineExtension ? $node->source : null;

        return $source !== null ? ':' . $source->name . Atom::OPEN . $source->body . Atom::CLOSE : null;
    }

    /**
     * Whether the node is the core reading of an extension source, whose body is written as it stands (`CoreSources`).
     */
    public function isCoreSource(?Node $node): bool
    {
        return $node instanceof InlineExtension && $node->source !== null
            && !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR);
    }

    /**
     * C2-W-070: the kinds in the supplied node that a core reading stands for, null for any other node.
     *
     * @return list<string>|null
     */
    public function suppliedKinds(?Node $node): ?array
    {
        return $node instanceof InlineExtension && $node->version !== null && $this->isCoreSource($node)
            ? explode(' ', $node->version) : null;
    }

    /**
     * Whether the extension has the form `:name[...]`. A qualified one without a source record is written as its fallback.
     */
    public function spellsExtension(InlineExtension $node): bool
    {
        return $node->source !== null || !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR);
    }

    /**
     * The content that is written for an extension without a source.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public function writtenFallback(InlineExtension $node): array
    {
        return $this->nodes($node, 'fallback') ?? $this->childList($node);
    }

    /**
     * Whether what follows the node still meets the text before it: a braced comment, or a node the writer spells
     * nothing for.
     */
    public function standsBetween(InlineContent|Node|null $node): bool
    {
        if ($node instanceof Comment) {
            return $node->form->value === Position::COMMENT_FORM;
        }
        if (!$node instanceof InlineExtension || $this->spellsExtension($node)) {
            return $this->writesNothing($node instanceof Node ? $node : null);
        }
        foreach ($node->fallback ?? [] as $item) {
            if (!$this->standsBetween($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every node is an empty text or ruby, or small caps, a pair or a written fallback around nothing else.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function holdNothing(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $isEmpty = match (true) {
                $node instanceof Text => $node->value === '',
                $node instanceof InlineExtension => !$this->spellsExtension($node) && $this->holdNothing($this->writtenFallback($node)),
                $node instanceof Ruby => $node->pairs === [],
                default => ($node instanceof SmallCaps || $this->isPair($node)) && $this->holdNothing($this->childList($node)),
            };
            if (!$isEmpty) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-116, C2-W-117: whether the node is a pair without content. Its two delimiters alone are text, so it is left out
     * with its attributes.
     */
    public function isOmittedPair(Node $node): bool
    {
        return $this->isPair($node) && $this->holdNothing($this->childList($node));
    }

    private function isPair(Node $node): bool
    {
        $kind = $node->type()->value;

        return isset(Marks::BARE[$kind]) || isset(Marks::BRACED_ONLY[$kind]);
    }

    /**
     * Whether the writer spells nothing for the node: an empty text, a pair without content, or a collapsed or shortcut
     * reference without content. A full reference keeps its label, and an attribute block stands without that reference.
     */
    public function writesNothing(?Node $node): bool
    {
        if ($node === null) {
            return false;
        }
        if ($this->isOmittedPair($node)) {
            return true;
        }
        if ($this->childList($node) !== [] || BraceBlock::of($node) !== '') {
            return false;
        }
        if ($node instanceof Link) {
            return in_array($node->refForm, [RefForm::Collapsed, RefForm::Shortcut], true);
        }

        return $node instanceof Text && $node->value === '';
    }

    /**
     * Whether a string of the node's attributes holds `$mark`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param string $mark
     */
    public function attrsHold(?Node $node, string $mark): bool
    {
        $attrs = $node->attrs ?? null;
        if (!$attrs instanceof Attributes) {
            return false;
        }
        $strings = [$attrs->id ?? '', ...$attrs->classes ?? []];
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $strings[] = $key;
            $strings[] = $value;
        }

        return str_contains(implode("\0", $strings), $mark);
    }

    /**
     * Whether one of the strings of a node, at any depth, holds `$mark`; an enum case holds its schema value. Value
     * objects of a readonly node are left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     * @param string|null $skip A field of `$node` itself left out.
     */
    public function textHolds(Node $node, string $mark, ?string $skip = null): bool
    {
        // A text's strings are its value, id and lang, and the schema value of its dir; its other fields are objects.
        if ($node instanceof Text && ($skip === null || $skip === 'children')) {
            return str_contains($node->value, $mark) || str_contains($node->lang ?? '', $mark)
                || str_contains($node->id ?? '', $mark) || str_contains($node->dir->value ?? '', $mark);
        }
        foreach ((array)$node as $key => $value) {
            if ($key === $skip || $value === null) {
                continue;
            }
            if (
                is_string($value) ? str_contains($value, $mark)
                : ($value instanceof Node ? $this->textHolds($value, $mark)
                : (is_array($value) ? $this->valuesHold($value, $mark) : str_contains($this->stringOf($value) ?? '', $mark)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one of the values, at any depth, holds `$mark`, as `textHolds()` reads the fields of a node.
     *
     * @param array<DecodedValue> $list
     * @param string $mark
     */
    public function valuesHold(array $list, string $mark): bool
    {
        foreach ($list as $item) {
            if (
                is_string($item) ? str_contains($item, $mark)
                : ($item instanceof Node ? $this->textHolds($item, $mark)
                : (is_array($item) ? $this->valuesHold($item, $mark) : str_contains($this->stringOf($item) ?? '', $mark)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a break stands in `$nodes`, at any depth.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function holdsBreak(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof SoftBreak || $node instanceof HardBreak) {
                return true;
            }
            foreach ($node instanceof Ruby ? $node->pairs : [] as $pair) {
                if ($this->holdsBreak($this->nodes($pair, 'base') ?? []) || $this->holdsBreak($this->nodes($pair, 'annotation') ?? [])) {
                    return true;
                }
            }
            if ($this->holdsBreak($this->childList($node))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The path of the hard break at the end of `$nodes`, which reads back, also of the small caps there, which are written as their
     * content (C2-A-175).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path The path of the list.
     */
    public function endBreak(array $nodes, string $path): ?string
    {
        $last = array_pop($nodes);
        while ($last instanceof SoftBreak || ($last instanceof Text && $last->value === '')) {
            $last = array_pop($nodes);
        }
        if ($last instanceof SmallCaps) {
            return $this->endBreak($this->childList($last), $path . '/' . count($nodes) . '/children');
        }

        return $last instanceof HardBreak ? $path . '/' . count($nodes) : null;
    }

    /**
     * Whether `$node` is a break with more than one of its text fields. The writer names the first one where it drops it.
     */
    public function isBreakWithFields(Node $node): bool
    {
        return ($node instanceof HardBreak || $node instanceof SoftBreak)
            && (int)($node->attrs !== null) + (int)($node->lang !== null) + (int)($node->dir !== null) > 1;
    }
}
