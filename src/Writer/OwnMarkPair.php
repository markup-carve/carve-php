<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-125 case five: where the bare parse misses an emphasis or strong because a construct of another kind opens in
 * its content, the first bare mark of the pair's own kind in that content takes the backslash. The local plan escapes
 * the other kind but does not see the missed pair, so such a tree goes to the rounds.
 *
 * @internal
 */
final class OwnMarkPair
{
    /**
     * @var array<string, string>
     */
    private const MARKS = ['emphasis' => '/', 'strong' => '*'];

    /**
     * Whether the local write escaped a character of another kind in a text inside an emphasis or strong whose own
     * texts hold its mark. Only the ancestors of the escaped texts are read.
     *
     * @param array<string, mixed> $tree
     * @param array<string, array<int, true>> $escapes The local write's escapes by text path.
     */
    public static function atRisk(array $tree, array $escapes): bool
    {
        foreach ($escapes as $path => $offsets) {
            $ancestors = [];
            $own = '{}';
            $node = $tree;
            foreach (explode('/', ltrim($path, '/')) as $step) {
                if (is_array($node) && is_string($node['type'] ?? null) && isset(self::MARKS[$node['type']])) {
                    $ancestors[] = $node;
                    $own .= self::MARKS[$node['type']];
                }
                $node = is_array($node) ? $node[ctype_digit($step) ? (int)$step : $step] ?? null : null;
            }
            if ($ancestors !== [] && self::otherKind($node, $offsets, $own) && self::holdsOwnMark($ancestors)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an escape in `$text` is of another kind than the braces and marks `$own` of the pairs around it.
     *
     * @param mixed $text
     * @param array<int, true> $offsets
     * @param string $own
     */
    private static function otherKind(mixed $text, array $offsets, string $own): bool
    {
        $value = is_array($text) && is_string($text['value'] ?? null) ? $text['value'] : '';
        foreach (array_keys($offsets) as $at) {
            if (isset($value[$at]) && !str_contains($own, $value[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<mixed>> $pairs
     */
    private static function holdsOwnMark(array $pairs): bool
    {
        foreach ($pairs as $pair) {
            $mark = self::MARKS[is_string($pair['type'] ?? null) ? $pair['type'] : ''] ?? '';
            foreach (is_array($pair['children'] ?? null) ? $pair['children'] : [] as $child) {
                $text = is_array($child) && ($child['type'] ?? null) === 'text' ? $child['value'] ?? null : null;
                if ($mark !== '' && is_string($text) && str_contains($text, $mark)) {
                    return true;
                }
            }
        }

        return false;
    }
}
