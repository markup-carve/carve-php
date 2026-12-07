<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Export\MarkdownAutolinks;
use MarkupCarve\Carve\Html\Typed\TypedChildren;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * One walk of a readonly document before the Markdown export writes it (Markdown::collectKeys()): the footnote and
 * reference keys, the link definitions, whether any text could open an autolink. A kind the walk does not know (a
 * snippet) sends the document to the engine path.
 *
 * @internal
 */
final class TypedMarkdownScan
{
    use TypedChildren;

    /**
     * The first footnote definition of each key among the document's blocks and its expanded includes.
     *
     * @var array<\MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    public array $definitions = [];

    /**
     * C2-H-209: the first heading, in the order of the walk, that `headingShift` raises above level 6.
     */
    public ?Heading $aboveSix = null;

    /**
     * Whether a footnote holds a heading, whose GFM slug follows those of the body.
     */
    public bool $headingInNote = false;

    /**
     * Whether the document holds a snippet use outside the definitions, which the export expands first.
     */
    public bool $snippetUses = false;

    public function __construct(private TypedMarkdownRun $run, private TypedMarkdownLeaves $leaves)
    {
    }

    public function document(Document $doc, int $headingShift): void
    {
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->leaves->linkDefs[$child->key] ??= $child;
            } elseif ($child instanceof AbbreviationDef) {
                $this->leaves->abbreviationDefs[$child->key] ??= $child;
            }
        }
        $this->collectDefinitions($doc->children, []);
        /** @var array<array{0: object, 1: bool}> $pending */
        $pending = [];
        foreach (array_reverse($doc->children) as $child) {
            $pending[] = [$child, false];
        }
        // A snippet use ends the walk: the export walks the expanded document instead.
        while ($pending !== [] && !$this->snippetUses) {
            [$node, $inNote] = array_pop($pending);
            if ($node instanceof Heading) {
                $this->heading($node, $inNote, $headingShift);
            } else {
                $this->visit($node);
            }
            $note = $inNote || $node instanceof Footnote;
            try {
                $kids = $this->childrenOf($node)[1];
            } catch (UnsupportedNode $unknown) {
                $kids = $this->extensionKids($node) ?? throw $unknown;
            }
            foreach (array_reverse($kids) as $child) {
                $pending[] = [$child, $note];
            }
        }
    }

    /**
     * The nodes below an extension, which TypedChildren does not know, in the order the engine walks them: its
     * children, then its fallback; null for any other kind. Slots, which the export does not write, take the engine
     * path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array<object>|null
     */
    private function extensionKids(object $node): ?array
    {
        if ($node instanceof SnippetUse || $node instanceof SnippetDefinition) {
            // A definition writes nothing; its uses are expanded before the export reads the document.
            $this->snippetUses = $this->snippetUses || $node instanceof SnippetUse;

            return [];
        }
        if ($node instanceof LeafExtension) {
            $this->run->nodes->extensions = true;

            return $node->children;
        }
        if (!$node instanceof InlineExtension && !$node instanceof BlockExtension) {
            return null;
        }
        // The export writes no slot but the rows and caption of a list table, which hold nodes of its fallback.
        if ($node->slots !== null && !($node instanceof BlockExtension && TypedMarkdownListTable::isExtension($node))) {
            throw new UnsupportedNode();
        }
        $this->run->nodes->extensions = true;
        // Markdown::mayAutolink(): an inline extension's fallback is no child of the walk.
        $this->run->autolinkCandidates = $this->run->autolinkCandidates || $node instanceof InlineExtension;

        return [...$node->children, ...$node->fallback ?? []];
    }

    private function heading(Heading $node, bool $inNote, int $headingShift): void
    {
        $this->headingInNote = $this->headingInNote || $inNote;
        if ($headingShift > 0 && $node->level + $headingShift > 6) {
            $this->aboveSix ??= $node;
        }
    }

    private function visit(object $node): void
    {
        if ($node instanceof Footnote) {
            $this->leaves->footnotes[$node->key] = true;
            $this->run->reservedNoteKeys[$node->key] = true;
        } elseif ($node instanceof FootnoteRef) {
            $this->run->reservedNoteKeys[$node->key] = true;
        } elseif (($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null)) {
            if ($node->key !== null) {
                $this->leaves->referenced[$node->key] = true;
            }
        } elseif (!$this->run->autolinkCandidates && $node instanceof InlineContent) {
            $value = $this->run->nodes->candidateText($node);
            $this->run->autolinkCandidates = $value !== null && MarkdownAutolinks::isCandidate($value);
        }
    }

    /**
     * Exporter::footnoteDefinitions().
     *
     * @param array<object> $children
     * @param array<string, true> $keys
     *
     * @return array<string, true>
     */
    private function collectDefinitions(array $children, array $keys): array
    {
        foreach ($children as $child) {
            if ($child instanceof IncludeNode) {
                $keys = $this->collectDefinitions($child->children ?? [], $keys);
            } elseif ($child instanceof Footnote && !isset($keys[$child->key])) {
                $keys[$child->key] = true;
                $this->definitions[] = $child;
            }
        }

        return $keys;
    }

    /**
     * Markdown::orderedFootnoteSection(): the written definitions in the order their nodes take in the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param array<int, string> $definitions
     */
    public function ordered(Document $doc, array $definitions): string
    {
        $out = '';
        $pending = array_reverse($doc->children);
        while ($pending !== []) {
            $node = array_pop($pending);
            $id = spl_object_id($node);
            $out .= $definitions[$id] ?? $this->run->inlineNotes[$id]['definition'] ?? '';
            try {
                $kids = $this->childrenOf($node)[1];
            } catch (UnsupportedNode $unknown) {
                $kids = $this->extensionKids($node) ?? throw $unknown;
            }
            foreach (array_reverse($kids) as $child) {
                $pending[] = $child;
            }
        }

        return $out;
    }
}
