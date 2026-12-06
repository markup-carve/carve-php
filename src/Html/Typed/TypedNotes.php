<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * The notes of a readonly document in number order and the ids of their marks, as RenderState computes them
 * (C2-H-087, C2-H-088, C2-H-202): the marks of the body first, then those inside each note in number order, every
 * generated id clear of the ids the document already takes.
 *
 * @internal
 */
final class TypedNotes
{
    use TypedChildren;

    /**
     * Notes by number: a footnote definition, or the inline footnote itself.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Generated\Footnote|\MarkupCarve\Carve\Ast\Generated\InlineFootnote>
     */
    public array $notes = [];

    /**
     * @var array<int, string>
     */
    public array $noteIds = [];

    /**
     * The ids of the marks of each note, in the order they were given.
     *
     * @var array<int, array<string>>
     */
    public array $backlinks = [];

    /**
     * @var array<int, string>
     */
    private array $refIds = [];

    /**
     * Generated title ids of titled admonitions their author did not name, by node.
     *
     * @var array<int, string>
     */
    private array $titleIds = [];

    private int $admonitions = 0;

    /**
     * Authored ids and heading ids.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * The first definition of each key among the document's blocks (C2-B-085).
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private array $definitions = [];

    public function __construct(Document $doc)
    {
        foreach ($doc->children as $child) {
            if ($child instanceof Footnote) {
                $this->definitions[$child->key] ??= $child;
            }
        }
        $this->scan($doc->children, true);
        ksort($this->notes);
        // C2-H-156: the admonition ids come first, the body before the footnote bodies in number order.
        foreach ($doc->children as $child) {
            if (!$child instanceof Footnote) {
                $this->titles([$child]);
            }
        }
        foreach ($this->notes as $note) {
            if ($note instanceof Footnote) {
                $this->titles([$note]);
            }
        }
        foreach ($doc->children as $child) {
            if (!$child instanceof Footnote) {
                $this->assign([$child]);
            }
        }
        foreach ($this->notes as $note) {
            $this->assign($note->children);
        }
    }

    public function refId(FootnoteRef|InlineFootnote $mark): ?string
    {
        return $this->refIds[spl_object_id($mark)] ?? null;
    }

    public function titleId(Admonition $admonition): ?string
    {
        return $this->titleIds[spl_object_id($admonition)] ?? null;
    }

    /**
     * Whether the author labeled an admonition, which then takes no generated title id (C2-H-155).
     */
    private function namedByAuthor(?Attributes $attrs): bool
    {
        foreach ($attrs->keyValues ?? [] as [$key]) {
            $lower = strtolower($key);
            if ($lower === 'aria-label' || $lower === 'aria-labelledby') {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives each titled admonition its author did not name an `adm-N` id, in document order.
     *
     * @param array<object> $nodes
     */
    private function titles(array $nodes): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->childrenOf($node);
            if ($node instanceof Admonition && $node->title !== null && !$this->namedByAuthor($attrs)) {
                $base = 'adm-' . ++$this->admonitions;
                $id = $base;
                for ($n = 2; isset($this->taken[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $this->taken[$id] = true;
                $this->titleIds[spl_object_id($node)] = $id;
            }
            $this->titles($children);
        }
    }

    /**
     * Takes the authored and heading ids, and collects the note of every mark, in or out of the body.
     *
     * @param array<object> $nodes
     * @param bool $top The document's own blocks, the only place a definition can stand.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function scan(array $nodes, bool $top = false): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->childrenOf($node);
            $id = $node instanceof Heading ? $attrs->id ?? $node->generatedId : $attrs?->id;
            if ($id !== null) {
                $this->taken[$id] = true;
            }
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $this->noteOf($node);
            } elseif ($node instanceof Footnote && !$top) {
                throw new UnsupportedNode();
            } elseif ($node instanceof Table) {
                $this->scan($node->columns);
            }
            $this->scan($children);
        }
    }

    private function noteOf(FootnoteRef|InlineFootnote $mark): void
    {
        if ($mark->number === null) {
            return;
        }
        $note = $mark instanceof InlineFootnote ? $mark : $this->definitions[$mark->key] ?? null;
        if ($note !== null) {
            $this->notes[$mark->number] ??= $note;
        }
    }

    /**
     * Gives the marks of `$nodes` their ids in document order; an inline footnote's own marks wait for its number.
     *
     * @param array<object> $nodes
     */
    private function assign(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $this->mark($node);
                if ($node instanceof InlineFootnote) {
                    continue;
                }
            }
            $this->assign($this->childrenOf($node)[1]);
        }
    }

    /**
     * C2-H-202: a new note takes its id before its first mark.
     */
    private function mark(FootnoteRef|InlineFootnote $mark): void
    {
        $number = $mark->number;
        if ($number === null || !isset($this->notes[$number])) {
            return;
        }
        $this->noteIds[$number] ??= $this->unique('fn' . $number);
        $k = count($this->backlinks[$number] ?? []) + 1;
        $id = $mark->attrs->id ?? $this->unique('fnref' . $number . ($k > 1 ? '-' . $k : ''));
        $this->refIds[spl_object_id($mark)] = $id;
        $this->backlinks[$number][] = $id;
    }

    private function unique(string $base): string
    {
        $id = $base;
        $next = $this->suffix[$base] ?? 2;
        while (isset($this->taken[$id])) {
            $id = $base . '-' . $next++;
        }
        $this->suffix[$base] = $next;
        $this->taken[$id] = true;

        return $id;
    }
}
