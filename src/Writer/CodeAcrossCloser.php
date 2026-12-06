<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-088 (carve#7701, CC-3277): the bulk candidate escapes only the first backtick of each run, so a text run of two
 * keeps one bare backtick. Where a later single backtick closes it and the bare parse also pairs a run of a bracketed
 * node's content across that node, no candidate reads back: the node is lost, and a source-backed write keeps the
 * authored block (carve-js; carve-rs `lose_code_across_closer`).
 *
 * @internal
 */
final class CodeAcrossCloser
{
    /**
     * @var array<string, true> The nodes that close with `]`.
     */
    private const BRACKETED = ['span' => true, 'link' => true, 'inline_footnote' => true, 'inline_extension' => true];

    /**
     * @var array<string, true> A run of text glued to one of these takes a backslash on each backtick (C2-W-125, case
     * six), so it pairs with no other run.
     */
    private const CODE = ['code' => true, 'raw_inline' => true, 'literal_inline' => true, 'math' => true];

    /**
     * The indexes of the bracketed nodes in `$nodes` that no candidate spells.
     *
     * @param array<mixed> $nodes
     *
     * @return array<int|string>
     */
    public static function lost(array $nodes): array
    {
        $bracketed = [];
        foreach ($nodes as $k => $node) {
            if (is_array($node) && is_string($node['type'] ?? null) && isset(self::BRACKETED[$node['type']]) && self::holdsTick($node)) {
                $bracketed[] = $k;
            }
        }
        if ($bracketed === []) {
            return [];
        }
        $runs = self::runs(array_values($nodes), array_keys($nodes));
        if (!self::keepsBareTick($runs)) {
            return [];
        }
        $lost = [];
        foreach ($bracketed as $k) {
            if (self::pairsBehind($runs, $k) || self::opensIntoNode($runs, $k)) {
                $lost[] = $k;
            }
        }

        return $lost;
    }

    /**
     * @param array<mixed> $node
     */
    private static function holdsTick(array $node): bool
    {
        foreach (self::texts($node) as $text) {
            if (str_contains($text, '`')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a run in the content of the node at `$k` has a run of the same length in a sibling behind it.
     *
     * @param array<\MarkupCarve\Carve\Writer\TickRun> $runs
     * @param string|int $k
     */
    private static function pairsBehind(array $runs, string|int $k): bool
    {
        $inside = [];
        foreach ($runs as $run) {
            if ($run->sibling === $k && !$run->glued && !$run->fence) {
                $inside[$run->length] = true;
            }
        }
        $seen = false;
        foreach ($runs as $run) {
            if ($seen && $run->sibling !== $k && !$run->glued && isset($inside[$run->length])) {
                return true;
            }
            $seen = $seen || $run->sibling === $k;
        }

        return false;
    }

    /**
     * Whether a text run of two stands before the node at `$k` and a single backtick in its content closes the bare one
     * the bulk candidate leaves of that run.
     *
     * @param array<\MarkupCarve\Carve\Writer\TickRun> $runs
     * @param string|int $k
     */
    private static function opensIntoNode(array $runs, string|int $k): bool
    {
        $pair = false;
        $singles = 0;
        foreach ($runs as $run) {
            if ($run->glued || $run->fence) {
                continue;
            }
            if ($run->sibling === $k && $run->length === 1 && $pair && ++$singles === 2) {
                return true;
            }
            if ($run->sibling !== $k) {
                $pair = $pair || $run->length === 2;
            }
        }

        return false;
    }

    /**
     * Whether a text run of two, not glued to a code span, has a later single backtick, which closes the backtick the
     * bulk candidate leaves bare behind the escaped first one.
     *
     * @param array<\MarkupCarve\Carve\Writer\TickRun> $runs
     */
    private static function keepsBareTick(array $runs): bool
    {
        $later = [];
        for ($i = count($runs) - 1; $i >= 0; $i--) {
            $run = $runs[$i];
            if ($run->length === 2 && !$run->glued && !$run->fence && isset($later[1])) {
                return true;
            }
            $later[$run->length] = true;
        }

        return false;
    }

    /**
     * The backtick runs of the texts of `$nodes` and below them, in written order.
     *
     * @param array<mixed> $nodes
     * @param array<int|string> $keys
     *
     * @return array<\MarkupCarve\Carve\Writer\TickRun>
     */
    private static function runs(array $nodes, array $keys): array
    {
        $runs = [];
        foreach ($nodes as $i => $node) {
            if (is_array($node)) {
                self::nodeRuns($node, $nodes[$i - 1] ?? null, $nodes[$i + 1] ?? null, $keys[$i], $runs);
            }
        }

        return $runs;
    }

    /**
     * Adds the runs of `$node`, between the siblings `$before` and `$after` of its list.
     *
     * @param array<mixed> $node
     * @param mixed $before
     * @param mixed $after
     * @param string|int $sibling
     * @param array<\MarkupCarve\Carve\Writer\TickRun> $runs
     */
    private static function nodeRuns(array $node, mixed $before, mixed $after, string|int $sibling, array &$runs): void
    {
        $type = $node['type'] ?? null;
        if (($type === 'code' || $type === 'raw_inline') && is_string($node['value'] ?? null)) {
            // Its fences are runs of the bare text too: a bare tick before it closes on its opening fence.
            $fence = strspn(Inline::codeSpan($node['value']), '`');
            $runs[] = new TickRun($fence, false, $sibling, true);
            $runs[] = new TickRun($fence, false, $sibling, true);

            return;
        }
        if ($type !== 'text') {
            $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
            foreach ($children as $i => $child) {
                if (is_array($child)) {
                    self::nodeRuns($child, $children[$i - 1] ?? null, $children[$i + 1] ?? null, $sibling, $runs);
                }
            }

            return;
        }
        $text = is_string($node['value'] ?? null) ? $node['value'] : '';
        self::textRuns($text, self::isCode($before), self::isCode($after), $sibling, $runs);
    }

    /**
     * @param string $text
     * @param bool $behindCode
     * @param bool $beforeCode
     * @param string|int $sibling
     * @param array<\MarkupCarve\Carve\Writer\TickRun> $runs
     */
    private static function textRuns(string $text, bool $behindCode, bool $beforeCode, string|int $sibling, array &$runs): void
    {
        preg_match_all('/`+/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            $glued = ($beforeCode && $at + strlen($run) === strlen($text)) || ($behindCode && $at === 0);
            $runs[] = new TickRun(strlen($run), $glued, $sibling);
        }
    }

    private static function isCode(mixed $node): bool
    {
        return is_array($node) && is_string($node['type'] ?? null) && isset(self::CODE[$node['type']]);
    }

    /**
     * The text values of a text node, or of the texts below another node.
     *
     * @param array<mixed> $node
     *
     * @return array<string>
     */
    private static function texts(array $node): array
    {
        if (($node['type'] ?? null) === 'text') {
            return is_string($node['value'] ?? null) ? [$node['value']] : [];
        }
        $out = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child)) {
                array_push($out, ...self::texts($child));
            }
        }

        return $out;
    }
}
