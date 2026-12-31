<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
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
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * C2-N-094: what the copy of a definition costs the snippet budgets, at least what the engine charges.
 *
 * @internal
 */
final class TypedSnippetCost
{
    public function __construct(private readonly TypedPlainText $plain)
    {
    }

    /**
     * C2-N-094: the node count and the bytes of the copy of a definition's content, at least what the engine counts:
     * each node, its kind and its strings.
     *
     * @param \MarkupCarve\Carve\Ast\Node\SnippetDefinition $def
     * @param \Closure(): bool $retitles Whether a heading holds a use, so a reference copy resolves against other ids.
     *   Not kept: it holds the TypedSnippets that holds this object, a cycle that would keep the document.
     *
     * @return array{0: int, 1: int}
     */
    public function of(SnippetDefinition $def, Closure $retitles): array
    {
        $count = 0;
        $bytes = 0;
        $pending = $def->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            $count++;
            $bytes += strlen($node->type()->value) + $this->strings($node, $retitles) + $this->common($node);
            array_push($pending, ...$this->plain->children($node));
        }

        return [$count, $bytes];
    }

    /**
     * The string fields of a node a copy may hold.
     *
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     * @param \Closure(): bool $retitles
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function strings(InlineContent $node, Closure $retitles): int
    {
        if ($node instanceof Link) {
            // C2-N-092: a copy of a reference use drops its target and resolves again, against the expanded headings
            // too, which differ from the parse's where a heading holds a use: the engine path's.
            if ($node->key !== null && $retitles()) {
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
