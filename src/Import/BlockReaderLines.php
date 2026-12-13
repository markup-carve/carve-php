<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A cohesive part of the HTML block reader.
 *
 * @internal
 */
trait BlockReaderLines
{
    /**
     * C2-H-218: a leaf extension's div holds its label, inline content only.
     */
    private static function onlyInlineContent(HtmlNode $node): bool
    {
        foreach ($node->children as $child) {
            if ($child->isElement() && (Elements::isBlock($child) || !self::onlyInlineContent($child))) {
                return false;
            }
        }

        return true;
    }

    private static function lineBlockFault(HtmlNode $node): ?string
    {
        if ($node->has('data-carve-div')) {
            return 'the element is also a div';
        }
        if (!in_array('line-block', $node->classes(), true)) {
            return 'the element lacks the class line-block';
        }
        foreach ($node->children as $child) {
            if (!$child->isBlank() && !$child->isElement('p')) {
                return 'the element holds more than paragraphs';
            }
        }

        return null;
    }

    /**
     * C2-H-043: one paragraph per stanza, a line per `<br>`, and the no-break spaces of the verse whitespace as spaces.
     * A `<br>` with only whitespace after it is the hard break of the stanza's last line; a line that is empty or ends
     * in a space or tab keeps the hard break its `<br>` stands for, as it cannot be written without it (C2-H-195 row 18).
     *
     * @return array<string, mixed>
     */
    private function lineBlock(HtmlNode $node): array
    {
        $lines = [];
        $this->context->splitLines = true;
        foreach ($node->elements() as $stanza) {
            if ($lines !== []) {
                $lines[] = ['type' => 'line', 'children' => []];
            }
            $pieces = [[]];
            $breaks = [];
            foreach ($stanza->children as $child) {
                if ($child->isElement('br')) {
                    $pieces[] = [];
                    $breaks[] = $child;
                } else {
                    $pieces[count($pieces) - 1][] = $child;
                }
            }
            array_push($lines, ...$this->stanzaLines($stanza, $pieces, $breaks));
        }
        $this->context->splitLines = false;

        return ['type' => 'line_block', 'children' => $lines]
            + Attrs::withoutClasses(Attrs::of($node, $this->context, alignStyle: true), ['line-block']);
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $stanza
     * @param array<array<\MarkupCarve\Carve\Import\HtmlNode>> $pieces The content before, between and after the `<br>`s.
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $breaks
     *
     * @return array<array<string, mixed>>
     */
    private function stanzaLines(HtmlNode $stanza, array $pieces, array $breaks): array
    {
        $lines = [];
        $end = count($pieces) - 1;
        $tail = null;
        foreach ($pieces as $i => $piece) {
            if ($i === $end && $tail === []) {
                break;
            }
            $parts = $this->lineInline($piece, $stanza, $i === 0, $i === $end, $i === $end ? $tail : null);
            $children = array_pop($parts);
            foreach ($parts as $part) {
                $lines[] = ['type' => 'line', 'children' => $part];
            }
            $deferred = [];
            if ($i === $end - 1) {
                // carve#6785, carve#7412: a `<br>` followed only by what imports to nothing is the last hard break.
                $mark = count($this->context->diagnostics);
                $tail = $this->importedTail($pieces[$end]);
                $deferred = array_splice($this->context->diagnostics, $mark);
            }
            if ($i === $end - 1 && $tail === [] || $i < $end && self::needsHardBreak($children)) {
                $children[] = ['type' => 'hard_break'] + Attrs::of($breaks[$i], $this->context);
            } elseif (isset($breaks[$i])) {
                Breaks::reportAttributes($breaks[$i], $this->context);
            }
            // The tail reports after its `<br>`, in document order.
            array_push($this->context->diagnostics, ...$deferred);
            $lines[] = ['type' => 'line', 'children' => $children];
        }

        return $lines;
    }

    /**
     * The import of each node after a stanza's last `<br>`, or `[]` when it is only whitespace and nodes that import
     * to nothing (C2-M-066); those still report their drop.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     *
     * @return array<int, array<array<string, mixed>>>
     */
    private function importedTail(array $nodes): array
    {
        $parts = [];
        $empty = true;
        foreach ($nodes as $i => $node) {
            $parts[$i] = $this->inline->inline($node);
            $empty = $empty && ($parts[$i] === [] || ($node->isBlank() && !str_contains($node->name, "\f")));
        }

        return $empty ? [] : $parts;
    }

    /**
     * @param array<array<string, mixed>> $children
     *
     * @return bool
     */
    private static function needsHardBreak(array $children): bool
    {
        if ($children === []) {
            return true;
        }
        $end = $children[count($children) - 1];

        return $end['type'] === 'text' && in_array(substr(J::str($end, 'value'), -1), [' ', "\t"], true);
    }

    /**
     * The lines of the content between two edges of a stanza. A line feed is read by C2-M-015 and C2-M-017 first: at the
     * stanza's edges it is C2-M-018, after a `<br>` it is the layout of a render, and inside the content it ends a line,
     * as the canonical source spells it (CC-2797, carve#7411).
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param bool $stanzaStart
     * @param bool $stanzaEnd
     * @param array<int, array<array<string, mixed>>>|null $imported The nodes' import, when it has been read already.
     *
     * @return non-empty-array<array<array<string, mixed>>>
     */
    private function lineInline(array $nodes, HtmlNode $host, bool $stanzaStart, bool $stanzaEnd, ?array $imported = null): array
    {
        [$children, $dropped] = $this->sourcedInline($nodes, $imported);
        if (!$stanzaStart) {
            $this->dropRenderBreak($children, $host);
        }
        // C2-M-017: a line feed directly before a `<br>` is removed with the break, in the same report.
        if (!$stanzaEnd) {
            $children[] = ['type' => 'hard_break'];
        }
        $content = Whitespace::breaks($children, $host, $this->context, $nodes, $dropped, keepSources: true);
        if (!$stanzaEnd) {
            array_pop($content);
        }
        if ($stanzaStart) {
            $this->dropEdgeBreak($content, false, $host);
        }
        if ($stanzaEnd) {
            $this->dropEdgeBreak($content, true, $host);
        }
        // Counted after the line endings, which own the spaces around them (carve#7423), and before C2-M-111 reads
        // no-break spaces as spaces, which stay content.
        $end = $content[count($content) - 1] ?? null;
        $tail = $stanzaEnd && $end !== null && $end['type'] === 'text' ? self::trailingHorizontal(J::str($end, 'value')) : 0;
        $lines = $this->verseLines(Whitespace::withoutSources($content), $stanzaEnd, $host);
        if ($tail === 0) {
            return $lines;
        }
        $origin = $end['_htmlSource'] ?? null;
        $source = $origin instanceof InlineSource ? $origin->last : null;
        $source = $source instanceof HtmlNode ? $source : ($nodes[count($nodes) - 1] ?? $host);
        $last = count($lines) - 1;
        $lines[$last] = $this->trimStanzaEnd($lines[$last], $tail, $source);

        return $lines;
    }

    /**
     * The inline content of `$nodes` with the HTML node of each part, and the positions whose result was empty.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, array<array<string, mixed>>>|null $imported
     *
     * @return array{array<array<string, mixed>>, array<int, true>}
     */
    private function sourcedInline(array $nodes, ?array $imported): array
    {
        $children = [];
        $dropped = [];
        foreach ($nodes as $i => $node) {
            $part = Whitespace::withSource($imported[$i] ?? $this->inline->inline($node), $node);
            if ($part === []) {
                $dropped[$i] = true;
            }
            array_push($children, ...$part);
        }

        return [Whitespace::coalesce($children), $dropped];
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param bool $stanzaEnd
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     *
     * @return non-empty-array<array<array<string, mixed>>>
     */
    private function verseLines(array $children, bool $stanzaEnd, HtmlNode $host): array
    {
        // carve#6785: a `<br>` at the end of an inline element that ends the stanza is the hard break of the last line.
        $final = $stanzaEnd && ($children[count($children) - 1]['type'] ?? null) === 'hard_break' ? array_pop($children) : null;
        $lines = [];
        foreach (InlineReader::partsAtBreaks($children) as ['children' => $part, 'end' => $end]) {
            $lead = true;
            $line = self::verseSpaces(Whitespace::coalesce($part), $lead);
            $lines[] = $end === null ? $line : $this->endLine($line, $end, $host);
        }
        if ($final !== null) {
            $lines[count($lines) - 1][] = $final;
        }

        return $lines;
    }

    /**
     * carve#7424, C2-H-195 row 17: a line that ends in spaces keeps the break of its line feed or `<br>`, and so does an
     * empty one its `<br>`.
     *
     * @param array<array<string, mixed>> $line
     * @param array<string, mixed> $end
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     *
     * @return array<array<string, mixed>>
     */
    private function endLine(array $line, array $end, HtmlNode $host): array
    {
        $needed = self::needsHardBreak($line);
        if ($end['type'] === 'soft_break') {
            if ($line !== [] && $needed) {
                $line[] = ['type' => 'hard_break'];
            }
        } elseif ($needed) {
            $line[] = $end;
        } else {
            Breaks::reportDropped($end, $host, $this->context);
        }

        return $line;
    }

    /**
     * C2-M-018, C2-M-020: a soft break at the start or the end of a line-block stanza, reported at the text node of its
     * line feed.
     *
     * @param array<array<string, mixed>> $children
     * @param bool $end
     * @param \MarkupCarve\Carve\Import\HtmlNode $fallback
     *
     * @return void
     */
    private function dropEdgeBreak(array &$children, bool $end, HtmlNode $fallback): void
    {
        $edge = $end ? ($children[count($children) - 1] ?? null) : ($children[0] ?? null);
        if ($edge === null || $edge['type'] !== 'soft_break') {
            return;
        }
        if ($end) {
            array_pop($children);
        } else {
            array_shift($children);
        }
        $source = WhitespaceSources::sourceOf($edge, false) ?? $fallback;
        $this->context->report($source, 'import-whitespace-normalized', 'Whitespace at the edge of a block removed');
    }

    /**
     * C2-H-043: a render writes `<br>` and one line feed, which is removed silently. Further line feeds and the spaces
     * and tabs around them are removed by C2-M-017 and reported once (carve#7431).
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $fallback
     *
     * @return void
     */
    private function dropRenderBreak(array &$children, HtmlNode $fallback): void
    {
        $last = self::lastLeadingBreak($children);
        if ($last === -1) {
            return;
        }
        $run = array_splice($children, 0, $last + 1);
        $trimmed = self::trimLineStart($children);
        $changed = count($run) > 1 ? $run[0] : $trimmed;
        if ($changed === null) {
            return;
        }
        $source = WhitespaceSources::sourceOf($changed, true) ?? $fallback;
        $this->context->report($source, 'import-whitespace-normalized', 'HTML whitespace around a line ending removed');
    }

    /**
     * The last soft break of the soft breaks, spaces and tabs that start the children, or -1.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return int
     */
    private static function lastLeadingBreak(array $children): int
    {
        $last = -1;
        foreach ($children as $i => $child) {
            if ($child['type'] === 'soft_break') {
                $last = $i;
            } elseif ($child['type'] !== 'text' || ltrim(J::str($child, 'value'), " \t") !== '') {
                break;
            }
        }

        return $last;
    }

    /**
     * The text at the start of the children, when it loses spaces or tabs.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>|null
     */
    private static function trimLineStart(array &$children): ?array
    {
        $first = $children[0] ?? null;
        if ($first === null || $first['type'] !== 'text') {
            return null;
        }
        $value = ltrim(J::str($first, 'value'), " \t");
        if ($value === $first['value']) {
            return null;
        }
        if ($value === '') {
            array_shift($children);
        } else {
            $children[0]['value'] = $value;
        }

        return $first;
    }

    private static function trailingHorizontal(string $value): int
    {
        return strlen($value) - strlen(rtrim($value, " \t"));
    }

    /**
     * C2-M-018, C2-M-020: the `$tail` spaces and tabs at the end of a line-block stanza go, reported at the text that
     * held them. A line block keeps U+000C and span edges.
     *
     * @param array<array<string, mixed>> $line
     * @param int $tail
     * @param \MarkupCarve\Carve\Import\HtmlNode $source
     *
     * @return array<array<string, mixed>>
     */
    private function trimStanzaEnd(array $line, int $tail, HtmlNode $source): array
    {
        $index = count($line) - 1;
        if ($index < 0 || $line[$index]['type'] !== 'text') {
            return $line;
        }
        $value = J::str($line[$index], 'value');
        $count = min($tail, self::trailingHorizontal($value));
        if ($count === 0) {
            return $line;
        }
        if ($count === strlen($value)) {
            array_pop($line);
        } else {
            $line[$index]['value'] = substr($value, 0, -$count);
        }
        $this->context->report($source, 'import-whitespace-normalized', 'Whitespace at the edge of a block removed');

        return $line;
    }

    /**
     * C2-H-043 read back: a no-break space run the renderer wrote for spaces is spaces again. The renderer writes a
     * run as `&nbsp;` only when it leads the line or covers two or more columns, and always takes the whole space and
     * tab run, so a lone interior no-break space or one next to a space or tab was authored and stays.
     *
     * @param array<array<string, mixed>> $nodes
     * @param bool $lead
     *
     * @return array<array<string, mixed>>
     */
    private static function verseSpaces(array $nodes, bool &$lead): array
    {
        foreach ($nodes as $k => $node) {
            if ($node['type'] === 'text') {
                $value = J::str($node, 'value');
                if (str_contains($value, "\u{00A0}")) {
                    $first = $lead;
                    $nodes[$k]['value'] = preg_replace_callback(
                        '/(?<![ \t\x{00A0}])\x{00A0}+(?![ \t\x{00A0}])/u',
                        static fn (array $m): string => $m[0][1] === 0 && $first || strlen($m[0][0]) > 2
                            ? str_repeat(' ', strlen($m[0][0]) >> 1) : $m[0][0],
                        $value,
                        flags: PREG_OFFSET_CAPTURE,
                    ) ?? $value;
                }
            } elseif (isset($node['children'])) {
                // An inline element's authored no-break space is not the line's renderer-written indent.
                $lead = false;
                $nodes[$k]['children'] = self::verseSpaces(J::nodes($node), $lead);
            }
            $lead = false;
        }

        return $nodes;
    }
}
