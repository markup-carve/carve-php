<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * One comparison of written blocks with their parse: what it asks the next write to change (carve-js `Check`,
 * write-check.ts). Sets of escapes are keyed by `spl_object_id` of the `Escape`, sets of nodes by that of the `Node`.
 *
 * @phpstan-import-type MarkedWrite from \MarkupCarve\Carve\Writer\Check\MarkedTrace
 * @internal
 */
final class Check
{
    private ?MarkedTrace $markedTrace = null;

    /**
     * Whether a nonempty set of escapes marks only backticks.
     *
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    public function allTicks(array $escapes): bool
    {
        foreach ($escapes as $escape) {
            if (!$escape->isTick()) {
                return false;
            }
        }

        return $escapes !== [];
    }

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $escapes = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape> Escapes of an earlier round that did not help and are taken back (C2-W-088).
     */
    public array $retracted = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape> The escapes a node that did not form asked for (C2-W-125 trials).
     */
    public array $trials = [];

    /**
     * @var array<int, array<int, bool>> The escapes asked for and taken back, by text node id and offset.
     */
    public array $marks = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $forms = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $respelled = [];

    public bool $misaligned = false;

    /**
     * The line of the parse that holds the first written line of the group, or null in a probe of part of it.
     */
    public ?int $firstLine = null;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node> Paragraphs that met a block opened on a line above them.
     */
    public array $displaced = [];

    /**
     * @var array<int, int>|null The parse line of each written paragraph, by node id.
     */
    private ?array $writtenLines = null;

    /**
     * C2-W-124: the blocks hold a lost node that other blocks are read from, so the texts alone tell what to repair.
     */
    public bool $settlesByText = false;

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> What no change repairs.
     */
    public array $losses = [];

    /**
     * The flags the content under comparison was written with (`Spell::IN_*`).
     */
    public int $flags = 0;

    /**
     * C2-A-093: the counts of a cell are a resolution result in a table that has span marks.
     */
    public bool $spanMarks = false;

    /**
     * Whether the blocks stand in a div with hard breaks (`BlockSources`).
     */
    public bool $hardDiv = false;

    public ?Node $owner = null;

    /**
     * Escapes that open a run of escapes (`extendChains`), with the construct each stops.
     *
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, int, \MarkupCarve\Carve\Writer\Check\Node}>
     */
    public array $chains = [];

    /**
     * The written group the parse under comparison was made of, or null in a probe of part of it.
     */
    public ?string $source = null;

    // The first expected inline at which comparison could not resume, and the parsed byte behind it (C2-W-088).
    public ?Node $stopNode = null;

    public int $stopByte = 0;

    /**
     * @var array<int, array<int, true>> C2-W-088: the escapes among `escapes` that make a line opener text, by text node id.
     */
    public array $lineEscapes = [];

    /**
     * @var array<int, array<int, true>> C2-W-088: block openers inside a line, by text node id.
     */
    public array $ownEscapes = [];

    /**
     * The text whose start the parse read as a task box.
     */
    public ?Node $boxed = null;

    public bool $cut = false;

    /**
     * Whether the blocks under comparison stand at a content column, where a list marker interrupts a paragraph.
     */
    public bool $atContentColumn = false;

    /**
     * C2-W-040: the content under comparison is a container title, whose markup quotes take a backslash.
     */
    public bool $inTitle = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $leadTrials = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $codeTrials = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape> The code trials behind a node's closer, which close a
     *   code span the parse opened in the node's content.
     */
    public array $codeClosers = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $closers = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $readOn = [];

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Escape}>
     */
    public array $earlyClosers = [];

    /**
     * @var list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, int, int}> The inline nodes around the content, innermost last.
     */
    public array $around = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $reported = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape> The escapes of openers of constructs the parse holds and the tree does not.
     */
    public array $constructs = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $behind = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>|null The escapes the round asked for before C2-W-088 added
     *   every potential opener of the reported kinds; null where it added none.
     */
    public ?array $beforeKinds = null;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $lengthening = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $pairedLengthening = [];

    /**
     * C2-I-118: the capped openers escaped, with the end of their construct.
     *
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, int, int}>
     */
    public array $capped = [];

    public bool $earlyCloser = false;

    /**
     * @var array<int, array<int, \MarkupCarve\Carve\Writer\Check\Escape>> The first `$indexed` escapes, by text id and offset.
     */
    private array $placedAt = [];

    private int $indexed = 0;

    /**
     * @var array<int, array<int, true>>
     */
    public array $notesDone = [];

    /**
     * @var array<int, bool> Whether a node of the tree holds a caret pair, by object id (C2-W-125 case eight).
     */
    public array $caretPairs = [];

    public ?Node $note = null;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $parsed = [];

    public int $parsedAt = 0;

    /**
     * The offset in the text `$parsed[$parsedAt]` where the unread node stands.
     */
    public int $parsedOffset = 0;

    /**
     * The last block row one looked for behind a missing node: the id of its text node, its brace, its end, below zero
     * where it is none, and whether the brace took the backslash.
     *
     * @var array{int, int, int, bool}
     */
    public array $attributeText = [0, 0, -1, false];

    public bool $formsAround = false;

    /**
     * @var array{
     *     head: \MarkupCarve\Carve\Writer\Check\Node|null, length: int, end: int, breaks: int,
     *     plain: bool, state: array{int, int, int}, flags: int
     * }|null
     */
    public ?array $breakPrefix = null;

    /**
     * @var array{
     *     head: \MarkupCarve\Carve\Writer\Check\Node|null, length: int, end: int, retracted: int
     * }|null
     */
    public ?array $noteScan = null;

    /**
     * C2-W-088: Stage B applies one ordered C2-W-125 row per missing node in the bare comparison.
     */
    public bool $stageB = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node> The node or text before each escape of `behind`, where a
     *   reported opener would repair it instead (carve-js `behind` map).
     */
    public array $behindOwners = [];

    /**
     * The Stage B parse already reads back as the group.
     */
    public bool $readsBack = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape> Escapes C2-W-125 rows one and five place in the bare
     *   round (carve#7900): a construct reported there keeps its kind.
     */
    public array $bareRows = [];

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Escape, bool}> The escapes a line that opened a block asks for,
     *   with whether each reports a construct; placed after the round's line openers.
     */
    public array $openedLines = [];

    public function __construct(public WriterState $w)
    {
    }

    /**
     * A Compare service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function compare(): Compare
    {
        return new Compare($this);
    }

    /**
     * A Respell service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function respell(): Respell
    {
        return new Respell($this);
    }

    /**
     * A Kinds service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function kinds(): Kinds
    {
        return new Kinds($this);
    }

    /**
     * A Smart service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function smart(): Smart
    {
        return new Smart($this);
    }

    /**
     * The escape this round placed before the character `$at` of `$node`, or null.
     */
    public function placed(Node $node, int $at): ?Escape
    {
        for ($count = count($this->escapes); $this->indexed < $count; $this->indexed++) {
            $escape = $this->escapes[$this->indexed];
            $this->placedAt[spl_object_id($escape->node)][$escape->at] = $escape;
        }

        return $this->placedAt[spl_object_id($node)][$at] ?? null;
    }

    /**
     * Removes the escapes from the one at `$from` on and returns them.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function takeEscapes(int $from): array
    {
        $this->indexed = min($this->indexed, $from);

        return array_splice($this->escapes, $from);
    }

    /**
     * The trace of `$write`, kept for the next block of the same comparison.
     *
     * @phpstan-param MarkedWrite $write
     *
     * @param array{source: string, ...} $write
     * @param string $source
     */
    public function markedTrace(array $write, string $source): MarkedTrace
    {
        if ($this->markedTrace?->isOf($write, $source) !== true) {
            $this->markedTrace = new MarkedTrace($write, $source);
        }

        return $this->markedTrace;
    }

    /**
     * A Unheld service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function unheld(): Unheld
    {
        return new Unheld($this);
    }

    /**
     * A Notes service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function notes(): Notes
    {
        return new Notes($this);
    }

    /**
     * A CloserBatch service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function closerBatch(): CloserBatch
    {
        return new CloserBatch($this);
    }

    /**
     * A Round service for this check; it holds no state of its own, so it is built per use and no cycle keeps the check alive.
     */
    public function round(): Round
    {
        return new Round($this);
    }

    /**
     * Whether the block `$parsed` starts above the first written line of the paragraph `$node`.
     */
    public function startsAbove(Node $parsed, Node $node): bool
    {
        if ($this->firstLine === null || $parsed->line === null) {
            return false;
        }
        if ($this->writtenLines === null) {
            $this->writtenLines = [];
            foreach ($this->w->starts as [$paragraph, $place]) {
                $this->writtenLines[spl_object_id($paragraph)] = intdiv($place, WriterState::PLACE_COLUMNS) + $this->firstLine;
            }
        }

        return $parsed->line < ($this->writtenLines[spl_object_id($node)] ?? 0);
    }

    /**
     * carve-js `changes`.
     */
    public function changes(): int
    {
        return count($this->escapes) + count($this->forms) + count($this->retracted);
    }

    /**
     * Whether this comparison asked for the backslash itself, so the parse under comparison was read without it.
     */
    public function escapesNow(Node $node, int $at): bool
    {
        return $this->marks[spl_object_id($node)][$at] ?? false;
    }

    /**
     * The last escape asked for.
     */
    public function last(): Escape
    {
        return $this->escapes[count($this->escapes) - 1];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $set
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     */
    public static function add(array &$set, Escape $escape): void
    {
        $set[spl_object_id($escape)] = $escape;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $set
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     */
    public static function has(array $set, Escape $escape): bool
    {
        return isset($set[spl_object_id($escape)]);
    }
}
