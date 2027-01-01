<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The canonical writer (`writer.md`): a tree, and optionally the layout sidecar returned with it (C2-W-001), to Carve
 * source. Options: `alignTables` (C2-W-068), `normalize` (C2-W-127).
 *
 * @phpstan-type GroupRange array{int, int, int, int, bool}
 * @phpstan-type BareRead array{
 *     string, \MarkupCarve\Carve\Ast\Node\Document, string, array<string, string>|null, string, array<int, GroupRange>|null
 * }
 * @phpstan-type MarkedCandidate array{
 *     source: string,
 *     text: array<int, int>,
 *     paths: array<int, string>,
 *     nodes: array<int, array{string, string, int, int}>,
 *     ranges: array<string, array{int, int}>
 * }
 * @phpstan-type MarkedBare array{string, MarkedCandidate}
 * @phpstan-type DecodedValue mixed
 *
 * @internal
 */
final class WriteSession
{
    use WriteAuthoredReferences;
    use WriteAuthoredLeafLines;
    use WriteReferenceAndAttributeChecks;
    use WriteCheckInitialization;
    use WriteDirectCappedPass;
    use WriteGeneratedCertificate;
    use WriteSoftBreakLines;
    use WriteLineCaretEscapes;
    use WriteKindAndLegacyChecks;
    use WriteLocalAndUnspelledRepair;
    use WritePassesResult;
    use WriteBareSettledGroups;
    use WriteUnspelledGroupChecks;
    use WriteGroupPasses;
    use WriteBareEscapeChecks;
    use WriteLossAndStandaloneChecks;
    use WriteLintRound;
    use WriteGroupReadback;
    use WriteCheckedGroups;
    use WriteCandidateAndSourceRules;
    use WriteLossAudit;
    use WriteInterruptedInline;
    use WriteTextFieldShape;
    use WriteWrappedLinkTicks;
    use WriteStructuralRecovery;
    use WriteRespelledSlots;

    public readonly TextWriteContext $text;

    public readonly PlanSession $plan;

    public readonly CompareSession $compare;

    public readonly NodeRead $nodeRead;

    private readonly FieldLossesOnly $fieldsOnly;

    public function __construct(?TextWriteContext $text = null, ?CompareSession $compare = null)
    {
        $this->text = $text ?? new TextWriteContext();
        $this->plan = new PlanSession($this->text);
        $this->compare = $compare ?? new CompareSession($this->text);
        $this->nodeRead = new NodeRead();
        $this->fieldsOnly = new FieldLossesOnly($this->compare);
    }

    /**
     * Whether the sections of the tree of the write in progress leave it with `OmittedNodes`.
     */
    private bool $opensSections = false;

    /**
     * The marks of the paired spans whose braced opener in their text the local write leaves to the read-back.
     *
     * @var array<string, string>
     */
    private const BRACED_CLOSERS = Marks::BRACED_ONLY;

    /**
     * Emphasis and strong may be written braced, where a braced opener of their mark in their text takes the closer.
     *
     * @var array<string, string>
     */
    private const PAIRED_CLOSERS = Marks::BARE;

    /**
     * The fields the writer does not spell as text.
     *
     * @var array<string, true>
     */
    private const NO_SPELLING = ['type' => true, 'astVersion' => true];

    /**
     * @var string
     */
    private const PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /**
     * The source while `formatWithDiagnostics` writes the tree of its parse, which a read-back can match field for
     * field; a supplied tree may lack fields a parse adds, so its read-back is no proof of a misread.
     */
    private ?string $parsedSource = null;

    /**
     * The formatter source retained while its checked writer runs.
     */
    private ?string $sourceForWrite = null;

    /**
     * Whether a write since the last reset escaped a plus form (`PlusFree`): that local write is no bare form, so
     * Stage B decides its group (C2-W-088).
     */
    private bool $plusEscaped = false;

    /**
     * The last unscoped read of written source for the reference href audit. Longer sources are released after their
     * first check, as the writer's readback memo does (carve#6413).
     *
     * @var array{string, \MarkupCarve\Carve\Ast\Node\Document}|null
     */
    private ?array $lastWrittenReadback = null;

    /**
     * @var int The maximum source bytes retained for the next reference audit.
     */
    private const SHARED_READBACK_BYTES = 65536;

    /**
     * The tree of a write with a loss and the print its escaped local write reads back as, which stands in for the
     * tree's own print in the checks of that write.
     *
     * @var array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    private ?array $lossTarget = null;

    /**
     * Whether the first local write of the outer check left an escape to the read-back.
     */
    private ?bool $firstUndecided = null;

    /**
     * The fingerprint each read-back of the outer write gave, by source: the steps after the rounds read some of their
     * forms again. Each entry also holds whether the read came through `ReadbackRound` and whether it has a table cell,
     * the one node the two decodings spell apart. Null outside `writeWithDiagnostics()`.
     *
     * @var array<string, array{string, bool, bool}>|null
     */
    private ?array $readPrints = null;

    /**
     * @var int The source bytes `$readPrints` keeps at most.
     */
    private const READ_PRINT_BYTES = 1_048_576;

    /**
     * `trimmedPrint()` of the last trees of the outer write, newest first: the steps after the rounds compare with the
     * print the rounds compared with, and whether nothing was trimmed. Null outside `writeWithDiagnostics()`.
     *
     * @var array<int, array{\MarkupCarve\Carve\Ast\Node, array<string, mixed>, string, bool}>|null
     */
    private ?array $trimmedPrints = null;

    /**
     * @var int The trees `$trimmedPrints` keeps at most.
     */
    private const TRIMMED_PRINTS = 4;

    /**
     * The scan of the supplied tree, until the write of that tree takes it.
     */
    private ?SuppliedScan $scan = null;

    /**
     * The layout with its verbatim reference texts while the rounds write every reference from the tree (C2-W-075).
     */
    private ?Layout $verbatimLayout = null;

    /**
     * Whether the fallbacks after the rounds settle a lossy write of the tree being written (carve-js `settleLosses`).
     *
     * @var (\Closure(\MarkupCarve\Carve\Writer\WriteResult): bool)|null
     */
    private ?Closure $lossSettles = null;

    /**
     * C2-W-088 (carve#7872): the write in which every lossy group whose authored source reads back takes it, kept for
     * when no other fallback settles the loss (carve-js `authoredGroupReadsBack`).
     */
    private ?string $authoredGroupForm = null;

    /**
     * Whether each authored form of the last passes took only the slots that did not read back, not a whole group.
     */
    private bool $slotsRecovered = true;

    /**
     * Whether a group of the last passes took the plain fallback.
     */
    private bool $plainKept = false;

    /**
     * Whether the write already reports a loss before its local write, so its read-back is skipped as carve-js skips
     * the check of a group with a loss.
     */
    private bool $lossReported = false;

    /**
     * Whether a tree of this write holds a block extension with a source.
     */
    private bool $hasBlockSources = false;

    /**
     * C2-W-134: `image-alt-unknown` is not among them.
     *
     * @var array<string, true>
     */
    public const REFUSING_CODES = ['field-unspellable' => true, 'structure-unspellable' => true, 'writer-refused' => true];

    /**
     * Whether a supplied tree the heuristics call safe is read back. The importer writes trees of its own build, whose
     * one-paragraph read-back does not fit the memory its gates allow (carve-php#5664, #5722).
     */
    private bool $readsSupplied = true;

    /**
     * `$this->text->recordedOwn` of the last local write.
     *
     * @var array<string, array<int, true>>
     */
    private array $localOwn = [];

    /**
     * `$this->text->caseFive` of the last local write.
     */
    private bool $localCaseFive = false;

    /**
     * `$this->text->gluedElsewhere` of the last local write.
     */
    private bool $localGluedElsewhere = false;

    /**
     * `$this->text->closesFence` of the last local write.
     */
    private bool $localClosesFence = false;

    /**
     * `$this->text->recordedSpelling` of the last local write, null where `$this->text->unrecorded` was set.
     *
     * @var array<string, array<int, true>>|null
     */
    private ?array $localSpelling = null;

    /**
     * Whether the last `bareSource()` placed a backslash of C2-W-125 itself.
     */
    private bool $bareRepaired = false;

    /**
     * The writes of the current check, each as its source and its top-level group ranges.
     *
     * @var array<int, array{string, array<int, array{int, int, int, int, bool}>|null}>|null
     */
    private ?array $captured = null;

    /**
     * Whether the next `writeInternal()` keeps its group ranges where it reports a loss, and the source and ranges it
     * kept, for `unspelledRepair()`.
     */
    private bool $keepLossyRanges = false;

    /**
     * @var array{string, array<int, array{int, int, int, int, bool}>|null}|null
     */
    private ?array $lossyRanges = null;

    /**
     * The source and group ranges of the last `firstWrite()`, which the Stage B passes settle groups from.
     *
     * @var array{string, array<int, array{int, int, int, int, bool}>|null}|null
     */
    private ?array $localRanges = null;

    /**
     * Whether the current check writes the groups of `checkedGroups()` alone.
     */
    private bool $inGroups = false;

    /**
     * Inert text: words of letters, digits, periods and commas between single spaces, with no space where it opens a
     * line.
     *
     * @var string
     */
    private const INERT_TEXT = '~^(?=.) ?(?:[A-Za-z0-9.,]++(?: [A-Za-z0-9.,]++)*+ ?)?$~D';

    /**
     * @var string
     */
    private const INERT_OPENING = '~^[A-Za-z0-9.,]++(?: [A-Za-z0-9.,]++)*+ ?$~D';

    /**
     * @var string
     */
    private const INERT_TEXT_UNICODE = '~^(?=.) ?(?:[\p{L}\p{N}.,]++(?: [\p{L}\p{N}.,]++)*+ ?)?$~Du';

    /**
     * @var string
     */
    private const INERT_OPENING_UNICODE = '~^[\p{L}\p{N}.,]++(?: [\p{L}\p{N}.,]++)*+ ?$~Du';

    /**
     * @var int
     */
    private const SHAPE_TYPE = 1;

    /**
     * @var int
     */
    private const SHAPE_TEXT = 2;

    /**
     * @var int
     */
    private const SHAPE_BRACKET = 4;

    /**
     * The node types whose blocks a group check may leave out: none feeds the resolve stage (C2-A-133) or the parse
     * of another block. A key only reads a definition, which stays; an id, a caption or a long description would
     * feed it.
     *
     * @var array<string, true>
     */
    private const PLAIN = Marks::NODES + [
        'paragraph' => true,
        'block_quote' => true,
        'list' => true,
        'list_item' => true,
        'code_block' => true,
        'thematic_break' => true,
        'text' => true,
        'soft_break' => true,
        'hard_break' => true,
        'code' => true,
        'link' => true,
        'autolink' => true,
        'smart_punctuation' => true,
        'table' => true,
        'table_head' => true,
        'table_body' => true,
        'table_row' => true,
        'table_cell' => true,
        'table_column' => true,
        'cell_paragraph' => true,
        'definition_list' => true,
        'definition_term' => true,
        'definition_description' => true,
        'div' => true,
        'admonition' => true,
        'line_block' => true,
        'line' => true,
        'literal_inline' => true,
        'span' => true,
        'image' => true,
        'abbreviation' => true,
        'xref' => true,
    ];

    /**
     * @var int Past this many trials of a pass, the authored-block fallback takes the rest of the pass at once (C2-W-133).
     */
    private const MAX_AUTHORED_TRIALS = 32;

    /**
     * @var int Past this many references a block whose verbatim texts do not read back together keeps the rest from the
     *   tree.
     */
    private const MAX_VERBATIM_TRIALS = 32;

    /**
     * Whether the last local write left a cell backtick to the rounds (`$this->text->cellTicks`).
     */
    private bool $cellTicks = false;

    /**
     * Whether the last local write gave a cell the backslashes of the backtick kind (`$this->text->cellKinds`).
     */
    private bool $cellKinds = false;

    /**
     * @var array<string, true>
     */
    private const UNREAD_CONTAINERS = [
        'document' => true,
        'list' => true,
        'list_item' => true,
        'footnote' => true,
        'definition_list' => true,
        'definition_description' => true,
        'block_quote' => true,
        'div' => true,
        'admonition' => true,
        'directive' => true,
    ];
}
