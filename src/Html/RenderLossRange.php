<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\LinkTail;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;

/**
 * The source range a render loss reports: the node's, narrowed to the dropped key or the denied URL.
 *
 * @internal
 */
final class RenderLossRange
{
    /**
     * @var array<string, array{0: int, 1: int}> One direct destination per authored span in this render.
     */
    private array $destinations = [];

    /**
     * @var array<string, self> The ranges in each included file, whose offsets are its own.
     */
    private array $files = [];

    /**
     * The ranges in the source, or in an included file.
     */
    public function in(?string $file): self
    {
        return $file === null ? $this : $this->files[$file] ??= new self();
    }

    /**
     * The render losses of `$log`, each noted at its node; a loss on a node the snippet expansion placed is noted at the
     * authored node it stands for (C2-A-173).
     */
    public function findings(RenderLog $log, ?string $source, Node $doc): Findings
    {
        $this->destinations = [];
        $this->files = [];
        $ranges = new DeniedRanges($doc);
        $losses = new Findings();
        $placement = new Placement();
        foreach ($log->entries as $entry) {
            $node = $entry['node'] === null ? null : $placement->standIn($entry['node']);
            [$start, $end] = $this->of($source, $entry, $node, $ranges, $doc->includeSources);
            $losses->add($entry['code'], $node, $entry['file'] ?? $node?->file, $start, $end, $entry['message']);
        }

        return $losses;
    }

    /**
     * @param string|null $source
     * @param array{code: string, slots: array<string, string|int>} $entry
     * @param \MarkupCarve\Carve\Node|null $node The node the loss is located at.
     * @param \MarkupCarve\Carve\Html\DeniedRanges $ranges
     * @param array<string, string> $files The text of each included file, by id.
     *
     * @return array{int, int}
     */
    private function of(?string $source, array $entry, ?Node $node, DeniedRanges $ranges, array $files): array
    {
        $text = $node?->file === null ? null : $files[$node->file] ?? null;
        if ($text !== null && $node->start >= 0 && $entry['code'] === 'destination-denied') {
            return $this->in($node->file)->denied($text, $entry['slots'], $node, $ranges);
        }
        if ($text !== null && $node->start >= 0 && $entry['code'] === 'carrier-attribute-dropped') {
            // The definition may stand in another file, so the reference is the place.
            return $this->inherits($node, (string)($entry['slots']['key'] ?? ''))
                ? [$node->start, $node->end] : $this->ownAttribute($text, $entry['slots'], $node);
        }
        // C2-N-063: a node of an included file is ranged in that file, by its own position, not by a search of the source.
        if ($source === null || $node === null || $node->start < 0 || $node->file !== null) {
            return [-1, -1];
        }
        $start = $node->start;
        $end = $node->end;
        if ($entry['code'] === 'carrier-attribute-dropped') {
            $definition = $this->attributeDefinition($node, (string)($entry['slots']['key'] ?? ''), $ranges);
            if ($definition !== null) {
                return $this->droppedRange($source, $entry['slots'], $definition->startOffset, $definition->endOffset, [], false);
            }

            return $this->ownAttribute($source, $entry['slots'], $node);
        }
        if ($entry['code'] === 'destination-denied') {
            return $this->denied($source, $entry['slots'], $node, $ranges);
        }

        return [$start, $end];
    }

    /**
     * @param string $source The text of the node's file.
     * @param array<string, string|int> $slots
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Html\DeniedRanges $ranges
     *
     * @return array{int, int}
     */
    private function denied(string $source, array $slots, Node $node, DeniedRanges $ranges): array
    {
        $key = $node->f['key'] ?? null;
        $key = is_string($key) ? $key : null;
        $used = $node->linkDefinition;
        $used = $used === null || $used->file !== $node->file || $used->start < 0 ? null : new ByteRange($used->start, $used->end);
        $range = $ranges->locate($source, $key, $slots, $node->start, $node->end, $node->file, $used);
        if ($range !== null) {
            return [$range->startOffset, $range->endOffset];
        }
        // The destination of a reference with no definition in its included file stands in a file further out.
        if (isset($slots['attribute']) || ($node->file !== null && $key !== null)) {
            return [$node->start, $node->end];
        }

        return $this->nodeDestination($source, $node, $node->start, $node->end);
    }

    /**
     * @param string $source The text of the node's file.
     * @param array<string, string|int> $slots
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array{int, int}
     */
    private function ownAttribute(string $source, array $slots, Node $node): array
    {
        $literal = in_array($node->kind, [NodeType::CodeBlock, NodeType::RawBlock, NodeType::BlockExtension], true);

        return $this->droppedRange($source, $slots, $node->start, $node->end, $this->childPlaces($node), $literal);
    }

    /**
     * C2-H-010: a reference takes the attributes it does not have itself from its definition.
     */
    private function attributeDefinition(Node $node, string $name, DeniedRanges $ranges): ?ByteRange
    {
        $key = $node->f['key'] ?? null;

        return is_string($key) && $this->inherits($node, $name) ? $ranges->definition($key) : null;
    }

    private function inherits(Node $node, string $name): bool
    {
        if (!is_string($node->f['key'] ?? null) || !in_array($node->kind, [NodeType::Link, NodeType::Image], true)) {
            return false;
        }
        foreach ($node->attrs()->pairs ?? [] as [$own]) {
            if (strcasecmp($own, $name) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-138: the key and the value of the dropped attribute, or the node where the source does not hold it.
     *
     * @param string $source
     * @param array<string, string|int> $slots
     * @param int $start
     * @param int $end
     * @param list<array{int, int}> $children The offsets of the child nodes in `$source`.
     * @param bool $literal Whether the node ends with literal text.
     *
     * @return array{int, int}
     */
    public function droppedRange(string $source, array $slots, int $start, int $end, array $children, bool $literal): array
    {
        $places = [];
        foreach ($children as [$from, $to]) {
            $places[] = [$from - $start, $to - $start];
        }
        $range = (new WrittenAttributes(substr($source, $start, $end - $start)))
            ->own((string)($slots['key'] ?? ''), (string)($slots['value'] ?? ''), $places, $literal);

        return $range === null ? [$start, $end] : [$start + $range->startOffset, $start + $range->endOffset];
    }

    /**
     * @return list<array{int, int}>
     */
    private function childPlaces(Node $node): array
    {
        $places = [];
        foreach (Walk::allKids($node) as $child) {
            if ($child->start < 0 || $child->file !== $node->file) {
                continue;
            }
            // The code block in the fallback of a claimed fence is the node itself.
            if ($child->kind === NodeType::CodeBlock && $node->kind === NodeType::BlockExtension && $child->end === $node->end) {
                return $this->childPlaces($child);
            }
            $places[] = [$child->start, $child->end];
        }

        return $places;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function nodeDestination(string $source, Node $node, int $start, int $end): array
    {
        $url = $node->f[$node->kind === NodeType::Image ? 'src' : 'href'] ?? null;
        if (!is_string($url)) {
            return [$start, $end];
        }
        if (!in_array($node->kind, [NodeType::Image, NodeType::Link], true) || isset($node->f['refForm'])) {
            return $this->literalRange($source, $url, $start, $end);
        }
        $children = $node->children ?? [];
        $labelEnd = $children === [] ? null : $children[array_key_last($children)]->end;
        $alt = $node->f['alt'] ?? null;

        return $this->destinationRange($source, $url, $start, $end, $labelEnd, is_string($alt) ? $alt : null);
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function destinationRange(string $source, string $url, int $start, int $end, ?int $labelEnd, ?string $alt): array
    {
        $key = $start . ':' . $end;
        if (isset($this->destinations[$key])) {
            return $this->destinations[$key];
        }

        return $this->destinations[$key] = $this->directRange($source, $url, $start, $end, $labelEnd, $alt);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function directRange(string $source, string $url, int $start, int $end, ?int $labelEnd, ?string $alt): array
    {
        if (($source[$start] ?? '') === '<') {
            return $this->literalRange($source, $url, $start, $end);
        }
        $base = $this->labelEnd($source, $start, $end, $labelEnd);
        $raw = substr($source, $base, $end - $base);
        if (str_contains($raw, '](')) {
            $span = (new LinkTail($raw, strlen($raw)))->destinationSpan($url, substr_count($alt ?? '', ']'));
            if ($span !== null) {
                return [$base + $span[0], $base + $span[1]];
            }
        }

        return $this->literalRange($source, $url, $start, $end);
    }

    private function labelEnd(string $source, int $start, int $end, ?int $labelEnd): int
    {
        if ($labelEnd !== null && $labelEnd > $start && $labelEnd < $end) {
            return $labelEnd;
        }
        if (($source[$start] ?? '') !== '[' || ($source[$start + 1] ?? '') === ']') {
            return $start;
        }
        $nodes = InlineRunner::parse($source, [$start, $end], new InlineContext());
        $children = $nodes[0]->children ?? [];

        return $children === [] ? $start : $children[array_key_last($children)]->end;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function literalRange(string $source, string $url, int $start, int $end): array
    {
        $at = strpos($source, $url, $start);

        return $at === false || $at >= $end ? [$start, $end] : [$at, $at + strlen($url)];
    }
}
