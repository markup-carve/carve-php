<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The source range a render loss reports: the node's, narrowed to the dropped key or the denied URL.
 *
 * @internal
 */
final class RenderLossRange
{
    /**
     * @param string|null $source
     * @param array{code: string, node: \MarkupCarve\Carve\Node|null, slots: array<string, string|int>} $entry
     *
     * @return array{int, int}
     */
    public function of(?string $source, array $entry): array
    {
        $node = $entry['node'];
        if ($source === null || $node === null || $node->start < 0) {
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
            $url = $node->f[$node->kind === NodeType::Image ? 'src' : 'href'] ?? null;
            $at = is_string($url) ? strpos($source, $url, $start) : false;
            if ($at !== false && $at < $end) {
                $start = $at;
                $end = $at + strlen($url);
            }
        }

        return [$start, $end];
    }
}
