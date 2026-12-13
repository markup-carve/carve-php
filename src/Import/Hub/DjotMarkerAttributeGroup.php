<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Gives the Djot library its single-line marker attribute form for a wrapped source group.
 *
 * @internal
 */
final class DjotMarkerAttributeGroup
{
    /**
     * @param array<string> $lines
     * @param array<int>|null $lineMap
     * @param int $start
     * @param string $content
     *
     * @return array{array<string>, array<int>, int}|null The source view, line map and removed line count.
     */
    public function join(array $lines, ?array $lineMap, int $start, string $content): ?array
    {
        if (!DjotAttributeOpener::opens($content)) {
            return null;
        }
        $column = strlen($lines[$start]) - strlen($content);
        $parts = [rtrim($content, " \t")];
        $end = $start + 1;
        while (isset($lines[$end]) && strspn($lines[$end], " \t") > $column) {
            $part = ltrim($lines[$end], " \t");
            if ($part === '') {
                break;
            }
            $parts[] = rtrim($part, " \t");
            if (str_contains($part, '}') && DjotAttributeOpener::closes($parts)) {
                $lines[$start] = substr($lines[$start], 0, $column) . implode(' ', $parts);
                $map = $lineMap ?? array_keys($lines);
                $removed = $end - $start;
                array_splice($lines, $start + 1, $removed);
                array_splice($map, $start + 1, $removed);

                return [$lines, $map, $removed];
            }
            $end++;
        }

        return null;
    }
}
