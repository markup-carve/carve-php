<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @internal
 */
trait RepairPlannerRules1
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_LITERAL_INLINE_MATH_RAW_INLINE = [
        NodeType::Code,
        NodeType::LiteralInline,
        NodeType::Math,
        NodeType::RawInline,
    ];

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $seed The escapes of the local write, which the rounds go on from.
     * @param string|null $treePrint `TreeEquality::fingerprint()` of `$tree`, when the caller has it.
     * @param \MarkupCarve\Carve\Writer\WriteSession|null $writer
     */
    public function __construct(
        private \MarkupCarve\Carve\Ast\Node|array $tree,
        private ?Layout $layout,
        private array $options = [],
        array $seed = [],
        ?string $treePrint = null,
        ?WriteSession $writer = null,
    ) {
        if (is_array($tree) && is_string($tree['type'] ?? null)) {
            $tree = $this->tree = (new Kinds())->tree($tree);
        }
        $this->writer = $writer ?? new WriteSession();
        $this->nodeRead = $this->writer->nodeRead;
        foreach ($seed as $path => $offsets) {
            $value = self::leafValue($this->nodeRead, $tree, $path);
            foreach ($offsets as $at => $_) {
                // A backslash the local write doubled (C2-W-097) is doubled by the bare write itself.
                if ($value !== null && isset($value[$at]) && $value[$at] !== '\\') {
                    $this->escapes[$path][$at] = true;
                }
            }
        }
        $encoded = json_encode($tree, JSON_INVALID_UTF8_SUBSTITUTE);
        $allowance = $encoded === false ? 0 : strlen($encoded) * 4;
        $this->limit = max(24_000_000, 1000 * $allowance);
        self::textOrder($this->nodeRead, $tree, '', $this->textOrder);
        $this->treePrint = $treePrint ?? TreeEquality::fingerprint($tree);
    }

    /**
     * @param array<string, array<int, true>> $escapes
     * @param array<string, array<int, true>> $more
     *
     * @return array<string, array<int, true>>
     */
    private static function mergedEscapes(array $escapes, array $more): array
    {
        foreach ($more as $path => $offsets) {
            $escapes[$path] = ($escapes[$path] ?? []) + $offsets;
        }

        return $escapes;
    }

    /**
     * C2-I-015, C2-W-125 case six: a text that starts with a backtick right behind a code, literal or math span would
     * lengthen that span's closing run, so the procedure takes that backslash in every case, before its first round
     * (carve-js `escapeGluedBacktick`).
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     * @param array<string, array<int, true>> $out
     *
     * @return array<string, array<int, true>>
     */
    public static function gluedTicks(NodeRead $nodeRead, Node|array $node, string $path = '', array $out = []): array
    {
        $children = $nodeRead->childList($node);
        $before = null;
        foreach ($children as $at => $child) {
            $value = $nodeRead->string($child, 'value');
            if ($nodeRead->is($child, NodeType::Text) && is_string($value) && Inline::gluesTick($value, $before)) {
                $out[$path . '/children/' . $at][0] = true;
            }
            if ($nodeRead->is($child, NodeType::CellParagraph)) {
                $out = self::cellTickKind($nodeRead, $child, $path . '/children/' . $at, $out);
            }
            $out = self::gluedTicks($nodeRead, $child, $path . '/children/' . $at, $out);
            $before = $child;
        }

        return $out;
    }

    /**
     * C2-W-088, C2-W-125 case six: a glued backtick lengthens the closing run of its code span. Where the bare text of
     * the cell then pairs its backtick runs otherwise than the tree, the parse reports the backtick kind, so every
     * backtick that starts a run in the text of the cell takes a backslash (carve-js `escapeBacktickKind`).
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $block
     * @param string $path
     * @param array<string, array<int, true>> $out
     *
     * @return array<string, array<int, true>>
     */
    private static function cellTickKind(NodeRead $nodeRead, Node|array $block, string $path, array $out): array
    {
        $bare = ['text' => '', 'fromText' => [], 'leaves' => [], 'spans' => [], 'glued' => false];
        self::flattenTicks($nodeRead, $block, $path, $bare);
        if (!$bare['glued'] || array_diff(self::bareSpans($bare), $bare['spans']) === []) {
            return $out;
        }
        foreach ($bare['leaves'] as [$leaf, $value]) {
            for ($at = strpos($value, '`'); $at !== false; $at = strpos($value, '`', $at + 1)) {
                if ($at === 0 || $value[$at - 1] !== '`') {
                    $out[$leaf][$at] = true;
                }
            }
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     * @param array{
     *     text: string,
     *     fromText: array<int, bool>,
     *     leaves: array<int, array{string, string}>,
     *     spans: array<int, string>,
     *     glued: bool
     * } $bare
     */
    private static function flattenTicks(NodeRead $nodeRead, Node|array $node, string $path, array &$bare): void
    {
        $before = null;
        foreach ($nodeRead->childList($node) as $at => $child) {
            $type = $nodeRead->kind($child);
            $value = $nodeRead->string($child, 'value');
            if ($type === NodeType::Text && is_string($value)) {
                $bare['glued'] = $bare['glued'] || Inline::gluesTick($value, $before);
                $bare['leaves'][] = [$path . '/children/' . $at, $value];
                $bare['fromText'] += array_fill(strlen($bare['text']), strlen($value), true);
                $bare['text'] .= $value;
            } elseif (in_array($type, self::KINDS_CODE_LITERAL_INLINE_MATH_RAW_INLINE, true) && is_string($value)) {
                $spelled = Inline::codeSpan($value);
                $bare['spans'][] = strlen($bare['text']) . ':' . (strlen($bare['text']) + strlen($spelled));
                self::addBare($bare, $type === NodeType::RawInline ? $spelled . "\x01" : $spelled);
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                self::addBare($bare, "\n");
            } else {
                self::addBare($bare, "\x01");
                self::flattenTicks($nodeRead, $child, $path . '/children/' . $at, $bare);
                self::addBare($bare, "\x01");
            }
            $before = $child;
        }
    }

    /**
     * @param array{
     *     text: string,
     *     fromText: array<int, bool>,
     *     leaves: array<int, array{string, string}>,
     *     spans: array<int, string>,
     *     glued: bool
     * } $bare
     * @param string $spelled
     */
    private static function addBare(array &$bare, string $spelled): void
    {
        if ($spelled !== '') {
            $bare['fromText'] += array_fill(strlen($bare['text']), strlen($spelled), false);
        }
        $bare['text'] .= $spelled;
    }

    /**
     * The code spans that the bare text forms by its backtick runs (C2-I-015), as `start:end`.
     *
     * @param array{
     *     text: string,
     *     fromText: array<int, bool>,
     *     leaves: array<int, array{string, string}>,
     *     spans: array<int, string>,
     *     glued: bool
     * } $bare
     *
     * @return array<int, string>
     */
    private static function bareSpans(array $bare): array
    {
        $text = $bare['text'];
        $runs = [];
        preg_match_all('/`+/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $start]) {
            $escaped = $start > 0 && ($bare['fromText'][$start] ?? false) && ($bare['fromText'][$start - 1] ?? false)
                && $text[$start - 1] === '\\';
            $runs[] = [$escaped ? $start + 1 : $start, $start + strlen($run)];
        }
        $next = [];
        $nearest = [];
        for ($at = count($runs) - 1; $at >= 0; $at--) {
            $length = $runs[$at][1] - $runs[$at][0];
            $next[$at] = $nearest[$length] ?? -1;
            $nearest[$length] = $at;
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

    /**
     * C2-W-088: rounds that escape only the reported openers, which write a group again where its kind rounds end with
     * a node of the tree that did not read back. They go on from the characters those rounds read (C2-W-133).
     */
    public function reportedOpenersAfter(?self $kindRounds): self
    {
        $this->kindRounds = false;
        $this->read = $kindRounds->read ?? 0;

        return $this;
    }

    /**
     * C2-W-125: the rounds of a retesting pass are those of the same pass without a log up to where it stopped, so a
     * pass that starts in the same state goes on from there, with the log those rounds would have written.
     */
    public function twinOf(?self $twin): self
    {
        $this->twin = $twin;

        return $this;
    }

    /**
     * Everything the rounds from the first comparison on read: the planner without its budget, its log, the caches
     * and what a comparison derives from its read-back, and the round's source and the escapes its candidate was
     * written with, which give the comparison. Null where those escapes are not known.
     *
     * @param string $source
     * @param array<string, array<int, true>>|null $escapes
     *
     * @return array<mixed>|null
     */
    private function startState(string $source, ?array $escapes): ?array
    {
        if ($escapes === null) {
            return null;
        }
        $state = get_object_vars($this);
        unset(
            $state['read'],
            $state['trialLog'],
            $state['trialsRetested'],
            $state['twin'],
            $state['startAt'],
            $state['stop'],
            $state['logItems'],
            $state['first'],
            $state['firstEscapes'],
            $state['nextRead'],
            $state['stopRetests'],
            $state['placedOrder'],
            $state['trialled'],
            $state['singleParagraph'],
            $state['readParts'],
        );

        return [$state, $source, $escapes];
    }

    /**
     * In a pass without a trial log, keeps where its rounds stopped: for want of a repair, where a pass with a log
     * retests, or on a repeated state, where it returns.
     *
     * @param array{array<string, true>, string|null, int, array{string, int, int}|null, array<string, array<int, true>>, int} $locals
     * @param bool $retests
     */
    private function keepStop(array $locals, bool $retests): void
    {
        if ($this->trialLog !== null || $this->startAt === null) {
            return;
        }
        [$state, $read] = $this->startAt;
        $planner = clone $this;
        $planner->startAt = null;
        $this->stop = [
            'planner' => $planner,
            'locals' => $locals,
            'consumed' => $this->read - $read,
            'state' => $state,
            'read' => $read,
            'retests' => $retests,
        ];
    }

    /**
     * Before the first comparison of a pass with a trial log: where its twin stopped from the same state, inside this
     * pass's budget, this pass takes over that stop and returns the loop state there. Otherwise it keeps its own state
     * for a later twin.
     *
     * @param string $source
     * @param array<string, array<int, true>>|null $escapes
     *
     * @return array{array<string, true>, string|null, int, array{string, int, int}|null, array<string, array<int, true>>, int}|null
     */
    private function resumedStop(string $source, ?array $escapes): ?array
    {
        if ($this->parent !== null) {
            return null;
        }
        $state = $this->startState($source, $escapes);
        $stop = $this->twin?->stop;
        $this->twin = null;
        $this->startAt = $state === null ? null : [$state, $this->read];
        if (
            $stop === null || $state === null || $this->trialLog === null || $this->read < $stop['read']
            || $this->read + $stop['consumed'] > $this->limit || $stop['state'] !== $state
        ) {
            return null;
        }
        $this->startAt = null;
        $this->adopt($stop['planner'], $stop['consumed']);
        $this->stopRetests = $stop['retests'];

        return $stop['locals'];
    }

    /**
     * Whether a pass that took over its twin's stop retests there, as the twin's rounds would have with a log.
     *
     * @param array<string, array<int, true>> $logged
     */
    private function retestsAtStop(array $logged): bool
    {
        if (!$this->stopRetests) {
            return false;
        }
        $this->logTrials($logged);

        return $this->retestedTrials();
    }

    /**
     * Takes over the state of the twin where it stopped, and replays the log its rounds would have written onto this
     * pass's log.
     */
    private function adopt(self $planner, int $consumed): void
    {
        $own = [
            'read', 'trialLog', 'trialsRetested', 'twin', 'startAt', 'stop', 'logItems', 'limit', 'parent', 'probed',
            'firstEscapes', 'stopRetests',
        ];
        foreach (get_object_vars($planner) as $name => $value) {
            if (!in_array($name, $own, true)) {
                $this->$name = $value;
            }
        }
        $this->read += $consumed;
        foreach ($planner->logItems as [$path, $at]) {
            $this->logTrial($path, $at);
        }
    }

    /**
     * C2-W-125: the pass after every other form lost a node logs the escapes it places and, where it loses the node
     * too, retests them (carve-js `wholeTrials`). The log of an earlier such pass carries over, as do its characters.
     */
    public function retestingAfter(?self $previous): self
    {
        $this->trialLog = $previous->trialLog ?? [];
        $this->read = $previous->read ?? $this->read;

        return $this;
    }

    /**
     * The characters `$other` read are charged to this planner too, so the passes after it share one budget.
     */
    public function chargedAfter(self $other): self
    {
        $this->read = max($this->read, $other->read);

        return $this;
    }

    /**
     * Adds the escapes the round placed beyond `$before` to the trial log of their leaf block, each once, up to its cap.
     *
     * @param array<string, array<int, true>> $before
     */
    private function logTrials(array $before): void
    {
        $placed = $this->placedOrder;
        $this->placedOrder = [];
        foreach ($placed as [$path, $at]) {
            if (!isset($this->escapes[$path][$at])) {
                continue;
            }
            $this->logOne($before, $path, $at);
            $before[$path][$at] = true;
        }
        foreach ($this->escapes as $path => $offsets) {
            foreach ($offsets as $at => $_) {
                $this->logOne($before, $path, $at);
            }
        }
    }

    /**
     * @param array<string, array<int, true>> $before
     * @param string $path
     * @param int $at
     */
    private function logOne(array $before, string $path, int $at): void
    {
        if (isset($before[$path][$at]) || isset($this->linkPlaced[$path][$at])) {
            return;
        }
        if ($this->trialLog === null) {
            $this->logItems[] = [$path, $at];

            return;
        }
        $this->logTrial($path, $at);
    }

    /**
     * @param string $path
     * @param int $at
     */
    private function logTrial(string $path, int $at): void
    {
        $leaf = $this->leafOf($path);
        $log = $this->trialLog[$leaf] ?? [];
        // Past the cap the leaf is not retested, so its log stops growing.
        if (count($log) <= self::MAX_RETESTED_TRIALS && !in_array([$path, $at], $log, true)) {
            $this->trialLog[$leaf][] = [$path, $at];
        }
    }

    /**
     * C2-W-125: each escape was tested with only the escapes placed before it, so one a later escape makes needless
     * or harmful stays. Where the pass loses a node, the logged escapes of each leaf block that does not read back are
     * tested again together, fewest first, and the first set that gives that block is taken (carve-js `retestTrials`,
     * which runs per block group as its rounds do). Each trial reads the top-level block of the leaf alone, so the
     * retest stays linear in the document; the next round reads the whole again.
     */
    private function retestedTrials(): bool
    {
        if ($this->trialLog === null || $this->trialLog === [] || $this->trialsRetested) {
            return false;
        }
        $this->trialsRetested = true;
        $index = $this->writer->layoutIndex($this->layout);
        $byChild = [];
        foreach ($this->trialLog as $leaf => $log) {
            if (preg_match('~^/children/(\d+)~', $leaf, $m) === 1 && count($log) <= self::MAX_RETESTED_TRIALS) {
                $byChild[(int)$m[1]][$leaf] = $log;
            }
        }
        $changed = false;
        $ofChild = $this->escapesByChild();
        foreach ($byChild as $child => $leaves) {
            [$tree, $layout] = $this->writer->isolatedBlock($this->tree, $this->layout, $index, $child);
            $prefix = '/children/' . $child;
            $local = static fn (string $path): string => '/children/0' . substr($path, strlen($prefix));
            $escapes = [];
            foreach ($ofChild[$child] ?? [] as $path => $offsets) {
                $escapes[$local($path)] = $offsets;
            }
            $wanted = self::readPrints($tree)[1];
            foreach ($leaves as $leaf => $log) {
                $want = $wanted[$local($leaf)] ?? null;
                if ($want === null) {
                    continue;
                }
                $log = array_map(static fn (array $entry): array => [$local($entry[0]), $entry[1]], $log);
                $found = $this->rememberedRetest($tree, $layout, $escapes, $log, $local($leaf), $want);
                if ($found === null) {
                    break 2;
                }
                if ($found !== $escapes) {
                    $escapes = $found;
                    $changed = true;
                }
            }
            foreach (array_keys($ofChild[$child] ?? []) as $path) {
                unset($this->escapes[$path]);
            }
            foreach ($escapes as $path => $offsets) {
                $this->escapes[$prefix . substr($path, strlen('/children/0'))] = $offsets;
            }
        }

        return $changed;
    }

    /**
     * `retestedLeaf()`, run once per isolated block, escapes, log and write state: blocks of the same content in one
     * write take the same retest.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, array<int, true>> $escapes
     * @param array<array{string, int}> $log
     * @param string $leaf
     * @param string $want
     *
     * @return array<string, array<int, true>>|null
     */
    private function rememberedRetest(\MarkupCarve\Carve\Ast\Node|array $tree, ?Layout $layout, array $escapes, array $log, string $leaf, string $want): ?array
    {
        $flag = $this->writer->repairFlag();
        if ($flag === null) {
            return $this->retestedLeaf($tree, $layout, $escapes, $log, $leaf, $want);
        }
        $root = $this->root();
        $read = $root->read;
        $inputs = ['retest', $tree, self::retestLayoutKey($tree, $layout), $escapes, $log, $leaf, $want, $this->options, $flag];
        $retest = function () use ($tree, $layout, $escapes, $log, $leaf, $want, $root, $read): array {
            $found = $this->retestedLeaf($tree, $layout, $escapes, $log, $leaf, $want);

            return [[$found, $this->writer->repairFlag() ?? false], $root->read - $read];
        };
        [[$found, $after], $charged] = $this->writer->plan->probe($inputs, $root->limit - $read, $retest);
        $root->read = $read + $charged;
        $this->writer->restoreRepairFlag($after);

        return $found;
    }

    /**
     * The layout of an isolated block as its writes read it: they read the sidecar source only for a control comment
     * (`ControlLines::keepAbove()`) and the byte offsets only in the authored-block fallback, so the key leaves out the
     * source and holds the offsets relative to the block.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    private static function retestLayoutKey(Node|array $tree, ?Layout $layout): ?Layout
    {
        if ($layout === null || str_contains(serialize($tree), 'carve-lint-disable-next-line')) {
            return $layout;
        }
        $base = null;
        foreach ($layout->nodes as $entry) {
            if ($entry->startByte !== null) {
                $base = min($base ?? $entry->startByte, $entry->startByte);
            }
        }
        $nodes = [];
        foreach ($layout->nodes as $entry) {
            $nodes[] = $entry->withByteRange(
                $entry->startByte === null ? null : $entry->startByte - (int)$base,
                $entry->endByte === null ? null : $entry->endByte - (int)$base,
            );
        }

        return $layout->withNodes($nodes)->withoutSource();
    }
}
