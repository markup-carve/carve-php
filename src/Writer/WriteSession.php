<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The canonical writer (`writer.md`): a tree, and optionally the layout sidecar returned with it (C2-W-001), to Carve
 * source. Options: `alignTables` (C2-W-068), `normalize` (C2-W-127).
 *
 * @phpstan-type GroupRange array{int, int, int, int, bool}
 * @phpstan-type BareRead array{
 *     string, \MarkupCarve\Carve\Ast\Generated\Document, string, array<string, string>|null, string, array<int, GroupRange>|null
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
    use WriteReferenceAndAttributeChecks;
    use WriteCheckInitialization;
    use WriteKindAndLegacyChecks;
    use WriteLocalAndUnspelledRepair;
    use WriteUnspelledGroupChecks;
    use WriteGroupPasses;
    use WriteBareEscapeChecks;
    use WriteLossAndStandaloneChecks;
    use WriteGroupReadback;
    use WriteCandidateAndSourceRules;
    use WriteLossAudit;
    use WriteWrappedLinkTicks;

    public readonly TextWriteContext $text;

    public readonly PlanSession $plan;

    public readonly CompareSession $compare;

    public readonly NodeRead $nodeRead;

    public function __construct(?TextWriteContext $text = null, ?CompareSession $compare = null)
    {
        $this->text = $text ?? new TextWriteContext();
        $this->plan = new PlanSession($this->text);
        $this->compare = $compare ?? new CompareSession($this->text);
        $this->nodeRead = new NodeRead();
    }

    /**
     * The marks of the paired spans whose braced opener in their text the local write leaves to the read-back.
     *
     * @var array<string, string>
     */
    private const BRACED_CLOSERS = [
        'superscript' => '^',
        'subscript' => ',',
        'underline' => '_',
        'strike' => '~',
        'highlight' => '=',
        'insert' => '+',
        'delete' => '-',
    ];

    /**
     * Emphasis and strong may be written braced, where a braced opener of their mark in their text takes the closer.
     *
     * @var array<string, string>
     */
    private const PAIRED_CLOSERS = ['emphasis' => '/', 'strong' => '*'];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const PAIRED_INLINES = [
        NodeType::Superscript, NodeType::Subscript, NodeType::Emphasis, NodeType::Strong, NodeType::Underline,
        NodeType::Strike, NodeType::Highlight, NodeType::Insert, NodeType::Delete, NodeType::Link, NodeType::Span,
        NodeType::InlineFootnote, NodeType::InlineExtension,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BRACKETED_INLINES = [
        NodeType::Link, NodeType::Image, NodeType::Span, NodeType::InlineFootnote, NodeType::InlineExtension,
    ];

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
     * @var string
     */
    private const PLAIN_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789 ';

    /**
     * The source while `formatWithDiagnostics` writes the tree of its parse, which a read-back can match field for
     * field; a supplied tree may lack fields a parse adds, so its read-back is no proof of a misread.
     */
    private ?string $parsedSource = null;

    /**
     * The tree of a write with a loss and the print its escaped local write reads back as, which stands in for the
     * tree's own print in the checks of that write.
     *
     * @var array{\MarkupCarve\Carve\Ast\Node|array<string, mixed>, string}|null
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
     * @var array<int, array{\MarkupCarve\Carve\Ast\Node|array<string, mixed>, array<string, mixed>, string, bool}>|null
     */
    private ?array $trimmedPrints = null;

    /**
     * @var int The trees `$trimmedPrints` keeps at most.
     */
    private const TRIMMED_PRINTS = 4;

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
     * Whether the write already reports a loss before its local write, so its read-back is skipped as carve-js skips
     * the check of a group with a loss.
     */
    private bool $lossReported = false;

    /**
     * C2-W-134: `image-alt-unknown` is not among them.
     *
     * @var array<string, true>
     */
    public const REFUSING_CODES = ['field-unspellable' => true, 'structure-unspellable' => true, 'writer-refused' => true];

    /**
     * C2-M-074, C2-W-117: the fields no source spells on a node of the type, beside `dir`, which none spells.
     *
     * @var array<string, array<string>>
     */
    private const UNSPELLED_FIELDS = [
        'caption' => ['attrs', 'lang'],
        'definition_term' => ['attrs', 'lang'],
        'definition_description' => ['attrs', 'lang'],
        'image' => ['longDescription'],
    ];

    /**
     * The node fields `fieldLosses()` does not walk: they hold no node.
     *
     * @var array<string, true>
     */
    private const UNWALKED_FIELDS = TreeDepth::OPAQUE_FIELDS + ['attrs' => true, 'pos' => true, 'metadata' => true];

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
     * Whether the current check writes the groups of `checkedGroups()` alone.
     */
    private bool $inGroups = false;

    /**
     * `BRACKETED_INLINES` by type.
     *
     * @var array<string, true>
     */
    private const BRACKETED_TYPES = [
        'link' => true,
        'image' => true,
        'span' => true,
        'inline_footnote' => true,
        'inline_extension' => true,
    ];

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
    private const PLAIN = [
        'paragraph' => true,
        'block_quote' => true,
        'list' => true,
        'list_item' => true,
        'code_block' => true,
        'thematic_break' => true,
        'text' => true,
        'soft_break' => true,
        'hard_break' => true,
        'emphasis' => true,
        'strong' => true,
        'code' => true,
        'link' => true,
        'autolink' => true,
        'smart_punctuation' => true,
        'strike' => true,
        'underline' => true,
        'superscript' => true,
        'subscript' => true,
        'highlight' => true,
        'insert' => true,
        'delete' => true,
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
