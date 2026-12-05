<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Node;

/**
 * Source positions and include line indexes for one render.
 *
 * @internal
 */
final class SourceLineState
{
    /**
     * Byte offsets of line starts in the main source.
     *
     * @var list<int>
     */
    private array $starts;

    /**
     * Byte offsets of line starts in included sources.
     *
     * @var array<string, list<int>>
     */
    private array $includes = [];

    public function __construct(private Node $document, private ?string $source)
    {
        $this->starts = $source === null ? [] : self::starts($source);
    }

    public function line(Node $node): ?int
    {
        if ($this->source === null) {
            $position = TreeDecoder::position($node);

            return is_array($position) && is_int($position['startLine'] ?? null) ? $position['startLine'] : null;
        }
        if ($node->start < 0) {
            return null;
        }
        $starts = $this->starts;
        $file = $node->file;
        if (isset($node->layout['lineFile'])) {
            $file = is_string($node->layout['lineFile']) && $node->layout['lineFile'] !== ''
                ? $node->layout['lineFile'] : null;
        }
        if ($file !== null && isset($this->document->includeSources[$file])) {
            $starts = $this->includes[$file] ??= self::starts($this->document->includeSources[$file]);
        }
        $lo = 0;
        $hi = count($starts) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($starts[$mid] <= $node->start) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo + 1;
    }

    /**
     * @return list<int>
     */
    private static function starts(string $source): array
    {
        $starts = [0];
        $pos = 0;
        while (($nl = strpos($source, "\n", $pos)) !== false) {
            $starts[] = $nl + 1;
            $pos = $nl + 1;
        }

        return $starts;
    }
}
