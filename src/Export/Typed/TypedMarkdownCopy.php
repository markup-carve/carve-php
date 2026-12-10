<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use BackedEnum;
use LogicException;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\Ruby;
use MarkupCarve\Carve\Ast\Generated\RubyPair;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigins;

/**
 * Expander::copy() for the content of a snippet definition: each node new, with no position and no authored id, its
 * result fields resolved again where the copy stands; the node count and the string bytes of the copy (C2-N-092,
 * C2-N-094).
 *
 * @internal
 */
final class TypedMarkdownCopy
{
    public int $count = 0;

    public int $bytes = 0;

    /**
     * Set for a render view, which names the authored use behind each copied use.
     */
    public ?TypedViewOrigins $origins = null;

    /**
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs $refs
     * @param \MarkupCarve\Carve\Export\Typed\TypedStandIns $standIns Each copy and the
     *   definition node it was copied from.
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $files The file of each copied reference (C2-N-092).
     */
    public function __construct(
        private TypedMarkdownCopyRefs $refs,
        private TypedStandIns $standIns,
        private ?TypedCopyFiles $files = null,
    ) {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Generated\IncludeNode> $includes The includes around the definition being
     *   copied, innermost first.
     */
    public function scope(array $includes): void
    {
        $this->refs->includes = $includes;
    }

    public function reset(): void
    {
        $this->count = 0;
        $this->bytes = 0;
    }

    public function inline(InlineContent $node): InlineContent
    {
        $this->count++;
        $this->bytes += strlen($node->type()->value) + $this->strings($node);
        if ($node instanceof SnippetUse) {
            $copy = $node->withPos(null);
            $this->origins?->copiedUse($copy, $node);
            $this->standIns->set($copy, $node);

            return $copy;
        }
        $copy = $this->refs->resolved($this->placed($this->withChildren($node)));
        $this->standIns->set($copy, $node);
        if ($copy instanceof Link || $copy instanceof Image || $copy instanceof Abbreviation || $copy instanceof FootnoteRef) {
            $this->files?->set($copy, $this->refs->includes[0] ?? null);
        }

        return $copy;
    }

    public function attrsBytes(?Attributes $attrs): int
    {
        $bytes = 0;
        foreach ($attrs->classes ?? [] as $class) {
            $bytes += strlen($class);
        }
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $bytes += strlen($key) + strlen($value);
        }

        return $bytes;
    }

    /**
     * The string fields the engine counts: each one but the result fields a copy drops.
     */
    private function strings(InlineContent|RubyPair $node): int
    {
        $type = $node->type()->value;
        $results = Tables::AST_RESULTS[$type] ?? [];
        $reference = ($node instanceof Link || $node instanceof Image) && $node->key !== null;
        $bytes = 0;
        foreach (get_object_vars($node) as $field => $value) {
            // The engine stores an enum field (a use's mode, a punctuation kind) as its string.
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }
            if (!is_string($value)) {
                continue;
            }
            $drops = $results[$field] ?? null;
            if ($drops !== null && ($drops !== 'reference use' || $reference)) {
                continue;
            }
            $bytes += strlen($value);
        }

        return $bytes;
    }

    private function withChildren(InlineContent $node): InlineContent
    {
        if ($node instanceof Ruby) {
            return $node->withPairs(array_map($this->pair(...), $node->pairs));
        }
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline || $node instanceof Span || $node instanceof SmallCaps
            || $node instanceof Link || $node instanceof InlineFootnote || $node instanceof InlineExtension
        ) {
            $children = [];
            foreach ($node->children as $child) {
                $children[] = $this->inline($child);
            }

            return $node->withChildren($children);
        }

        return $node;
    }

    /**
     * A supplied ruby's pair, copied and counted as the engine copies every node a field holds.
     */
    private function pair(RubyPair $pair): RubyPair
    {
        $this->count++;
        $this->bytes += strlen($pair->type()->value) + $this->strings($pair);
        $attrs = $pair->attrs;
        if ($attrs !== null && $attrs->id !== null) {
            $attrs = ($attrs->classes ?? []) === [] && ($attrs->keyValues ?? []) === [] ? null : $attrs->withId(null);
        }
        $this->bytes += $this->attrsBytes($attrs);

        return $pair->withBase(array_map($this->inline(...), $pair->base))
            ->withAnnotation(array_map($this->inline(...), $pair->annotation))
            ->withAttrs($attrs)
            ->withPos(null);
    }

    /**
     * The node with no position and no authored id; attributes left with nothing are dropped.
     *
     * @throws \LogicException
     */
    private function placed(InlineContent $node): InlineContent
    {
        if (
            !$node instanceof Abbreviation && !$node instanceof Autolink && !$node instanceof CaptionNumber
            && !$node instanceof CitationGroup && !$node instanceof Code && !$node instanceof Comment
            && !$node instanceof CriticComment && !$node instanceof Delete && !$node instanceof Emphasis
            && !$node instanceof FootnoteRef && !$node instanceof HardBreak && !$node instanceof Highlight
            && !$node instanceof Image && !$node instanceof InlineExtension && !$node instanceof InlineFootnote
            && !$node instanceof Insert && !$node instanceof Link && !$node instanceof LiteralInline && !$node instanceof Math
            && !$node instanceof Mention && !$node instanceof NonBreakingSpace && !$node instanceof RawInline
            && !$node instanceof Ruby && !$node instanceof SmallCaps && !$node instanceof SmartPunctuation
            && !$node instanceof SoftBreak && !$node instanceof Span && !$node instanceof Strike && !$node instanceof Strong
            && !$node instanceof Subscript && !$node instanceof Superscript && !$node instanceof Symbol
            && !$node instanceof Tag && !$node instanceof Text && !$node instanceof Underline && !$node instanceof Xref
        ) {
            throw new LogicException('Not an inline kind: ' . $node->type()->value);
        }
        $attrs = $node->attrs;
        if ($attrs !== null && $attrs->id !== null) {
            $attrs = ($attrs->classes ?? []) === [] && ($attrs->keyValues ?? []) === [] ? null : $attrs->withId(null);
            $node = $node->withAttrs($attrs);
        }
        $this->bytes += $this->attrsBytes($attrs);

        return $node->withPos(null);
    }
}
