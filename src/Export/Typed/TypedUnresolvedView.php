<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * Whether a parse left a view of an extension node without results that an export reads: it resolves the view that the
 * node's renderer writes, or the fallback where none is registered (C2-X-032).
 *
 * @internal
 */
final readonly class TypedUnresolvedView
{
    public function in(Document $doc): bool
    {
        if ($doc->extensions === null) {
            return false;
        }
        $walker = new NodeWalker($doc);
        $pending = [[$doc, false]];
        while ($pending !== []) {
            [$node, $inside] = array_pop($pending);
            if ($inside && $this->unresolved($node)) {
                return true;
            }
            $inside = $inside || $node instanceof BlockExtension || $node instanceof InlineExtension;
            foreach ($walker->children($node) as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return false;
    }

    private function unresolved(Node $node): bool
    {
        return match (true) {
            $node instanceof SnippetUse => true,
            $node instanceof Heading => $node->generatedId === null && $node->attrs?->id === null,
            $node instanceof FootnoteRef, $node instanceof InlineFootnote, $node instanceof Math => $node->number === null,
            $node instanceof CaptionNumber => $node->n === null,
            $node instanceof Link, $node instanceof Xref => $node->href === null,
            $node instanceof Image => $node->src === null,
            $node instanceof Abbreviation => $node->expansion === null,
            default => false,
        };
    }
}
