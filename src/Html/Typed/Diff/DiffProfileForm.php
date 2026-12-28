<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Html\Typed\TypedDegrade;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Html\Typed\TypedRenderLosses;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * C2-H-219, C2-H-165: a tree in the form its profile writes it, so a diff compares what the render writes: a degraded
 * block is its paragraphs, a degraded inline node its text. A task item keeps the name read from its authored blocks.
 *
 * @internal
 */
final class DiffProfileForm
{
    private TypedDegrade $degrade;

    private TypedDiffView $view;

    private ChildListRewriter $rewriter;

    private NodeWalker $walker;

    /**
     * The rebuilt notes, by the object id of the authored one.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\InlineFootnote>
     */
    private array $notes = [];

    /**
     * Whether the walk is in a list of inline nodes, below an inline node, and below a link that writes its anchor.
     */
    private bool $inline = false;

    private bool $nested = false;

    private bool $linked = false;

    /**
     * Whether an inline node was found whose loss counts for `strictLosses` (C2-H-204).
     */
    private bool $lost = false;

    public function __construct(private readonly TypedHtmlRenderer $renderer)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffView $view
     * @param bool $strict C2-H-130: a loss under `strictLosses` throws, as `render()` of the after tree does.
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function of(TypedDiffView $view, bool $strict): Document
    {
        $doc = $view->document;
        if ($this->renderer->o->profile === RenderProfile::Full) {
            return $doc;
        }
        $out = $this->renderer->renderLogged($doc, $view->includes, resolution: $view->resolution)
            ?? throw new UnsupportedNode();
        if ($strict && (new TypedRenderLosses($this->renderer->o, []))->fail($out->losses)) {
            throw new CarveRenderError();
        }
        $degrade = $this->renderer->degrade;
        if ($degrade === null) {
            return $doc;
        }
        $this->degrade = $degrade;
        $this->view = $view;
        $this->walker = new NodeWalker($doc);
        // edit() enters each node of a list itself, since the state it reads depends on the node around the list.
        $this->rewriter = new ChildListRewriter($this->edit(...), enter: static fn (Node $node): bool => $node instanceof Caption);
        $degrade->readAgain();
        $form = $this->rewriter->document($doc);
        $view->resolution->replaceNotes($this->notes);
        if ($this->lost && $this->renderer->o->strictLosses) {
            throw new CarveRenderError();
        }

        return $form;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edit(array $nodes, ChildSlot $slot): array
    {
        $inline = $this->inline || $slot === ChildSlot::Title || $slot === ChildSlot::Short;
        $written = $inline ? $this->degrade->withoutComments($nodes, $this->nested) : $nodes;
        if ($written !== $nodes) {
            $this->lose(DiagnosticCode::ProfileConstructDegraded);
        }
        $out = [];
        foreach ($written as $node) {
            $parts = $inline ? $this->inlineParts($node) : $this->blockParts($node);
            if ($parts === null) {
                $out[] = $this->isUnwritten($node) ? $node : $this->below($node);
            } else {
                array_push($out, ...$parts);
            }
        }

        return $out;
    }

    /**
     * Whether `$node` writes nothing at its place, whose source a template quotes as it stands.
     */
    private function isUnwritten(Node $node): bool
    {
        return $node instanceof SnippetDefinition || $node instanceof LinkReferenceDefinition || $node instanceof AbbreviationDef
            || $node instanceof CitationDefinition || ($node instanceof Footnote && !$this->degrade->writesNotes());
    }

    /**
     * The paragraphs of a degraded block; null for one the profile writes.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function blockParts(Node $node): ?array
    {
        return $node instanceof BlockContent && $this->degrade->degrades($node) ? $this->degrade->nodes($node) : null;
    }

    private function lose(DiagnosticCode $code): void
    {
        $this->lost = $this->lost || !isset($this->renderer->o->allowLosses[$code->value]);
    }

    /**
     * What stands for an inline node the profile writes as text; null for one it writes as itself.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function inlineParts(Node $node): ?array
    {
        if (!$node instanceof InlineContent || $node instanceof Text || $node instanceof Comment) {
            return null;
        }
        $refused = !$this->linked && ($node instanceof Link || $node instanceof Autolink) && $this->degrade->refuses($node);
        if (!$refused && $this->degrade->admits($node)) {
            return null;
        }
        $this->lose($refused ? DiagnosticCode::DestinationDenied : DiagnosticCode::ProfileConstructDegraded);
        $parts = [];
        $text = '';
        foreach ($refused ? [$node] : $this->leaves($node) as $leaf) {
            if (!$leaf instanceof FootnoteRef) {
                $text .= $this->degrade->textOf($leaf);

                continue;
            }
            // A reference in the text writes its mark, which is compared on its own.
            if ($text !== '') {
                $parts[] = new Text($text);
                $text = '';
            }
            $parts[] = new FootnoteRef($leaf->key, $leaf->namespace);
        }
        if ($text !== '') {
            $parts[] = new Text($text);
        }

        return $parts;
    }

    /**
     * The nodes whose texts make the text of `$node`: the node itself, or those around the footnote references in it.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function leaves(Node&InlineContent $node): array
    {
        if ($node instanceof FootnoteRef || ($node instanceof InlineExtension && $node->fallback !== null)) {
            return [$node];
        }
        $out = [];
        $references = false;
        foreach ($this->walker->children($node) as $child) {
            if (!$child instanceof InlineContent) {
                return [$node];
            }
            $below = $this->leaves($child);
            $references = $references || $below !== [$child] || $child instanceof FootnoteRef;
            array_push($out, ...$below);
        }

        return $references ? $out : [$node];
    }

    /**
     * The node with the lists below it in the form the profile writes; a rebuilt node keeps what it resolved to.
     */
    private function below(Node $node): Node
    {
        [$inline, $nested, $linked] = [$this->inline, $this->nested, $this->linked];
        if (!$node instanceof IncludeNode) {
            $this->nested = $node instanceof InlineContent;
            $this->inline = $this->nested || $node instanceof Paragraph || $node instanceof Heading
                || $node instanceof CellParagraph || $node instanceof DefinitionTerm || $node instanceof Line;
        }
        $this->linked = $linked || ($node instanceof Link && !$this->degrade->isUnresolved($node));
        $kept = $this->rewriter->rewrite($this->withoutRole($node));
        [$this->inline, $this->nested, $this->linked] = [$inline, $nested, $linked];
        if ($kept === $node) {
            return $node;
        }
        $this->view->resolution->standIn($kept, $node);
        if ($kept instanceof Footnote || $kept instanceof InlineFootnote) {
            $this->notes[spl_object_id($node)] = $kept;
        }
        $label = $node instanceof ListItem ? $this->renderer->taskLabels->written($node) : null;
        if ($label !== null && $kept instanceof ListItem) {
            $this->renderer->taskLabels->give($kept, $label);
        }

        return $kept;
    }

    /**
     * A lone image the profile writes as text is no image paragraph.
     */
    private function withoutRole(Node $node): Node
    {
        if (!$node instanceof Paragraph || $node->role === null || $node->caption !== null) {
            return $node;
        }
        foreach ($node->children as $child) {
            if (($child instanceof Image || $child instanceof Math) && !$this->degrade->admits($child)) {
                return $node->withRole(null);
            }
        }

        return $node;
    }
}
