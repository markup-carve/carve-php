<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListBlock;

/**
 * Give a task item's marker-line block its own virtual line at the box's content column.
 * The source-line map still points both lines at the authored marker line.
 *
 * @internal
 */
final class DjotTaskMarkerView
{
    public function __construct(private DjotListParser $lists)
    {
    }

    /**
     * @param array<string> $lines
     * @param array<int>|null $lineMap
     * @param int $start
     *
     * @return array{array<string>, array<int, int>, array<int, int>, array<int>}|null
     */
    public function split(array $lines, ?array $lineMap, int $start): ?array
    {
        $base = strspn($lines[$start], " \t");
        $first = $this->lists->parseListItemMarker(ltrim($lines[$start], " \t"));
        if ($first === null || $first['type'] !== ListBlock::TYPE_TASK) {
            return null;
        }
        $view = [];
        $sources = [];
        $original = [];
        $changed = false;
        $itemIndex = -1;
        $splitItems = [];
        foreach ($lines as $at => $line) {
            $item = $at >= $start && strspn($line, " \t") === $base
                ? $this->lists->parseListItemMarker(ltrim($line, " \t")) : null;
            if ($item !== null) {
                $itemIndex++;
            }
            $content = $item['content'] ?? '';
            $split = $item !== null && $item['type'] === ListBlock::TYPE_TASK
                && preg_match('/\A(?:[:>](?:[ \t]|$)|[-*+][ \t]|[0-9]+[.)][ \t]|\[\^[^\]\r\n]+\]:(?:[ \t]|$))/', $content) === 1;
            $source = $lineMap[$at] ?? $at;
            if ($split) {
                $changed = true;
                $splitItems[] = $itemIndex;
                $column = strlen($line) - strlen($content);
                $view[] = rtrim(substr($line, 0, $column), " \t");
                $sources[] = $source;
                $original[] = $at;
                $line = str_repeat(' ', $column) . $content;
            }
            $view[] = $line;
            $sources[] = $source;
            $original[] = $at;
        }

        return $changed ? [$view, $sources, $original, $splitItems] : null;
    }
}
