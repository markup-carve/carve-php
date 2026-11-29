<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Inline\Chars;

final class GfmAbbreviationResolution
{
    /**
     * Inline parents whose children share one visible word flow.
     *
     * @var array<string, true>
     */
    private const FLOWS = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'span' => true,
        'link' => true,
        'inline_footnote' => true,
        'small_caps' => true,
    ];

    /**
     * @param array<mixed> $children
     *
     * @return array<mixed>
     */
    public static function resolve(array $children): array
    {
        return self::blocks($children, []);
    }

    /**
     * @param array<mixed> $children
     * @param array<string, string> $inherited
     *
     * @return array<mixed>
     */
    private static function blocks(array $children, array $inherited): array
    {
        $terms = [];
        foreach ($children as $child) {
            if (is_array($child) && ($child['type'] ?? null) === 'abbreviation_def' && is_string($child['key'] ?? null)) {
                $terms[$child['key']] ??= is_string($child['expansion'] ?? null) ? $child['expansion'] : '';
            }
        }
        $terms += $inherited;
        foreach ($children as &$child) {
            if (!is_array($child) || !is_array($child['children'] ?? null)) {
                continue;
            }
            if (self::isFlow($child)) {
                $child['children'] = self::inlines($child['children'], $terms);
            } else {
                $child['children'] = self::blocks($child['children'], $terms);
            }
        }
        unset($child);

        return $children;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, string> $terms
     * @param int $after
     * @param int $before
     *
     * @return array<mixed>
     */
    private static function inlines(array $nodes, array $terms, int $before = -1, int $after = -1): array
    {
        if ($terms === []) {
            return $nodes;
        }
        $following = [];
        $next = $after;
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $following[$i] = $next;
            $next = self::first($nodes[$i], $next);
        }
        $out = [];
        $previous = $before;
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                $out[] = $node;

                continue;
            }
            if (($node['type'] ?? null) === 'text' && is_string($node['value'] ?? null)) {
                array_push($out, ...self::split($node['value'], $terms, $previous, $following[$i]));
                $previous = Chars::before($node['value'], strlen($node['value']));
            } else {
                if (self::isFlow($node) && is_array($node['children'] ?? null)) {
                    $innerBefore = $node['type'] === 'inline_footnote' ? -1 : $previous;
                    $innerAfter = $node['type'] === 'inline_footnote' ? -1 : $following[$i];
                    $node['children'] = self::inlines($node['children'], $terms, $innerBefore, $innerAfter);
                }
                $out[] = $node;
                $previous = self::last($node, $previous);
            }
        }

        return $out;
    }

    /**
     * @param string $value
     * @param array<string, string> $terms
     * @param int $after
     * @param int $before
     *
     * @return array<array<string, mixed>>
     */
    private static function split(string $value, array $terms, int $before, int $after): array
    {
        preg_match_all('/[A-Za-z0-9]+/', $value, $matches, PREG_OFFSET_CAPTURE);
        $out = [];
        $end = 0;
        foreach ($matches[0] as [$word, $at]) {
            $right = $at + strlen($word);
            $leftCp = $at === 0 ? $before : Chars::before($value, $at);
            $rightCp = $right === strlen($value) ? $after : Chars::at($value, $right);
            if (!isset($terms[$word]) || Chars::isWord($leftCp) || Chars::isWord($rightCp)) {
                continue;
            }
            if ($at > $end) {
                $out[] = ['type' => 'text', 'value' => substr($value, $end, $at - $end)];
            }
            $out[] = ['type' => 'abbreviation', 'key' => $word, 'namespace' => 'abbr', 'expansion' => $terms[$word]];
            $end = $right;
        }
        if ($end < strlen($value)) {
            $out[] = ['type' => 'text', 'value' => substr($value, $end)];
        }

        return $out;
    }

    private static function first(mixed $node, int $fallback): int
    {
        if (!is_array($node)) {
            return -1;
        }
        $visible = self::visibleValue($node);
        if ($visible !== null) {
            return $visible === '' ? $fallback : Chars::at($visible, 0);
        }
        if (($node['type'] ?? null) === 'comment') {
            return $fallback;
        }
        if (!self::isFlow($node) || $node['type'] === 'inline_footnote' || !is_array($node['children'] ?? null)) {
            return -1;
        }
        foreach ($node['children'] as $child) {
            $found = self::first($child, $fallback);
            if ($found !== $fallback) {
                return $found;
            }
        }

        return $fallback;
    }

    private static function last(mixed $node, int $fallback): int
    {
        if (!is_array($node)) {
            return -1;
        }
        $visible = self::visibleValue($node);
        if ($visible !== null) {
            return $visible === '' ? $fallback : Chars::before($visible, strlen($visible));
        }
        if (($node['type'] ?? null) === 'comment') {
            return $fallback;
        }
        if (!self::isFlow($node) || $node['type'] === 'inline_footnote' || !is_array($node['children'] ?? null)) {
            return -1;
        }
        foreach (array_reverse($node['children']) as $child) {
            $found = self::last($child, $fallback);
            if ($found !== $fallback) {
                return $found;
            }
        }

        return $fallback;
    }

    /**
     * @param array<mixed> $node
     */
    private static function isFlow(array $node): bool
    {
        $type = $node['type'] ?? null;

        return is_string($type) && isset(self::FLOWS[$type]);
    }

    /**
     * @param array<mixed> $node
     */
    private static function visibleValue(array $node): ?string
    {
        $type = $node['type'] ?? null;
        $value = $type === 'text' ? ($node['value'] ?? null)
            : ($type === 'abbreviation' ? ($node['key'] ?? null) : null);

        return is_string($value) ? $value : null;
    }
}
