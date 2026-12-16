<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class InlineEdits
{
    /**
     * @var array<string, string>
     */
    public const SEPARATOR = ['type' => 'comment', 'form' => 'braced', 'value' => ''];

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $type
     * @param bool $caption
     */
    public static function loose(array $nodes, string $type, bool $caption): bool
    {
        if ($type === 'line' && count(EditorLines::split([['type' => 'line', 'children' => $nodes]])) > 1) {
            return true;
        }

        return self::tidy($nodes, $type, false, $caption) !== $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $type
     * @param bool $spaces
     * @param bool $caption
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tidy(array $nodes, string $type, bool $spaces = false, bool $caption = false): array
    {
        if (!$spaces && $type === 'cell_paragraph') {
            self::trimEnd($nodes);
        }
        // Before the comments: a space that goes anyway is no reason to brace one.
        if (!$spaces && $type !== 'line') {
            $nodes = self::edges($nodes);
        }
        $nodes = self::separate($nodes);
        if ($type === 'paragraph' && !$caption && isset($nodes[0]) && EditorComments::line($nodes[0]) && !isset($nodes[0]['$host'])) {
            EditorComments::brace($nodes[0]);
        }

        return $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return array<int, array<string, mixed>>
     */
    public static function title(array $nodes): array
    {
        self::trimEnd($nodes);

        return self::separate($nodes);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return array<int, array<string, mixed>>
     */
    private static function separate(array $nodes): array
    {
        $last = count($nodes) - 1;
        if ($last > 0 && EditorComments::line($nodes[$last - 1]) && self::blank($nodes[$last])) {
            array_pop($nodes);
        }
        $nodes = self::siblings($nodes, '');
        $previous = null;
        self::abbreviations($nodes, $previous);
        EditorQuotes::turn($nodes);

        return $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $parent
     *
     * @return array<int, array<string, mixed>>
     */
    private static function siblings(array $nodes, string $parent): array
    {
        $out = [];
        foreach ($nodes as $at => $node) {
            if (isset($node['$host'])) {
                $out[] = $node;

                continue;
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::siblings(Kit::nodes($node['children']), Kit::str($node['type'] ?? null));
            }
            $next = $nodes[$at + 1] ?? null;
            if (EditorComments::line($node)) {
                if ($next === null ? $parent !== '' : ($next['type'] ?? null) !== 'soft_break') {
                    EditorComments::brace($node);
                } else {
                    self::beforeComment($out, $node);
                }
            }
            self::append($out, $node);
        }

        return InlineNames::separate($out, $parent === 'underline' ? '_' : '');
    }

    /**
     * @param array<int, array<string, mixed>> $out
     * @param array<string, mixed> $node
     */
    private static function append(array &$out, array $node): void
    {
        $at = count($out) - 1;
        $before = $out[$at]['type'] ?? null;
        $type = $node['type'] ?? null;
        if (Kit::map($out[$at]['attrs'] ?? null) !== [] || isset($out[$at]['$host'])) {
            $out[] = $node;

            return;
        }
        $literal = $before === 'math' || $before === 'literal_inline';
        if ($type === 'raw_inline' && ($literal || $before === 'code')) {
            $out[] = self::SEPARATOR;
        }
        if ($type === 'code' && $before === 'code') {
            if (!self::plain($out[$at]) && !self::plain($node)) {
                $out[] = self::SEPARATOR;
                $out[] = $node;

                return;
            }
            if (is_string($out[$at]['value'] ?? null)) {
                $out[$at]['value'] .= Kit::str($node['value'] ?? null);
            }
            $out[$at] += $node;

            return;
        }
        if ($type === 'code' && $literal) {
            $value = Kit::str($node['value'] ?? null);
            $spaces = strspn($value, ' ');
            if ($spaces > 0 && $spaces < strlen($value)) {
                $out[] = ['type' => 'text', 'value' => substr($value, 0, $spaces)];
                $node['value'] = substr($value, $spaces);
            } else {
                $out[] = self::SEPARATOR;
            }
        }
        $out[] = $node;
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function plain(array $node): bool
    {
        return count($node) === (isset($node['$pointer']) ? 3 : 2) && is_string($node['value'] ?? null);
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function blank(array $node): bool
    {
        return ($node['type'] ?? null) === 'text' && !isset($node['$host']) && self::plain($node)
            && trim(Kit::str($node['value'] ?? null), " \t") === '';
    }

    private static function endsWord(string $word): bool
    {
        return preg_match('/[\p{L}\p{N}]$/uD', $word) === 1;
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function continues(array $node): bool
    {
        return match ($node['type'] ?? null) {
            'text', 'abbreviation' => preg_match('/^[\p{L}\p{N}]/u', EditorQuotes::source($node)) === 1,
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $node
     */
    public static function asText(array &$node): void
    {
        $node['type'] = 'text';
        $node['value'] = $node['key'] ?? '';
        unset($node['key'], $node['namespace'], $node['expansion']);
    }

    private static function mark(string $type): bool
    {
        return $type !== 'inline_footnote' && isset(Kit::MARKS[$type]);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array{node: array<array-key, mixed>}|null $previous
     */
    private static function abbreviations(array &$nodes, ?array &$previous): void
    {
        foreach ($nodes as &$node) {
            $type = Kit::str($node['type'] ?? null);
            if (isset($node['$host'])) {
                $previous = null;
            } elseif ($type === 'text' || $type === 'abbreviation') {
                if (($previous['node']['type'] ?? null) === 'abbreviation' && self::continues($node)) {
                    self::asText($previous['node']);
                }
                if ($type === 'abbreviation' && self::endsWord(EditorQuotes::source(Kit::map($previous['node'] ?? null)))) {
                    self::asText($node);
                }
                $previous = ['node' => &$node];
            } elseif ($type !== 'comment') {
                $mark = self::mark($type) && is_array($node['children'] ?? null);
                if (!$mark) {
                    $previous = null;
                }
                if (is_array($node['children'] ?? null)) {
                    $children = Kit::nodes($node['children']);
                    self::abbreviations($children, $previous);
                    $node['children'] = $children;
                }
                if (!$mark) {
                    $previous = null;
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<string, mixed> $comment
     */
    private static function beforeComment(array &$nodes, array &$comment): void
    {
        $at = count($nodes) - 1;
        while ($at >= 0 && self::blank($nodes[$at])) {
            array_pop($nodes);
            $at--;
        }
        if (($nodes[$at]['type'] ?? null) !== 'text' || isset($nodes[$at]['$host'])) {
            return;
        }
        $value = rtrim(Kit::str($nodes[$at]['value'] ?? null), " \t");
        if ($value === '') {
            EditorComments::brace($comment);
        } else {
            $nodes[$at]['value'] = $value;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     */
    private static function trimEnd(array &$nodes): void
    {
        while ($nodes !== []) {
            $at = count($nodes) - 1;
            if (isset($nodes[$at]['$host'])) {
                return;
            }
            $type = $nodes[$at]['type'] ?? null;
            if ($type === 'text') {
                $nodes[$at]['value'] = rtrim(Kit::str($nodes[$at]['value'] ?? null), " \t");
                if ($nodes[$at]['value'] !== '') {
                    return;
                }
            } elseif ($type !== 'soft_break') {
                return;
            }
            array_pop($nodes);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param bool $nested
     *
     * @return array<int, array<string, mixed>>
     */
    private static function edges(array $nodes, bool $nested = false): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $at = count($out) - 1;
            $before = $out[$at]['type'] ?? null;
            $starts = in_array($before, ['soft_break', 'hard_break'], true) || (!$nested && $at < 0);
            $type = Kit::str($node['type'] ?? null);
            if (isset($node['$host'])) {
                $out[] = $node;

                continue;
            }
            if ($starts && $type === 'soft_break') {
                continue;
            }
            if (self::mark($type) && is_array($node['children'] ?? null)) {
                $node['children'] = self::edges(Kit::nodes($node['children']), true);
            }
            if ($starts && $type === 'text') {
                $node['value'] = ltrim(Kit::str($node['value'] ?? null), " \t");
                if ($node['value'] === '') {
                    continue;
                }
            }
            $out[] = $node;
        }
        if (!$nested) {
            self::trimBreaks($out);
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     */
    private static function trimBreaks(array &$nodes): void
    {
        $at = count($nodes) - 1;
        while (($nodes[$at]['type'] ?? null) === 'soft_break' && !isset($nodes[$at]['$host'])) {
            array_pop($nodes);
            $at--;
        }
    }
}
