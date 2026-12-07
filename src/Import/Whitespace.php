<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The section "Whitespace" of import-html.md (C2-M-015 to C2-M-021) on a list of inline nodes in JSON form.
 *
 * @internal
 */
final class Whitespace
{
    /**
     * @var string
     */
    private const HORIZONTAL = " \t";

    /**
     * @var string
     */
    private const EDGE = " \t\n\f\r";

    /**
     * @var string
     */
    private const MARKDOWN_EDGE = " \t\n\r";

    /**
     * C2-M-015: each line feed is a `soft_break`; U+0000 is U+FFFD (C2-M-003).
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Import\HtmlNode|null $source
     *
     * @return array<array<string, mixed>>
     */
    public static function soft(string $value, ?HtmlNode $source = null): array
    {
        $out = [];
        $origin = $source === null ? [] : ['_htmlSource' => new InlineSource($source, $source)];
        foreach (explode("\n", str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], $value)) as $i => $part) {
            if ($i > 0) {
                $out[] = ['type' => 'soft_break'] + $origin;
            }
            if ($part !== '') {
                $out[] = ['type' => 'text', 'value' => $part] + $origin;
            }
        }

        return $out;
    }

    /**
     * C2-M-073: adjacent text is joined.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    public static function coalesce(array $children): array
    {
        $out = [];
        $last = -1;
        foreach ($children as $child) {
            if ($child['type'] === 'text' && $last >= 0 && $out[$last]['type'] === 'text') {
                $out[$last]['value'] = J::str($out[$last], 'value') . J::str($child, 'value');
                $origin = $out[$last]['_htmlSource'] ?? null;
                $end = $child['_htmlSource'] ?? null;
                if ($origin instanceof InlineSource) {
                    $out[$last]['_htmlSource'] = $origin->withLast($end instanceof InlineSource ? $end->last : null);
                } elseif ($end instanceof InlineSource && $end->last !== null) {
                    $out[$last]['_htmlSource'] = new InlineSource(null, $end->last);
                }

                continue;
            }
            $out[] = $child;
            $last++;
        }

        return $out;
    }

    /**
     * Carry the HTML owner across a join when an inline reader returned unsourced text.
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $source
     *
     * @return array<array<string, mixed>>
     */
    public static function withSource(array $children, HtmlNode $source): array
    {
        foreach ($children as $i => $child) {
            if (
                in_array($child['type'], ['text', 'soft_break'], true)
                && !isset($child['_htmlSource'])
            ) {
                $children[$i]['_htmlSource'] = new InlineSource($source, $source);
            }
        }

        return $children;
    }

    /**
     * C2-M-017: spaces and tabs around a line feed are removed, a run of line feeds is one soft break, and a line feed
     * directly before a `<br>` is layout (C2-H-195 row 5).
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<\MarkupCarve\Carve\Import\HtmlNode>|null $sourceNodes
     * @param array<int, true>|null $droppedNodes Source positions whose importer result was empty.
     * @param bool $keepSources
     *
     * @return array<array<string, mixed>>
     */
    public static function breaks(
        array $children,
        HtmlNode $node,
        ImportContext $context,
        ?array $sourceNodes = null,
        ?array $droppedNodes = null,
        bool $keepSources = false,
    ): array {
        foreach ($children as $child) {
            if (isset($child['_htmlSource'])) {
                $out = self::sourcedBreaks($children, $node, $context, $sourceNodes, $droppedNodes);

                return $keepSources ? $out : self::withoutSources($out);
            }
        }

        return self::plainBreaks($children, $node, $context, $sourceNodes, $droppedNodes);
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<\MarkupCarve\Carve\Import\HtmlNode>|null $sourceNodes
     * @param array<int, true>|null $droppedNodes
     *
     * @return array<array<string, mixed>>
     */
    private static function plainBreaks(
        array $children,
        HtmlNode $node,
        ImportContext $context,
        ?array $sourceNodes,
        ?array $droppedNodes,
    ): array {
        $out = [];
        $changed = false;
        foreach ($children as $child) {
            $changed = match ($child['type']) {
                'soft_break' => self::appendSoft($out, $child),
                'hard_break' => self::appendHard($out, $child),
                'text' => self::appendText($out, $child),
                default => self::append($out, $child),
            } || $changed;
        }
        if ($changed) {
            $sources = $sourceNodes ?? $node->children;
            $source = self::firstLossSource($sources, $droppedNodes ?? []);
            $context->report($source ?? $node, 'import-whitespace-normalized', 'HTML whitespace around a line ending removed');
        }

        return $out;
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<\MarkupCarve\Carve\Import\HtmlNode>|null $sourceNodes
     * @param array<int, true>|null $droppedNodes
     *
     * @return array<array<string, mixed>>
     */
    private static function sourcedBreaks(
        array $children,
        HtmlNode $node,
        ImportContext $context,
        ?array $sourceNodes,
        ?array $droppedNodes,
    ): array {
        $out = [];
        $changed = false;
        $changedSource = null;
        foreach ($children as $child) {
            $before = $out[count($out) - 1] ?? null;
            $removed = match ($child['type']) {
                'soft_break' => self::appendSoft($out, $child),
                'hard_break' => self::appendHard($out, $child),
                'text' => self::appendText($out, $child),
                default => self::append($out, $child),
            };
            if ($removed && !$changed) {
                $changedSource = self::changedSource($child, $before, $sourceNodes ?? $node->children, $droppedNodes ?? []);
            }
            $changed = $removed || $changed;
        }
        if ($changed) {
            $sources = $sourceNodes ?? $node->children;
            $source = $changedSource ?? self::firstLossSource($sources, $droppedNodes ?? []);
            $context->report($source ?? $node, 'import-whitespace-normalized', 'HTML whitespace around a line ending removed');
        }

        return $out;
    }

    /**
     * Source-node references are only an importer normalization aid, never tree fields.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    public static function withoutSources(array $children): array
    {
        foreach ($children as $i => $child) {
            if (isset($child['_htmlSource'])) {
                unset($children[$i]['_htmlSource']);
            }
        }

        return $children;
    }

    /**
     * A soft break that leaves its inline element at a line end of a stanza is reported at its own text (carve#7425).
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    public static function onlyBreakSources(array $children): array
    {
        foreach ($children as $i => $child) {
            if ($child['type'] !== 'soft_break') {
                unset($children[$i]['_htmlSource']);
            }
        }

        return $children;
    }

    /**
     * @param array<string, mixed> $child
     * @param array<string, mixed>|null $before
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $sourceNodes
     * @param array<int, true> $droppedNodes
     */
    private static function changedSource(array $child, ?array $before, array $sourceNodes, array $droppedNodes): ?HtmlNode
    {
        if ($child['type'] === 'soft_break' && $before !== null && $before['type'] === 'text') {
            $value = J::str($before, 'value');
            if (rtrim($value, self::HORIZONTAL) !== $value) {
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
                return $previous !== null && rtrim($previous->name, self::HORIZONTAL) !== $previous->name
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
                    && rtrim(self::textOf($previous), self::HORIZONTAL) !== self::textOf($previous)
                ) {
                    return $previous;
                }
                if (
                    $previous !== null && str_ends_with(self::textOf($previous), "\n")
                    && ltrim($node->name, self::HORIZONTAL) !== $node->name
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
    private static function firstLossSource(array $nodes, array $droppedNodes): ?HtmlNode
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
     * @param array<array<string, mixed>> $out
     * @param array<string, mixed> $child
     */
    private static function append(array &$out, array $child): bool
    {
        $out[] = $child;

        return false;
    }

    /**
     * @param array<array<string, mixed>> $out
     * @param array<string, mixed> $child
     */
    private static function appendSoft(array &$out, array $child): bool
    {
        $changed = false;
        $last = count($out) - 1;
        if ($last >= 0 && $out[$last]['type'] === 'text') {
            $value = rtrim(J::str($out[$last], 'value'), self::HORIZONTAL);
            $changed = $value !== $out[$last]['value'];
            $out[$last]['value'] = $value;
            if ($value === '') {
                array_pop($out);
            }
        }
        $before = $out[count($out) - 1]['type'] ?? null;
        if ($before === 'soft_break' || $before === 'hard_break') {
            return true;
        }
        $out[] = $child;

        return $changed;
    }

    /**
     * @param array<array<string, mixed>> $out
     * @param array<string, mixed> $child
     */
    private static function appendHard(array &$out, array $child): bool
    {
        $dropped = ($out[count($out) - 1]['type'] ?? null) === 'soft_break';
        if ($dropped) {
            array_pop($out);
        }
        $out[] = $child;

        return $dropped;
    }

    /**
     * @param array<array<string, mixed>> $out
     * @param array<string, mixed> $child
     */
    private static function appendText(array &$out, array $child): bool
    {
        $before = $out[count($out) - 1]['type'] ?? null;
        if ($before !== 'soft_break' && $before !== 'hard_break') {
            $out[] = $child;

            return false;
        }
        $value = ltrim(J::str($child, 'value'), self::HORIZONTAL);
        $changed = $value !== J::str($child, 'value');
        if ($value !== '') {
            $child['value'] = $value;
            $out[] = $child;
        }

        return $changed || $value === '';
    }

    /**
     * C2-M-018, C2-M-019: whitespace of every kind, a soft break and, at the end, a `<br>` at the edges of the inline
     * content of a block. A no-break space is no whitespace.
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<\MarkupCarve\Carve\Import\HtmlNode>|null $sourceNodes
     *
     * @return array<array<string, mixed>>
     */
    public static function edges(array $children, HtmlNode $node, ImportContext $context, ?array $sourceNodes = null): array
    {
        $edge = $context->markdownEdges && !$node->isElement('td') && !$node->isElement('th') ? self::MARKDOWN_EDGE : self::EDGE;
        $edgeChild = $children[0] ?? null;
        $trimmedStart = self::trimStart($children, $edge);
        if (!$trimmedStart) {
            $edgeChild = $children[count($children) - 1] ?? null;
        }
        $children = array_reverse($children);
        $dropped = [];
        $firstBreak = null;
        $trimmedEnd = self::trimEnd($children, $edge, $dropped, $firstBreak, preserveTerminalBreak: $context->djotTerminalBreak);
        $children = array_reverse($children);
        if ($trimmedStart || $trimmedEnd) {
            $nodes = $sourceNodes ?? $node->children;
            $source = ($edgeChild['type'] ?? null) === 'span'
                ? self::spanEdgeSource($nodes, $trimmedStart, $firstBreak)
                : self::edgeSource($nodes, !$trimmedStart, $context->rawHtml);
            // Fostered table text can merge with preceding text. In an explicit block, the table owns an edge trim
            // of that tail; a trim at the text's leading edge still belongs to the text.
            if (
                !$trimmedStart && $source?->isText() && $node->sourceStart >= 0
            ) {
                foreach ($node->children as $sibling) {
                    if (
                        $sibling->isElement('table') && $sibling->sourceStart > $source->sourceStart
                        && $sibling->sourceStart < $source->sourceEnd
                    ) {
                        $source = $sibling;

                        break;
                    }
                }
            }
            $context->report($source ?? $node, 'import-whitespace-normalized', 'Whitespace at the edge of a block removed');
            foreach ($dropped as $break) {
                Breaks::reportDropped($break, $node, $context);
            }
        }

        return $children;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $last
     * @param bool $rawHtml
     */
    private static function edgeSource(array $nodes, bool $last, bool $rawHtml): ?HtmlNode
    {
        if ($last) {
            $nodes = array_reverse($nodes);
        }
        foreach ($nodes as $at => $node) {
            if (!$rawHtml && Elements::isRaw($node) && $node->sourceStart >= 0) {
                $before = $last ? ($nodes[$at + 1] ?? null) : null;

                return $before?->isText() && rtrim($before->name, self::EDGE) !== $before->name ? $before : $node;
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

    /**
     * A blank alt text after a `<br>` is folded into that break, which then owns the edge.
     */
    private static function ownsEdge(HtmlNode $image): bool
    {
        $alt = self::textOf($image);
        if ($alt === '') {
            return false;
        }
        if (trim($alt, self::EDGE) !== '') {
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
    private static function spanEdgeSource(array $nodes, bool $leading, ?array $firstBreak): ?HtmlNode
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

    /**
     * @param array<array<string, mixed>> $children
     * @param string $edge
     * @param bool $keep The text of an authored span stays (carve#7454).
     */
    private static function trimStart(array &$children, string $edge, bool $keep = false): bool
    {
        $trimmed = false;
        while ($children !== []) {
            if ($children[0]['type'] === 'span') {
                return self::trimSpan($children[0], $edge, false) || $trimmed;
            }
            if ($keep) {
                break;
            }
            $value = J::str($children[0], 'value');
            if ($children[0]['type'] === 'text' && ltrim($value, $edge) !== '') {
                $children[0]['value'] = ltrim($value, $edge);

                return $trimmed || $children[0]['value'] !== $value;
            }
            if ($children[0]['type'] !== 'text' && $children[0]['type'] !== 'soft_break') {
                break;
            }
            array_shift($children);
            $trimmed = true;
        }

        return $trimmed;
    }

    /**
     * The same at the end of a reversed list, where a `<br>` renders no line either.
     *
     * @param array<array<string, mixed>> $children
     * @param string $edge
     * @param array<array<string, mixed>> $dropped The hard breaks removed, last first.
     * @param array<string, mixed>|null $firstBreak The first break removed, a soft or a hard one.
     * @param bool $keep The text of an authored span stays (carve#7454).
     * @param bool $preserveTerminalBreak A Djot block's final hard break stays after edge trimming.
     */
    private static function trimEnd(
        array &$children,
        string $edge,
        array &$dropped,
        ?array &$firstBreak = null,
        bool $keep = false,
        bool $preserveTerminalBreak = false,
    ): bool {
        $trimmed = false;
        while ($children !== []) {
            if ($children[0]['type'] === 'span') {
                return self::trimSpan($children[0], $edge, true, $dropped, $firstBreak, $preserveTerminalBreak) || $trimmed;
            }
            if ($keep || ($preserveTerminalBreak && $children[0]['type'] === 'hard_break')) {
                break;
            }
            if ($firstBreak === null && in_array($children[0]['type'], ['soft_break', 'hard_break'], true)) {
                $firstBreak = $children[0];
            }
            $value = J::str($children[0], 'value');
            if ($children[0]['type'] === 'text' && rtrim($value, $edge) !== '') {
                $children[0]['value'] = rtrim($value, $edge);

                return $trimmed || $children[0]['value'] !== $value;
            }
            if (!in_array($children[0]['type'], ['text', 'soft_break', 'hard_break'], true)) {
                break;
            }
            if ($children[0]['type'] === 'hard_break') {
                $dropped[] = $children[0];
            }
            array_shift($children);
            $trimmed = true;
        }

        return $trimmed;
    }

    /**
     * Only the span a denied image falls back to is trimmed; the trim passes through an authored span to reach it.
     *
     * @param array<string, mixed> $span
     * @param string $edge
     * @param bool $end
     * @param array<array<string, mixed>> $dropped
     * @param array<string, mixed>|null $firstBreak
     * @param bool $preserveTerminalBreak A Djot block's final hard break stays after edge trimming.
     */
    private static function trimSpan(
        array &$span,
        string $edge,
        bool $end,
        array &$dropped = [],
        ?array &$firstBreak = null,
        bool $preserveTerminalBreak = false,
    ): bool {
        /** @var array<array<string, mixed>> $inner */
        $inner = $span['children'] ?? [];
        $keep = !isset($span[Breaks::FALLBACK]);
        if (!$end) {
            $trimmed = self::trimStart($inner, $edge, $keep);
            $span['children'] = $inner;

            return $trimmed;
        }
        $inner = array_reverse($inner);
        $trimmed = self::trimEnd($inner, $edge, $dropped, $firstBreak, $keep, $preserveTerminalBreak);
        $span['children'] = array_reverse($inner);

        return $trimmed;
    }

    /**
     * C2-M-117: a line edge of a math value keeps only the whitespace a parse keeps there (C2-I-002).
     */
    public static function mathValue(string $value, HtmlNode $node, ImportContext $context): string
    {
        $trimmed = implode("\n", self::lineEdges($value));
        if ($trimmed !== $value) {
            $context->report($node, 'import-whitespace-normalized', 'Whitespace at a line edge of a math value removed');
        }

        return $trimmed;
    }

    /**
     * C2-M-050: an alt text is inline content of its paragraph, so it holds no blank line and no space at a line edge.
     */
    public static function altLines(string $value, HtmlNode $node, ImportContext $context): string
    {
        if (!str_contains($value, "\n")) {
            return $value;
        }
        $alt = preg_match('/[ \t\r]\n|\n[ \t\n]/', $value) === 1 ? self::withoutLineEdges($value) : $value;
        $context->altMarker = $context->altMarker
            || (preg_match('/\n(?:[-*]|[0-9]*[.)]|[A-Za-z][.)]) /', $alt) === 1 && self::inItem($node));
        if ($alt !== $value) {
            $context->report($node, 'import-whitespace-normalized', 'Whitespace around a line ending of an alt text removed');
        }

        return $alt;
    }

    /**
     * Whether the node stands where source nests it in a list item or a description, as a cell of a list table does.
     */
    private static function inItem(HtmlNode $node): bool
    {
        for ($parent = $node->parent; $parent !== null; $parent = $parent->parent) {
            if (in_array($parent->name, ['li', 'dd', 'td', 'th'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function withoutLineEdges(string $value): string
    {
        $lines = self::lineEdges(str_replace("\r\n", "\n", $value));
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            if ($line === '' && $index !== 0 && $index !== $last) {
                unset($lines[$index]);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The image with its alt text on one line.
     *
     * @param array<string, mixed> $image
     *
     * @return array<string, mixed>
     */
    public static function joinAltLines(array $image): array
    {
        if (is_string($image['alt'] ?? null)) {
            $image['alt'] = str_replace("\n", ' ', $image['alt']);
        }

        return $image;
    }

    /**
     * The lines of `value` without the spaces and tabs that a parse removes at their edges (C2-I-002).
     *
     * @return array<int, string>
     */
    private static function lineEdges(string $value): array
    {
        $lines = explode("\n", $value);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            $start = $index === 0 ? $line : ltrim($line, self::HORIZONTAL);
            $lines[$index] = $index === $last ? $start : self::lineEnd($start);
        }

        return $lines;
    }

    /**
     * C2-I-002, as the parser's line end: trailing spaces and tabs go, except a space behind an odd run of backslashes.
     */
    private static function lineEnd(string $line): string
    {
        $end = strlen(rtrim($line, self::HORIZONTAL));
        if ($end === strlen($line) || $line[$end] !== ' ') {
            return substr($line, 0, $end);
        }
        $first = $end;
        while ($first > 0 && $line[$first - 1] === '\\') {
            $first--;
        }

        return substr($line, 0, ($end - $first) % 2 === 1 ? $end + 1 : $end);
    }
}
