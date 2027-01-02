<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use BackedEnum;
use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\View\CopiedClaim;
use MarkupCarve\Carve\Extension\View\CoreFallback;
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

    private bool $core = false;

    /**
     * Whether the walk copies a slot. A slot keeps its parse state: only the active view of a node resolves (C2-X-032).
     */
    private bool $inSlot = false;

    private ?CoreFallback $coreFallback = null;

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
     * @param array<int, \MarkupCarve\Carve\Ast\Node\IncludeNode> $includes The includes around the definition being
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

    public function isInFallback(): bool
    {
        return $this->core;
    }

    /**
     * C2-X-022: a fallback holds no extension node, so each one `$walk` copies becomes its core content.
     *
     * @template T of object
     *
     * @param \Closure(): array<int, T> $walk
     *
     * @return array<int, T>
     */
    public function inFallback(Closure $walk): array
    {
        $outer = $this->core;
        $this->core = true;
        try {
            return $walk();
        } finally {
            $this->core = $outer;
        }
    }

    /**
     * The copies of `$nodes` as they stand in the slot the copy is placed in.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function inlines(array $nodes): array
    {
        $out = [];
        $lowered = null;
        foreach ($nodes as $node) {
            $before = [$this->count, $this->bytes];
            $copy = $this->inline($node);
            if ($this->core && $copy instanceof InlineExtension) {
                $lowered ??= $node;
                $this->coreFallback ??= $this->refs->coreFallback();
                array_push($out, ...$this->standingFor($this->coreFallback->ofCopy($copy, $this->readClaim($copy, $before)), $node));
            } else {
                $out[] = $copy;
            }
        }

        return $lowered === null || $this->coreFallback === null
            ? $out : $this->standingFor($this->coreFallback->visible($out), $lowered);
    }

    /**
     * The copied content of a claim that only its source record holds, or null for any other node (C2-N-092). The copy
     * costs the span and this content, not the claimed node (C2-N-094).
     *
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param array{int, int} $before The count and the bytes before the node was copied.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function readClaim(InlineExtension $node, array $before): ?array
    {
        $read = (new CopiedClaim())->read($node, $this->refs->scope());

        if ($read === null) {
            return null;
        }
        $this->count = $before[0] + 1;
        $this->bytes = $before[1] + strlen(NodeType::Span->value) + strlen('ext-' . ($node->source->name ?? ''))
            + $this->attrsBytes($node->attrs) + strlen($node->lang ?? '') + strlen($node->dir->value ?? '');

        return $this->inlines($read);
    }

    /**
     * The core content of a copied extension node, each new node in it standing for the authored one.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $core
     * @param \MarkupCarve\Carve\Ast\InlineContent $authored
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function standingFor(array $core, InlineContent $authored): array
    {
        foreach ($core as $node) {
            if ($this->standIns->of($node) === $node) {
                $this->standIns->set($node, $authored);
            }
        }

        return $core;
    }

    public function inline(InlineContent $node): InlineContent
    {
        if ($node instanceof Text && $node->attrs === null) {
            return $this->text($node);
        }
        $this->count++;
        $this->bytes += strlen($node->type()->value) + $this->strings($node);
        if ($node instanceof SnippetUse) {
            $copy = $node->withPos(null);
            $this->origins?->copiedUse($copy, $node);
            $this->standIns->set($copy, $node);

            return $copy;
        }
        $copy = $this->placed($this->withChildren($node));
        $copy = $this->inSlot ? $copy : $this->refs->resolved($copy);
        $this->standIns->set($copy, $node);
        if ($copy instanceof Link || $copy instanceof Image || $copy instanceof Abbreviation || $copy instanceof FootnoteRef) {
            $this->files?->set($copy, $this->refs->includes[0] ?? null);
        }

        return $copy;
    }

    /**
     * `inline()` for most of the nodes, a text without attributes.
     */
    private function text(Text $node): Text
    {
        $this->count++;
        $this->bytes += strlen(NodeType::Text->value) + strlen($node->value) + strlen($node->lang ?? '')
            + strlen($node->dir->value ?? '') + strlen($node->id ?? '');
        $copy = $node->pos === null ? clone $node : $node->withPos(null);
        $this->standIns->set($copy, $node);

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
            $copy = $node->withChildren($this->inlines($node->children));

            return $copy instanceof InlineExtension ? $this->withClaim($copy) : $copy;
        }

        return $node;
    }

    /**
     * A claimed node with its slots and fallback copied.
     */
    private function withClaim(InlineExtension $node): InlineExtension
    {
        if ($node->slots !== null) {
            $outer = $this->inSlot;
            $this->inSlot = true;
            $node = $node->withSlots(new NodeSlots(array_map($this->slot(...), $node->slots->items)));
            $this->inSlot = $outer;
        }
        if ($node->fallback !== null) {
            $node = $node->withFallback($this->inlines($node->fallback));
        }
        $source = $node->source;
        if ($source !== null) {
            $this->bytes += strlen($source->form->value) + strlen($source->name) + strlen($source->body)
                + strlen($source->title ?? '') + strlen($source->groupLabel ?? '');
        }

        return $node;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function slot(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            array_push($out, ...$node instanceof InlineContent ? $this->inlines([$node]) : [$node]);
        }

        return array_values(array_filter($out, static fn (object $node): bool => $node instanceof Node));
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

        return $pair->withBase($this->inlines($pair->base))
            ->withAnnotation($this->inlines($pair->annotation))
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

    /**
     * Expander::rendersAsOne(): an element that takes the carriers itself, a link only where no note mark moves out
     * behind it.
     */
    public function rendersAsOne(InlineContent $node): bool
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Underline || $node instanceof Strike
            || $node instanceof Highlight || $node instanceof Superscript || $node instanceof Subscript
            || $node instanceof Insert || $node instanceof Delete || $node instanceof Span || $node instanceof Code
        ) {
            return true;
        }
        if (!$node instanceof Link) {
            return false;
        }
        foreach ((new NodeWalker($node))->walk() as $kid) {
            if ($kid instanceof FootnoteRef || $kid instanceof InlineFootnote || $kid instanceof SnippetUse) {
                return false;
            }
        }

        return true;
    }
}
