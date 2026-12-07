<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-088 (carve#7701, CC-3277): the bulk candidate escapes only the first backtick of each run, so a text run of two
 * keeps one bare backtick. Where a later single backtick closes it and the bare parse also pairs a run of a bracketed
 * node's content across that node, no candidate reads back: the node is lost, and a source-backed write keeps the
 * authored block (carve-js; carve-rs `lose_code_across_closer`).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * @var array<\MarkupCarve\Carve\Writer\TickRun> The backtick runs of the list, in written order.
     */
    private array $runs = [];

    /**
     * @param array<DecodedValue> $nodes
     */
    private function collect(array $nodes): void
    {
        $this->runs = [];
        $list = array_values($nodes);
        $keys = array_keys($nodes);
        foreach ($list as $i => $node) {
            if (is_array($node)) {
                $this->addNode($node, $this->sibling($list, $i - 1), $this->sibling($list, $i + 1), $keys[$i]);
            }
        }
    }

    /**
     * The keys of the bracketed nodes in the inline list `$nodes` that no candidate spells.
     *
     * @param array<DecodedValue> $nodes
     *
     * @return array<string|int>
     */
    public function lost(array $nodes): array
    {
        $bracketed = [];
        foreach ($nodes as $k => $node) {
            if (is_array($node) && isset(self::BRACKETED[Kinds::name($node)]) && $this->holdsTick($node)) {
                $bracketed[] = $k;
            }
        }
        if ($bracketed === []) {
            return [];
        }
        $this->collect($nodes);
        if (!$this->keepsBareTick()) {
            return [];
        }

        return array_values(array_filter(
            $bracketed,
            fn (string|int $k): bool => $this->pairsBehind($k) || $this->opensIntoNode($k),
        ));
    }

    /**
     * Whether a run in the content of the node at `$k` has a run of the same length in a sibling behind it.
     */
    private function pairsBehind(string|int $k): bool
    {
        $inside = [];
        foreach ($this->runs as $run) {
            if ($run->sibling === $k && !$run->glued && !$run->fence) {
                $inside[$run->length] = true;
            }
        }
        $seen = false;
        foreach ($this->runs as $run) {
            if ($seen && $run->sibling !== $k && !$run->glued && isset($inside[$run->length])) {
                return true;
            }
            $seen = $seen || $run->sibling === $k;
        }

        return false;
    }

    /**
     * Whether a text run of two stands before the node at `$k` and the second of two single backticks in its content
     * closes the bare one the bulk candidate leaves of that run.
     */
    private function opensIntoNode(string|int $k): bool
    {
        $pair = false;
        $singles = 0;
        foreach ($this->runs as $run) {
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
     */
    private function keepsBareTick(): bool
    {
        $later = false;
        for ($i = count($this->runs) - 1; $i >= 0; $i--) {
            $run = $this->runs[$i];
            if ($run->length === 2 && !$run->glued && !$run->fence && $later) {
                return true;
            }
            $later = $later || $run->length === 1;
        }

        return false;
    }

    /**
     * Adds the runs of `$node`, between the siblings `$before` and `$after` of its list.
     *
     * @param array<DecodedValue> $node
     * @param array<DecodedValue>|null $before
     * @param array<DecodedValue>|null $after
     * @param string|int $sibling
     */
    private function addNode(array $node, ?array $before, ?array $after, string|int $sibling): void
    {
        $type = Kinds::name($node);
        $value = $node['value'] ?? null;
        if (($type === 'code' || $type === 'raw_inline') && is_string($value)) {
            // Its fences are runs of the bare text too: a bare tick before it closes on its opening fence.
            $fence = strspn(Inline::codeSpan($value), '`');
            $this->runs[] = new TickRun($fence, false, $sibling, true);
            $this->runs[] = new TickRun($fence, false, $sibling, true);

            return;
        }
        if ($type === 'text') {
            $this->addText(is_string($value) ? $value : '', $this->isCode($before), $this->isCode($after), $sibling);

            return;
        }
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        foreach ($children as $i => $child) {
            if (is_array($child)) {
                $this->addNode($child, $this->sibling($children, $i - 1), $this->sibling($children, $i + 1), $sibling);
            }
        }
    }

    private function addText(string $text, bool $behindCode, bool $beforeCode, string|int $sibling): void
    {
        preg_match_all('/`+/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            $glued = ($beforeCode && $at + strlen($run) === strlen($text)) || ($behindCode && $at === 0);
            $this->runs[] = new TickRun(strlen($run), $glued, $sibling);
        }
    }

    /**
     * @param array<DecodedValue> $list
     * @param int $i
     *
     * @return array<DecodedValue>|null
     */
    private function sibling(array $list, int $i): ?array
    {
        $node = $list[$i] ?? null;

        return is_array($node) ? $node : null;
    }

    /**
     * @param array<DecodedValue>|null $node
     */
    private function isCode(?array $node): bool
    {
        return $node !== null && isset(self::CODE[Kinds::name($node)]);
    }

    /**
     * Whether a text below `$node` holds a backtick.
     *
     * @param array<DecodedValue> $node
     */
    private function holdsTick(array $node): bool
    {
        if (Kinds::name($node) === 'text') {
            return is_string($node['value'] ?? null) && str_contains($node['value'], '`');
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child) && $this->holdsTick($child)) {
                return true;
            }
        }

        return false;
    }
}
