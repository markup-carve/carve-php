<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * @internal
 */
trait TextContextSearch
{
    /**
     * C2-I-035: a valid attribute block is one atom, so one that reads on into the spelling of a later node takes that
     * node in as text. Atoms are read with their spelling; at any other node the first character of its spelling is
     * probed, where a closing brace can still follow: `{key=` before a span takes it, `{k` before a link cannot.
     *
     * @param string $flat
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function braceTakesNode(string $flat, int $at, Context $c): bool
    {
        $node = $this->nextNodeOf($flat, $at, $c);
        if ($node === false) {
            return false;
        }
        $line = $this->nextOf($flat, "\n", $at);
        if ($line !== false && $line < $node) {
            return false;
        }
        $end = $line === false ? strlen($flat) : $line;
        $run = Text::asWritten(substr($flat, $at, $node - $at));
        if (AttributeParser::readRun($run, 0, strlen($run), new Attrs()) >= 0) {
            return false;
        }
        $spelled = Text::withAtoms($run, $flat, $node, $end, $c);
        if ($spelled === null) {
            return false;
        }
        [$run, $node] = $spelled;
        $valid = AttributeParser::readRun($run, 0, strlen($run), new Attrs()) >= 0;
        if ($node === false || $valid) {
            return $valid;
        }
        if (!($c->flatBraces[$node] ?? true) && !$this->closeAtOrBehind($flat, $node, $end, $c)) {
            return false;
        }
        $first = $c->flatFirst[$node] ?? -1;
        $first = $first < 0 ? 'a' : (string)mb_chr($first, 'UTF-8');
        foreach (['}', '"}', "'}"] as $close) {
            $probe = $run . $first . $close;
            if (AttributeParser::readRun($probe, 0, strlen($probe), new Attrs()) === strlen($probe)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `strpos($flat, $needle, $at)` for the braces of one leaf in order: the last answer holds for every offset up to it,
     * or each brace of a long leaf without a node would scan to its end.
     *
     * @param string $flat
     * @param string $needle
     * @param int $at
     *
     * @return int|false
     */
    private function nextOf(string $flat, string $needle, int $at): int|false
    {
        [$text, $from, $found] = $this->nextOfLast[$needle] ?? ['', PHP_INT_MAX, false];
        if ($at >= $from && ($found === false || $at <= $found) && $flat === $text) {
            return $found;
        }
        $found = strpos($flat, $needle, $at);
        $this->nextOfLast[$needle] = [$flat, $at, $found];

        return $found;
    }

    private function nextNodeOf(string $flat, int $at, Context $c): int|false
    {
        return $c->flatTypes === [] ? false : $this->nextOf($flat, "\0", $at);
    }

    /**
     * The run of `$value[$i]` without the mark that a bare brace before it takes as a braced opener; null
     * when `$i` is that mark.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array{0: int, 1: int}|null
     */
    private function run(string $value, int $i, Context $c): ?array
    {
        [$start, $end] = $this->bounds($value, $i);
        if ($start > 0 && $value[$start - 1] === Marks::LBRACE && ($c->escapedAt[$start - 1] ?? true) === false) {
            if ($i === $start) {
                return null;
            }
            $start++;
        }

        return [$start, $end];
    }

    /**
     * The first and last offset of the run of `$value[$i]` around `$i`. Every mark of a run asks for its run, so the
     * bounds of the last run are kept: measured again for each mark, a run of n marks cost n squared.
     *
     * @param string $value
     * @param int $i
     *
     * @return array{0: int, 1: int}
     */
    private function bounds(string $value, int $i): array
    {
        if ($i >= $this->boundsLast[1] && $i <= $this->boundsLast[2] && $value === $this->boundsLast[0]) {
            return [$this->boundsLast[1], $this->boundsLast[2]];
        }
        $ch = $value[$i];
        $start = $i;
        while ($start > 0 && $value[$start - 1] === $ch) {
            $start--;
        }
        $end = $i;
        $n = strlen($value);
        while ($end + 1 < $n && $value[$end + 1] === $ch) {
            $end++;
        }
        $this->boundsLast = [$value, $start, $end];

        return [$start, $end];
    }

    /**
     * C2-I-114: three bare dots read as an ellipsis. Short runs keep the writer's simple spelling; long runs use the
     * compact spelling of one escape per three dots. The tail also needs escapes until at most two bare dots remain.
     *
     * A run goes on through the text and dot atoms around the value.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function dot(string $value, int $i, Context $c): bool
    {
        [$start, $end] = $this->bounds($value, $i);
        $before = $start === 0 ? $c->dotsBefore : 0;
        $after = $end === strlen($value) - 1 ? $c->dotsAfter : 0;
        $length = $end - $start + 1 + $before + $after;
        $offset = $i - $start + $before;
        if ($length < 15) {
            return $end - $i + $after >= 2;
        }
        $last = intdiv($length - 3, 3) * 3;

        return $offset <= $length - 3 && ($offset % 3 === 0 || $offset > $last);
    }
}
