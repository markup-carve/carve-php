<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use WeakMap;

/**
 * The tree `flatten` writes: each expanded include replaced by the blocks it expanded to. A definition or a later
 * metadata block that an include brought into a container stands at the top level, directly after the outermost block
 * that holds the include (C2-T-047, C2-A-049, C2-A-052).
 *
 * @internal
 */
final class IncludeSplice
{
    private ChildListRewriter $rewriter;

    /**
     * @var bool Whether the next list is the one of the document.
     */
    private bool $top = true;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node> What left the containers of the top-level block at hand, in the order of the expanded tree.
     */
    private array $lifted = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true> The nodes whose lists are done, which the rewriter does not enter.
     */
    private WeakMap $done;

    /**
     * @param array<string, string> $sources The text of each included file, by id.
     */
    public function __construct(private array $sources)
    {
        $this->done = new WeakMap();
    }

    public function document(Document $doc): Document
    {
        $this->top = true;
        $this->lifted = [];
        $order = [];
        foreach ($doc->extensions ?? [] as $extension) {
            $order[$extension->name] = $extension->slots;
        }
        $this->rewriter = new ChildListRewriter($this->edited(...), slotOrder: $order, enter: $this->isOpen(...));

        return $this->rewriter->document($doc);
    }

    private function isOpen(Node $node): bool
    {
        return !isset($this->done[$node]);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edited(array $nodes): array
    {
        $spliced = $this->spliced($nodes);
        if ($this->top) {
            $this->top = false;

            return $this->topLevel($spliced);
        }
        $out = [];
        foreach ($spliced as $node) {
            if ($this->standsAtTopOnly($node)) {
                $this->lifted[] = $node;
            } else {
                $out[] = $this->entered($node);
            }
        }

        return $out;
    }

    /**
     * A lifted footnote can hold an include of its own, so it is a top-level block like the one it left.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function topLevel(array $nodes): array
    {
        $out = [];
        $pending = array_reverse($nodes);
        while (($node = array_pop($pending)) !== null) {
            $out[] = $this->entered($node);
            foreach (array_reverse($this->takeLifted()) as $lifted) {
                $pending[] = $lifted;
            }
        }

        return $out;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function takeLifted(): array
    {
        $lifted = $this->lifted;
        $this->lifted = [];

        return $lifted;
    }

    /**
     * The node with its lists done here and not by the rewriter, which edits a whole list before it enters the first
     * node of it and so would lift in another order.
     */
    private function entered(Node $node): Node
    {
        $node = $this->filled($this->rewriter->rewrite($node));
        $this->done[$node] = true;

        return $node;
    }

    /**
     * The source of an item, a description or a note spells an empty body as a comment (C2-W-057), also where an include
     * left nothing in it, as when that held only definitions.
     */
    private function filled(Node $node): Node
    {
        if ($node instanceof ListItem || $node instanceof DefinitionDescription) {
            return $node->children === [] ? $node->withChildren([new Comment(CommentForm::Line, '')]) : $node;
        }
        if ($node instanceof Footnote && $node->children === []) {
            return $node->withChildren([new Paragraph([new Comment(CommentForm::Braced, '')])]);
        }

        return $node;
    }

    private function standsAtTopOnly(Node $node): bool
    {
        return $node instanceof Footnote || $node instanceof LinkReferenceDefinition || $node instanceof AbbreviationDef
            || $node instanceof SnippetDefinition || $node instanceof CitationDefinition || $node instanceof Frontmatter;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function spliced(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!$node instanceof IncludeNode) {
                $out[] = $node;

                continue;
            }
            foreach ($this->spliced($this->children($node)) as $k => $expanded) {
                if ($k !== 0 || !$this->leadingMetadata($expanded)) {
                    $out[] = $expanded;
                }
            }
        }

        return $out;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function children(IncludeNode $node): array
    {
        $out = [];
        foreach ($node->children ?? [] as $child) {
            if ($child instanceof Node) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * C2-T-047: only the leading metadata block of the included file goes; later metadata blocks stay.
     */
    private function leadingMetadata(Node $node): bool
    {
        if (!$node instanceof Frontmatter) {
            return false;
        }
        $bom = str_starts_with($this->sources[$node->pos->file ?? ''] ?? '', "\u{FEFF}") ? 3 : 0;

        return $node->pos?->startOffset === $bom;
    }
}
