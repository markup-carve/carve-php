<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * HTML owners for inline whitespace normalization and edge trims.
 *
 * @internal
 */
final class WhitespaceSources
{
    /**
     * @param array<string, mixed> $child
     * @param array<string, mixed>|null $before
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $sourceNodes
     * @param array<int, true> $droppedNodes
     */
    public static function changedSource(array $child, ?array $before, array $sourceNodes, array $droppedNodes): ?HtmlNode
    {
        if ($child['type'] === 'soft_break' && $before !== null && $before['type'] === 'text') {
            $value = J::str($before, 'value');
            if (rtrim($value, Whitespace::HORIZONTAL) !== $value) {
                $origin = $child['_htmlSource'] ?? null;
                $first = $origin instanceof InlineSource ? $origin->first : null;

                return self::inlineSource($before, false)
                    ?? self::textBeforeSource($sourceNodes, $droppedNodes, $first);
            }
        }
        if ($child['type'] === 'hard_break' && $before !== null && $before['type'] === 'soft_break') {
            return self::inlineSource($before, false);
        }

        return self::inlineSource($child, true);
    }

    /**
     * The text node an inline child was read from: its first or its last.
     *
     * @param array<string, mixed> $child
     * @param bool $first
     */
    public static function sourceOf(array $child, bool $first): ?HtmlNode
    {
        return self::inlineSource($child, $first);
    }

    /**
     * @param array<string, mixed> $child
     * @param bool $first
     */
    private static function inlineSource(array $child, bool $first): ?HtmlNode
    {
        $origin = $child['_htmlSource'] ?? null;
        $source = $origin instanceof InlineSource ? ($first ? $origin->first : $origin->last) : null;
        if (!$source instanceof HtmlNode) {
            return null;
        }

        if ($source->isText()) {
            return $source;
        }
        $leaves = [];
        self::collectTextLeaves($source->children, $leaves);

        return self::plainTextSource($source->children) ?? ($first ? ($leaves[0] ?? $source) : ($leaves[count($leaves) - 1] ?? $source));
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, true> $droppedNodes
     * @param mixed $target
     */
    private static function textBeforeSource(array $nodes, array $droppedNodes, mixed $target): ?HtmlNode
    {
        $previous = null;
        foreach ($nodes as $i => $node) {
            if ($node === $target) {
                return $previous !== null && rtrim($previous->name, Whitespace::HORIZONTAL) !== $previous->name
                    ? $previous : null;
            }
            if ($node->isText()) {
                $previous = $node;
            } elseif (!isset($droppedNodes[$i])) {
                $previous = null;
            }
        }

        return null;
    }

    /**
     * A short text node may precede a line feed in another node after an empty inline element or dropped comment.
     * The short text path is shared, so its source is recovered only when normalization actually removed its spaces.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, true> $droppedNodes
     */
    private static function textBeforeSplitLineFeed(array $nodes, array $droppedNodes): ?HtmlNode
    {
        $previous = null;
        foreach ($nodes as $i => $node) {
            if ($node->isText()) {
                if (
                    $previous !== null && str_starts_with($node->name, "\n")
                    && rtrim(self::textOf($previous), Whitespace::HORIZONTAL) !== self::textOf($previous)
                ) {
                    return $previous;
                }
                if (
                    $previous !== null && str_ends_with(self::textOf($previous), "\n")
                    && ltrim($node->name, Whitespace::HORIZONTAL) !== $node->name
                ) {
                    return $node;
                }
                $previous = $node;
            } elseif ($node->deniedImage) {
                $previous = $node;
            } elseif (!isset($droppedNodes[$i])) {
                $previous = null;
            }
        }

        return null;
    }

    /**
     * The text a node reads as: a text node's own, or the alt text a denied image falls back to.
     */
    private static function textOf(HtmlNode $node): string
    {
        return $node->deniedImage ? str_replace(["\r\n", "\r"], "\n", (string)$node->attr('alt')) : $node->name;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, true> $droppedNodes
     */
    public static function firstLossSource(array $nodes, array $droppedNodes): ?HtmlNode
    {
        $first = null;
        $candidates = [
            self::textBeforeSplitLineFeed($nodes, $droppedNodes),
            self::textBeforeBreak($nodes),
            self::changedDirectLineEndingText($nodes),
            self::lineFeedAfterBreak($nodes),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && ($first === null || $candidate->sourceStart < $first->sourceStart)) {
                $first = $candidate;
            }
        }

        return $first ?? self::lineEndingText($nodes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $last
     * @param bool $rawHtml
     */
    public static function edgeSource(array $nodes, bool $last, bool $rawHtml): ?HtmlNode
    {
        if ($last) {
            $nodes = array_reverse($nodes);
        }
        foreach ($nodes as $at => $node) {
            if (!$rawHtml && !$node->isComment() && Elements::isRaw($node) && $node->sourceStart >= 0) {
                return self::rawEdgeSource($node, $nodes[$at + 1] ?? null, $last);
            }
            if ($node->isText()) {
                return $node->sourceStart >= 0 ? $node : null;
            }
            if ($node->isElement('br') && $node->sourceStart >= 0) {
                return $node;
            }
            // C2-M-051: the alt text a denied image falls back to is owned by the image.
            if ($node->deniedImage && $node->sourceStart >= 0 && self::ownsEdge($node)) {
                return $node;
            }
            if ($node->children !== []) {
                $found = self::edgeSource($node->children, $last, $rawHtml);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private static function rawEdgeSource(HtmlNode $raw, ?HtmlNode $adjacent, bool $last): HtmlNode
    {
        $inSourceOrder = $adjacent !== null && ($last
            ? $adjacent->sourceEnd <= $raw->sourceStart
            : $adjacent->sourceStart >= $raw->sourceEnd);
        if ($adjacent?->isText() && $inSourceOrder) {
            $edgeText = $last
                ? rtrim($adjacent->name, Whitespace::EDGE) !== $adjacent->name
                : ltrim($adjacent->name, Whitespace::EDGE) !== $adjacent->name;
            if ($edgeText) {
                return $adjacent;
            }
        }

        return $raw;
    }

    /**
     * A blank alt text after a `<br>` is folded into that break, which then owns the edge.
     */
    private static function ownsEdge(HtmlNode $image): bool
    {
        $alt = self::textOf($image);
        if ($alt === '') {
            return false;
        }
        if (trim($alt, Whitespace::EDGE) !== '') {
            return true;
        }
        $siblings = $image->parent->children ?? [];
        $at = array_search($image, $siblings, true);

        return !is_int($at) || $at === 0 || !$siblings[$at - 1]->isElement('br');
    }

    /**
     * An edge trimmed inside a span is reported at the break it removed last, else at the block's edge text.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $leading
     * @param array<string, mixed>|null $firstBreak The break the end trim removed first.
     */
    public static function spanEdgeSource(array $nodes, bool $leading, ?array $firstBreak): ?HtmlNode
    {
        $ordered = $leading ? $nodes : array_reverse($nodes);
        $edgeNode = $ordered[0] ?? null;
        if (!$leading && $firstBreak !== null && $edgeNode !== null && !$edgeNode->isElement('img')) {
            $found = $firstBreak['type'] === 'hard_break'
                ? ($firstBreak[Breaks::SOURCE] ?? self::lastDescendant($edgeNode, 'br'))
                : self::lastDescendant($edgeNode, null);
            if ($found instanceof HtmlNode) {
                return $found;
            }
        }
        foreach ($ordered as $candidate) {
            if ($candidate->isText()) {
                return $candidate->sourceStart >= 0 ? $candidate : null;
            }
        }

        return $edgeNode !== null && $edgeNode->sourceStart >= 0 ? $edgeNode : null;
    }

    /**
     * The last `<br>` (or, without a name, the last text holding a line feed) under a node.
     */
    private static function lastDescendant(HtmlNode $node, ?string $name): ?HtmlNode
    {
        for ($i = count($node->children) - 1; $i >= 0; $i--) {
            $child = $node->children[$i];
            $found = self::lastDescendant($child, $name);
            if ($found !== null) {
                return $found;
            }
            $match = $name === null
                ? ($child->isText() || $child->deniedImage) && str_contains(self::textOf($child), "\n")
                : $child->isElement($name);
            if ($match && $child->sourceStart >= 0) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function lineEndingText(array $nodes): ?HtmlNode
    {
        $beforeBreak = self::textBeforeBreak($nodes);
        $changed = self::changedDirectLineEndingText($nodes);
        if ($beforeBreak !== null && $changed !== null) {
            return $beforeBreak->sourceStart < $changed->sourceStart ? $beforeBreak : $changed;
        }

        return $beforeBreak ?? $changed ?? self::changedLineEndingText($nodes) ?? self::lastLineEndingText($nodes);
    }

    /**
     * C2-M-017 removes a line feed directly before a break, so the preceding text owns that change.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function textBeforeBreak(array $nodes): ?HtmlNode
    {
        for ($i = 0, $count = count($nodes); $i < $count; $i++) {
            $node = $nodes[$i];
            if (
                $node->isText() && $node->sourceStart >= 0 && str_ends_with($node->name, "\n")
                && isset($nodes[$i + 1]) && $nodes[$i + 1]->isElement('br')
            ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function changedLineEndingText(array $nodes): ?HtmlNode
    {
        $direct = self::changedDirectLineEndingText($nodes);
        if ($direct !== null) {
            return $direct;
        }
        foreach ($nodes as $node) {
            $found = self::changedLineEndingText($node->children);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function changedDirectLineEndingText(array $nodes): ?HtmlNode
    {
        foreach ($nodes as $node) {
            if (
                $node->isText() && $node->sourceStart >= 0
                && preg_match('/[ \t][\r\n]|[\r\n][ \t]|[\r\n][ \t\r\n]*[\r\n]/', $node->name) === 1
            ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The plain text synthesized from a leaf element has not already normalized any descendant.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function changedLineEndingTextInOrder(array $nodes): ?HtmlNode
    {
        foreach ($nodes as $node) {
            if (
                $node->isText() && $node->sourceStart >= 0
                && preg_match('/[ \t][\r\n]|[\r\n][ \t]|[\r\n][ \t\r\n]*[\r\n]/', $node->name) === 1
            ) {
                return $node;
            }
            $found = self::changedLineEndingTextInOrder($node->children);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function plainTextSource(array $nodes): ?HtmlNode
    {
        $leaves = [];
        self::collectTextLeaves($nodes, $leaves);
        $split = self::textBeforeSplitLineFeed($leaves, []);
        $within = self::changedLineEndingTextInOrder($nodes);
        if ($split !== null && $within !== null) {
            return $split->sourceStart < $within->sourceStart ? $split : $within;
        }

        return $split ?? $within;
    }

    /**
     * A line feed directly after a br is renderer layout, even when it occupies a text node of its own. Only direct
     * children belong to this normalization; a nested element reports its own loss independently.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function lineFeedAfterBreak(array $nodes): ?HtmlNode
    {
        $previous = null;
        foreach ($nodes as $node) {
            if (
                $previous?->isElement('br') && $node->isText() && $node->sourceStart >= 0
                && $node->name !== '' && ($node->name[0] === "\n" || $node->name[0] === "\r")
            ) {
                return ($nodes[0] ?? null) === $previous ? $previous : $node;
            }
            $previous = $node;
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $leaves
     */
    private static function collectTextLeaves(array $nodes, array &$leaves): void
    {
        foreach ($nodes as $node) {
            if ($node->isText()) {
                $leaves[] = $node;
            } else {
                self::collectTextLeaves($node->children, $leaves);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function lastLineEndingText(array $nodes): ?HtmlNode
    {
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $node = $nodes[$i];
            $found = self::lastLineEndingText($node->children);
            if ($found !== null) {
                return $found;
            }
            if ($node->isText() && $node->sourceStart >= 0 && strpbrk($node->name, "\r\n") !== false) {
                return $node;
            }
        }

        return null;
    }
}
