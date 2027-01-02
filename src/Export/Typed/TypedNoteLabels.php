<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\Typed\TypedChildren;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * C2-N-098: the labels of the notes in an export, whose notes share one name space over all included files.
 *
 * @internal
 */
final class TypedNoteLabels
{
    use TypedChildren;

    /**
     * The definitions the export writes, in source order.
     *
     * @var array<\MarkupCarve\Carve\Ast\Node\Footnote>
     */
    public array $definitions = [];

    /**
     * The definitions in the order they take their labels: the referenced ones by first reference, then the others.
     *
     * @var array<\MarkupCarve\Carve\Ast\Node\Footnote>
     */
    public array $ordered = [];

    /**
     * The object ids of the definitions that the walk or a reference reached; an include in a duplicate definition holds
     * others.
     *
     * @var array<int, true>
     */
    private array $written = [];

    /**
     * The object ids of the definitions that a reference reaches.
     *
     * @var array<int, true>
     */
    public array $referenced = [];

    /**
     * The label by the object id of the definition.
     *
     * @var array<int, string>
     */
    private array $labels = [];

    /**
     * The definition by the object id of the reference.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $targets = [];

    /**
     * The file of each written definition, by its object id.
     *
     * @var array<int, \MarkupCarve\Carve\Export\Typed\TypedNoteFile>
     */
    private array $files = [];

    /**
     * The file of each expanded include, by its object id.
     *
     * @var array<int, \MarkupCarve\Carve\Export\Typed\TypedNoteFile>
     */
    private array $included = [];

    /**
     * The notes in the order of their first reference (C2-H-087), whose content follows the body.
     *
     * @var array<int, array{0: \MarkupCarve\Carve\Ast\Node, 1: \MarkupCarve\Carve\Export\Typed\TypedNoteFile}>
     */
    private array $queue = [];

    private int $queueAt = 0;

    /**
     * The object ids of the notes that were queued.
     *
     * @var array<int, true>
     */
    private array $queued = [];

    /**
     * Whether an exporter writes a node that the walk met, so the references there are unknown before it runs.
     */
    public bool $exported = false;

    private TypedNoteFile $top;

    private NodeWalker $walker;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownNodes $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownListTable|null $listTables Null for an export that writes the
     *   fallback of a list table.
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles The file of each reference in a snippet copy
     *   (C2-N-092).
     * @param bool $pageOrder Reads the references as Markdown writes them: the caption of a list table behind its rows,
     *   and none in a long description.
     * @param \MarkupCarve\Carve\Export\Typed\TypedExporters|null $exporters Set to fill `$exported`.
     */
    public function __construct(
        private Document $doc,
        private TypedMarkdownNodes $nodes,
        private ?TypedMarkdownListTable $listTables,
        private ?TypedCopyFiles $copyFiles,
        private bool $pageOrder = false,
        private ?TypedExporters $exporters = null,
    ) {
        $this->walker = new NodeWalker($doc);
        $this->top = $this->file($doc->children, null);
        if ($copyFiles !== null) {
            $this->includedFiles();
        }
        $this->walk($doc->children, $this->top);
        $this->walkQueue();
        $order = [];
        foreach ($this->targets as $definition) {
            $order[spl_object_id($definition)] = $definition;
        }
        $this->referenced = array_fill_keys(array_keys($order), true);
        // The references in a note that nothing uses reach their notes too, but use none. An include in it adds definitions.
        for ($at = 0; isset($this->definitions[$at]); $at++) {
            $definition = $this->definitions[$at];
            $this->queue($definition, $this->files[spl_object_id($definition)]);
            $this->walkQueue();
        }
        $this->definitions = $this->inDocumentOrder();
        foreach ($this->definitions as $definition) {
            $order[spl_object_id($definition)] ??= $definition;
        }
        $this->ordered = array_values($order);
        $this->label($order);
    }

    /**
     * The label of a definition or of a reference, null for a reference that finds no note.
     */
    public function of(Footnote|FootnoteRef $node): ?string
    {
        $definition = $node instanceof Footnote ? $node : $this->targets[spl_object_id($node)] ?? null;

        return $definition === null ? null : $this->labels[spl_object_id($definition)] ?? null;
    }

    /**
     * @param array<object> $children
     * @param \MarkupCarve\Carve\Export\Typed\TypedNoteFile|null $outer
     */
    private function file(array $children, ?TypedNoteFile $outer): TypedNoteFile
    {
        $file = new TypedNoteFile($outer);
        foreach ($children as $child) {
            if ($child instanceof Footnote && !isset($file->notes[$child->key])) {
                $file->notes[$child->key] = $child;
                $this->files[spl_object_id($child)] = $file;
            }
        }

        return $file;
    }

    /**
     * C2-N-092: a snippet copy may stand before the include of its definition, so the files are read first.
     */
    private function includedFiles(): void
    {
        $pending = [[$this->doc->children, $this->top]];
        while ($pending !== []) {
            [$nodes, $file] = array_pop($pending);
            foreach ($nodes as $node) {
                if ($node instanceof IncludeNode && $node->children !== null) {
                    $this->included[spl_object_id($node)] = $this->file($node->children, $file);
                    $pending[] = [$node->children, $this->included[spl_object_id($node)]];
                } elseif ($node instanceof Node && !$node instanceof InlineContent) {
                    $pending[] = [$this->written($node), $file];
                }
            }
        }
    }

    private function queue(Node $note, TypedNoteFile $file): void
    {
        if (!isset($this->queued[spl_object_id($note)])) {
            $this->queued[spl_object_id($note)] = true;
            $this->queue[] = [$note, $file];
        }
    }

    private function walkQueue(): void
    {
        // The walk adds the notes that it meets.
        while (isset($this->queue[$this->queueAt])) {
            [$note, $file] = $this->queue[$this->queueAt++];
            $this->walk($this->written($note), $file);
        }
    }

    /**
     * The definitions as they stand in the document; the walk meets those inside a note after the body.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private function inDocumentOrder(): array
    {
        $found = [];
        $pending = array_reverse($this->doc->children);
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node || $node instanceof InlineContent) {
                continue;
            }
            if ($node instanceof Footnote && isset($this->written[spl_object_id($node)])) {
                $found[] = $node;
            }
            $below = $node instanceof IncludeNode && $node->children !== null ? $node->children : $this->written($node);
            array_push($pending, ...array_reverse($below));
        }

        return $found;
    }

    /**
     * Visits the nodes and those below them in source order.
     *
     * @param array<object> $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedNoteFile $file
     */
    private function walk(array $nodes, TypedNoteFile $file): void
    {
        $pending = [];
        $this->push($pending, $nodes, $file);
        while ($pending !== []) {
            [$node, $file] = array_pop($pending);
            if ($node instanceof Text || !$node instanceof Node) {
                continue;
            }
            if ($node instanceof Footnote) {
                if (isset($this->files[spl_object_id($node)])) {
                    $this->definitions[] = $node;
                    $this->written[spl_object_id($node)] = true;
                }
            } elseif ($node instanceof FootnoteRef) {
                $this->reach($node, $file);
            } elseif ($node instanceof InlineFootnote) {
                $this->queue($node, $file);
            } else {
                if ($node instanceof IncludeNode && $node->children !== null) {
                    $file = $this->included[spl_object_id($node)] ??= $this->file($node->children, $file);
                }
                $this->exported = $this->exported || $this->isExported($node);
                $this->push($pending, $this->written($node), $file);
            }
        }
    }

    private function isExported(Node $node): bool
    {
        return ($node instanceof BlockExtension || $node instanceof InlineExtension) && $this->exporters?->has($node) === true;
    }

    /**
     * @param array<array{0: object, 1: \MarkupCarve\Carve\Export\Typed\TypedNoteFile}> $pending
     * @param array<object> $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedNoteFile $file
     */
    private function push(array &$pending, array $nodes, TypedNoteFile $file): void
    {
        foreach (array_reverse($nodes) as $node) {
            $pending[] = [$node, $file];
        }
    }

    /**
     * The metadata blocks in the definitions that are not written, such as a repeated one. A snippet can refer to a note
     * inside one of those, so each definition decides for itself.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\Frontmatter>
     */
    public function unwrittenMetadata(Document $doc): array
    {
        $ids = [];
        foreach ($this->definitions as $note) {
            $ids[spl_object_id($note)] = true;
        }
        $found = [];
        /** @var array<array{0: \MarkupCarve\Carve\Ast\Node, 1: bool}> $pending */
        $pending = [[$doc, false]];
        while ($pending !== []) {
            [$node, $lost] = array_pop($pending);
            if ($node instanceof Footnote) {
                $lost = !isset($ids[spl_object_id($node)]);
            } elseif ($lost && $node instanceof Frontmatter) {
                $found[] = $node;
            }
            foreach (array_reverse($this->written($node)) as $child) {
                if ($child instanceof Node) {
                    $pending[] = [$child, $lost];
                }
            }
        }

        return $found;
    }

    /**
     * The nodes below a node that the export writes, in source order; the caption of a list table comes first
     * (C2-H-087), unless `$pageOrder` is set.
     *
     * @return array<object>
     */
    public function written(Node $node): array
    {
        if ($node instanceof SnippetDefinition || $this->isHidden($node)) {
            return [];
        }
        if ($node instanceof InlineExtension) {
            return $this->nodes->extensionContent($node);
        }
        if ($node instanceof LeafExtension) {
            return $node->children;
        }
        if ($this->pageOrder && $node instanceof Div && $this->listTables?->rows($node) !== null) {
            return [...$node->children, ...$node->title ?? []];
        }
        if ($node instanceof BlockExtension) {
            if ($this->listTables?->rows($node) !== null) {
                if ($this->pageOrder) {
                    return $this->listTables->slots($node);
                }

                return [...(new TypedListTableTitle())->caption($node), ...$node->slots->items['rows'] ?? []];
            }

            return [...(new TypedListTableTitle())->caption($node), ...$node->fallback !== [] ? $node->fallback : $node->children];
        }
        try {
            return $this->childrenOf($node)[1];
        } catch (UnsupportedNode) {
            return $this->walker->children($node);
        }
    }

    /**
     * Whether the walk skips what is below a node; Markdown writes no long description.
     */
    private function isHidden(Node $node): bool
    {
        return $this->pageOrder && $node instanceof Image;
    }

    private function reach(FootnoteRef $node, TypedNoteFile $file): void
    {
        $origin = $this->copyFiles?->fileOf($node);
        if ($origin !== null) {
            $file = $origin instanceof IncludeNode ? $this->included[spl_object_id($origin)] ?? $file : $this->top;
        }
        $definition = $file->note($node->key);
        if ($definition === null) {
            return;
        }
        $this->targets[spl_object_id($node)] = $definition;
        $this->written[spl_object_id($definition)] = true;
        $this->queue($definition, $this->files[spl_object_id($definition)]);
    }

    /**
     * The first note keeps its label; a later one takes the first of `-2`, `-3`, ... that no note has, written or
     * generated.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Footnote> $order The definitions by their object ids.
     */
    private function label(array $order): void
    {
        $taken = [];
        foreach ($order as $definition) {
            $taken[$definition->key] = true;
        }
        $counts = [];
        foreach ($order as $id => $definition) {
            $label = $definition->key;
            $count = $counts[$definition->key] ?? 0;
            if ($count > 0) {
                do {
                    $count++;
                    $label = $definition->key . '-' . $count;
                } while (isset($taken[$label]));
                $taken[$label] = true;
            }
            $counts[$definition->key] = max($count, 1);
            $this->labels[$id] = $label;
        }
    }
}
