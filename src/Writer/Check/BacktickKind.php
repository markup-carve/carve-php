<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\Inline;

/**
 * C2-W-088 and C2-W-125 case six: a text tick glued to a code fence lengthens its run. A tick before the opening fence
 * takes its case-six escape first; the Stage B comparison then decides whether any other kind is reported. Where text
 * after a closing fence changes the bare pairing, every potential text opener of the reported kind takes an escape.
 * Offsets are bytes where carve-js counts UTF-16 units; only ASCII backticks and backslashes are read here.
 *
 * @internal
 */
final class BacktickKind
{
    /**
     * @var array<string, true>
     */
    private const CODE_LIKE = ['code' => true, 'literal_inline' => true, 'math' => true, 'raw_inline' => true];

    /**
     * @var array<string, true> The spans whose closing run the text behind them touches; a raw span ends in its
     * `{=format}` suffix.
     */
    private const GLUED = ['code' => true, 'literal_inline' => true, 'math' => true];

    /**
     * @var array<string, true> The spans whose opening run a text backtick run directly before them lengthens.
     */
    private const TICK_PREFIX = ['code' => true, 'raw_inline' => true];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function escape(WriterState $w, array $nodes): void
    {
        if (!$w->kindRounds) {
            return;
        }
        $bare = new BareText();
        $this->flatten($nodes, $bare);
        if (!$bare->glued) {
            return;
        }
        if ($this->escapeBeforeFence($w, $bare)) {
            return;
        }
        $held = array_flip($bare->spans);
        $differs = $bare->gluedBefore !== [];
        foreach ($this->bareSpans($bare) as $span) {
            if (!isset($held[$span])) {
                $differs = true;

                break;
            }
        }
        if (!$differs) {
            return;
        }
        $added = [];
        foreach ($bare->leaves as $node) {
            $value = $node->value ?? '';
            $escapes = array_flip($w->escapesOf($node));
            $gluedRun = isset($bare->gluedBefore[spl_object_id($node)]) ? strlen(rtrim($value, '`')) : strlen($value);
            for ($at = strpos($value, Atom::TICK); $at !== false; $at = strpos($value, Atom::TICK, $at + 1)) {
                if (($at >= $gluedRun || $at === 0 || $value[$at - 1] !== Atom::TICK) && !isset($escapes[$at])) {
                    $escapes[$at] = true;
                    $added[] = new Escape($node, $at);
                }
            }
        }
        $w->roundState()->addEscapes($added);
    }

    private function escapeBeforeFence(WriterState $w, BareText $bare): bool
    {
        if ($bare->gluedBefore === [] || $bare->gluedAfter || $bare->hasOtherInline) {
            return false;
        }
        $held = array_fill_keys($bare->spans, true);
        $read = array_fill_keys($this->bareSpans($bare, $bare->prefixOffsets), true);
        if (array_diff_key($held, $read) !== [] || array_diff_key($read, $held) !== []) {
            return false;
        }
        // The text tick before an opening fence takes case six. Let Stage B compare that form before it reports a
        // backtick kind: the bare fence may have made its own closer pair with a later, otherwise harmless tick.
        $prefix = [];
        foreach ($bare->leaves as $node) {
            if (!isset($bare->gluedBefore[spl_object_id($node)])) {
                continue;
            }
            $at = strlen($node->value ?? '') - 1;
            if ($at >= 0 && !in_array($at, $w->escapesOf($node), true)) {
                $prefix[] = new Escape($node, $at);
            }
        }
        $w->roundState()->addEscapes($prefix);

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\BareText $bare
     */
    private function flatten(array $nodes, BareText $bare): void
    {
        $before = null;
        foreach ($nodes as $index => $node) {
            if ($node->kind === NodeType::Text) {
                $value = $node->value ?? '';
                if (str_ends_with($value, Atom::TICK) && isset(self::TICK_PREFIX[$nodes[$index + 1]->type ?? 'text'])) {
                    $bare->glued = true;
                    $bare->gluedBefore[spl_object_id($node)] = true;
                    $bare->prefixOffsets[strlen($bare->text) + strlen($value) - 1] = true;
                }
                $glued = $before !== null && isset(self::GLUED[$before->type]) && $before->field('attrs') === null;
                if ($glued && str_starts_with($value, Atom::TICK)) {
                    $bare->glued = true;
                    $bare->gluedAfter = true;
                }
                $bare->leaves[] = $node;
                $bare->add($value, true);
            } elseif (isset(self::CODE_LIKE[$node->type]) && is_string($node->value)) {
                $spelled = Inline::codeSpan($node->value);
                $start = strlen($bare->text);
                $bare->spans[] = $start . ':' . ($start + strlen($spelled));
                $bare->add($node->kind === NodeType::RawInline ? "{$spelled}\x01" : $spelled, false);
            } elseif ($node->isBreak()) {
                $bare->hasOtherInline = true;
                $bare->add("\n", false);
            } else {
                $bare->hasOtherInline = true;
                $bare->add("\x01", false);
                $this->flatten($node->children(), $bare);
                $bare->add("\x01", false);
            }
            $before = $node;
        }
    }

    /**
     * The code spans that bare text forms by its backtick runs (C2-I-015), as `start:end`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\BareText $bare
     * @param array<int, true> $escaped Ticks already escaped by the prefix case-six repair.
     *
     * @return list<string>
     */
    private function bareSpans(BareText $bare, array $escaped = []): array
    {
        $runs = [];
        $text = $bare->text;
        $length = strlen($text);
        for ($at = 0; $at < $length; $at++) {
            if ($text[$at] !== Atom::TICK) {
                continue;
            }
            $start = $at;
            while (($text[$at + 1] ?? '') === Atom::TICK) {
                $at++;
            }
            $slashed = $start > 0 && ($bare->fromText[$start] ?? '') === '1' && $bare->fromText[$start - 1] === '1'
                && $text[$start - 1] === Atom::ESCAPE;
            $partStart = $slashed ? $start + 1 : $start;
            for ($k = $partStart; $k <= $at; $k++) {
                if (!isset($escaped[$k])) {
                    continue;
                }
                if ($partStart < $k) {
                    $runs[] = [$partStart, $k];
                }
                $partStart = $k + 1;
            }
            if ($partStart <= $at) {
                $runs[] = [$partStart, $at + 1];
            }
        }
        // The next run of the same length behind each run, so the pairing reads the runs once.
        $next = array_fill(0, count($runs), -1);
        $nearest = [];
        for ($at = count($runs) - 1; $at >= 0; $at--) {
            $runLength = $runs[$at][1] - $runs[$at][0];
            $next[$at] = $nearest[$runLength] ?? -1;
            $nearest[$runLength] = $at;
        }
        $spans = [];
        $count = count($runs);
        for ($open = 0; $open < $count; $open++) {
            [$start, $end] = $runs[$open];
            $close = $next[$open];
            if ($start === $end || $close < 0) {
                continue;
            }
            $spans[] = $start . ':' . $runs[$close][1];
            $open = $close;
        }

        return $spans;
    }
}
