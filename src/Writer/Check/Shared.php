<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use WeakMap;

/**
 * What the writer of a group shares with the writers of its probes: carve-js copies its `Writer` with a spread, so
 * these maps and the work count stay one object across every probe level, while a `WriterState` clone does not.
 *
 * @phpstan-type ProbeTaken list<array{\MarkupCarve\Carve\Writer\Check\Node, int}>
 * @phpstan-type Probe array{found: bool|null, taken: ProbeTaken, leads: ProbeTaken}
 *
 * @internal
 */
final class Shared
{
    /**
     * @var int The headroom below the limit both a kept pass and its replay must leave.
     */
    private const HEADROOM = 2_000_000;

    /**
     * @var array<string, bool> Whether a line opens a block behind the paragraph line written before it.
     */
    public array $lineOpens = [];

    /**
     * @var array<string, Probe>
     */
    public array $probes = [];

    /**
     * @var array<int, array<string, \MarkupCarve\Carve\Writer\Check\Node>> The stand-in texts of a probe, by anchor node.
     */
    public array $standIns = [];

    /**
     * @var array<int, true> C2-A-175: the pair text of each ruby or small caps the writer lost, and the stand-ins for its
     * parentheses, by node id.
     */
    public array $lostContent = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\ReadForm> By definition list.
     */
    public WeakMap $readForms;

    /**
     * @var array<int, true> The nodes that stand in for a lost list, by id. `$readForms` keeps them alive.
     */
    public array $readStandIns = [];

    /**
     * @var array<int, int> The id of each node in the keys of the probes.
     */
    public array $nodeIds = [];

    /**
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> C2-I-118: the escapes placed behind a capped opener.
     */
    public array $cappedRuns = [];

    /**
     * @var array<int, string> The content key of each node `extendClosers` compared, by node id.
     */
    public array $contentKeys = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, list<int>> Object ids below an inline node, including that node.
     */
    public WeakMap $inlineMembers;

    /**
     * Side-effect-free inline spellings by node and local writer state.
     *
     * @var array<string, array{\MarkupCarve\Carve\Writer\Check\Node, string}>
     */
    public array $inlineSpells = [];

    public int $inlineBytes = 0;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, int>
     */
    public WeakMap $pathNodeTokens;

    public int $nextPathNodeToken = 0;

    /**
     * @var array<string, array{paths: array<int, list<string>>, bytes: int}>
     */
    public array $pathMaps = [];

    public int $pathMapBytes = 0;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, string>
     */
    public WeakMap $codeSpells;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, bool>
     */
    public WeakMap $plainTexts;

    /**
     * @var array<string, true> C2-W-088: the braced kinds a round reported, `{` and its mark.
     */
    public array $reportedBraceKinds = [];

    public int $parses = 0;

    public ParseCache $parseCache;

    /**
     * C2-W-133: the characters the repair of the group has parsed, and its limit.
     */
    public int $chars = 0;

    public int $limit = PHP_INT_MAX;

    /**
     * C2-W-133: bytes the repair has written in all rounds of this document.
     */
    public int $rewritten = 0;

    /**
     * Keeps the stand-ins and mirrored nodes alive, so no `spl_object_id` key is reused within one write.
     *
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $held = [];

    public function __construct()
    {
        $this->parseCache = new ParseCache();
        $this->inlineMembers = new WeakMap();
        $this->readForms = new WeakMap();
        $this->pathNodeTokens = new WeakMap();
        $this->codeSpells = new WeakMap();
        $this->plainTexts = new WeakMap();
    }

    /**
     * Whether the charges with `chars` and `rewritten` more stay so far below the parse limit that no pass sizes its work
     * by the rest.
     */
    public function roomy(int $chars = 0, int $rewritten = 0): bool
    {
        return max($this->chars + $chars, $this->rewritten + $rewritten) + self::HEADROOM <= $this->limit;
    }
}
