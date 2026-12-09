<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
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
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * C2-N-094: what the copy of a definition costs the snippet budgets, at least what the engine charges.
 *
 * @internal
 */
final class TypedSnippetCost
{
    /**
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $plain
     * @param \Closure(): bool $retitles Whether a heading holds a use, so a reference copy resolves against other ids.
     */
    public function __construct(private readonly TypedPlainText $plain, private readonly Closure $retitles)
    {
    }

    /**
     * C2-N-094: the node count and the bytes of the copy of a definition's content, at least what the engine counts:
     * each node, its kind and its strings.
     *
     * @return array{0: int, 1: int}
     */
    public function of(SnippetDefinition $def): array
    {
        $count = 0;
        $bytes = 0;
        $pending = $def->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            $count++;
            $bytes += strlen($node->type()->value) + $this->strings($node) + $this->common($node);
            array_push($pending, ...$this->plain->children($node));
        }

        return [$count, $bytes];
    }

    /**
     * The string fields of a node a copy may hold.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function strings(InlineContent $node): int
    {
        if ($node instanceof Link) {
            // C2-N-092: a copy of a reference use drops its target and resolves again, against the expanded headings
            // too, which differ from the parse's where a heading holds a use: the engine path's.
            if ($node->key !== null && ($this->retitles)()) {
                throw new UnsupportedNode();
            }
            $target = $node->key === null ? strlen($node->href ?? '') + strlen($node->tooltip ?? '') : strlen($node->key);

            return $target + strlen($node->targetKind->value ?? '') + strlen($node->namespace ?? '') + strlen($node->refForm->value ?? '');
        }

        return match (true) {
            $node instanceof Text, $node instanceof Code => strlen($node->value),
            $node instanceof Math => strlen($node->value) + strlen($node->numberPrefix ?? ''),
            $node instanceof SmartPunctuation => strlen($node->kind->value) + strlen($node->source) + strlen($node->glyph),
            default => $this->namedStrings($node),
        };
    }

    /**
     * The string fields of the kinds that name or point somewhere; the kinds without strings count none.
     */
    private function namedStrings(InlineContent $node): int
    {
        return match (true) {
            $node instanceof Autolink => strlen($node->href) + strlen($node->text ?? ''),
            $node instanceof Abbreviation => strlen($node->key) + strlen($node->namespace) + strlen($node->expansion ?? ''),
            $node instanceof Mention => strlen($node->target) + strlen($node->kind) + strlen($node->label ?? ''),
            $node instanceof Tag, $node instanceof Symbol => strlen($node->name),
            $node instanceof SnippetUse => strlen($node->name) + strlen($node->mode->value),
            default => 0,
        };
    }

    /**
     * The attributes, the language and the direction of a node a copy may hold; annotation data takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function common(InlineContent $node): int
    {
        if ($node instanceof SnippetUse) {
            return $node->data === null ? 0 : throw new UnsupportedNode();
        }
        if (
            !$node instanceof Text && !$node instanceof Code && !$node instanceof Math && !$node instanceof SmartPunctuation
            && !$node instanceof Link && !$node instanceof Autolink && !$node instanceof Abbreviation
            && !$node instanceof Mention && !$node instanceof Tag && !$node instanceof Symbol && !$node instanceof SoftBreak
            && !$node instanceof HardBreak && !$node instanceof NonBreakingSpace && !$node instanceof Emphasis
            && !$node instanceof Strong && !$node instanceof Delete && !$node instanceof Insert && !$node instanceof Highlight
            && !$node instanceof Strike && !$node instanceof Subscript && !$node instanceof Superscript
            && !$node instanceof Underline && !$node instanceof Span && !$node instanceof SmallCaps
        ) {
            throw new UnsupportedNode();
        }
        if ($node->data !== null || $node->metadata !== null) {
            throw new UnsupportedNode();
        }

        return $this->attrsBytes($node->attrs) + strlen($node->lang ?? '') + strlen($node->dir->value ?? '');
    }

    public function attrsBytes(?Attributes $attrs): int
    {
        $bytes = strlen($attrs->id ?? '');
        foreach ($attrs->classes ?? [] as $class) {
            $bytes += strlen($class);
        }
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $bytes += strlen($key) + strlen($value);
        }

        return $bytes;
    }
}
