<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\Generated\Tables;
use function strlen;

/**
 * The first two steps of the scan (C2-I-004): atoms and the bracket stack. The result is a token list
 * in which every formed bracket construct is one token holding the tokens of its content; the
 * delimiter stack runs on those lists afterwards (C2-I-007).
 *
 * Token shapes: [0, value, ts, te, literal] text; [1, InlineBuilder, ts, te, host, inner TokenList or null] node;
 * [2, sub, ts, te, mark, flags] delimiter, flags of CAN_OPEN, CAN_CLOSE, POISON and FALLBACK; [3, Attrs, ts, te]
 * attribute block.
 *
 * @internal
 */
final class Scanner
{
    use ScannerAtoms;
    use ScannerConstructs;
    use ScannerDelimiters;
    use ScannerFrames;
    use ScannerClosures;

    /**
     * @var int
     */
    public const TEXT = 0;

    /**
     * @var int
     */
    public const NODE = 1;

    /**
     * @var int
     */
    public const DELIM = 2;

    /**
     * @var int
     */
    public const ATTR = 3;

    /**
     * Token slot of the cap depth of a delimiter token that no cap delimiter tracks: the open entries when the scan
     * read it (C2-I-118).
     *
     * Integer slots keep a token a packed array: a string key turns it into a hash table of twice the size, and more
     * than eight slots double it too.
     *
     * @var int
     */
    public const CAP_DEPTH = 6;

    /**
     * `Tables::BARE_DELIMITERS` as node kinds, read once per plain pair.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\NodeType>
     */
    public const BARE_KINDS = [
        '/' => NodeType::Emphasis,
        '*' => NodeType::Strong,
    ];

    /**
     * Delimiter flags: the mark can open, can close, stands between word characters (C2-I-053), and as a braced closer
     * falls back to a bare mark without its opener (C2-I-057).
     *
     * @var int
     */
    public const CAN_OPEN = 1;

    /**
     * @var int
     */
    public const CAN_CLOSE = 2;

    /**
     * @var int
     */
    public const POISON = 4;

    /**
     * @var int
     */
    public const FALLBACK = 8;

    /**
     * @var int
     */
    public const BARE = 0;

    /**
     * @var int
     */
    public const OPENER = 1;

    /**
     * @var int
     */
    public const CLOSER = 2;

    /**
     * @var string
     */
    /**
     * C2-B-144: no line comment in a line block.
     *
     * @var int
     */
    public const LINE_BLOCK = 1;

    /**
     * C2-A-068: every line end of a hard-break block is a hard break.
     *
     * @var int
     */
    public const HARD_BREAKS = 2;

    /**
     * C2-B-150: the content of a caption reads the caption number mark.
     *
     * @var int
     */
    public const CAPTION = 4;

    /**
     * C2-B-223: the content of a table cell.
     *
     * @var int
     */
    public const CELL = 8;

    private bool $lineBlock;

    public bool $cell;

    private bool $hardBreaks;

    public bool $caption;

    /**
     * @var string
     */
    public const SPECIALS = "\\`!\$<{}%:@#[]^*/\n";

    /**
     * The characters that can follow the `{` of an attribute block: a space, `}`, or the first of a part.
     *
     * @var string
     */
    private const ATTR_STARTS = ' }#.:' . Tables::ATTR_KEY_FIRST;

    /**
     * @var int
     */
    private const F_BRACKET = 0;

    /**
     * @var int
     */
    private const F_IMAGE = 1;

    /**
     * @var int
     */
    private const F_FOOTNOTE = 2;

    /**
     * @var int
     */
    private const F_EXTENSION = 3;

    public string $t;

    public int $n;

    /**
     * @var array<int, array<mixed>>
     */
    public array $tok = [];

    /**
     * Open bracket frames: [kind, token index, opener start, content start, name, delimiter stack, poison counts].
     *
     * @var array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}>
     */
    private array $frames = [];

    /**
     * @var array<array{0: string, 1: int}>
     */
    private array $openBraces = [];

    /**
     * C2-I-118: provisional delimiter openers for the bracket cap decision.
     *
     * @var array<array{0: string, 1: int, 2: int, 3: int}>
     */
    private array $capDelims = [];

    /**
     * C2-I-053: poison counts used by the provisional delimiter stack.
     *
     * @var array<string, int>
     */
    private array $capPoison = ['*' => 0, '/' => 0];

    private int $textStart = 0;

    /**
     * End offset of a braced comment to its start, for the neighbor tests of C2-I-026.
     *
     * @var array<int, int>
     */
    public array $commentStart = [];

    private ?ScanMemo $memo = null;

    /**
     * The read pointer into the backtick runs of each length.
     *
     * @var array<int, int>
     */
    private array $runPtr = [];

    /**
     * Where the scan starts, and from where on it stops at the first end of a part (`withPart()`).
     */
    public int $from = 0;

    private int $goal = PHP_INT_MAX;

    /**
     * Where the scan stopped.
     */
    public int $end = 0;

    private ?AttributeMemo $attributeMemo = null;

    /**
     * Whether a token that the finisher's attach step reads (an attribute block, a caption mark) was emitted.
     */
    public bool $attaches = false;

    /**
     * Whether a delimiter token or an image was emitted; without either the delimiter pass changes nothing.
     */
    public bool $delims = false;

    public bool $images = false;

    /**
     * C2-I-118: each possible opener uses one of these four characters.
     */
    public bool $capTracking;

    /**
     * Bare marks already given to the delimiter pass, by mark.
     *
     * @var array<string, true>
     */
    private array $bareSeen = [];

    /**
     * Source start of the break at a text offset, where a line comment owns the line's trailing spaces.
     *
     * @var array<int, int>
     */
    private array $breakStart = [];

    /**
     * C2-I-074: what the scans of this content know of the `%%` in alt text, or null where it holds no `%%`.
     */
    public readonly ?AltImages $altImages;

    /**
     * The closing bracket of every image this scan formed, by the offset of its `!`, in the order of the brackets.
     *
     * @var array<int, int>
     */
    public array $formed = [];

    /**
     * C2-I-089: the close of each bracket that follows a caret, by the offset of the bracket; filled for the
     * notes this scan formed and, inside a note, for the ordinary brackets of its caret pairs.
     *
     * @var array<int, int>
     */
    public array $caretCloses = [];

    /**
     * C2-I-089: ordinary `[^` brackets that closed in this scan, by the offset of their `[`.
     *
     * @var array<int, int>
     */
    public array $caretRefCloses = [];

    /**
     * The closers of ordinary pairs and images; filled only where the cap may refuse an opener (`$capTracking`).
     *
     * @var array<int>
     */
    public array $pairCloses = [];

    /**
     * C2-I-089: whether an `^[` read outside every note was still open at the end of the scan.
     */
    public bool $noteUnclosed = false;

    /**
     * C2-I-089: whether a caret pair was read while a note was open. Without one, an unclosed `^[` reads as it did.
     */
    public bool $caretInNote = false;

    /**
     * Notes retained across planning scans, or null outside a narrowing scan.
     *
     * @var array<int, int>|null
     */
    private ?array $candidateNotes = null;

    private int $candidateNotesOpen = 0;

    /**
     * Candidate passes: the own readings of the swallowed notes, while a candidate note is open (C2-I-118).
     */
    private ?OwnReads $passOwn = null;

    /**
     * Candidate passes: the open brackets that are the `[` of a swallowed candidate note.
     */
    private int $probesOpen = 0;

    /**
     * @var array<int, true> The open frames counted in `$probesOpen`, by the offset of their `[`.
     */
    private array $probeFrames = [];

    /**
     * C2-I-089: the candidate notes whose `^[` an open candidate note read as text in this scan, in source order.
     *
     * @var array<int>
     */
    private array $swallowed = [];

    /**
     * The notes of `$swallowed` whose `[` was still open at the end of the scan.
     *
     * @var array<int>
     */
    public array $swallowedOpen = [];

    /**
     * Every note this scan opened, by caret offset, with -1 for one still open at the end.
     *
     * @var array<int, int>
     */
    public array $noteStates = [];

    /**
     * Notes that became text after a candidate scan left them unclosed.
     *
     * @var array<int, int>
     */
    private array $textNotes = [];

    /**
     * Sorted text-note starts and their furthest reaching closes.
     *
     * @var array<int>
     */
    private array $textNoteStarts = [];

    /**
     * @var array<int>
     */
    private array $textNoteReach = [];

    /**
     * C2-I-089: every caret pair opens, at any depth; the scan that finds where a note would close.
     */
    private bool $caretsOpen = false;

    /**
     * Whether an opener was refused at the depth cap (C2-I-118).
     */
    public bool $capHit = false;

    /**
     * The first bracket that was refused there.
     */
    public int $refusedFrom = PHP_INT_MAX;

    /**
     * The most entries that were open where an opener was read; counts delimiters only with `$capTracking`.
     */
    public int $depthPeak = 0;

    /**
     * Whether the delimiter just read is text: a closer whose bare reading can only open, at the cap (C2-I-118).
     */
    private bool $capText = false;

    /**
     * The inline footnotes open on the bracket stack.
     */
    private int $notesOpen = 0;

    /**
     * C2-I-118: unclosed notes demoted to text still occupied a stack entry when read.
     */
    private int $depthTextNotes = 0;

    /**
     * C2-I-118: per unclosed note demoted to text, the frame count and delimiter count when it was read. Such a note
     * still bounds the delimiters read inside it, as it did when pushed.
     *
     * @var array<array{0: int, 1: int}>
     */
    private array $textNoteFloors = [];

    /**
     * C2-I-089: per `^[` outside every note, by the offset of its bracket: the close with its caret pairs
     * ordinary, and the close with every caret pair open. Null on the first scan.
     *
     * @var array{0: array<int, int>, 1: array<int, int>}|null
     */
    private ?array $notePlan = null;

    /**
     * @var array<int>|null The active caret-bracket starts, in source order; built only for a note with content.
     */
    private ?array $plannedCaretStarts = null;

    /**
     * @var array<int, int>
     */
    private array $plannedRefCloses = [];

    /**
     * C2-I-089: the notes the candidate passes settled, by caret offset, with their close (-1 while unsettled).
     *
     * @var array<int, int>
     */
    private array $closingNotes = [];

    /**
     * C2-I-089: up to this offset the caret pairs are ordinary brackets (the tie-break).
     */
    private int $ordinaryUntil = -1;

    /**
     * Closes plain code spans as they are read (`withCloser()`).
     */
    private ?InlineCloser $closer = null;

    /**
     * @param \MarkupCarve\Carve\Inline\Content $c
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $depth Inline depth at the start of the content (C2-I-118).
     * @param int $mode Bits of LINE_BLOCK, HARD_BREAKS, CAPTION and CELL.
     * @param \MarkupCarve\Carve\Inline\AltImages|null $altImages What earlier scans of the content know; null in a first one.
     * @param \MarkupCarve\Carve\Inline\ScanMemo|null $memo What earlier scans of the content searched.
     */
    public function __construct(
        public Content $c,
        private InlineContext $ctx,
        public int $depth,
        int $mode = 0,
        ?AltImages $altImages = null,
        ?ScanMemo $memo = null,
    ) {
        $this->t = $c->t;
        $this->n = strlen($this->t);
        $this->altImages = $altImages ?? $ctx->altImages($this->t);
        $this->memo = $memo;
        // The four counts together never exceed the length, so a short content needs none of them.
        $this->capTracking = $depth + $this->n >= Tables::INLINE_DEPTH
            && $depth + ($memo === null ? $this->capMarks() : $memo->capMarks ??= $this->capMarks()) >= Tables::INLINE_DEPTH;
        $this->lineBlock = ($mode & self::LINE_BLOCK) !== 0;
        $this->hardBreaks = ($mode & self::HARD_BREAKS) !== 0;
        $this->caption = ($mode & self::CAPTION) !== 0;
        $this->cell = ($mode & self::CELL) !== 0 || $ctx->inCell;
    }

    private function attributeMemo(): AttributeMemo
    {
        return $this->attributeMemo ??= new AttributeMemo();
    }

    /**
     * A scanner of a typed parse that closes the nodes the finisher would close unchanged.
     *
     * @return $this
     */
    public function withCloser(?InlineCloser $closer)
    {
        $this->closer = $closer;

        return $this;
    }

    private function capMarks(): int
    {
        return substr_count($this->t, '[') + substr_count($this->t, '{')
            + substr_count($this->t, '*') + substr_count($this->t, '/');
    }

    /**
     * C2-I-074: a scanner that reads a part of the content from an offset where no bracket is open, and stops at the
     * first end of a part at the goal or behind it.
     *
     * @return $this
     */
    public function withPart(int $from, int $goal)
    {
        $this->from = $from;
        $this->goal = $goal;

        return $this;
    }

    /**
     * C2-I-089: a scanner that opens every caret pair while respecting the C2-I-118 depth cap.
     *
     * @return $this
     */
    public function withCaretsOpen()
    {
        $this->caretsOpen = true;

        return $this;
    }

    /**
     * C2-I-089: a scanner that reads each `^[` outside every note by the closes of the two earlier scans.
     *
     * @param array<int, int> $noteCloses
     * @param array<int, int> $openCloses
     * @param array<int, int> $refCloses
     * @param array<int, int> $textNotes
     * @param array<int, int> $closingNotes
     *
     * @return $this
     */
    public function withNotePlan(
        array $noteCloses,
        array $openCloses,
        array $refCloses,
        array $textNotes = [],
        array $closingNotes = [],
    ) {
        $this->notePlan = [$noteCloses, $openCloses];
        $this->closingNotes = $closingNotes;
        $this->plannedRefCloses = $refCloses;
        $this->setTextNotes($textNotes);

        return $this;
    }

    /**
     * Read a pass with the notes retained so far. Caret pairs in a retained note are ordinary brackets.
     *
     * @param array<int, int> $candidates
     * @param array<int, int> $textNotes
     *
     * @return $this
     */
    public function withCandidates(array $candidates, array $textNotes)
    {
        $this->candidateNotes = $candidates;
        $this->passOwn = new OwnReads();
        $this->setTextNotes($textNotes);

        return $this;
    }

    /**
     * @param array<int, int> $textNotes
     */
    private function setTextNotes(array $textNotes): void
    {
        $this->textNotes = $textNotes;
        $this->textNoteStarts = array_keys($textNotes);
        sort($this->textNoteStarts, SORT_NUMERIC);
        $reach = -1;
        foreach ($this->textNoteStarts as $start) {
            $reach = max($reach, $textNotes[$start]);
            $this->textNoteReach[] = $reach;
        }
    }

    /**
     * C2-B-224: in a cell an escaped pipe is a literal pipe in a destination and in a reference label.
     *
     * @param string $value
     *
     * @return string
     */
    private function cellPipes(string $value): string
    {
        return $this->cell ? str_replace('\\|', '|', $value) : $value;
    }

    /**
     * @return array<int, array<mixed>>
     */
    public function scan(): array
    {
        $t = $this->t;
        $n = $this->n;
        $this->altImages?->startScan();
        $i = $this->from;
        $this->textStart = $i;
        while ($i < $n) {
            if ($i >= $this->goal && $this->endsPart($i)) {
                $n = $i;

                break;
            }
            $i += strcspn($t, self::SPECIALS, $i);
            if ($i >= $n) {
                break;
            }
            $next = $this->special($i);
            if ($next < 0 && $t[$i] === ':') {
                // C2-I-093, C2-I-094: a colon followed by a colon opens nothing, so only the last of a run is read.
                $next = $i + max(1, strspn($t, ':', $i) - 1);
            }
            $i = $next < 0 ? $i + 1 : $next;
        }
        $this->flush($n);
        $this->end = $n;
        $this->noteUnclosed = $this->notePlan === null && !$this->caretsOpen && $this->notesOpen > 0 && $this->caretInNote;
        $this->collectSwallowedOpen();
        $this->frames = [];
        $this->notesOpen = 0;
        $tokens = $this->tok;
        // The caller consumes the list; the scanner keeps no second reference to it.
        $this->tok = [];

        return $tokens;
    }

    /**
     * Whether a part of the content ends here (C2-I-074): no bracket and no note is open, so nothing behind changes what
     * stands in front, and the part holds something that took or may take another read.
     */
    private function endsPart(int $i): bool
    {
        if ($this->frames !== [] || $this->notesOpen > 0 || $this->textNotes !== [] || $this->altImages === null) {
            return false;
        }
        // A part starts with no entry open that the cap counts (C2-I-118).
        if ($this->capDelims !== [] || $this->depthTextNotes > 0 || $this->capText) {
            return false;
        }

        return $this->altImages->isUnsettled() || $this->altImages->settledBefore($i) || $this->caretInNote
            || $this->candidateNotes !== null || $this->notePlan !== null;
    }
}
