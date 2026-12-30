<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutEncoding;
use WeakMap;

/**
 * Per-call text escape records and read-back caches.
 *
 * @phpstan-import-type WriteState from \MarkupCarve\Carve\Writer\Text
 * @internal
 */
final class TextWriteContext extends Text
{
    use TextContextRules1;
    use TextContextRules2;
    use TextContextRules3;
    use TextContextSearch;

    /**
     * The nodes read ahead of a span for the line behind it, for the tests that count work.
     */
    public int $nodesReadBehindSpans = 0;

    /**
     * @var array{string, int, int}
     */
    private array $boundsLast = ['', -1, -1];

    /**
     * @var array<string, array{string, int, int|false}>
     */
    private array $nextOfLast = [];

    /**
     * @var array<string, string>|null
     */
    public ?array $leadMemo = null;

    /**
     * The blanks to write in front of a node, although no parse reads them (`LostLines`).
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>|null
     */
    private ?WeakMap $lineBlanks = null;

    /**
     * The place in the line stays a line start behind the blanks: a block opener there is one too.
     */
    public function blankBefore(Node $node): string
    {
        return $this->lineBlanks === null ? '' : $this->lineBlanks[$node] ?? '';
    }

    /**
     * Whether `LostLines` put `$node` in place of a break, or blanks in front of it.
     */
    public function isPlaced(Node $node): bool
    {
        return $this->lineBlanks !== null && isset($this->lineBlanks[$node]);
    }

    /**
     * `$rewrite`, which gives the copy of a node or null, with the blanks in front of the node kept for the copy.
     *
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|null) $rewrite
     *
     * @return \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|null)
     */
    public function keepingBlanks(Closure $rewrite): Closure
    {
        return function (Node $node) use ($rewrite): ?Node {
            $copy = $rewrite($node);
            $blank = $copy === null ? '' : $this->blankBefore($node);
            if ($copy !== null && $blank !== '' && $this->lineBlanks !== null) {
                $this->lineBlanks[$copy] = $blank;
            }

            return $copy;
        };
    }

    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $blanks
     */
    public function addLineBlanks(WeakMap $blanks): void
    {
        foreach ($blanks as $node => $blank) {
            $this->lineBlanks ??= new WeakMap();
            $this->lineBlanks[$node] = $blank;
        }
    }

    /**
     * @var array<string, array<string>>
     */
    public array $containerMemo = [];

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function withLeadMemo(Closure $write): mixed
    {
        $outer = $this->leadMemo;
        $this->leadMemo ??= [];
        try {
            return $write();
        } finally {
            $this->leadMemo = $outer;
        }
    }

    public ?AuthoredDelimitedRows $authoredRows = null;

    private ?string $encodedSource = null;

    private ?string $decodedSource = null;

    // Remapping a layout to a repair group retains the same source, even across marked writes.

    public function layoutBytes(?Layout $layout): ?string
    {
        if ($layout?->encoding !== LayoutEncoding::Base64) {
            return $layout?->source;
        }
        if ($this->encodedSource !== $layout->source) {
            $this->encodedSource = $layout->source;
            $this->decodedSource = $layout->bytes();
        }

        return $this->decodedSource;
    }

    public readonly GroupWrite $group;

    public readonly TableReadbacks $tableReadbacks;

    public readonly BlockListScans $blockListScans;

    public readonly TrimmedTrees $trimmedTrees;

    public readonly CollapsedReads $collapsedReads;

    /**
     * Position-free keys of the nodes the write memos read.
     */
    public readonly NodeKeys $nodeKeys;

    private ?AltReadbackCache $altReadback = null;

    /**
     * @var array<string, string>
     */
    private array $imageSpellings = [];

    private int $imageSpellingBytes = 0;

    private bool $otherAltForm = false;

    /**
     * @var array<string, string>
     */
    private array $codeSpellings = [];

    private int $codeSpellingBytes = 0;

    public function codeSpan(string $value): string
    {
        if (isset($this->codeSpellings[$value])) {
            return $this->codeSpellings[$value];
        }
        $spelled = Inline::codeSpan($value);
        $bytes = strlen($spelled);
        if ($bytes > 1_048_576) {
            return $spelled;
        }
        $entries = count($this->codeSpellings);
        while ($entries >= 512 || $this->codeSpellingBytes + $bytes > 1_048_576) {
            $oldest = array_key_first($this->codeSpellings);
            if ($oldest === null) {
                break;
            }
            $this->codeSpellingBytes -= strlen($this->codeSpellings[$oldest]);
            unset($this->codeSpellings[$oldest]);
            --$entries;
        }
        $this->codeSpellings[$value] = $spelled;
        $this->codeSpellingBytes += $bytes;

        return $spelled;
    }

    public function imageSpelling(string $alt, ?string $tail): string
    {
        $key = ($tail ?? "\0") . "\0" . $alt;
        if (isset($this->imageSpellings[$key])) {
            return $this->imageSpellings[$key];
        }
        $spelled = AltSource::image($alt, $tail, $this);
        $bytes = strlen($key) + strlen($spelled);
        if ($bytes > 4_194_304) {
            return $spelled;
        }
        if ($this->imageSpellingBytes + $bytes > 4_194_304) {
            $this->imageSpellings = [];
            $this->imageSpellingBytes = 0;
        }
        $this->imageSpellings[$key] = $spelled;
        $this->imageSpellingBytes += $bytes;

        return $spelled;
    }

    /**
     * An alt text did not read back in the form of C2-W-097 and got another one.
     */
    public function noteOtherAltForm(): void
    {
        $this->otherAltForm = true;
    }

    public function wroteOtherAltForm(): bool
    {
        return $this->otherAltForm;
    }

    public function altReadback(): AltReadbackCache
    {
        return $this->altReadback ??= new AltReadbackCache();
    }

    public function __construct(public readonly bool $importing = false)
    {
        parent::__construct();
        $this->group = new GroupWrite();
        $this->nodeKeys = new NodeKeys();
        $this->tableReadbacks = new TableReadbacks();
        $this->blockListScans = new BlockListScans();
        $this->trimmedTrees = new TrimmedTrees();
        $this->collapsedReads = new CollapsedReads();
    }

    private ?Inline $inline = null;

    private function inline(): Inline
    {
        return $this->inline ??= new Inline(new State([], false, false, $this));
    }

    /**
     * While set, the offsets each text path's last escape placed a backslash before, by path.
     *
     * @var array<string, array<int, true>>|null
     */
    public ?array $recorded = null;

    /**
     * While `$recorded` is set, the escapes of each text path that are not the glued brace of C2-W-125 case one, by
     * path.
     *
     * @var array<string, array<int, true>>
     */
    public array $recordedDecided = [];

    /**
     * While `$recorded` is set, the escapes of each text path that C2-W-146 placed for a pair of bare marks, by path.
     *
     * @var array<string, array<int, true>>
     */
    public array $recordedPairs = [];

    /**
     * @var array<string, true>|null C2-B-207: the top-level texts of the caption being written before its number mark,
     *     null outside a caption.
     */
    public ?array $captionTexts = null;

    /**
     * While `$recorded` is set, the escapes of each text path that `Context::$ownAt` holds, by path.
     *
     * @var array<string, array<int, true>>
     */
    public array $recordedOwn = [];

    /**
     * While `$recorded` is set, the escapes of each text path that a write without escapes places too
     * (`RepairTrace::ownSpelling()`).
     *
     * @var array<string, array<int, true>>
     */
    public array $recordedSpelling = [];

    /**
     * While `$recorded` is set: a backslash was written that the records above do not hold, so a traced write with the
     * recorded escapes may spell the document otherwise.
     */
    public bool $unrecorded = false;

    /**
     * How many backtick rounds escaped every potential opener of the kind; a leaf reads it to know its form took them.
     */
    public int $tickKindRounds = 0;

    /**
     * C2-W-088: set where the bracket plan left a bracket bare that a node beside it may still pair, so the writer
     * reads the form back instead of trusting the plan.
     */
    public bool $undecided = false;

    /**
     * Set where the bracket plan escaped a text `[` for C2-W-125 case five (`caseFiveLinks()`).
     */
    public bool $caseFive = false;

    /**
     * While `$recorded` is set: a glued brace of C2-W-125 case one was escaped that stands elsewhere than before the
     * opener of a node whose mark is not `#`.
     */
    public bool $gluedElsewhere = false;

    /**
     * While `$recorded` is set: a line of text that is a colon run as long as the fence of the fenced block it stands in
     * directly took a backslash. Bare, it closes that block, so the form without escapes does not read back.
     */
    public bool $closesFence = false;

    /**
     * Set where a cell holds a text backtick: the tick plan of the leaf cannot see the pipes a code span pairs across
     * (C2-B-169) or the fragments of a continued cell (C2-B-184), so the read-back rounds place those backslashes.
     */
    public bool $cellTicks = false;

    /**
     * Set where a cell took the backslashes of the backtick kind (`Context::$cellKind`).
     */
    public bool $cellKinds = false;

    /**
     * While set, the bracket plan takes the backslash wherever it cannot decide, the form the writer falls back to
     * where the read-back rounds stop.
     */
    public bool $conservative = false;

    /**
     * Whether the first write is of a supplied tree, which C2-W-124 reads back only where an escape is left undecided.
     */
    public bool $suppliedTree = false;

    /**
     * C2-W-090: the escapes of the leaves that read back with those of joined signs alone, and as another leaf without.
     *
     * @var array<string, array<int, true>>
     */
    public array $signEscapes = [];

    /**
     * Whether a conservative write leaves a sigil glued to a node bare, the first retry of an undecided write.
     */
    public bool $bareSigils = false;

    /**
     * The last texts `bracedCloserFrom()` read per mark, each with its table.
     *
     * @var array<string, array<array{0: string, 1: string}>>
     */
    private array $closerTables = [];

    /**
     * The bracket plan of the last text inside another node, by its value.
     *
     * @var array{string, array<string, true>, array<int, bool>}|null
     */
    private ?array $nestedBrackets = null;

    /**
     * The recent answers of `opensBehind()`, by the two lines.
     *
     * @var array<string, bool>
     */
    private array $behindReads = [];

    /**
     * Whether the last leaf around a nested text is near the depth cap, by its flattened text.
     *
     * @var array{string, bool}|null
     */
    private ?array $nestedCap = null;

    /**
     * Whether the current first local write reached the nested bracket depth cap.
     */
    private bool $depthCapSeen = false;

    /**
     * `blockRead()` by line, at most `BLOCK_READS` of them.
     *
     * @var array<string, array{int, string}>
     */
    private array $blockReads = [];
}
