<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Inline\LinkTail;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Placement;

/**
 * The source range a render loss reports: the node's, narrowed to the dropped key or the denied URL.
 *
 * @internal
 */
final class RenderLossRange
{
    /**
     * The render losses of `$log`, each noted at its node; a loss on a node the snippet expansion placed is noted at the
     * authored node it stands for (C2-A-173).
     */
    public function findings(RenderLog $log, ?string $source): Findings
    {
        $losses = new Findings();
        $placement = new Placement();
        foreach ($log->entries as $entry) {
            $node = $entry['node'] === null ? null : $placement->standIn($entry['node']);
            [$start, $end] = $this->of($source, $entry, $node);
            $losses->add($entry['code'], $node, $entry['file'] ?? $node?->file, $start, $end, $entry['message']);
        }

        return $losses;
    }

    /**
     * @param string|null $source
     * @param array{code: string, slots: array<string, string|int>} $entry
     * @param \MarkupCarve\Carve\Node|null $node The node the loss is located at.
     *
     * @return array{int, int}
     */
    private function of(?string $source, array $entry, ?Node $node): array
    {
        // C2-N-063: a node of an included file is ranged in that file, by its own position, not by a search of the source.
        if ($source === null || $node === null || $node->start < 0 || $node->file !== null) {
            return [-1, -1];
        }
        $start = $node->start;
        $end = $node->end;
        if ($entry['code'] === 'carrier-attribute-dropped') {
            $key = $entry['slots']['key'] ?? null;
            $at = is_string($key) ? stripos($source, $key, $start) : false;
            if ($at !== false && $at < $end) {
                $start = $at;
                $close = strpos($source, '}', $at);
                $end = $close === false ? $at + strlen($key) : $close;
            }
        } elseif ($entry['code'] === 'destination-denied') {
            return $this->nodeDestination($source, $node, $start, $end);
        }

        return [$start, $end];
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
        $base = $labelEnd !== null && $labelEnd >= $start && $labelEnd < $end ? $labelEnd : $start;
        $raw = substr($source, $base, $end - $base);
        if (str_contains($raw, '](')) {
            $span = (new LinkTail($raw, strlen($raw)))->destinationSpan($url, substr_count($alt ?? '', ']'));
            if ($span !== null) {
                return [$base + $span[0], $base + $span[1]];
            }
        }

        return $this->literalRange($source, $url, $start, $end);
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
