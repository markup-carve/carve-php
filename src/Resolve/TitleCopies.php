<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\Toc;
use MarkupCarve\Carve\Extension\View\HeadingTitles;
use MarkupCarve\Carve\Node;
use function array_key_last;
use function is_array;
use function is_string;
use function strlen;

/**
 * C2-N-053, C2-N-054 on engine nodes, as {@see \MarkupCarve\Carve\Html\Typed\TypedTitleCopies} on readonly ones: a
 * title that a table of contents or a numbered cross-reference copied is read in the file of its heading.
 *
 * @internal
 */
final class TitleCopies
{
    /**
     * The headings of each id, in document order.
     *
     * @var array<string, list<\MarkupCarve\Carve\Node>>
     */
    private array $headings = [];

    /**
     * Each link that holds a copy, with the heading's id and its place among the headings of that id.
     *
     * @var list<array{\MarkupCarve\Carve\Node, string, int}>
     */
    private array $copies = [];

    /**
     * The references of each heading that has a copy, by its object id.
     *
     * @var array<int, array<string, non-empty-list<int>>>
     */
    private array $references = [];

    /**
     * Gives each reference in a copied title the scope of the reference it was copied from.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param array<int, int> $scopes The scope of each node, by its object id.
     */
    public function scope(Node $doc, array &$scopes): void
    {
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            $this->visit($node);
            array_push($stack, ...array_reverse(Walk::allKids($node)));
        }
        foreach ($this->copies as [$link, $id, $at]) {
            $originals = $this->originals($id, $at);
            foreach ($originals === [] ? [] : $this->referencesIn($link) as $key => $found) {
                foreach ($found as $i => $copy) {
                    $original = $originals[$key][$i] ?? $originals[$key][0] ?? null;
                    if ($original !== null) {
                        $scopes[$copy] = $scopes[$original] ?? 0;
                    }
                }
            }
        }
    }

    /**
     * @return array<string, non-empty-list<int>> The references of the heading a title was copied from.
     */
    private function originals(string $id, int $at): array
    {
        $headings = $this->headings[$id] ?? [];
        $heading = $headings[$at] ?? $headings[0] ?? null;

        return $heading === null ? [] : $this->references[spl_object_id($heading)] ??= $this->referencesIn($heading);
    }

    private function visit(Node $node): void
    {
        if ($node->kind === NodeType::Heading) {
            $id = $node->attrs()->id ?? $node->f['generatedId'] ?? null;
            if (is_string($id)) {
                $this->headings[$id][] = $node;
            }
        } elseif ($node->kind === NodeType::Link) {
            $data = $node->f['data'] ?? null;
            foreach (is_array($data) ? $data : [] as $value) {
                if (is_string($value) && str_starts_with($value, HeadingTitles::COPY)) {
                    $this->copies[] = [$node, substr($value, strlen(HeadingTitles::COPY)), 0];
                }
            }
        } elseif ($node->kind === NodeType::BlockExtension) {
            $this->contents($node);
        }
    }

    private function contents(Node $node): void
    {
        $slots = $node->f['slots'] ?? null;
        $list = is_array($slots) && is_array($slots['list'] ?? null) ? $slots['list'][0] ?? null : null;
        $name = $node->f['name'] ?? null;
        if (!$list instanceof Node || ($name !== Toc::TOC && $name !== Toc::PLACEMENT)) {
            return;
        }
        $fallback = $node->f['fallback'] ?? null;
        // The generated list closes the fallback, behind the authored title and body.
        $last = is_array($fallback) && $fallback !== [] ? $fallback[array_key_last($fallback)] : null;
        foreach ([$list, $last] as $copy) {
            $seen = [];
            if ($copy instanceof Node) {
                $this->entries($copy, $seen);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $list
     * @param array<string, int> $seen How many entries of each id the list held so far.
     */
    private function entries(Node $list, array &$seen): void
    {
        foreach ($list->kind === NodeType::ListNode ? $list->children ?? [] : [] as $item) {
            foreach ($item->children ?? [] as $block) {
                $link = $block->kind === NodeType::Paragraph ? $block->children[0] ?? null : null;
                $href = $link?->kind === NodeType::Link ? $link->f['href'] ?? null : null;
                if ($link !== null && is_string($href)) {
                    $id = substr($href, 1);
                    $this->copies[] = [$link, $id, $seen[$id] ?? 0];
                    $seen[$id] = ($seen[$id] ?? 0) + 1;
                }
                $this->entries($block, $seen);
            }
        }
    }

    /**
     * The object ids of the references below a node by kind and key, in document order. A copied title holds no note.
     *
     * @return array<string, non-empty-list<int>>
     */
    private function referencesIn(Node $holder): array
    {
        $found = [];
        $stack = [$holder];
        while ($stack !== []) {
            $node = array_pop($stack);
            $key = $node->f['key'] ?? null;
            if (is_string($key) && in_array($node->kind, [NodeType::Link, NodeType::Image, NodeType::Abbreviation], true)) {
                $found[$node->type . ' ' . $key][] = spl_object_id($node);
            }
            if ($node->kind !== NodeType::InlineFootnote) {
                array_push($stack, ...array_reverse(Walk::allKids($node)));
            }
        }

        return $found;
    }
}
