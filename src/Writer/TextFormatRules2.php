<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\SoftBreak as ReadonlySoftBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Lint\PairRanges;

/**
 * @internal
 */
trait TextFormatRules2
{
    /**
     * C2-I-035: an escaped brace starts no attribute block, so the backticks the plan shielded inside it are live.
     *
     * @param string $value
     * @param int $i The escaped brace.
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>
     */
    protected static function liveTicks(string $value, int $i, Context $c): array
    {
        $shielded = $c->tickShielded[$c->textPath] ?? [];
        $end = $shielded === [] ? -1 : self::literalBlockEnd($value, $i);
        $live = [];
        foreach (array_keys($shielded) as $k) {
            if ($k > $i && $k < $end) {
                $live[$k] = true;
            }
        }

        return $live;
    }

    /**
     * C2-I-005, C2-I-035: a backtick inside a literal attribute block of the text opens no code span, as the block is
     * an atom; it can still close a span opened before it. A block glued behind a node may attach and is not trusted.
     *
     * @param string $value
     * @param int $offset Where the text starts in the plan.
     * @param bool $behindNode
     * @param array<int, true> $shielded
     *
     * @return void
     */
    protected static function shieldTicks(string $value, int $offset, bool $behindNode, array &$shielded): void
    {
        if (!str_contains($value, '`')) {
            return;
        }
        for ($i = strpos($value, '{'); $i !== false; $i = strpos($value, '{', $i + 1)) {
            $end = $i === 0 && $behindNode ? -1 : self::literalBlockEnd($value, $i);
            if ($end < 0) {
                continue;
            }
            for ($k = strpos($value, '`', $i); $k !== false && $k < $end; $k = strpos($value, '`', $k + 1)) {
                $shielded[$offset + $k] = true;
            }
            $i = $end - 1;
        }
    }

    /**
     * The first ticks of the code spans that the text's backtick runs open when the ticks in `$escaped` take a
     * backslash. An escaped tick starts a closer run of its own, since a span's content keeps the backslash.
     *
     * @param array<array{int, int}> $runs
     * @param array<int, true> $escaped
     * @param \Closure(int): bool|null $fixed Whether the tick at an offset takes no escape; such an opener pairs but is
     *   not reported.
     * @param array<int, true> $shielded
     *
     * @return array<int>
     */
    protected static function spanOpeners(array $runs, array $escaped, ?Closure $fixed = null, array $shielded = []): array
    {
        $parts = [];
        foreach ($runs as [$at, $length]) {
            $start = $at;
            for ($k = $at + 1; $k < $at + $length; $k++) {
                if (isset($escaped[$k])) {
                    $parts[] = [$start, $k - $start];
                    $start = $k;
                }
            }
            $parts[] = [$start, $at + $length - $start];
        }
        $openers = [];
        $count = count($parts);
        for ($p = 0; $p < $count; $p++) {
            [$start, $length] = $parts[$p];
            $skip = isset($escaped[$start]) ? 1 : 0;
            if ($length - $skip === 0 || isset($shielded[$start + $skip])) {
                continue;
            }
            for ($q = $p + 1; $q < $count; $q++) {
                if ($parts[$q][1] === $length - $skip) {
                    if ($fixed === null || !$fixed($start + $skip)) {
                        $openers[] = $start + $skip;
                    }
                    $p = $q;

                    break;
                }
            }
        }

        return $openers;
    }

    /**
     * C2-W-088: the escapes of a text that holds one backtick run. Glued to a backtick outside the text it takes the
     * backslashes. Where no run of the leaf's text has a run of its length behind it, no run pairs and all stay bare.
     * The only run of the leaf's text is escaped as far as the verbatim nodes behind it close it.
     *
     * @param string $value
     * @param array{int, int} $run
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param int $marks
     *
     * @return array<int, true>|null
     */
    protected function singleRunEscapes(string $value, array $run, Context $c, int $next, int $marks): ?array
    {
        [$at, $length] = $run;
        if ($c->flat === null || ($at === 0 && $c->last === 0x60) || ($at + $length === strlen($value) && $next === 0x60)) {
            return null;
        }
        $c->tickRuns ??= $this->tickRuns($c);
        if (!self::tickPairs($c->tickRuns)) {
            // C2-W-092: behind the backslash of a line opener the rest of the run is shorter by one.
            return $marks === $at && self::runBehind($c, $at + $length, $length - 1) ? null : [];
        }
        $c->neighborTick ??= $this->hasNeighborTick($c);

        return !$c->neighborTick && $c->here >= 0 && substr_count((string)$c->flat, '`') === $length
            ? $this->loneRunEscapes($at, $length, $c) : null;
    }

    /**
     * The backtick runs of the leaf in order, its own text's and those in the spelling of each other node.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<array{int, int, bool}>
     */
    protected function tickRuns(Context $c): array
    {
        $flat = (string)$c->flat;
        $runs = [];
        $n = strlen($flat);
        for ($i = 0; $i < $n; $i++) {
            if ($flat[$i] === '`') {
                $length = strspn($flat, '`', $i);
                $runs[] = [$i, $length, true];
                $i += $length - 1;
            } elseif (isset($c->flatNodes[$i])) {
                $this->nodeTickRuns($c->flatNodes[$i], $i, $runs);
            }
        }

        return $runs;
    }

    /**
     * Appends the backtick runs of the spelling of `$node`: those of its text, and the fence and value of a verbatim
     * node, which takes no escape. A verbatim node without a string value counts as a tick of its own.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $offset
     * @param array<array{int, int, bool}> $runs
     *
     * @return void
     */
    protected function nodeTickRuns(Node $node, int $offset, array &$runs): void
    {
        $type = $this->read->kind($node);
        $value = $this->read->string($node, 'value');
        $verbatim = in_array($type, self::TICK_ATOMS, true);
        if ($type === NodeType::Text || $verbatim) {
            $source = !$verbatim ? (is_string($value) ? $value : '') : Inline::codeSpan(is_string($value) ? $value : '`');
            if (preg_match_all('/`+/', $source, $matches)) {
                foreach ($matches[0] as $run) {
                    $runs[] = [$offset, strlen($run), !$verbatim];
                }
            }

            return;
        }
        foreach ($this->read->childList($node) as $child) {
            $this->nodeTickRuns($child, $offset, $runs);
        }
    }

    /**
     * Whether a run of text has a run of the same length behind it, where a right-to-left plan of the runs escapes one
     * (C2-W-088, C2-W-091).
     *
     * @param array<array{int, int, bool}> $runs
     *
     * @return bool
     */
    protected static function tickPairs(array $runs): bool
    {
        $later = [];
        for ($r = count($runs) - 1; $r >= 0; $r--) {
            [, $length, $text] = $runs[$r];
            if ($text && isset($later[$length])) {
                return true;
            }
            $later[$length] = true;
        }

        return false;
    }

    /**
     * Whether the leaf holds a run of `$length` behind offset `$end` of this text; true where the text has no offset.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $end
     * @param int $length
     *
     * @return bool
     */
    protected static function runBehind(Context $c, int $end, int $length): bool
    {
        if ($c->here < 0) {
            return true;
        }
        foreach ((array)$c->tickRuns as [$offset, $run]) {
            if ($offset >= $c->here + $end && $run === $length) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-088, C2-W-091: the backticks of the leaf's only text run that take a backslash. A run of a verbatim node
     * behind it closes the run, so its first ticks are escaped while such runs of the remaining lengths follow. Null
     * where a node behind it has no value to measure.
     *
     * @param int $at
     * @param int $length
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>|null
     */
    protected function loneRunEscapes(int $at, int $length, Context $c): ?array
    {
        $later = [];
        $from = $c->here + $at;
        foreach ($c->flatTypes as $offset => $type) {
            if ($offset < $from || !in_array($type, self::TICK_ATOMS, true)) {
                continue;
            }
            $value = $this->read->string($c->flatNodes[$offset] ?? null, 'value');
            if (!is_string($value)) {
                return null;
            }
            preg_match_all('/`+/', Inline::codeSpan($value), $matches);
            foreach ($matches[0] as $run) {
                $later[strlen($run)] = true;
            }
        }
        $escaped = [];
        for ($count = 0; $count < $length && isset($later[$length - $count]); $count++) {
            $escaped[$at + $count] = true;
        }

        return $escaped;
    }

    protected function hasNeighborTick(Context $c): bool
    {
        foreach ($c->flatNodes as $node) {
            $type = $this->read->kind($node);
            if ($type instanceof NodeType && !isset(self::WHOLE[$type->value]) && $this->read->textHolds($node, '`')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The escapes of the rounds of `escapePairs()` from `$asked` on, settled on the spelling alone (carve-php#5704).
     *
     * Each round escapes one opener per pair, so the next mark pairs anew and the rounds halve. The offsets the pair
     * rules ask for are `_`, `~`, `=` or `*` bytes, and the escape loop reads its own escapes and the pair escapes only
     * at `-`, `{` and `:` (secondHyphen, run, markEscaped, innerColons). A pair escape therefore only adds its own
     * backslash, and the write of a round is the previous write with those backslashes added.
     *
     * @param-out int $round
     *
     * @param string $value
     * @param array<int, bool> $escaped Whether each byte offset of `$value` took a backslash in the first write.
     * @param array<int, mixed> $forced
     * @param array<int, bool> $asked What the first write asks for, not in `$forced`.
     * @param int $round Set to the last round the settled escapes stand for.
     * @param string $before The character written immediately before the text.
     * @param string $after The character written immediately after the text.
     *
     * @return array<int, bool> Every offset the rounds ask for, not in `$forced`.
     */
    protected static function settledPairEscapes(
        string $value,
        array $escaped,
        array $forced,
        array $asked,
        int &$round,
        string $before = '',
        string $after = '',
    ): array {
        $all = [];
        while (true) {
            $all += $asked;
            $forced += $asked;
            foreach ($asked as $i => $_) {
                $escaped[$i] = true;
            }
            if ($round >= 63) {
                return $all;
            }
            $out = '';
            $at = 0;
            ksort($escaped);
            foreach ($escaped as $i => $on) {
                if ($on) {
                    $out .= substr($value, $at, $i - $at) . '\\';
                    $at = $i;
                }
            }
            $out .= substr($value, $at);
            $asked = array_diff_key(self::pairOpeners($out, $escaped, $value, -1, $before, $after), $forced);
            if ($asked === []) {
                return $all;
            }
            $round++;
        }
    }

    /**
     * C2-W-146: the offsets the pair rules ask a backslash for in the text nodes of `$tree` as the rounds spell them
     * with `$escapes`, by path, each run of text and soft breaks tested whole.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes
     *
     * @return array<string, array<int, true>>
     */
    public static function treePairOpeners(Node $tree, array $escapes): array
    {
        $read = new NodeRead();
        $asked = [];
        $pending = [['', $tree]];
        while ($pending !== []) {
            [$path, $node] = array_pop($pending);
            foreach ($read->fieldValues($node) as $key => $list) {
                if (!is_array($list) || !array_is_list($list)) {
                    continue;
                }
                $run = [];
                $before = '';
                foreach ([...$list, null] as $at => $child) {
                    $child = $child instanceof Node ? $child : null;
                    $childPath = $path . '/' . $key . '/' . $at;
                    if ($child instanceof Node) {
                        $type = $child instanceof ReadonlyText ? NodeType::Text
                            : ($child instanceof ReadonlySoftBreak ? NodeType::SoftBreak : null);
                        $value = $child instanceof ReadonlyText ? $child->value : null;
                    } else {
                        $type = $read->kind($child);
                        $value = $type === NodeType::Text ? $read->string($child, 'value') : null;
                    }
                    if ($value !== null) {
                        $run[] = self::spelledEntry($childPath, $value, $escapes[$childPath] ?? []);

                        continue;
                    }
                    if ($type === NodeType::SoftBreak) {
                        $run[] = new RunEntry($childPath, "\n", 1, [], '');

                        continue;
                    }
                    [$first, $last] = self::pairBoundary($child, $read);
                    self::askRunPairs($run, $asked, $before, $first);
                    $run = [];
                    $before = $last;
                    if ($child !== null) {
                        $pending[] = [$childPath, $child];
                    }
                }
            }
        }

        return $asked;
    }

    /**
     * The characters at an inline node's written boundaries that can affect a bare highlight pair next to it.
     *
     * @return array{string, string}
     */
    private static function pairBoundary(?Node $node, NodeRead $read): array
    {
        if ($node === null) {
            return ['', ''];
        }
        $type = $read->kind($node);
        if ($type === NodeType::Autolink) {
            return ['<', BraceBlock::of($node) === '' ? '>' : '}'];
        }
        if ($type === NodeType::Xref) {
            return ['<', '>'];
        }
        if ($type === NodeType::Image || $type === NodeType::LiteralInline) {
            return ['!', ''];
        }
        if ($type === NodeType::SmartPunctuation || $type === NodeType::CitationGroup) {
            $source = $type === NodeType::SmartPunctuation ? $read->source($node) ?? '' : $read->string($node, 'raw') ?? '';
            $last = $type === NodeType::CitationGroup && BraceBlock::of($node) !== '' ? '}' : substr($source, -1);

            return [$source[0] ?? '', $last];
        }

        return ['', ''];
    }

    /**
     * The text node `$value` as `RepairTrace::bareText()` spells it with the rounds' escapes `$offsets`.
     *
     * @param string $path
     * @param string $value
     * @param array<int, true> $offsets
     */
    protected static function spelledEntry(string $path, string $value, array $offsets): RunEntry
    {
        if ($offsets === [] && !str_contains($value, '\\')) {
            return new RunEntry($path, $value, 0, [], $value);
        }
        $out = '';
        $escaped = [];
        $n = strlen(rtrim($value, "\r\n"));
        for ($i = 0; $i < $n; $i++) {
            // An escape and the doubled literal backslash are placed apart, as bareText() places them.
            $count = (int)isset($offsets[$i]) + (int)($value[$i] === '\\' && $i + 1 < $n && self::isPunct($value[$i + 1]));
            if ($count > 0) {
                $out .= str_repeat('\\', $count);
                $escaped[$i] = $count;
            }
            $out .= $value[$i];
        }

        return new RunEntry($path, $out . substr($value, $n), 0, $escaped, $value);
    }

    /**
     * Adds to `$asked` what the pair rules ask of one run of text nodes and soft breaks.
     *
     * @param array<\MarkupCarve\Carve\Writer\RunEntry> $run
     * @param array<string, array<int, true>> $asked
     * @param string $before The preceding inline node's last written character.
     * @param string $after The following inline node's first written character.
     */
    protected static function askRunPairs(array $run, array &$asked, string $before = '', string $after = ''): void
    {
        $texts = array_values(array_filter($run, static fn (RunEntry $entry): bool => $entry->value !== ''));
        if ($texts === []) {
            return;
        }
        $found = count($run) === 1
            ? [$texts[0]->path => self::pairOpeners($texts[0]->out, $texts[0]->escaped, $texts[0]->value, -1, $before, $after)]
            : self::runPairOpeners($run, $before, $after);
        foreach ($found as $path => $offsets) {
            foreach ($offsets as $i => $on) {
                if ($on) {
                    $asked[$path][$i] = true;
                }
            }
        }
    }

    /**
     * C2-W-146: the offsets of the text nodes of each run of text and soft breaks in `$log` that the pair rules ask a
     * backslash for, by path.
     *
     * @param array<\MarkupCarve\Carve\Writer\RunEntry> $log
     * @param string $before The preceding inline node's last written character.
     * @param string $after The following inline node's first written character.
     *
     * @return array<string, array<int, bool>>
     */
    public static function runPairOpeners(array $log, string $before = '', string $after = ''): array
    {
        // A run takes two entries.
        if (count($log) < 2) {
            return [];
        }
        // The run of each entry by number, so a long paragraph of lone texts builds no array per entry (carve-php#5664).
        $runOf = [];
        $sizes = [];
        $lastIndex = [];
        $lastRun = [];
        foreach ($log as $entry) {
            $slash = strrpos($entry->path, '/');
            $list = substr($entry->path, 0, (int)$slash);
            $index = (int)substr($entry->path, (int)$slash + 1);
            if (isset($lastIndex[$list]) && $lastIndex[$list] === $index - 1) {
                $run = $lastRun[$list];
                $sizes[$run]++;
            } else {
                $run = count($sizes);
                $sizes[] = 1;
            }
            $runOf[] = $run;
            $lastIndex[$list] = $index;
            $lastRun[$list] = $run;
        }
        unset($lastIndex, $lastRun);
        $runs = [];
        foreach ($log as $i => $entry) {
            if ($sizes[$runOf[$i]] >= 2) {
                $runs[$runOf[$i]][] = $entry;
            }
        }
        unset($runOf, $sizes);
        ksort($runs);
        $asked = [];
        foreach ($runs as $run) {
            $source = $before === '=' ? '!' : $before;
            $owners = [];
            foreach ($run as $at => $entry) {
                $source .= substr($entry->out, 0, $entry->prefix);
                $owners[$at] = strlen($source);
                $source .= substr($entry->out, $entry->prefix);
            }
            $source .= $after === '=' ? '!' : $after;
            foreach (self::PAIR_RULES as [$mark, $id]) {
                $size = strlen($mark);
                foreach (PairRanges::find($source, $mark, $id) as [$from]) {
                    for ($k = 0; $k < $size; $k++) {
                        self::askRun($run, $owners, $from + $k, $asked);
                    }
                }
            }
        }

        return $asked;
    }

    /**
     * @param-out array<string, array<int, bool>> $asked
     *
     * @param array<\MarkupCarve\Carve\Writer\RunEntry> $run
     * @param array<int, int> $owners Where the text of each entry starts in the source of the run.
     * @param int $byte
     * @param array<string, array<int, bool>> $asked
     *
     * @return void
     */
    protected static function askRun(array $run, array $owners, int $byte, array &$asked): void
    {
        foreach ($run as $at => $entry) {
            $from = $owners[$at];
            $written = substr($entry->out, $entry->prefix);
            if ($byte < $from || $byte >= $from + strlen($written) || $entry->value === '') {
                continue;
            }
            $place = self::pairOpeners($written, $entry->escaped, $entry->value, $byte - $from);
            foreach ($place as $i => $_) {
                $asked[$entry->path][$i] = true;
            }

            return;
        }
    }

    /**
     * @param string $out The text as written.
     * @param array<int, bool|int> $escaped Whether each byte offset of `$value` took a backslash, or how many.
     * @param string $value
     * @param int $only A byte of `$out` whose offset in `$value` is asked for alone, or -1 for the pairs of `$out`.
     * @param string $before The character written immediately before the text.
     * @param string $after The character written immediately after the text.
     *
     * @return array<int, bool> The offsets of `$value` that the pair rules ask a backslash for.
     */
    protected static function pairOpeners(
        string $out,
        array $escaped,
        string $value,
        int $only = -1,
        string $before = '',
        string $after = '',
    ): array {
        if (strpbrk($out, '_~=*') === false) {
            return [];
        }
        // The offset in `$value` of each byte of `$out` that a character of the value starts; without escapes, its own.
        $place = [];
        $n = strlen($value);
        if ($escaped === [] && $n > 0) {
            $place = range(0, $n - 1);
            $n = 0;
        }
        $at = 0;
        for ($i = 0; $i < $n; $i++) {
            $at += (int)($escaped[$i] ?? 0);
            $place[$at] = $i;
            $at++;
        }
        $asked = [];
        if ($only >= 0) {
            $i = $place[$only] ?? null;
            if ($i !== null && !($escaped[$i] ?? false)) {
                $asked[$i] = true;
            }

            return $asked;
        }
        foreach (self::PAIR_RULES as [$mark, $id]) {
            $size = strlen($mark);
            foreach (self::pairStarts($out, $mark, $id, $before, $after) as $from) {
                for ($k = 0; $k < $size; $k++) {
                    $i = $place[$from + $k] ?? null;
                    if ($i !== null && !($escaped[$i] ?? false)) {
                        $asked[$i] = true;
                    }
                }
            }
        }

        return $asked;
    }

    /**
     * @return list<int> Opening byte offsets within the text, with written neighbors for highlight eligibility.
     */
    private static function pairStarts(string $out, string $mark, string $id, string $before, string $after): array
    {
        $highlight = $id === 'deprecated-bare-highlight';
        // A virtual equals neighbor must affect eligibility without becoming a pair candidate itself.
        $source = $highlight ? ($before === '=' ? '!' : $before) . $out . ($after === '=' ? '!' : $after) : $out;
        $shift = $highlight ? strlen($before) : 0;
        $starts = [];
        foreach (PairRanges::find($source, $mark, $id) as [$from]) {
            $at = $from - $shift;
            if ($at >= 0 && $at + strlen($mark) <= strlen($out)) {
                $starts[] = $at;
            }
        }

        return $starts;
    }

    /**
     * The ASCII neighbor of a text run, if the writer knows one.
     */
    protected static function asciiBoundary(int $codepoint): string
    {
        return $codepoint >= 0 && $codepoint < 128 ? chr($codepoint) : '';
    }

    /**
     * C2-I-055, C2-I-060: whether the mark `$ch` before `}` closes the node of that mark open around the text.
     */
    protected static function closesOpenMark(string $ch, int $after, Context $c): bool
    {
        return $after === 0x7D && $c->marks !== '' && str_contains($c->marks, $ch);
    }

    /**
     * The most brackets of the flattened leaf open at once, and every node or mark that may open inside an open
     * bracket, as carve-js counts toward the cap.
     */
    protected static function openDepth(string $flat): int
    {
        $open = 0;
        $most = 0;
        $inside = 0;
        $n = strlen($flat);
        for ($k = strcspn($flat, "[]\0*/{"); $k < $n; $k += 1 + strcspn($flat, "[]\0*/{", $k + 1)) {
            $ch = $flat[$k];
            if ($ch === '[') {
                $most = max($most, ++$open);
            } elseif ($ch === ']') {
                $open = max(0, $open - 1);
            } elseif ($open > 0 && ($ch === "\0" || $ch === '{' || self::canOpen($flat, $k))) {
                $inside++;
            }
        }

        return $most + $inside;
    }

    /**
     * C2-I-047: whether the `*` or `/` at `$k` of the flattened leaf may open, not after a word character and not
     * before a space or the end.
     */
    protected static function canOpen(string $flat, int $k): bool
    {
        $before = $k > 0 ? ord($flat[$k - 1]) : -1;
        $after = $k + 1 < strlen($flat) ? ord($flat[$k + 1]) : -1;

        return !Chars::isWord($before) && $after !== -1 && !Chars::isSpace($after);
    }

    /**
     * @param array<int, true> $sealed
     * @param int $at
     * @param int $holder
     *
     * @return int
     */
    protected static function holderAt(array $sealed, int $at, int $holder): int
    {
        return isset($sealed[$at]) ? $holder : $at;
    }

    /**
     * @param string $flat
     * @param int $at
     * @param array<int, int> $open
     * @param bool $bareToNode
     * @param int $node
     * @param array<int, true> $caseFive
     * @param array<string, true> $labels
     *
     * @return bool
     */
    protected static function caseFiveOpener(
        string $flat,
        int $at,
        array $open,
        bool $bareToNode,
        int $node,
        array $caseFive,
        array $labels,
    ): bool {
        return $open === [] && $bareToNode && isset($caseFive[$node]) && $labels === []
            && ($flat[$at + 1] ?? '') !== '^' && self::plainOpener($flat, $at);
    }
}
