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
    use ScannerNotes;
    use ScannerParts;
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
    public const F_IMAGE = 1;

    /**
     * @var int
     */
    public const F_FOOTNOTE = 2;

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
     * End offset of a braced comment to the start of the run of them that it ends, for the neighbor tests of C2-I-026.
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

    private ?ScanMark $front = null;

    /**
     * Where the scan stopped.
     */
    public int $end = 0;

    /**
     * The state there, for a scan of a part.
     */
    public ?ScanMark $mark = null;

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
    public ?AltImages $altImages;

    /**
     * The closing bracket of every image this scan formed, by the offset of its `!`, in the order of the brackets.
     *
     * @var array<int, int>
     */
    public array $formed = [];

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
     * Whether such a caret pair would leave another source to read behind it if it opened. Not asked where a `%%` may
     * stand in alt text: the reads of such a content are bounded (C2-I-074).
     */
    public bool $caretPairDiffers = false;

    /**
     * The passes that settle the notes, or null in the first scan and in the one that opens every caret pair.
     */
    private ?NotePasses $notes = null;

    /**
     * What the open note reads, while one is open that may close.
     */
    public ?BracketReading $reading = null;

    /**
     * Every note this scan opened, by caret offset, with -1 for one still open at the end.
     *
     * @var array<int, int>
     */
    public array $noteStates = [];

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
        if ($this->attributeMemo === null) {
            $this->memo ??= new ScanMemo();
            $this->attributeMemo = $this->memo->attributes ??= new AttributeMemo();
        }

        return $this->attributeMemo;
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
     * C2-I-074: a scanner that goes on from the end of a part, and stops at the first end of a part at the goal or behind
     * it.
     *
     * @return $this
     */
    public function withPart(ScanMark $mark, int $goal)
    {
        $this->from = $mark->at;
        $this->goal = $goal;
        $this->front = $mark;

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
     * C2-I-089: a scanner that reads by the notes the passes so far kept.
     *
     * @return $this
     */
    public function withNotes(NotePasses $notes)
    {
        $this->notes = $notes;

        return $this;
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
        $n = $this->n;
        $this->begin();
        $i = $this->from;
        while ($i < $n) {
            if ($i >= $this->goal && $this->endsPart($i)) {
                $n = $i;

                break;
            }
            $text = strcspn($this->t, self::SPECIALS, $i);
            $i += $text;
            if ($i >= $n) {
                break;
            }
            if ($text > 0 && $this->noteImages !== null && $i >= $this->goal) {
                continue;
            }
            $i = $this->step($i);
        }
        $this->flush($n);
        $this->end = $n;
        $this->noteUnclosed = $this->notes === null && !$this->caretsOpen && $this->notesOpen > 0 && $this->caretInNote;
        if ($n === $this->n && $this->notes === null && !$this->caretsOpen && !$this->noteUnclosed) {
            $this->altImages?->finishScan($this->depthPeak);
        }
        if ($this->front !== null) {
            $this->mark = $this->markAt($n);
            $this->roomAtEnd = $this->roomLeft();
        }
        $this->frames = [];
        $this->notesOpen = 0;
        $tokens = $this->tok;
        // The caller consumes the list; the scanner keeps no second reference to it.
        $this->tok = [];

        return $tokens;
    }

    private function begin(): void
    {
        $this->altImages?->startScan($this->front);
        $this->textStart = $this->from;
        if ($this->front !== null) {
            $this->resume($this->front);
        }
        $this->startReading();
    }

    /**
     * Reads the special character at an offset, and returns the offset to go on at.
     */
    private function step(int $i): int
    {
        $next = $this->special($i);
        if ($next >= 0) {
            return $next;
        }

        // C2-I-093, C2-I-094: a colon followed by a colon opens nothing, so only the last of a run is read.
        return $i + ($this->t[$i] === ':' ? max(1, strspn($this->t, ':', $i) - 1) : 1);
    }

    /**
     * Whether a part of the content ends here (C2-I-074): no note is open and no open image may cover a `%%` in front, so
     * nothing behind changes what stands there, and the part holds something that took or may take another read.
     */
    private function endsPart(int $i): bool
    {
        if ($this->noteImages !== null) {
            return $this->endsPass($this->noteImages, $i);
        }
        if ($this->notesOpen > 0 || $this->notes?->texts->isEmpty() === false || $this->altImages === null) {
            return false;
        }
        if ($this->altImages->isUndecided() && !$this->imagesStayOpen($this->altImages, $i)) {
            return false;
        }

        return $this->altImages->isUnsettled() || $this->altImages->settledBefore($i) || $this->caretInNote
            || $this->caretsOpen || $this->notes !== null;
    }

    /**
     * Whether an earlier scan tells that no open image closes behind an offset.
     */
    private function imagesStayOpen(AltImages $altImages, int $i): bool
    {
        return $altImages->knows($i) && $this->capDelims === []
            && $altImages->staysOpen($i, Tables::INLINE_DEPTH - $this->openEntries());
    }

    private function resume(ScanMark $mark): void
    {
        $this->capDelims = $mark->capDelims;
        $this->capPoison = $mark->capPoison;
        $this->bareSeen = $mark->bareSeen;
        $this->commentStart = $mark->commentStart;
        $this->textStart = $mark->textStart;
        $this->textNoteFloors = $mark->textNoteFloors;
        $this->depthTextNotes = $mark->textNotes;
        $this->notesOpen = $mark->openNotes;
        [$this->frames, $this->tok] = $mark->opened();
    }

    private function markAt(int $at): ScanMark
    {
        return new ScanMark(
            $at,
            $this->frames,
            $this->capDelims,
            $this->capPoison,
            $this->bareSeen,
            isset($this->commentStart[$at]) ? [$at => $this->commentStart[$at]] : [],
            $this->textStart,
            $this->altImages?->openImages() ?? 0,
            $this->altImages?->lastKept() ?? -1,
            $this->textNoteFloors,
            $this->depthTextNotes,
            $this->notesOpen,
        );
    }
}
