<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use WeakMap;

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
     * @var array<\MarkupCarve\Carve\Ast\NodeType> A run of text glued to one of these takes a backslash on each
     * backtick (C2-W-125, case six), so it pairs with no other run.
     */
    private const CODE = [NodeType::Code, NodeType::RawInline, NodeType::LiteralInline, NodeType::Math];

    /**
     * @var array<\MarkupCarve\Carve\Writer\TickRun> The backtick runs of the list, in written order.
     */
    private array $runs = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $sourceBacked
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, false> $ticks The nested nodes without a tick, for the writes of
     *   one call: each level of a nest asks for the levels inside it again.
     */
    public function __construct(private NodeRead $read, private bool $sourceBacked, private WeakMap $ticks)
    {
    }

    /**
     * @param array<DecodedValue> $nodes
     */
    private function collect(array $nodes): void
    {
        $this->runs = [];
        $list = array_values($nodes);
        $keys = array_keys($nodes);
        foreach ($list as $i => $node) {
            if ($node instanceof Node) {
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
            if ($node instanceof Node && $this->read->isAny($node, Position::NESTED_BARRIERS_KINDS) && $this->holdsTick($node)) {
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
        $earlierDouble = false;
        foreach ($this->runs as $run) {
            if ($run->sibling === $k && !$run->glued && !$run->fence) {
                $inside[$run->length] = true;
            }
        }
        $seen = false;
        foreach ($this->runs as $run) {
            if ($seen && ($this->sourceBacked || $earlierDouble) && $run->sibling !== $k && !$run->glued && isset($inside[$run->length])) {
                return true;
            }
            if (!$seen && $run->sibling !== $k && $run->length === 2 && !$run->glued && !$run->fence) {
                $earlierDouble = true;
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\Node|null $before
     * @param \MarkupCarve\Carve\Ast\Node|null $after
     * @param string|int $sibling
     */
    private function addNode(Node $node, ?Node $before, ?Node $after, string|int $sibling): void
    {
        $type = $this->read->kind($node);
        $value = $this->read->string($node, 'value');
        if (in_array($type, Position::RUN_START_KINDS, true) && $value !== null) {
            // Its fences are runs of the bare text too: a bare tick before it closes on its opening fence.
            $fence = strspn(Inline::codeSpan($value), Atom::TICK);
            $this->runs[] = new TickRun($fence, false, $sibling, true);
            $this->runs[] = new TickRun($fence, false, $sibling, true);

            return;
        }
        if ($type === NodeType::Text) {
            $this->addText($value ?? '', $this->isCode($before), $this->isCode($after), $sibling);

            return;
        }
        $children = array_values($this->read->childList($node));
        foreach ($children as $i => $child) {
            $this->addNode($child, $this->sibling($children, $i - 1), $this->sibling($children, $i + 1), $sibling);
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
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function sibling(array $list, int $i): ?Node
    {
        $node = $list[$i] ?? null;

        return $node instanceof Node ? $node : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     */
    private function isCode(?Node $node): bool
    {
        return $this->read->isAny($node, self::CODE);
    }

    /**
     * Whether a text below `$node` holds a backtick.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function holdsTick(Node $node): bool
    {
        if ($node instanceof ReadonlyText) {
            return str_contains($this->read->string($node, 'value') ?? '', Atom::TICK);
        }
        if (isset($this->ticks[$node])) {
            return $this->ticks[$node];
        }
        $nested = false;
        foreach ($this->read->childList($node) as $child) {
            $nested = $nested || !$child instanceof ReadonlyText;
            if ($this->holdsTick($child)) {
                return true;
            }
        }
        if ($nested) {
            $this->ticks[$node] = false;
        }

        return false;
    }
}
