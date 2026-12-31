<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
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
     * The first footnote definition of each key among the document's blocks.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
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

    /**
     * Whether the document holds an expanded include.
     */
    public bool $includes = false;

    /**
     * Whether the document holds a numbered caption.
     */
    public bool $numbered = false;

    /**
     * The block extensions with named slots, such as the rows of a list table.
     *
     * @var array<\MarkupCarve\Carve\Ast\Node\BlockExtension>
     */
    public array $slotted = [];

    /**
     * Whether the walk ends at the first snippet use, which the caller expands first.
     */
    public bool $stopAtSnippetUse = true;

    public function __construct(private TypedMarkdownRun $run, private TypedMarkdownLeaves $leaves)
    {
    }

    public function document(Document $doc, int $headingShift): void
    {
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->leaves->linkDefs[$child->key] ??= $child;
            } elseif ($child instanceof Footnote) {
                $this->definitions[$child->key] ??= $child;
            } elseif ($child instanceof AbbreviationDef) {
                $this->leaves->abbreviationDefs[$child->key] ??= $child;
            }
        }
        $walker = new NodeWalker($doc);
        /** @var array<array{0: object, 1: bool}> $pending */
        $pending = [];
        foreach (array_reverse($doc->children) as $child) {
            $pending[] = [$child, false];
        }
        // On the first pass a snippet use ends the walk: the export walks the expanded document instead.
        while ($pending !== [] && !($this->stopAtSnippetUse && $this->snippetUses)) {
            [$node, $inNote] = array_pop($pending);
            if ($node instanceof Heading) {
                $this->heading($node, $inNote, $headingShift);
            } else {
                $this->visit($node);
            }
            $note = $inNote || $node instanceof Footnote;
            foreach (array_reverse($this->kids($node, $walker)) as $child) {
                $pending[] = [$child, $note];
            }
        }
    }

    /**
     * The nodes the walk visits below a node: a kind only a supplied tree holds (a section, ruby, a citation) through its
     * schema slots, as Exporter::eachNode() visits every node a field holds.
     *
     * @return array<object>
     */
    private function kids(object $node, NodeWalker $walker): array
    {
        try {
            return $this->childrenOf($node)[1];
        } catch (UnsupportedNode $unknown) {
            return $this->extensionKids($node, $walker) ?? ($node instanceof Node ? $walker->children($node) : throw $unknown);
        }
    }

    /**
     * The nodes below an extension, which TypedChildren does not know, in the order Exporter::eachNode() walks them:
     * the caption of a list table, its children, then its fallback; null for any other kind. No other slot is walked.
     *
     * @return array<object>|null
     */
    private function extensionKids(object $node, NodeWalker $walker): ?array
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
        $this->run->nodes->extensions = true;
        if ($node instanceof BlockExtension && $node->slots !== null) {
            $this->slotted[] = $node;
            $this->includes = $this->includes || $this->holdsInclude($node, $walker);
        }
        // Markdown::mayAutolink(): an inline extension's fallback is no child of the walk.
        $this->run->autolinkCandidates = $this->run->autolinkCandidates || $node instanceof InlineExtension;

        $caption = $node instanceof BlockExtension ? (new TypedListTableTitle())->caption($node) : [];

        return [...$caption, ...$node->children, ...$node->fallback ?? []];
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
        } elseif ($node instanceof CaptionNumber) {
            $this->numbered = true;
        } elseif ($node instanceof IncludeNode) {
            $this->includes = $this->includes || $node->children !== null;
        } elseif (!$this->run->autolinkCandidates && $node instanceof InlineContent) {
            $value = $this->run->nodes->candidateText($node);
            $this->run->autolinkCandidates = $value !== null && MarkdownAutolinks::isCandidate($value);
        }
    }

    /**
     * Markdown::orderedFootnoteSection(): the written definitions in the order their nodes take in the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param array<int, string> $definitions
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownListTable $listTables
     */
    public function ordered(Document $doc, array $definitions, TypedMarkdownListTable $listTables): string
    {
        $out = '';
        $walker = new NodeWalker($doc);
        $pending = array_reverse($doc->children);
        while ($pending !== []) {
            $node = array_pop($pending);
            $id = spl_object_id($node);
            $out .= $definitions[$id] ?? $this->run->inlineNotes[$id]['definition'] ?? '';
            foreach (array_reverse($this->writtenKids($node, $walker, $listTables)) as $child) {
                $pending[] = $child;
            }
        }

        return $out;
    }

    /**
     * The metadata blocks in the note definitions that are not written, such as a repeated one. A snippet can refer to
     * a note inside one of those, so each note decides for itself.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param array<\MarkupCarve\Carve\Ast\Node\Footnote> $written
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownListTable $listTables
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\Frontmatter>
     */
    public function unwrittenMetadata(Document $doc, array $written, TypedMarkdownListTable $listTables): array
    {
        $ids = [];
        foreach ($written as $note) {
            $ids[spl_object_id($note)] = true;
        }
        $found = [];
        $walker = new NodeWalker($doc);
        /** @var array<array{0: object, 1: bool}> $pending */
        $pending = [[$doc, false]];
        while ($pending !== []) {
            [$node, $lost] = array_pop($pending);
            if ($node instanceof Footnote) {
                $lost = !isset($ids[spl_object_id($node)]);
            } elseif ($lost && $node instanceof Frontmatter) {
                $found[] = $node;
            }
            foreach (array_reverse($this->writtenKids($node, $walker, $listTables)) as $child) {
                $pending[] = [$child, $lost];
            }
        }

        return $found;
    }

    /**
     * The keys of the footnotes that a node refers to.
     *
     * @return array<string>
     */
    public function noteKeys(Document $doc, object $root, TypedMarkdownListTable $listTables): array
    {
        $keys = [];
        $walker = new NodeWalker($doc);
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof FootnoteRef) {
                $keys[] = $node->key;
            }
            array_push($pending, ...$this->writtenKids($node, $walker, $listTables));
        }

        return $keys;
    }

    /**
     * The nodes below a node. Those of a list table are in its slots: the nodes of its fallback are other objects.
     *
     * @return array<object>
     */
    private function writtenKids(object $node, NodeWalker $walker, TypedMarkdownListTable $listTables): array
    {
        return $node instanceof BlockExtension && $listTables->rows($node) !== null
            ? $listTables->slots($node) : $this->kids($node, $walker);
    }

    /**
     * Whether the named slots of an extension, such as the rows of a list table, hold an expanded include.
     */
    private function holdsInclude(BlockExtension $node, NodeWalker $walker): bool
    {
        $pending = array_merge(...array_values($node->slots->items ?? []));
        while ($pending !== []) {
            $child = array_pop($pending);
            if ($child instanceof IncludeNode && $child->children !== null) {
                return true;
            }
            if (!$child instanceof Text) {
                array_push($pending, ...$walker->children($child));
            }
        }

        return false;
    }
}
