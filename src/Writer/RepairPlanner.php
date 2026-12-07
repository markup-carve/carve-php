<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The read-back rounds of C2-W-088, including the ordered C2-W-125 trials.
 *
 * @internal
 */
final class RepairPlanner
{
    use RepairPlannerRules1;
    use RepairPlannerRules2;
    use RepairPlannerRules3;
    use RepairPlannerRules4;
    use RepairPlannerRules5;
    use RepairPlannerRules6;
    use RepairPlannerRules7;
    use RepairPlannerRules8;

    private WriteSession $writer;

    private NodeRead $nodeRead;

    /**
     * @var array<string, array<int, true>>
     */
    private array $escapes = [];

    /**
     * @var array<string, int>
     */
    private array $attempts = [];

    /**
     * @var array<string, int>
     */
    private array $textOrder = [];

    /**
     * @var array<string, array<int, true>>
     */
    private array $trialEscapes = [];

    /**
     * C2-W-125 case five: the backslashes of lone link brackets the link fallback placed. The writer places them, not
     * a round, so the trial log does not take them (carve-js `escapeLoneLinkBrackets`).
     *
     * @var array<string, array<int, true>>
     */
    private array $linkPlaced = [];

    /**
     * The escapes `addEscape()` placed since the last `logTrials()`, in the order it placed them.
     *
     * @var array<array{string, int}>
     */
    private array $placedOrder = [];

    private int $read = 0;

    /**
     * @var array<string, array<array{string, int}>>|null The escapes a C2-W-125 retesting pass placed, by leaf block
     *   and in order; null in other passes.
     */
    private ?array $trialLog = null;

    private bool $trialsRetested = false;

    /**
     * The logged escapes a pass retests together at most: the subsets grow as 2^n (carve-js `MAX_RETESTED_TRIALS`).
     *
     * @var int
     */
    private const MAX_RETESTED_TRIALS = 8;

    /**
     * C2-W-088: whether a round escapes every potential opener of a reported kind, or the reported openers only.
     */
    private bool $kindRounds = true;

    /**
     * @var array<string, array<string, true>> The kinds already escaped, by leaf path.
     */
    private array $kindsDone = [];

    /**
     * @var array<string>
     */
    public const INLINE_CONTAINERS = [
        'superscript', 'subscript', 'emphasis', 'strong', 'underline', 'strike', 'highlight', 'insert', 'delete',
        'link', 'image', 'span', 'inline_footnote', 'inline_extension', 'citation', 'abbreviation', 'quote',
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const INLINE_LEAF_TYPES = [
        NodeType::Paragraph,
        NodeType::Heading,
        NodeType::DefinitionTerm,
        NodeType::CellParagraph,
        NodeType::Line,
        NodeType::CitationDefinition,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType> The nodes whose content a `]` closes.
     */
    private const BRACKETED = [NodeType::Link, NodeType::Span, NodeType::InlineFootnote, NodeType::InlineExtension];

    private int $limit;

    /**
     * The fingerprint of the tree every round compares its read-back with.
     */
    private string $treePrint;

    /**
     * The planner a content probe runs for: its character budget is the one charged.
     */
    private ?self $parent = null;

    /**
     * In a content probe, the type of the probed node.
     */
    private ?string $probed = null;

    /**
     * @var int
     */
    private const MAX_PROBE_ROUNDS = 32;

    /**
     * The first round's candidate and read-back.
     *
     * @var array{
     *     array{
     *         source: string,
     *         text: array<int, int>,
     *         paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>,
     *         ranges: array<string, array{int, int}>
     *     },
     *     array{
     *         equal: bool,
     *         openers: array<string, array<int, true>>,
     *         moved: array<int, array{string, string, int, int, int}>,
     *         read: \MarkupCarve\Carve\Ast\Generated\Document
     *     }
     * }|null
     */
    private ?array $first = null;

    /**
     * The escapes of this round's candidate and its source, while the round is applied.
     *
     * @var array{array<string, array<int, true>>, string}|null
     */
    private ?array $roundSource = null;

    /**
     * `roundSource` and the round's read-back, while the trials of the round are read.
     *
     * @var array{array<string, array<int, true>>, string, \MarkupCarve\Carve\Ast\Generated\Document}|null
     */
    private ?array $roundRead = null;

    /**
     * `roundSource` and the fingerprint of its read-back, while a lone trial of the round is read one source at a time.
     *
     * @var array{array<string, array<int, true>>, string, string}|null
     */
    private ?array $roundPrint = null;

    /**
     * `readPrints()` of the read-back the next round starts from, when its comparison has them.
     *
     * @var array<string, string>|null
     */
    private ?array $readParts = null;

    /**
     * `readParts` of the round's read-back, while `roundRead` holds it.
     *
     * @var array<string, string>|null
     */
    private ?array $roundParts = null;

    /**
     * A source a trial read and its read-back, which the next round takes when it writes the same source.
     *
     * @var array{string, \MarkupCarve\Carve\Ast\Generated\Document}|null
     */
    private ?array $nextRead = null;

    /**
     * Whether the last read-back of `compared()` is one paragraph, which a content probe's first round needs.
     */
    private bool $singleParagraph = false;

    /**
     * The backslashes the comparison of the last round asked for, before its kind escapes.
     *
     * @var array<string, array<int, true>>
     */
    private array $compareAsks = [];

    /**
     * @var array<string, true>|null `linkTexts()`.
     */
    private ?array $linkTexts = null;

    /**
     * The escapes of the source `repair()` settled on.
     *
     * @var array<string, array<int, true>>|null
     */
    private ?array $settledEscapes = null;

    /**
     * A pass without a trial log that this one repeats until its rounds stop (`repair()`).
     */
    private ?self $twin = null;

    /**
     * `startState()` after the first comparison, with the characters read until then.
     *
     * @var array{array<mixed>, int}|null
     */
    private ?array $startAt = null;

    /**
     * Where the rounds of a pass without a trial log stopped (`keepStop()`).
     *
     * @var array{
     *     planner: self,
     *     locals: array{array<string, true>, string|null, int, array{string, int, int}|null, array<string, array<int, true>>, int},
     *     consumed: int,
     *     state: array<mixed>,
     *     read: int,
     *     retests: bool
     * }|null
     */
    private ?array $stop = null;

    /**
     * Whether the stop this pass took over is one where a pass with a log retests.
     */
    private bool $stopRetests = false;

    /**
     * The escapes `logTrials()` would have logged, in order, while there is no log.
     *
     * @var array<array{string, int}>
     */
    private array $logItems = [];

    /**
     * The escapes the candidate of `startFrom()` was written with, where the caller names them.
     *
     * @var array<string, array<int, true>>|null
     */
    private ?array $firstEscapes = null;

    /**
     * @var array<string, array<int, true>> C2-W-125, case eight: the `[` of each text `^[` whose early closer this round
     *   escaped.
     */
    private array $notesDone = [];

    /**
     * @var array<string, array<string>>|null The text paths of each leaf block, in source order.
     */
    private ?array $leafTexts = null;

    /**
     * @var array<string, string>|null The leaf block of each text in `$textOrder`, by text path.
     */
    private ?array $textLeaf = null;

    /**
     * @var int
     */
    private const MAX_ACROSS = 16;
}
