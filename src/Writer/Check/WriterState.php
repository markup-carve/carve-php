<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use LogicException;
use MarkupCarve\Carve\Writer\CellPairFragments;
use MarkupCarve\Carve\Writer\CompareSession;
use MarkupCarve\Carve\Writer\DivNames;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\TextWriteContext;
use WeakMap;

/**
 * What the comparison and the rounds read and change of the writer (the fields of carve-js `Writer` in write-state.ts
 * that write-check.ts uses). Maps by node are keyed by `spl_object_id` of the `Node`.
 *
 * @internal
 */
final class WriterState
{
    public ?AuthoredSlots $authoredSlots = null;

    public TextWriteContext $text;

    public CompareSession $compare;

    /**
     * @var array{list<\MarkupCarve\Carve\Writer\Check\Node>, array<int, \MarkupCarve\Carve\Writer\Check\KindBlock>}|null
     */
    public ?array $kindBlockCache = null;

    /**
     * @var array<int, list<int>>
     */
    public array $subsetOrders = [];

    /**
     * @var array{string, int, array<int, true>}|null
     */
    public ?array $noteSpans = null;

    /**
     * The columns of a place: a paragraph is written at `line * PLACE_COLUMNS + column` (carve-js `PLACE_COLUMNS`).
     *
     * @var int
     */
    public const PLACE_COLUMNS = 8192;

    /**
     * A read-back source past which its views are made at once.
     *
     * @var int
     */
    private const LONG_READ = 65536;

    public Shared $shared;

    /**
     * The parse of the last comparison.
     */
    public ?Node $parsed = null;

    /**
     * @var array<string, mixed> The parse options (extensions).
     */
    public array $options = [];

    private ?DivNames $divNames = null;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, array<int, list<string>>> The prints of the core block of each
     *   extension by its spelling (`BlockSources`).
     */
    public WeakMap $extensionCores;

    public function divNames(): DivNames
    {
        $extensions = $this->options['extensions'] ?? null;

        return $this->divNames ??= new DivNames(
            is_array($extensions) ? array_filter($extensions, static fn ($item): bool => is_object($item) || is_string($item)) : [],
        );
    }

    /**
     * @var array<int, list<int>> The escapes placed so far, ascending offsets by text node id.
     */
    public array $escapes = [];

    /**
     * The exact group source whose final Stage B parse read back as the written group.
     */
    public ?string $verifiedStageBSource = null;

    public bool $lintChecked = false;

    /**
     * Whether the lines are those of the plain fallback (C2-W-088).
     */
    public bool $plainKept = false;

    /**
     * Whether the escapes of `AttributeQuotes` were tried for the group.
     */
    public bool $quotesTried = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node> The text nodes of `escapes`, by id.
     */
    public array $escaped = [];

    /**
     * @var array<int, int> The form each node is written in, by node id (carve-js `forms`).
     */
    public array $forms = [];

    /**
     * @var array<int, true> The nodes whose form the group writer glued to the text before them, by node id.
     */
    public array $glued = [];

    // The writer of the group's lines (carve-js `writeBlocks`).
    public ?GroupWriter $groupWriter = null;

    /**
     * The range trace of the candidate most recently written by `groupWriter`.
     *
     * @var array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     paragraphStarts?: array<string, array{int, int}>,
     *     fragments?: \MarkupCarve\Carve\Writer\CellPairFragments,
     *     nodeTypes?: list<string>
     * }|null
     */
    public ?array $groupCandidate = null;

    public ?CellPairFragments $groupFragments = null;

    /**
     * The bare write of a lone paragraph group that took no branch of a group write, with the writer, the inputs and
     * the `Text` state it read and the repair flag it left: a write outside a group spells it the same.
     *
     * @var array{
     *   object, \MarkupCarve\Carve\Ast\Node|array<string, mixed>, array<string, array<int, true>>,
     *   array<int, int>, array<mixed>, string, bool
     * }|null
     */
    public ?array $groupBare = null;

    // The same group written with the sidecar's authored reference text (C2-W-075).
    public ?GroupWriter $verbatimGroupWriter = null;

    public int $groupFirst = 0;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $group = [];

    /**
     * What `BareBreaks` found in a group.
     *
     * @var array{list<\MarkupCarve\Carve\Writer\Check\Node>, array<int, true>}|null
     */
    public ?array $bareBreaks = null;

    // C2-W-125 case five: the group holds link text, and its bare brackets took their backslash.
    public bool $sawLink = false;

    public bool $linkFallback = false;

    // The lines of the last pass still hold the backslashes that `pruneGroupEscapes` tests.
    public bool $pruneDue = false;

    /**
     * Links whose leading caret stays bare behind a text note closer (C2-W-125 case eight).
     *
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $caseEightLinks = [];

    /**
     * The nodes of `$caseEightLinks` that `PendingCarets` added, by object id, which it takes back once an escape ends
     * their note.
     *
     * @var array<int, true>
     */
    public array $pendingCarets = [];

    /**
     * @var array<int, array<int, true>> The backslashes `linkFallback` placed, by text node id.
     */
    public array $linkPlaced = [];

    /**
     * @var array<int, list<int>> The lone link brackets of each text in link text, by node id, while the link fallback
     * is on (carve-js `escapeLoneLinkBrackets`, which places them on every write of the link).
     */
    public array $linkLone = [];

    // C2-W-005: the group is written below one blank line.
    public bool $blankFirst = false;

    /**
     * @var list<array{int, \MarkupCarve\Carve\Writer\Check\Node}> carve-js `refuseRepair`: the loss entries of rounds
     * that repeated or ran out, by their index in `lossLog`. A restore that drops the entry drops the refusal.
     */
    public array $refusals = [];

    public ?Check $lastCheck = null;

    // The switches of the pass (write-passes.ts): the whole-tree trial test and the closer kinds of C2-W-088.
    public bool $wholeTrials = false;

    public bool $closerKinds = false;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>|null The trials of a `wholeTrials` pass, or null outside one.
     */
    public ?array $trialLog = null;

    public bool $trialsRetested = false;

    // What the pass being run read and charged (`PassMemo`), shared with its probes; null outside a pass.
    public ?PassTrace $pass = null;

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> Each loss in the order it was recorded.
     */
    public array $lossLog = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Attempt>
     */
    public array $attempts = [];

    /**
     * @var array<int, true> The nodes the writer reported as lost when it wrote them.
     */
    public array $lost = [];

    /**
     * @var array<int, list<string>> The attribute keys the writer reported and did not write, by node id.
     */
    public array $lostKeys = [];

    /**
     * @var array<int, string> The raw source the writer took for a node from the sidecar, by node id.
     */
    public array $raws = [];

    /**
     * @var array<int, true> The emphasis and strong nodes braced for their content or place.
     */
    public array $bracedAnyway = [];

    /**
     * @var list<string> The lines of the blocks being written.
     */
    public array $lines = [];

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> The paragraphs written and the place of each (carve-js `starts`).
     */
    public array $starts = [];

    public ?PlanWhy $planWhy = null;

    public ?string $authored = null;

    public bool $kindRounds = false;

    /**
     * C2-I-089: whether a failed fallback goes on beside a bare `^[`, after every other form lost a node.
     */
    public bool $noteRounds = false;

    /**
     * C2-W-125 case eight: whether every link or span text that starts with a caret counts as one that a note lets form.
     */
    public bool $anyCaret = false;

    /**
     * C2-W-088 Stage B (carve#6579): the group takes the bare, verify and fallback procedure.
     */
    public bool $stageB = true;

    /**
     * The plain fallback a group defers until its authored-block fallback has failed.
     */
    public ?PlainFallback $plainFallback = null;

    /**
     * The plain fallback that failed, with the escapes of the texts that do not read back alone (`PassesNearest`).
     */
    public ?GroupSnapshot $nearest = null;

    /**
     * @var array<string, true> The keys of the link definitions of the document (carve-js `linkKeys`).
     */
    public array $linkKeys = [];

    /**
     * The folded definitions of the document, which a group reads back with.
     */
    public ?ReadbackScope $foldedScope = null;

    /**
     * @var array<string, string> The abbreviation terms of the document, each with its expansion; the first wins.
     */
    public array $abbreviations = [];

    public function __construct(public Spell $spell, ?TextWriteContext $text = null, ?CompareSession $compare = null)
    {
        $this->shared = new Shared();
        $this->extensionCores = new WeakMap();
        $this->text = $text ?? new TextWriteContext();
        $this->compare = $compare ?? new CompareSession($this->text);
    }

    /**
     * Built per use: a service held here would point back at this state and keep it alive.
     */
    public function passMemoState(): PassMemoState
    {
        return new PassMemoState($this);
    }

    /**
     * Built per use: a service held here would point back at this state and keep it alive.
     */
    public function treeGroupState(): TreeGroupState
    {
        return new TreeGroupState($this);
    }

    /**
     * Built per use: a service held here would point back at this state and keep it alive.
     */
    public function roundState(): RoundState
    {
        return new RoundState($this);
    }

    /**
     * Built per use: a service held here would point back at this state and keep it alive.
     */
    public function passes(): Passes
    {
        return new Passes($this);
    }

    /**
     * The group written with the escapes `escapes` and parsed (carve-js `groupTree`).
     *
     * @phpstan-impure
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $escapes
     */
    public function groupTree(array $group, bool $first, array $escapes): Node
    {
        $round = $this->roundState();
        $round->useEscapes($escapes, $group);
        $this->lines = [];
        $this->starts = [];
        $this->writeGroup($group);

        return Compare::parseChunk($this, $round->source($first));
    }

    /**
     * C2-W-133: whether the repair of the group has parsed more than its limit.
     */
    public function exhausted(): bool
    {
        return $this->shared->chars > $this->shared->limit || $this->shared->rewritten > $this->shared->limit;
    }

    /**
     * @return list<int>
     */
    public function escapesOf(Node $node): array
    {
        return $this->escapes[spl_object_id($node)] ?? [];
    }

    /**
     * The index in `escapesOf($node)`, which stays ascending, of the first escape at or after `$from` (carve-js
     * `firstFrom`).
     */
    public function firstEscapeFrom(Node $node, int $from): int
    {
        $offsets = $this->escapes[spl_object_id($node)] ?? [];
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($offsets[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    public function hasEscape(Node $node, int $at): bool
    {
        return ($this->escapes[spl_object_id($node)][$this->firstEscapeFrom($node, $at)] ?? null) === $at;
    }

    /**
     * C2-W-011, C2-W-117: records that `node`, or its field `field`, could not be written. One entry per node, but the
     * glyph and the source of a sign follow its kind (C2-A-098).
     */
    public function lose(Node $node, ?string $field): void
    {
        $id = spl_object_id($node);
        if (isset($this->lost[$id])) {
            if ($field === 'glyph' || $field === 'source') {
                $this->lossLog[] = [$node, $field];
            }

            return;
        }
        $this->lost[$id] = true;
        $this->shared->held[] = $node;
        $this->lossLog[] = [$node, $field];
    }

    /**
     * Writes `group` into `lines` with the escapes and forms of this state.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @throws \LogicException Where no group writer is set.
     */
    public function writeGroup(array $group): void
    {
        if ($this->groupWriter === null) {
            throw new LogicException('A round writes its group through a group writer.');
        }
        $this->groupWriter->write($this, $group);
    }

    /**
     * The rounds repeat or run out, so `node`, the group's first block, has no spelling (carve-js `refuseRepair`).
     */
    public function refuse(Node $node): void
    {
        $this->lose($node, null);
        foreach ($this->lossLog as $at => [$lost]) {
            if ($lost === $node) {
                $this->refusals[] = [$at, $node];

                return;
            }
        }
    }

    /**
     * Whether a refusal is still in the loss log.
     */
    public function refused(): bool
    {
        foreach ($this->refusals as [$at, $node]) {
            if (($this->lossLog[$at][0] ?? null) === $node) {
                return true;
            }
        }

        return false;
    }

    /**
     * Takes back the losses recorded after the first `count` (carve-js `rollBackLosses`).
     */
    public function rollBackLosses(int $count): void
    {
        foreach (array_slice($this->lossLog, $count) as [$node]) {
            unset($this->lost[spl_object_id($node)]);
        }
        $this->lossLog = array_slice($this->lossLog, 0, $count);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function pairEscapes(array $group): array
    {
        return $this->groupWriter?->pairEscapes($this, $group) ?? [];
    }

    public function isLost(Node $node): bool
    {
        return isset($this->lost[spl_object_id($node)]);
    }

    public function form(Node $node): int
    {
        return $this->forms[spl_object_id($node)] ?? 0;
    }

    /**
     * carve-js `recordedRaw`.
     */
    public function recordedRaw(Node $node): ?string
    {
        return $this->raws[spl_object_id($node)] ?? null;
    }

    /**
     * carve-js `isBracedAnyway`.
     */
    public function isBracedAnyway(Node $node): bool
    {
        $id = spl_object_id($node);
        if (isset($this->bracedAnyway[$id])) {
            return true;
        }
        // A pass notes a node it finds absent, which a later member would change.
        if ($this->pass !== null) {
            $this->pass->braced[$id] = $node;
        }

        return false;
    }

    /**
     * Whether a parse of the writer reads nothing but its source, so a tree of the same source can stand in for it.
     */
    public function plainParse(): bool
    {
        return ($this->options['extensions'] ?? []) === [] && $this->abbreviations === [] && $this->linkKeys === [];
    }

    /**
     * A source whose tree the parse cache gave up is counted as `parseChunk` counts it, but its tree is reused.
     */
    public function parsedTree(string $source, bool $cacheable): Node
    {
        $store = $this->shared->parseCache->kept;
        $short = $cacheable && strlen($source) <= KeptTrees::MAX_PARSED_SOURCE;
        if ($short && isset($store->parsed[$source])) {
            return $store->parsed[$source];
        }
        // A group is read with the link keys and abbreviations of its document in place of its own (carve-js `parsedTree`).
        $scope = $this->foldedScope ?? new ReadbackScope($this->linkKeys, $this->abbreviations, false);
        $parsed = Node::view($this->compare->read($source, $this->options, scope: $scope), $this->compare->prints());
        // The views of a long group are made at once and the pages its read left empty go back, as a mirror's were.
        if (strlen($source) > self::LONG_READ) {
            $parsed->expand();
            gc_mem_caches();
        }
        if ($short) {
            $store->keep($source, $parsed);
        }

        return $parsed;
    }
}
