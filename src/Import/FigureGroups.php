<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-118, C2-B-127: a figure group nested anywhere inside another one becomes the div that source reads for it,
 * reported at its `<figure>`.
 *
 * @internal
 */
final class FigureGroups
{
    /**
     * The `<figure>` a figure group was read from, removed again by `repair()`.
     *
     * @var string
     */
    public const SOURCE = "\0figure";

    /**
     * @param array<string, mixed> $group
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<string, mixed>
     */
    public static function mark(array $group, HtmlNode $node, ImportContext $context): array
    {
        $group[self::SOURCE] = $node;
        $context->figureGroups = true;

        return $group;
    }

    /**
     * One pre-order walk over the finished tree, so the reports follow the source.
     *
     * @param array<array<string, mixed>> $nodes
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<array<string, mixed>>
     */
    public static function repair(array $nodes, ImportContext $context): array
    {
        if (!$context->figureGroups) {
            return $nodes;
        }
        self::walk($nodes, false, $context);

        return J::nodes(['children' => $nodes]);
    }

    /**
     * @param array<mixed> $list
     * @param bool $inside
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    private static function walk(array &$list, bool $inside, ImportContext $context): void
    {
        foreach ($list as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $group = ($value['type'] ?? null) === 'figure_group';
            if ($group) {
                $source = $value[self::SOURCE] ?? null;
                unset($value[self::SOURCE]);
                if ($inside) {
                    if ($source instanceof HtmlNode) {
                        $context->report($source, 'import-structure-repaired', 'A figure group inside a figure group read as a div');
                    }
                    $value = self::div($value);
                }
            }
            self::walk($value, $inside || $group, $context);
            $list[$key] = $value;
        }
    }

    /**
     * @param array<mixed> $group
     *
     * @return array<string, mixed>
     */
    private static function div(array $group): array
    {
        $caption = $group['caption'] ?? null;
        $children = is_array($group['children'] ?? null) ? $group['children'] : [];
        if (is_array($caption) && is_array($caption['children'] ?? null)) {
            $children = array_merge($children, $caption['children']);
        }
        $attrs = J::attrs($group);
        $attrs['classes'] = array_merge(['figure'], J::classes($attrs));
        unset($group['type'], $group['children'], $group['caption'], $group['attrs']);
        /** @var array<string, mixed> $rest */
        $rest = $group;

        return ['type' => 'div', 'children' => $children, 'attrs' => $attrs] + $rest;
    }
}
