<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\Inline;

/**
 * C2-W-088 and C2-W-125 case six: a text tick glued to a code fence lengthens its run. A tick before the opening fence
 * takes its case-six escape first. A new span opening in text makes the whole group escape its text openers.
 * Offsets are bytes where carve-js counts UTF-16 units; only ASCII backticks and backslashes are read here.
 *
 * @internal
 */
final class BacktickKind
{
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
        $found = $this->bareSpans($bare);
        if ($bare->gluedBefore === [] && array_diff($found, $bare->spans) === []) {
            return;
        }
        // Only a span that starts in text reports the backtick kind. An opener on a node takes its own repair.
        $bulk = $bare->gluedBefore === [] || $this->opensInText($bare, $found);
        $added = [];
        foreach ($bare->leaves as $node) {
            if (!$bulk && !isset($bare->gluedBefore[spl_object_id($node)])) {
                continue;
            }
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

    /**
     * @param \MarkupCarve\Carve\Writer\Check\BareText $bare
     * @param list<string> $spans
     */
    private function opensInText(BareText $bare, array $spans): bool
    {
        foreach ($spans as $span) {
            [$start] = explode(':', $span, 2);
            if ($bare->fromText[(int)$start] === '1') {
                return true;
            }
        }

        return false;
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
                if (str_ends_with($value, Atom::TICK) && isset(Position::RUN_START[$nodes[$index + 1]->type ?? ''])) {
                    $bare->glued = true;
                    $bare->gluedBefore[spl_object_id($node)] = true;
                }
                $glued = $before !== null && isset(Position::RUN_END[$before->type]) && $before->field('attrs') === null;
                if ($glued && str_starts_with($value, Atom::TICK)) {
                    $bare->glued = true;
                }
                $bare->leaves[] = $node;
                $bare->add($value, true);
            } elseif (isset(Position::TICK_NODES[$node->type]) && is_string($node->value)) {
                $spelled = Inline::codeSpan($node->value);
                $start = strlen($bare->text);
                $bare->spans[] = $start . ':' . ($start + strlen($spelled));
                $bare->add($node->kind === NodeType::RawInline ? "{$spelled}\x01" : $spelled, false);
            } elseif ($node->isBreak()) {
                $bare->add("\n", false);
            } else {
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
     *
     * @return list<string>
     */
    private function bareSpans(BareText $bare): array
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
