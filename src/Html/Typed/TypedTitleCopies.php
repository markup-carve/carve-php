<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Extension\Toc;
use MarkupCarve\Carve\Extension\View\HeadingTitles;
use MarkupCarve\Carve\Extension\View\ViewEdit;
use WeakMap;
use function array_key_last;
use function count;
use function strlen;

/**
 * C2-N-053, C2-N-054: a title that a table of contents or a numbered cross-reference copied is read in the file of its
 * heading, wherever the copy stands.
 *
 * @internal
 */
final class TypedTitleCopies
{
    /**
     * The headings of each id, in document order.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\Node\Heading>>
     */
    private array $headings = [];

    /**
     * Each link that holds a copy, with the heading's id and its place among the headings of that id.
     *
     * @var list<array{\MarkupCarve\Carve\Ast\Node\Link, string, int}>
     */
    private array $copies = [];

    /**
     * The references of each heading that has a copy, by its object id.
     *
     * @var array<int, array<string, non-empty-list<\MarkupCarve\Carve\Ast\Node>>>
     */
    private array $references = [];

    private NodeWalker $walker;

    private ViewEdit $edit;

    /**
     * Gives each reference in a copied title the scope of the reference it was copied from.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param \WeakMap<object, \MarkupCarve\Carve\Html\Typed\TypedViewScope> $scopes The scope of each node in an included file.
     */
    public function scope(Document $view, WeakMap $scopes): void
    {
        // Without an include every reference is read in the document.
        if (count($scopes) === 0) {
            return;
        }
        $this->walker = new NodeWalker($view);
        $this->edit = new ViewEdit();
        foreach ($this->walker->walk() as $node) {
            $this->visit($node);
        }
        foreach ($this->copies as [$link, $id, $at]) {
            $originals = $this->originals($id, $at);
            foreach ($originals === [] ? [] : $this->referencesIn($link) as $key => $found) {
                foreach ($found as $i => $copy) {
                    $original = $originals[$key][$i] ?? $originals[$key][0] ?? null;
                    if ($original !== null && isset($scopes[$original])) {
                        $scopes[$copy] = $scopes[$original];
                    } elseif ($original !== null) {
                        unset($scopes[$copy]);
                    }
                }
            }
        }
    }

    /**
     * @return array<string, non-empty-list<\MarkupCarve\Carve\Ast\Node>> The references of the heading a title was copied from.
     */
    private function originals(string $id, int $at): array
    {
        $headings = $this->headings[$id] ?? [];
        $heading = $headings[$at] ?? $headings[0] ?? null;

        return $heading === null ? [] : $this->references[spl_object_id($heading)] ??= $this->referencesIn($heading);
    }

    private function visit(Node $node): void
    {
        if ($node instanceof Heading) {
            $id = $this->edit->headingId($node);
            if ($id !== null) {
                $this->headings[$id][] = $node;
            }
        } elseif ($node instanceof Link && $node->data !== null) {
            foreach ($this->edit->dataStrings($node) as $value) {
                if (str_starts_with($value, HeadingTitles::COPY)) {
                    $this->copies[] = [$node, substr($value, strlen(HeadingTitles::COPY)), 0];
                }
            }
        } elseif ($node instanceof BlockExtension && ($node->name === Toc::TOC || $node->name === Toc::PLACEMENT)) {
            $lists = $node->slots->items['list'] ?? [];
            // The generated list closes the fallback, behind the authored title and body.
            $last = $lists === [] || ($node->fallback ?? []) === [] ? null : $node->fallback[array_key_last($node->fallback)];
            foreach ([$lists[0] ?? null, $last] as $list) {
                $seen = [];
                $this->entries($list, $seen);
            }
        }
    }

    /**
     * @param object|null $list
     * @param array<string, int> $seen How many entries of each id the list held so far.
     */
    private function entries(?object $list, array &$seen): void
    {
        foreach ($list instanceof ListNode ? $list->children : [] as $item) {
            foreach ($item instanceof ListItem ? $item->children : [] as $block) {
                $link = $block instanceof Paragraph ? $block->children[0] ?? null : null;
                if ($link instanceof Link && $link->href !== null) {
                    $id = substr($link->href, 1);
                    $this->copies[] = [$link, $id, $seen[$id] ?? 0];
                    $seen[$id] = ($seen[$id] ?? 0) + 1;
                }
                $this->entries($block, $seen);
            }
        }
    }

    /**
     * The references below a node by kind and key, in document order. A copied title holds no note.
     *
     * @return array<string, non-empty-list<\MarkupCarve\Carve\Ast\Node>>
     */
    private function referencesIn(Node $holder): array
    {
        $found = [];
        $stack = [$holder];
        while ($stack !== []) {
            $node = array_pop($stack);
            $isReference = $node instanceof Link || $node instanceof Image || $node instanceof Abbreviation;
            if ($isReference && $node->key !== null) {
                $found[$node::class . ' ' . $node->key][] = $node;
            }
            if (!$node instanceof InlineFootnote) {
                array_push($stack, ...array_reverse($this->walker->children($node)));
            }
        }

        return $found;
    }
}
