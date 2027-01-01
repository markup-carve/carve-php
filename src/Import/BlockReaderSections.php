<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A cohesive part of the HTML block reader.
 *
 * @internal
 */
trait BlockReaderSections
{
    /**
     * C2-M-026 to C2-M-028, C2-M-061: a section a render opens at a heading, a footnote section, or a div.
     *
     * @return array<array<string, mixed>>
     */
    private function section(HtmlNode $node, bool $top): array
    {
        if (Notes::isSection($node)) {
            return $this->footnoteSection($node);
        }
        $marked = Notes::hasMarker($node);
        $opening = self::sectionHeading($node);
        if ($opening === null) {
            foreach (['data-carve-explicit-id', 'data-carve-generated-id'] as $name) {
                if ($node->has($name)) {
                    $this->context->ignoredCarrier($node, $name, 'the section opens with no heading');
                }
            }
            if ($marked) {
                return $this->ordinaryMarkedSection($node, $top);
            }
            $this->context->report($node, 'import-element-mapped', 'HTML section without a heading read as a div');

            return [['type' => 'div', 'children' => $this->blocks($node)] + Attrs::of($node, $this->context)];
        }
        [$first, $level, $at] = $opening;
        $this->sectionAttributes($node, !$top);
        $heading = $this->heading($first, $level, $this->sectionId($node, $first));

        return array_merge([$heading], $this->flow(array_slice($node->children, $at + 1), $node, $top));
    }

    /**
     * The heading a section opens at, its level and its index, so it reads back as the heading and its blocks.
     *
     * @return array{0: \MarkupCarve\Carve\Import\HtmlNode, 1: int, 2: int}|null
     */
    public static function sectionHeading(HtmlNode $node): ?array
    {
        $first = $node->elements()[0] ?? null;
        $level = $first === null ? null : self::headingLevel($first);
        if ($first === null || $level === null) {
            return null;
        }
        $at = (int)array_search($first, $node->children, true);
        foreach (array_slice($node->children, 0, $at) as $before) {
            if (!$before->isBlank()) {
                return null;
            }
        }

        return [$first, $level, $at];
    }

    /**
     * A marked section without a first ordered list reads as ordinary content (carve#7060).
     *
     * @return array<array<string, mixed>>
     */
    private function ordinaryMarkedSection(HtmlNode $node, bool $top): array
    {
        $omit = $node->attr('role') === 'doc-endnotes' ? ['role'] : [];
        $mapped = Attrs::withoutClasses(Attrs::of($node, $this->context, $omit), ['footnotes']);
        if ($mapped !== []) {
            return [['type' => 'div', 'children' => $this->blocks($node)] + $mapped];
        }

        return $this->flow($node->children, $node, $top);
    }

    /**
     * C2-M-027: a render writes no attribute but the id on the section it opens at a heading.
     */
    private function sectionAttributes(HtmlNode $node, bool $snippetAlreadyReported): void
    {
        foreach ($node->attrs as $name => $value) {
            $name = (string)$name;
            if (
                $name === 'id' || $name === 'data-carve-explicit-id' || $name === 'data-carve-generated-id'
                || $name === 'data-carve-src' || Attrs::dropped($name, $value) !== null
            ) {
                continue;
            }
            if (Attrs::isCarrier($name)) {
                if ($name !== 'data-carve-snippet' || !$snippetAlreadyReported) {
                    $this->context->ignoredCarrier($node, $name, 'a section reads only the id carriers');
                }

                continue;
            }
            $this->context->report($node, 'import-attribute-dropped', 'Attribute ' . $name . ' of a section dropped');
        }
    }

    /**
     * C2-M-026: the id of the section is the heading's, unless the heading carries an id of its own that differs.
     *
     * @return array{0: string|null}|null
     */
    private function sectionId(HtmlNode $node, HtmlNode $first): ?array
    {
        $own = $first->attr('id');
        $outer = $node->attr('id');
        if ($own === null || $own === '') {
            return $this->headingId($node);
        }
        if ($outer !== null && $outer !== $own) {
            $message = 'Attribute id of a section dropped: its heading carries the id ' . $own;
            $this->context->report($node, 'import-attribute-dropped', $message);
        }

        return null;
    }

    /**
     * C2-M-061, C2-M-064: the notes of the footnote section, without an item whose key would be empty; a section with a
     * title, a label or blocks after it gives a `footnotes` directive at its place. Ordinary blocks around the note list
     * stay at the section's place (carve#7327).
     *
     * @return array<array<string, mixed>>
     */
    private function footnoteSection(HtmlNode $node): array
    {
        $ordered = $node->firstElement('ol');
        if ($ordered === null) {
            return [];
        }
        foreach ($ordered->elements() as $item) {
            if ($item->name !== 'li') {
                continue;
            }
            $id = $item->attr('id');
            if ($id === null || $id === '') {
                $this->context->report($item, 'import-structure-repaired', 'Footnote has no id');

                continue;
            }
            $note = $this->context->notes[$id] ?? null;
            if ($note !== null && $note->inline) {
                continue;
            }
            $key = $note->label ?? InlineCarriers::footnoteKey($id);
            if ($key === '') {
                $this->context->report($item, 'import-structure-repaired', 'Footnote key is empty');

                continue;
            }
            $note = ['type' => 'footnote', 'key' => $key, 'namespace' => 'footnote'];
            $this->context->footnotes[] = $note + ['children' => $this->blocks($item)];
        }
        $parts = $this->titled($node);
        [$visible, $behind] = $this->besideNotes($ordered, $parts['rest']);

        return array_merge(
            $this->flow($visible, $node),
            $this->notesDirective($node, $parts),
            $this->flow($behind, $node),
        );
    }

    /**
     * The nodes of a footnote section that are written at its place: those before its list and those behind it.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $ordered
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $rest
     *
     * @return array{array<\MarkupCarve\Carve\Import\HtmlNode>, array<\MarkupCarve\Carve\Import\HtmlNode>}
     */
    private function besideNotes(HtmlNode $ordered, array $rest): array
    {
        $index = (int)array_search($ordered, $rest, true);
        $before = array_slice($rest, 0, $index);
        // The renderer's rule immediately before the list is structural. Check the original order before discarding
        // pre-list headings, so a break separated from the list by a heading remains ordinary content.
        $separator = count($before) - 1;
        while ($separator >= 0 && $before[$separator]->isBlank()) {
            $separator--;
        }
        if ($separator >= 0 && $before[$separator]->isElement('hr') && $before[$separator]->attrs === []) {
            array_splice($before, $separator, 1);
        }
        $visible = array_values(array_filter(
            $before,
            static fn (HtmlNode $child): bool => !$child->isElement() || self::headingLevel($child) === null,
        ));

        return [$visible, array_slice($rest, $index + 1)];
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array{title?: array<array<string, mixed>>, groupLabel?: string, rest: array<\MarkupCarve\Carve\Import\HtmlNode>} $parts
     *
     * @return array<array<string, mixed>>
     */
    private function notesDirective(HtmlNode $node, array $parts): array
    {
        $behind = $this->placement($node);
        // C2-H-158, C2-M-082: only a top-level directive places the section, so a nested one moves to the end, reported.
        if ($behind === null) {
            $this->context->report($node, 'import-structure-repaired', 'Nested footnote section moved to the end of the document');

            return [];
        }
        if (!isset($parts['title']) && !isset($parts['groupLabel']) && !$behind) {
            return [];
        }
        unset($parts['rest']);

        return [['type' => 'directive', 'kind' => 'footnotes', 'children' => []] + $parts];
    }

    /**
     * Whether blocks stand behind a top-level section, or null when it is nested. A section opened at a heading reads
     * back as top-level blocks (C2-H-026), so a footnote section in one is top-level too.
     */
    private function placement(HtmlNode $node): ?bool
    {
        $current = $node;
        $behind = false;
        while ($current->parent !== null) {
            $parent = $current->parent;
            $behind = $behind || $this->blocksBehind($current, $parent);
            if ($parent->kind === HtmlNode::ROOT || $parent->isElement('body')) {
                return $behind;
            }
            if (!$parent->isElement('section') || Notes::isSection($parent) || self::sectionHeading($parent) === null) {
                return null;
            }
            $current = $parent;
        }

        return $behind;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     */
    private function blocksBehind(HtmlNode $node, HtmlNode $parent): bool
    {
        $at = (int)array_search($node, $parent->children, true);
        [$from, $block] = $this->nextBlocks[$parent] ?? [PHP_INT_MAX, 0];
        if ($at < $from || $at >= $block) {
            $block = $this->nextBlock(array_values($parent->children), $at + 1);
            $this->nextBlocks[$parent] = [$at, $block];
        }

        return $block < count($parent->children);
    }

    /**
     * The index of the first block from `$at` on, the number of siblings where there is none.
     *
     * @param list<\MarkupCarve\Carve\Import\HtmlNode> $siblings
     * @param int $at
     */
    private function nextBlock(array $siblings, int $at): int
    {
        $count = count($siblings);
        for (; $at < $count; $at++) {
            $sibling = $siblings[$at];
            if ($sibling->isBlank()) {
                continue;
            }
            // A later untitled note section contributes definitions, not a block after this placement point.
            if (Notes::isSection($sibling)) {
                $later = $this->titled($sibling);
                if (!isset($later['title']) && !isset($later['groupLabel']) && !$this->holdsText($sibling, $later['rest'])) {
                    continue;
                }
            }

            return $at;
        }

        return $count;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $section
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $rest
     */
    private function holdsText(HtmlNode $section, array $rest): bool
    {
        $ordered = $section->firstElement('ol');
        if ($ordered === null) {
            return false;
        }
        foreach (array_merge(...$this->besideNotes($ordered, $rest)) as $node) {
            if (!$node->isBlank()) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-154: `<p class="admonition-title">` and `<p class="div-label">` lead the body of a div or admonition.
     *
     * @return array{title?: array<array<string, mixed>>, groupLabel?: string, rest: array<\MarkupCarve\Carve\Import\HtmlNode>}
     */
    private function titled(HtmlNode $node): array
    {
        $nodes = $node->children;
        $count = count($nodes);
        $index = 0;
        $out = [];
        foreach (['admonition-title' => 'title', 'div-label' => 'groupLabel'] as $class => $field) {
            while ($index < $count && $nodes[$index]->isBlank()) {
                $index++;
            }
            $candidate = $nodes[$index] ?? null;
            if ($candidate === null || !$candidate->isElement('p') || $candidate->attr('class') !== $class) {
                continue;
            }
            $index++;
            $out[$field] = $field === 'title' ? $this->inline->children($candidate) : self::labelText($candidate->plain());
        }
        $out['rest'] = array_slice($nodes, $index);

        return $out;
    }

    /**
     * The label as HTML shows it: a line ending and each run of spaces read as one space.
     */
    private static function labelText(string $value): string
    {
        $line = (string)preg_replace('/[ \t]*(?:\r\n?|\n)[ \t]*/', ' ', $value);

        return trim((string)preg_replace('/ {2,}/', ' ', $line), ' ');
    }
}
