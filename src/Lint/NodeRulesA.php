<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The node rules of carve-js `lint/structure.ts`, first half.
 *
 * @internal
 */
final class NodeRulesA
{
    /**
     * @param string $text
     * @param string $mark
     * @param string $id
     * @param int|null $work
     *
     * @return array<array{0: int, 1: int}>
     */
    public static function pairRanges(string $text, string $mark, string $id, ?int &$work = null): array
    {
        return PairRanges::find($text, $mark, $id, $work);
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function substitutionArrow(array $node, string $path, Context $c): void
    {
        if (($node['type'] ?? null) !== 'strike') {
            return;
        }
        foreach (Support::kids($node) as $child) {
            if (($child['type'] ?? null) !== 'text') {
                continue;
            }
            $raw = Support::raw($child, $c);
            $at = strpos($raw, '~>');
            while ($at !== false) {
                $slashes = 0;
                for ($before = $at - 1; $before >= 0 && $raw[$before] === '\\'; $before--) {
                    $slashes++;
                }
                if ($slashes % 2 === 0) {
                    Support::reportNode('deprecated-substitution-arrow', $node, $path, $c);

                    return;
                }
                $at = strpos($raw, '~>', $at + 2);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function bidiControl(array $node, string $path, Context $c): void
    {
        if (!in_array($node['type'] ?? null, ['text', 'code', 'code_block', 'math'], true)) {
            return;
        }
        if (str_contains($path, '/title/')) {
            return;
        }
        $range = Support::bounds($node);
        if ($range === null) {
            return;
        }
        $text = substr($c->source, $range[0], $range[1] - $range[0]);
        if ($node['type'] === 'code_block' && !isset($c->options['payload'])) {
            $feed = strpos($text, "\n");
            if ($feed === false) {
                return;
            }
            $range[0] += $feed + 1;
            $text = substr($text, $feed + 1, strlen(Support::str($node, 'value') ?? ''));
        }
        if (preg_match_all('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return;
        }
        foreach ($matches[0] as [$char, $at]) {
            $code = strtoupper(str_pad(dechex(mb_ord($char, 'UTF-8') ?: 0), 4, '0', STR_PAD_LEFT));
            $c->report('bidi-control-in-source', $range[0] + $at, $range[0] + $at + strlen($char), $path, ['code' => $code]);
        }
    }

    /**
     * The complete 0.1.13 alignment spelling at the start of a cell.
     *
     * @return array{prefix: string, braced: string}|null
     */
    public static function oldAlignmentRun(string $source): ?array
    {
        $mark = self::oldAlignmentPrefix($source);
        if ($mark === '') {
            return null;
        }
        $block = '';
        $offset = strlen($mark);
        if (($source[$offset] ?? '') === '{') {
            $end = strpos($source, '}', $offset);
            if ($end === false) {
                return null;
            }
            $block = substr($source, $offset + 1, $end - $offset - 1);
            if (str_contains($block, '{')) {
                return null;
            }
        }
        $prefix = $block === '' && ($source[$offset] ?? '') !== '{' ? $mark : substr($source, 0, $offset + strlen($block) + 2);
        $after = $source[strlen($prefix)] ?? '';
        if (($after !== ' ' && $after !== "\t") || self::jsTrim(substr($source, strlen($prefix))) === '') {
            return null;
        }

        return ['prefix' => $prefix, 'braced' => '{' . $mark . (self::jsTrim($block) === '' ? '' : ' ' . self::jsTrim($block)) . '}'];
    }

    private static function oldAlignmentPrefix(string $source): string
    {
        $first = $source[0] ?? '';
        $second = $source[1] ?? '';
        $vertical = $second === '^' || $second === 'v' || $second === '~';
        if (in_array($first, ['<', '>', '~'], true)) {
            return $first . ($vertical ? $second : '');
        }

        return $first === '?' && $vertical ? '?' . $second : '';
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function collectFragment(array $node, string $path, Context $c): void
    {
        if (($node['type'] ?? null) === 'link' && str_starts_with(Support::str($node, 'href') ?? '', '#')) {
            $c->fragmentLinks[] = [$node, $path];
        }
    }

    /**
     * The JS `trim` of ECMAScript whitespace.
     *
     * @param string $text
     *
     * @return string
     */
    private static function jsTrim(string $text): string
    {
        return self::jsTrimEnd(self::jsTrimStart($text));
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function jsTrimStart(string $text): string
    {
        return preg_replace('/^[\s\p{Zs}\x{FEFF}\x{2028}\x{2029}]+/u', '', $text) ?? ltrim($text, " \t\n\r\v\f");
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function jsTrimEnd(string $text): string
    {
        return preg_replace('/[\s\p{Zs}\x{FEFF}\x{2028}\x{2029}]+$/u', '', $text) ?? rtrim($text, " \t\n\r\v\f");
    }
}
