<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class InlineNames
{
    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $closer
     *
     * @return array<int, array<string, mixed>>
     */
    public static function separate(array $nodes, string $closer): array
    {
        $out = [];
        $last = '';
        foreach ($nodes as $at => $node) {
            $type = $node['type'] ?? null;
            if ($type === 'comment' && ($node['form'] ?? null) === 'braced') {
                $out[] = $node;

                continue;
            }
            $separator = false;
            if (!isset($node['$host']) && in_array($type, ['tag', 'mention', 'symbol'], true)) {
                $source = self::source($node);
                if (preg_match('/[\p{L}\p{N}]$/uD', $last) && $source !== null && !isset($node['attrs'])) {
                    $node['type'] = 'text';
                    $node['value'] = $source;
                    unset($node['name'], $node['kind'], $node['target']);
                } else {
                    $separator = $type !== 'symbol' && self::runsOn(self::word($node), $nodes, $at, $closer);
                }
            }
            $last = self::word($node);
            $out[] = $node;
            if ($separator) {
                $out[] = InlineEdits::SEPARATOR;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function word(array $node): string
    {
        return Kit::str(match ($node['type'] ?? null) {
            'text' => $node['value'] ?? null,
            'abbreviation' => $node['key'] ?? null,
            'tag' => $node['name'] ?? null,
            'mention' => $node['target'] ?? null,
            default => '',
        });
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function source(array $node): ?string
    {
        $name = Kit::str($node['name'] ?? null);

        return match ($node['type'] ?? null) {
            'tag' => '#' . $name,
            'symbol' => ':' . $name . ':',
            default => ($node['kind'] ?? null) === 'user' ? '@' . self::word($node) : null,
        };
    }

    /**
     * @param string $part
     * @param array<int, array<string, mixed>> $nodes
     * @param int $at
     * @param string $closer
     */
    private static function bare(string $part, array $nodes, int $at, string $closer): bool
    {
        if ($closer === '' || !preg_match('/^[.-]+$/D', $part) || str_contains($part, '--') || str_contains($part, '..')) {
            return false;
        }
        while (isset($nodes[$at]) && preg_match('/^[.-]+$/D', EditorQuotes::source($nodes[$at]))) {
            $at++;
        }

        return !isset($nodes[$at]);
    }

    /**
     * @param string $name
     * @param array<int, array<string, mixed>> $nodes
     * @param int $at
     * @param string $closer
     */
    private static function runsOn(string $name, array $nodes, int $at, string $closer): bool
    {
        $next = $nodes[$at + 1] ?? null;
        $tail = EditorQuotes::source($next ?? []);
        $typed = $next !== null && ($next['type'] ?? null) !== 'smart_punctuation';
        if ($typed && !self::bare($tail, $nodes, $at + 2, $closer)) {
            return preg_match('/^[\p{L}\p{N}\p{M}]/u', $tail) === 1;
        }
        $part = $tail;
        $end = $at + 2;
        while (isset($nodes[$end]) && preg_match('/^[\w.-]*$/D', $part)) {
            $part = EditorQuotes::source($nodes[$end]);
            if ($part === '') {
                break;
            }
            $tail .= $part;
            $end++;
        }
        $source = $name . $tail . (isset($nodes[$end]) ? '' : $closer);
        preg_match('/^[\w.-]*/', $source, $match);
        $run = $match[0] ?? '';
        if (preg_match('/^[\p{L}\p{N}\p{M}]/u', substr($source, strlen($run)))) {
            return true;
        }
        preg_match('/^[\w-]+(?:\.[\w-]+)*/', $run, $match);

        return rtrim($match[0] ?? '', '.-') !== $name;
    }
}
