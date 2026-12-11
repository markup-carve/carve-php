<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use MarkupCarve\Carve\Snippet\Syntax;
use MarkupCarve\Carve\Utf8;
use function array_slice;
use function count;
use function in_array;
use function is_int;
use function ord;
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

    private bool $cell;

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

    /**
     * @var array<string, array{0: int, 1: int}>
     */
    private array $nextCache = [];

    /**
     * Backtick run length to the run starts in order, and the read pointer per length.
     *
     * @var array<int, array<int>>|null
     */
    private ?array $runs = null;

    /**
     * @var array<int, int>
     */
    private array $runPtr = [];

    /**
     * @var array{0: int, 1: int, 2: int}
     */
    private array $labelCache = [-1, -1, -1];

    /**
     * @var array{0: int, 1: int}
     */
    private array $xrefCache = [-1, -1];

    private ?LinkTail $tails = null;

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
     * Whether a `%%` was read as alt source before the scan knew which images form (C2-I-074).
     */
    public bool $percentInImage = false;

    /**
     * For each `%%` read as alt source on the first scan, the `!` offsets of the image openers around it.
     *
     * @var array<array<int>>
     */
    private array $percentImages = [];

    /**
     * Offsets of the `!` of every image this scan formed.
     *
     * @var array<int, true>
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
     * @param array<int, true>|null $formedImages The images an earlier scan formed, null on the first scan.
     */
    public function __construct(
        public Content $c,
        private InlineContext $ctx,
        public int $depth,
        int $mode = 0,
        private ?array $formedImages = null,
    ) {
        $this->t = $c->t;
        $this->n = strlen($this->t);
        // The four counts together never exceed the length, so a short content needs none of them.
        $this->capTracking = $depth + $this->n >= Tables::INLINE_DEPTH
            && $depth + substr_count($this->t, '[') + substr_count($this->t, '{')
            + substr_count($this->t, '*') + substr_count($this->t, '/') >= Tables::INLINE_DEPTH;
        $this->lineBlock = ($mode & self::LINE_BLOCK) !== 0;
        $this->hardBreaks = ($mode & self::HARD_BREAKS) !== 0;
        $this->caption = ($mode & self::CAPTION) !== 0;
        $this->cell = ($mode & self::CELL) !== 0;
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
        $i = 0;
        while ($i < $n) {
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
     * @param int $i
     *
     * @return int The offset to go on at, or -1 when the character is text.
     */
    private function special(int $i): int
    {
        $t = $this->t;

        return match ($t[$i]) {
            '\\' => $this->backslash($i),
            '`' => $this->codeSpan($i, $i, 'code'),
            '<' => $this->angle($i),
            '{' => $this->brace($i),
            '}' => $this->closingBrace($i),
            '[' => $this->openBracket($i),
            ']' => $this->closeBracket($i),
            '^' => $this->caret($i),
            '*', '/' => $this->bare($i),
            "\n" => $this->lineBreak($i, $i, $this->hardBreaks ? NodeType::HardBreak : NodeType::SoftBreak),
            default => $this->sigilChar($i),
        };
    }

    /**
     * The characters of SPECIALS that start a sigil-like form.
     *
     * @param int $i
     *
     * @return int
     */
    private function sigilChar(int $i): int
    {
        return match ($this->t[$i]) {
            '!' => $this->bang($i),
            '$' => $this->dollar($i),
            '%' => $this->lineComment($i),
            ':' => $this->colon($i),
            '@', '#' => $this->sigil($i),
            default => -1,
        };
    }

    /**
     * Turns the pending text before `$ts` into a token.
     *
     * @param int $ts
     *
     * @return void
     */
    private function flush(int $ts): void
    {
        if ($ts > $this->textStart) {
            $this->tok[] = [self::TEXT, substr($this->t, $this->textStart, $ts - $this->textStart), $this->textStart, $ts, false];
        }
    }

    /**
     * @param array<mixed> $token
     *
     * @return int
     */
    private function emit(array $token): int
    {
        assert(is_int($token[2]) && is_int($token[3]));
        $this->flush($token[2]);
        $this->tok[] = $token;
        $this->textStart = $token[3];

        return $token[3];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $ts
     * @param int $te
     *
     * @return \MarkupCarve\Carve\Inline\InlineBuilder
     */
    public function node(NodeType $type, int $ts, int $te): InlineBuilder
    {
        $node = clone ($this->ctx->blanks[$type->value] ??= new InlineBuilder($type, $type->value));
        $base = $this->c->base;
        if ($base >= 0) {
            $node->start = $base + $ts;
            $node->end = $base + $te;
        } else {
            $node->start = $this->c->src($ts);
            $node->end = $this->c->src($te);
        }

        return $node;
    }

    /**
     * @param string $needle
     * @param int $from
     *
     * @return int
     */
    public function nextPos(string $needle, int $from): int
    {
        $c = $this->nextCache[$needle] ?? null;
        if ($c !== null && $from >= $c[0] && ($c[1] < 0 || $from <= $c[1])) {
            return $c[1];
        }
        $p = $from > $this->n ? false : strpos($this->t, $needle, $from);
        $r = $p === false ? -1 : $p;
        $this->nextCache[$needle] = [$from, $r];

        return $r;
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function lineEnd(int $i): int
    {
        $p = $this->nextPos("\n", $i);

        return $p < 0 ? $this->n : $p;
    }

    /**
     * Code point before `$i` with braced comments skipped (C2-I-026).
     *
     * @param int $i
     *
     * @return int
     */
    public function prevCp(int $i): int
    {
        while (isset($this->commentStart[$i])) {
            $i = $this->commentStart[$i];
        }

        return Chars::before($this->t, $i);
    }

    /**
     * Code point at `$i` with braced comments skipped; an escaped space reads as U+00A0 (C2-I-011).
     *
     * @param int $i
     *
     * @return int
     */
    public function nextCp(int $i): int
    {
        $t = $this->t;
        while ($i + 1 < $this->n && $t[$i] === '{' && $t[$i + 1] === '%') {
            $end = $this->braceCommentEnd($i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        }
        if ($i + 1 < $this->n && $t[$i] === '\\' && $t[$i + 1] === ' ') {
            return 0xA0;
        }

        return Chars::at($t, $i);
    }

    /**
     * C2-I-026: offset behind consecutive formed braced comments.
     *
     * @param int $i
     *
     * @return int
     */
    public function afterComments(int $i): int
    {
        while ($i + 1 < $this->n && $this->t[$i] === '{' && $this->t[$i + 1] === '%') {
            $end = $this->braceCommentEnd($i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        }

        return $i;
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function braceCommentEnd(int $i): int
    {
        if (Chars::isGlue(Chars::at($this->t, $i + 2))) {
            return -1;
        }
        $p = $this->nextPos('%}', $i + 2);

        return $p < 0 ? -1 : $p + 2;
    }

    /**
     * C2-I-010 to C2-I-012, C2-I-102.
     *
     * @param int $i
     *
     * @return int
     */
    private function backslash(int $i): int
    {
        $t = $this->t;
        if ($i + 1 >= $this->n) {
            return $this->emit([self::NODE, $this->node(NodeType::HardBreak, $i, $i + 1), $i, $i + 1, false, null]);
        }
        $c = $t[$i + 1];
        if ($c === "\n") {
            return $this->lineBreak($i, $i + 1, NodeType::HardBreak);
        }
        if ($c === ' ') {
            if ($i + 2 >= $this->n) {
                return $this->emit([self::NODE, $this->node(NodeType::HardBreak, $i, $i + 2), $i, $i + 2, false, null]);
            }
            if ($t[$i + 2] === "\n") {
                return $this->lineBreak($i, $i + 2, NodeType::HardBreak);
            }

            return $this->emit([self::NODE, $this->node(NodeType::NonBreakingSpace, $i, $i + 2), $i, $i + 2, false, null]);
        }
        if (ctype_punct($c)) {
            // A run of escapes is one text token: the escapes behind the first are read the same way one at a time,
            // and the finisher joins their pieces into one text.
            $end = $i + 2;
            $value = $c;
            while ($end + 1 < $this->n && $t[$end] === '\\' && ctype_punct($t[$end + 1])) {
                $value .= $t[$end + 1];
                $end += 2;
            }

            return $this->emit([self::TEXT, $value, $i, $end, true]);
        }

        return -1;
    }

    /**
     * C2-I-102, C2-I-103: a break owns its line ending and the indent after it.
     *
     * @param int $start
     * @param int $nl
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     *
     * @return int
     */
    private function lineBreak(int $start, int $nl, NodeType $type): int
    {
        $end = $nl + 1 + strspn($this->t, " \t", $nl + 1);
        $node = isset($this->breakStart[$start])
            ? $this->ctx->node($type, $this->breakStart[$start], $this->c->src($end)) : $this->node($type, $start, $end);

        return $this->emit([self::NODE, $node, $start, $end, false, null]);
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function bang(int $i): int
    {
        $c = $this->t[$i + 1] ?? '';
        if ($c === '`') {
            return $this->codeSpan($i, $i + 1, 'literal');
        }
        if ($c === '[') {
            return $this->pushFrameOrText(self::F_IMAGE, $i, $i + 2, '');
        }

        return -1;
    }

    /**
     * C2-I-019: `$` and `$$` glued before a backtick run.
     *
     * @param int $i
     *
     * @return int
     */
    private function dollar(int $i): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 1] === '$' && $t[$i + 2] === '`') {
            return $this->codeSpan($i, $i + 2, 'display');
        }
        if ($i + 1 < $this->n && $t[$i + 1] === '`') {
            return $this->codeSpan($i, $i + 1, 'inline');
        }

        return -1;
    }

    /**
     * The next backtick run of exactly `$len` at or after `$from`, or -1.
     *
     * @param int $len
     * @param int $from
     *
     * @return int
     */
    private function closingRun(int $len, int $from): int
    {
        // The next run closes when it has the length; only then is the index of all runs not needed.
        $q = strpos($this->t, '`', $from);
        if ($q === false) {
            return -1;
        }
        if (strspn($this->t, '`', $q) === $len) {
            return $q;
        }
        if ($this->runs === null) {
            $this->runs = [];
            $t = $this->t;
            $p = 0;
            while (($p = strpos($t, '`', $p)) !== false) {
                $l = strspn($t, '`', $p);
                $this->runs[$l][] = $p;
                $p += $l;
            }
        }
        $list = $this->runs[$len] ?? [];
        $k = $this->runPtr[$len] ?? 0;
        $count = count($list);
        while ($k < $count && $list[$k] < $from) {
            $k++;
        }
        $this->runPtr[$len] = $k;

        return $k < $count ? $list[$k] : -1;
    }

    /**
     * C2-I-014 to C2-I-022.
     *
     * @param int $start
     * @param int $run
     * @param string $kind
     *
     * @return int
     */
    private function codeSpan(int $start, int $run, string $kind): int
    {
        $t = $this->t;
        $len = strspn($t, '`', $run);
        $close = $this->closingRun($len, $run + $len);
        if ($close < 0 || $this->c->crossesAtomStop($start, $close)) {
            // C2-I-017: the whole opener is text, and the scan resumes behind its run.
            return $run + $len;
        }
        $value = substr($t, $run + $len, $close - $run - $len);
        $end = $close + $len;
        // C2-I-016
        if (str_starts_with($value, ' `')) {
            $value = substr($value, 1);
        }
        if (str_ends_with($value, '` ')) {
            $value = substr($value, 0, -1);
        }
        if ($kind === 'code') {
            $raw = $this->rawSuffix($end);
            if ($raw !== null) {
                $node = $this->node(NodeType::RawInline, $start, $raw[1]);
                $node->variant = $raw[0];
                $node->value = $value;

                return $this->emit([self::NODE, $node, $start, $raw[1], false, null]);
            }
        }
        if ($kind === 'code') {
            $closed = $this->closedCode($value, $start, $end);
            if ($closed !== null) {
                return $this->emit([self::NODE, $closed, $start, $end, true, null]);
            }
            $node = $this->node(NodeType::Code, $start, $end);
        } elseif ($kind === 'literal') {
            $node = $this->node(NodeType::LiteralInline, $start, $end);
        } else {
            $node = $this->node(NodeType::Math, $start, $end);
            $node->display = $kind === 'display';
        }
        $node->value = $value;

        return $this->emit([self::NODE, $node, $start, $end, true, null]);
    }

    /**
     * A code span the finisher would close as it is, closed now: in a typed parse that closes nodes as it pairs them,
     * with no attribute block glued to it and no abbreviation to look for around it.
     */
    private function closedCode(string $value, int $start, int $end): ?Code
    {
        if ($this->closer === null || $this->ctx->abbreviations !== [] || ($this->t[$end] ?? '') === '{') {
            return null;
        }
        $base = $this->c->base;

        return $base >= 0
            ? $this->closer->code($value, $base + $start, $base + $end)
            : $this->closer->code($value, $this->c->src($start), $this->c->src($end));
    }

    /**
     * A plain pair the finisher would close as it is (`closedCode()`), when its text has nothing to replace.
     */
    private function closedPair(string $m, int $i, int $j): Strong|Emphasis|null
    {
        if ($this->closer === null || $this->ctx->abbreviations !== [] || ($this->t[$j + 1] ?? '') === '{') {
            return null;
        }
        $length = $j - $i - 1;
        if ($length === 0 || strcspn($this->t, Tables::SMART_TRIGGERS, $i + 1, $length) !== $length) {
            return null;
        }
        $value = substr($this->t, $i + 1, $length);
        $base = $this->c->base;
        if ($base >= 0) {
            return $this->closer->wrapped($m === '*', $value, $base + $i, $base + $j + 1, $base + $i + 1, $base + $j);
        }
        $c = $this->c;

        return $this->closer->wrapped($m === '*', $value, $c->src($i), $c->src($j + 1), $c->src($i + 1), $c->src($j));
    }

    /**
     * C2-I-021: `{=name}` glued to a closed plain code span.
     *
     * @param int $i
     *
     * @return array{0: string, 1: int}|null
     */
    private function rawSuffix(int $i): ?array
    {
        $t = $this->t;
        if ($i + 2 >= $this->n || $t[$i] !== '{' || $t[$i + 1] !== '=' || strspn($t[$i + 2], Tables::RAW_NAME_FIRST) === 0) {
            return null;
        }
        $k = 1 + strspn($t, Tables::RAW_NAME_REST, $i + 3);
        if ($i + 2 + $k >= $this->n || $t[$i + 2 + $k] !== '}') {
            return null;
        }

        return [substr($t, $i + 2, $k), $i + 3 + $k];
    }

    /**
     * C2-I-073, C2-I-096, C2-I-122 to C2-I-124.
     *
     * @param int $i
     *
     * @return int
     */
    private function angle(int $i): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 1] === '/' && $t[$i + 2] === '#') {
            $from = $i + 3;
            if ($from > $this->xrefCache[0] && $from <= $this->xrefCache[1]) {
                $stop = $this->xrefCache[1];
            } else {
                $stop = $from + strcspn($t, "> \n", $from);
                $this->xrefCache = [$from, $stop];
            }
            if ($stop > $from && $stop < $this->n && $t[$stop] === '>') {
                $node = $this->node(NodeType::Xref, $i, $stop + 1);
                $node->key = substr($t, $from, $stop - $from);
                $node->namespace = 'heading';

                return $this->emit([self::NODE, $node, $i, $stop + 1, false, null]);
            }

            return -1;
        }
        $gt = $this->nextPos('>', $i + 1);
        if ($gt < 0) {
            return -1;
        }
        $body = substr($t, $i + 1, $gt - $i - 1);
        $email = false;
        if (!self::isUrl($body)) {
            if (!self::isEmail($body)) {
                return -1;
            }
            $email = true;
        }
        $node = $this->node(NodeType::Autolink, $i, $gt + 1);
        $node->href = $email ? 'mailto:' . $body : $body;
        if ($email) {
            $node->text = $body;
        }

        return $this->emit([self::NODE, $node, $i, $gt + 1, true, null]);
    }

    /**
     * @param string $b
     *
     * @return bool
     */
    public static function isUrl(string $b): bool
    {
        // C2-B-218: a NUL or a malformed byte reads as U+FFFD before the target is tested.
        if (str_contains($b, "\0") || !mb_check_encoding($b, 'UTF-8')) {
            $b = Utf8::repair($b);
        }
        $len = strlen($b);
        if ($len < 3 || strspn($b[0], Tables::AUTOLINK_SCHEME_FIRST) === 0) {
            return false;
        }
        $k = 1 + strspn($b, Tables::AUTOLINK_SCHEME_REST, 1);
        if ($k >= $len - 1 || $b[$k] !== ':') {
            return false;
        }
        $p = $k + 1;
        while ($p < $len) {
            $p += strspn($b, Tables::AUTOLINK_URL_CHARS, $p);
            if ($p >= $len) {
                return true;
            }
            if (ord($b[$p]) < 0x80) {
                return false;
            }
            $q = $p;
            while ($q < $len && ord($b[$q]) >= 0x80) {
                $q++;
            }
            $chunk = substr($b, $p, $q - $p);
            if (Chars::hasNonUrlUnicode($chunk)) {
                return false;
            }
            $p = $q;
        }

        return true;
    }

    /**
     * @param string $b
     *
     * @return bool
     */
    public static function isEmail(string $b): bool
    {
        $len = strlen($b);
        $at = strspn($b, Tables::AUTOLINK_EMAIL_CHARS);
        if ($at === 0 || $at >= $len || $b[$at] !== '@') {
            return false;
        }
        $dom = $at + 1;
        if (strspn($b, Tables::AUTOLINK_EMAIL_CHARS, $dom) !== $len - $dom) {
            return false;
        }
        $dot = strrpos($b, '.');
        if ($dot === false || $dot <= $dom || $dot === $len - 1) {
            return false;
        }

        return strspn($b, Tables::AUTOLINK_EMAIL_LAST, $dot + 1) === $len - $dot - 1;
    }

    /**
     * C2-I-043: attribute block, braced comment, editorial comment, braced opener, text.
     *
     * @param int $i
     *
     * @return int
     */
    private function brace(int $i): int
    {
        $t = $this->t;
        // C2-I-128: a snippet use is read before the forms at an opening brace.
        if ($i + 1 < $this->n && $t[$i + 1] === '{') {
            $use = Syntax::useEnd($t, $i, $this->n);
            if ($use > 0) {
                $node = $this->node(NodeType::SnippetUse, $i, $use);
                $node->name = Syntax::useName($t, $i);
                $node->variant = 'inline';
                $this->ctx->snippetUse = true;

                return $this->emit([self::NODE, $node, $i, $use, false, null]);
            }
        }
        // An attribute block starts with a space, `}` or the first character of a part (C2-I-028).
        if (strspn($t, self::ATTR_STARTS, $i + 1, 1) === 1) {
            $attrs = new Attrs();
            $end = AttributeParser::read($t, $i, $this->lineEnd($i), $attrs);
            if ($end > 0) {
                $this->sourceIdRange($attrs);
                $this->attaches = true;

                // C2-I-040: an empty block joins only the glued run of a span or inline extension; the finisher checks.
                return $this->emit([self::ATTR, $attrs, $i, $end, strspn($t, ' ', $i + 1, $end - $i - 2) === $end - $i - 2]);
            }
        }
        if ($i + 1 >= $this->n) {
            return -1;
        }
        $m = $t[$i + 1];
        if ($m === '%') {
            $close = $this->braceCommentEnd($i);
            if ($close > 0 && !$this->c->crossesAtomStop($i, $close)) {
                $node = $this->node(NodeType::Comment, $i, $close);
                $node->variant = 'braced';
                $node->value = self::trimOne(substr($t, $i + 2, $close - $i - 4));
                $this->commentStart[$close] = $i;

                return $this->emit([self::NODE, $node, $i, $close, false, null]);
            }

            return -1;
        }
        if ($m === '#') {
            // C2-I-063: the first `#}` decides; the comment is a host (C2-I-036).
            $p = Chars::isGlue(Chars::at($t, $i + 2)) ? -1 : $this->nextPos('#}', $i + 2);
            if ($p > $i + 2 && !$this->c->crossesAtomStop($i, $p)) {
                $node = $this->node(NodeType::CriticComment, $i, $p + 2);
                $node->value = substr($t, $i + 2, $p - $i - 2);

                return $this->emit([self::NODE, $node, $i, $p + 2, true, null]);
            }

            return -1;
        }
        if (isset(Tables::BRACED_MARKS[$m]) && !Chars::isGlue(Chars::at($t, $i + 2))) {
            return $this->delim([self::DELIM, self::OPENER, $i, $i + 2, $m, 0]);
        }

        return -1;
    }

    /**
     * One space less at each end of a comment value (G-inline-1).
     *
     * @param string $v
     *
     * @return string
     */
    private static function trimOne(string $v): string
    {
        if (str_starts_with($v, ' ')) {
            $v = substr($v, 1);
        }

        return str_ends_with($v, ' ') ? substr($v, 0, -1) : $v;
    }

    /**
     * C2-I-057: a mark run before `}`; only the last mark and the brace are a closer.
     *
     * @param int $i
     *
     * @return int
     */
    private function closingBrace(int $i): int
    {
        $t = $this->t;
        if ($i === 0 || $i - 1 < $this->textStart) {
            return -1;
        }
        $m = $t[$i - 1];
        if (!isset(Tables::BRACED_MARKS[$m]) || isset(Tables::BARE_DELIMITERS[$m])) {
            return -1;
        }

        // C2-I-057: the marks before the last of a run stay text.
        return $this->delim([self::DELIM, self::CLOSER, $i - 1, $i + 1, $m, 0]);
    }

    /**
     * C2-I-046 to C2-I-050 for `*` and `/`, and their braced closers (C2-I-057).
     *
     * @param int $i
     *
     * @return int
     */
    private function bare(int $i): int
    {
        $t = $this->t;
        $m = $t[$i];
        $len = strspn($t, $m, $i);
        $after = $i + $len;
        if ($len >= 2) {
            if ($after < $this->n && $t[$after] === '}') {
                return $this->delim([self::DELIM, self::CLOSER, $after - 1, $after + 1, $m, 0]);
            }

            return $after;
        }
        if ($after < $this->n && $t[$after] === '}') {
            [$open, $close] = $this->flanks($i, $i + 1);
            // C2-I-057: without a braced opener this mark is bare, so later marks need the stack.
            $this->bareSeen[$m] = true;

            $flags = ($open ? self::CAN_OPEN : 0) | ($close ? self::CAN_CLOSE : 0) | self::FALLBACK;

            return $this->delim([self::DELIM, self::CLOSER, $i, $i + 2, $m, $flags]);
        }
        $c = $after < $this->n ? $t[$after] : '';
        if (($c === '' || $c === '{' || ord($c) >= 0x80) && Chars::isGlue($this->nextCp($i + 1))) {
            return $i + 1;
        }
        [$open, $close, $poison] = $this->flanks($i, $i + 1);
        if ($open && !isset($this->bareSeen[$m])) {
            $pair = $this->plainPair($i, $m);
            if ($pair >= 0) {
                return $pair;
            }
        }
        $this->bareSeen[$m] = true;

        $flags = ($open ? self::CAN_OPEN : 0) | ($close ? self::CAN_CLOSE : 0) | ($poison ? self::POISON : 0);

        return $this->delim([self::DELIM, self::BARE, $i, $i + 1, $m, $flags]);
    }

    /**
     * The delimiter pass's result for an opener whose content up to the next same mark is plain text and
     * whose mark is the first of its kind in the content: that mark closes it (C2-I-051, C2-I-053).
     *
     * @param int $i
     * @param string $m
     *
     * @return int The offset after the formed node, or -1 to take the general path.
     */
    private function plainPair(int $i, string $m): int
    {
        $t = $this->t;
        $j = $i + 1 + strcspn($t, self::SPECIALS, $i + 1);
        if ($j >= $this->n || $t[$j] !== $m || ($j + 1 < $this->n && ($t[$j + 1] === $m || $t[$j + 1] === '}'))) {
            return -1;
        }
        if ($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes >= Tables::INLINE_DEPTH) {
            return -1;
        }
        $c = $j + 1 < $this->n ? $t[$j + 1] : '';
        if (($c === '' || $c === '{' || ord($c) >= 0x80) && Chars::isGlue($this->nextCp($j + 1))) {
            return -1;
        }
        if (!$this->flanks($j, $j + 1)[1]) {
            return -1;
        }
        $closed = $this->closedPair($m, $i, $j);
        if ($closed !== null) {
            return $this->emit([self::NODE, $closed, $i, $j + 1, true, null]);
        }
        $inner = new TokenList([[self::TEXT, substr($t, $i + 1, $j - $i - 1), $i + 1, $j, false]]);

        return $this->emit([self::NODE, $this->node(self::BARE_KINDS[$m], $i, $j + 1), $i, $j + 1, true, $inner]);
    }

    /**
     * C2-I-047, C2-I-048, C2-I-053: can open, can close, stands between two word characters.
     *
     * @param int $ts
     * @param int $te
     *
     * @return array{0: bool, 1: bool, 2: bool}
     */
    private function flanks(int $ts, int $te): array
    {
        $t = $this->t;
        $p = $ts > 0 ? $t[$ts - 1] : ' ';
        $q = $te < $this->n ? $t[$te] : ' ';
        if (ord($p) < 0x80 && ord($q) < 0x80 && $q !== '{' && $q !== '\\' && !isset($this->commentStart[$ts])) {
            // ASCII neighbors without a comment or an escaped space between: the same test, read directly.
            $pw = ctype_alnum($p);
            $nw = ctype_alnum($q);
            $ps = $p === ' ' || $p === "\t" || $p === "\n";
            $ns = $q === ' ' || $q === "\t" || $q === "\n";

            return [!$pw && !$ns, !$ps && !$nw, $pw && $nw];
        }
        $prev = $this->prevCp($ts);
        $next = $this->nextCp($te);
        $pw = Chars::isWord($prev);
        $nw = Chars::isWord($next);

        return [!$pw && !Chars::isSpace($next), !Chars::isSpace($prev) && !$nw, $pw && $nw];
    }

    /**
     * C2-I-023, C2-I-024.
     *
     * @param int $i
     *
     * @return int
     */
    private function lineComment(int $i): int
    {
        $t = $this->t;
        if ($this->lineBlock || $i + 1 >= $this->n || $t[$i + 1] !== '%') {
            return -1;
        }
        $prev = Chars::before($t, $i);
        if ($prev !== -1 && $prev !== 0x0A && !Chars::isSpace($prev)) {
            return -1;
        }
        if ($this->inImageAlt()) {
            return -1;
        }
        $start = $i;
        while ($start > $this->textStart && ($t[$start - 1] === ' ' || $t[$start - 1] === "\t")) {
            $start--;
        }
        $lineEnd = $this->lineEnd($i);
        $end = $lineEnd;
        $value = substr($t, $i + 2, $end - $i - 2);
        if ($value !== '' && $value[0] === ' ') {
            $value = substr($value, 1);
        }
        // G-inline-1: the value ends at the last character that is no space, an escaped space included.
        $value = rtrim($value, " \t");
        // G-inline-7: the line form owns the spaces at the end of its line.
        $srcEnd = $this->c->lineEnd($i);
        $node = $this->ctx->node(NodeType::Comment, $this->c->src($start), $srcEnd);
        $this->breakStart[$end] = $srcEnd;
        $node->variant = 'line';
        $node->value = $value;

        return $this->emit([self::NODE, $node, $start, $end, false, null]);
    }

    /**
     * C2-I-074, C2-I-024: an image's alt is source text, but an opener that forms no image leaves `%%` a comment.
     *
     * @return bool
     */
    private function inImageAlt(): bool
    {
        for ($k = count($this->frames) - 1; $k >= 0; $k--) {
            $frame = $this->frames[$k];
            if ($frame[0] !== self::F_IMAGE) {
                continue;
            }
            if ($this->formedImages === null) {
                $this->percentInImage = true;
                $starts = [];
                for (; $k >= 0; $k--) {
                    if ($this->frames[$k][0] === self::F_IMAGE) {
                        $starts[] = $this->frames[$k][2];
                    }
                }
                $this->percentImages[] = $starts;

                return true;
            }
            if (isset($this->formedImages[$frame[2]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a `%%` the first scan read as alt source stands in no image that formed, so a scan that knows the formed
     * images reads it otherwise.
     *
     * @return bool
     */
    public function percentOutsideFormed(): bool
    {
        foreach ($this->percentImages as $starts) {
            $inside = false;
            foreach ($starts as $start) {
                if (isset($this->formed[$start])) {
                    $inside = true;

                    break;
                }
            }
            if (!$inside) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-090: a sigil starts a form at the content start or after a character that is no letter or number.
     *
     * @param int $i
     *
     * @return bool
     */
    private function boundary(int $i): bool
    {
        return !Chars::isWord($this->prevCp($i));
    }

    /**
     * C2-I-093, C2-I-094: a symbol or the opener of an inline extension.
     *
     * @param int $i
     *
     * @return int
     */
    private function colon(int $i): int
    {
        $t = $this->t;
        if ($i + 1 >= $this->n || !$this->boundary($i)) {
            return -1;
        }
        $c = $t[$i + 1];
        if (strspn($c, Tables::SIGIL_SYMBOL_FIRST) === 1) {
            $k = 1 + strspn($t, Tables::SIGIL_SYMBOL_REST, $i + 2);
            $close = $i + 1 + $k;
            if ($close < $this->n && $t[$close] === ':' && $t[$close - 1] !== '-') {
                $node = $this->node(NodeType::Symbol, $i, $close + 1);
                $node->name = substr($t, $i + 1, $k);

                return $this->emit([self::NODE, $node, $i, $close + 1, true, null]);
            }
        }
        if (
            ($this->prevCp($i) !== 0x3A || $this->escapedColonBefore($i))
            && strspn($c, Tables::SIGIL_INLINE_EXTENSION_FIRST) === 1
        ) {
            $k = 1 + strspn($t, Tables::SIGIL_INLINE_EXTENSION_REST, $i + 2);
            $b = $i + 1 + $k;
            if ($b < $this->n && $t[$b] === '[' && !in_array($t[$b - 1], ['-', '_'], true)) {
                return $this->pushFrameOrText(self::F_EXTENSION, $i, $b + 1, substr($t, $i + 1, $k));
            }
        }

        return -1;
    }

    /**
     * C2-I-129: an escaped colon frees the following colon, also across braced comments.
     */
    private function escapedColonBefore(int $i): bool
    {
        while (isset($this->commentStart[$i])) {
            $i = $this->commentStart[$i];
        }
        if (($this->t[$i - 1] ?? '') !== ':') {
            return false;
        }
        $slashes = 0;
        for ($at = $i - 2; $at >= 0 && $this->t[$at] === '\\'; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * @param array{int, int, int, int, string, int} $token
     *
     * @return int
     */
    private function delim(array $token): int
    {
        $this->delims = true;
        if ($this->capTracking) {
            // The pairing pass sees other open entries; the decision uses those open when the scan read it.
            $capDepth = $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
            if (!$this->trackCapDelimiter($token[1], $token[2], $token[3], $token[4], $token[5])) {
                $token[self::CAP_DEPTH] = $capDepth;
            }
            if ($this->capText) {
                $this->capText = false;

                return $token[3];
            }
        }
        if ($token[1] === self::OPENER) {
            $this->openBraces[] = [$token[4], $token[2]];
        } elseif ($token[1] === self::CLOSER) {
            for ($i = count($this->openBraces) - 1; $i >= 0; $i--) {
                if ($this->openBraces[$i][0] === $token[4]) {
                    // Pops, not a slice: a copy of the stack at each closer made deep nesting quadratic.
                    for ($drop = count($this->openBraces) - $i; $drop > 0; $drop--) {
                        array_pop($this->openBraces);
                    }

                    break;
                }
            }
        }

        return $this->emit($token);
    }

    /**
     * C2-I-118: delimiter openers count while a later bracket opener is read.
     *
     * @param int $role BARE, OPENER or CLOSER.
     * @param int $start
     * @param int $end
     * @param string $mark
     * @param int $flags
     */
    private function trackCapDelimiter(int $role, int $start, int $end, string $mark, int $flags): bool
    {
        if ($role === self::OPENER) {
            $this->openCapDelimiter('{' . $mark, $end);

            return false;
        }
        if ($role === self::CLOSER) {
            if ($this->closeCapDelimiter('{' . $mark, $start, false)) {
                return true;
            }
            if (($flags & self::FALLBACK) === 0) {
                return false;
            }
        }

        return $this->trackCapBare($role === self::BARE, $flags, $mark, $start, $end);
    }

    /**
     * C2-I-057: a closer with no braced opener falls back to its bare mark.
     *
     * @param bool $bare
     * @param int $flags
     * @param string $mark
     * @param int $start
     * @param int $end
     */
    private function trackCapBare(bool $bare, int $flags, string $mark, int $start, int $end): bool
    {
        if (($flags & self::CAN_CLOSE) !== 0 && $this->closeCapDelimiter($mark, $start, true)) {
            return true;
        }
        if (($flags & self::CAN_OPEN) !== 0) {
            // A braced closer read as a bare opener at the cap is text: it can close nothing either.
            $this->capText = !$this->openCapDelimiter($mark, $end) && !$bare && ($flags & self::CAN_CLOSE) === 0;

            return false;
        }
        if ($bare && ($flags & self::POISON) !== 0) {
            $this->capPoison[$mark]++;
        }

        return false;
    }

    /**
     * Returns whether the opener counts; one at the cap does not.
     */
    private function openCapDelimiter(string $kind, int $end): bool
    {
        if ($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes >= Tables::INLINE_DEPTH) {
            return false;
        }
        $this->capDelims[] = [$kind, $this->capPoison['*'], $this->capPoison['/'], $end];
        $this->passOwn?->drop();

        return true;
    }

    private function closeCapDelimiter(string $kind, int $start, bool $bare): bool
    {
        // C2-I-007: a delimiter inside a bracket construct cannot close one outside it.
        $base = $this->frames === [] ? 0 : count($this->frames[count($this->frames) - 1][5]);
        $floor = end($this->textNoteFloors);
        if ($floor !== false) {
            $base = max($base, $floor[1]);
        }
        for ($i = count($this->capDelims) - 1; $i >= $base; $i--) {
            $entry = $this->capDelims[$i];
            if ($entry[0] === $kind) {
                if ($bare && $this->capPoison[$kind] > $entry[$kind === '*' ? 1 : 2] || (!$bare && $entry[3] === $start)) {
                    if ($i === count($this->capDelims) - 1) {
                        array_pop($this->capDelims);
                    } else {
                        array_splice($this->capDelims, $i, 1);
                    }
                } else {
                    // Pops, not a slice, as in `delim()`: a copy at each closer made deep nesting quadratic.
                    for ($drop = count($this->capDelims) - $i; $drop > 0; $drop--) {
                        array_pop($this->capDelims);
                    }
                    if (!$bare) {
                        $this->capPoison['*'] = $entry[1];
                        $this->capPoison['/'] = $entry[2];
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function captionMark(int $i): int
    {
        $this->attaches = true;

        return $this->emit([self::NODE, $this->node(NodeType::CaptionNumber, $i, $i + 1), $i, $i + 1, false, null]);
    }

    /**
     * C2-I-092: a mention or a tag.
     *
     * @param int $i
     *
     * @return int
     */
    private function sigil(int $i): int
    {
        $t = $this->t;
        $chars = Tables::SIGIL_MENTION_CHARS;
        if (!$this->boundary($i)) {
            // C2-B-207: the caption mark has no boundary on its left.
            return $this->caption && $t[$i] === '#' && ($i + 1 >= $this->n || strspn($t[$i + 1], $chars) === 0)
                ? $this->captionMark($i) : -1;
        }
        // The run is read before a trailing dot or hyphen is trimmed: `#tag-é` and `#tag.é` are text.
        $run = $i + 1 + strspn($t, $chars . '.', $i + 1);
        if ($run > $i + 1 && $run < $this->n && ord($t[$run]) >= 0x80) {
            $cp = Chars::at($t, $run);
            if (Chars::isWord($cp) || Chars::inRanges($cp, UnicodeTables::UNICODE_MARK_RANGES)) {
                return $run;
            }
        }
        $j = $i + 1;
        while (true) {
            $k = strspn($t, $chars, $j);
            if ($k === 0) {
                break;
            }
            $j += $k;
            if ($j + 1 < $this->n && $t[$j] === '.' && strspn($t[$j + 1], $chars) === 1) {
                $j++;

                continue;
            }

            break;
        }
        while ($j > $i + 1 && ($t[$j - 1] === '-' || $t[$j - 1] === '.')) {
            $j--;
        }
        $name = substr($t, $i + 1, $j - $i - 1);
        if ($this->caption && $t[$i] === '#' && ($i + 1 >= $this->n || strspn($t[$i + 1], $chars) === 0)) {
            // C2-B-150, C2-B-207: the finisher keeps the first mark of the top-level list.
            return $this->captionMark($i);
        }
        if ($name === '' || strpbrk($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') === false) {
            return -1;
        }
        if ($t[$i] === '@') {
            $node = $this->node(NodeType::Mention, $i, $j);
            $node->name = $name;
            $node->variant = 'user';
        } else {
            $node = $this->node(NodeType::Tag, $i, $j);
            $node->name = $name;
        }

        return $this->emit([self::NODE, $node, $i, $j, false, null]);
    }

    /**
     * @param int $kind
     * @param int $ts
     * @param int $cs
     * @param string $name
     *
     * @return int
     */
    private function pushFrame(int $kind, int $ts, int $cs, string $name): int
    {
        $probes = $this->passOwn !== null && $this->readsOwnInPass($kind, $ts);
        // C2-I-118: an opener at the cap is text.
        if ($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes >= Tables::INLINE_DEPTH) {
            $this->capHit = true;

            return -1;
        }
        if ($kind === self::F_FOOTNOTE) {
            $this->notesOpen++;
            $this->noteStates[$ts] = -1;
            if ($this->candidateNotes !== null && isset($this->candidateNotes[$ts]) && $this->candidateNotesOpen++ === 0) {
                $this->passOwn?->start($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes);
            }
        }
        if ($probes) {
            $this->probesOpen++;
            $this->probeFrames[$ts] = true;
        }
        $this->flush($ts);
        $this->frames[] = [$kind, count($this->tok), $ts, $cs, $name, $this->capDelims, $this->capPoison];
        $this->tok[] = [self::TEXT, substr($this->t, $ts, $cs - $ts), $ts, $cs, false];
        $this->textStart = $cs;

        return $cs;
    }

    /**
     * C2-I-089: `^`, which with `[` behind it may open a note.
     *
     * @param int $i
     *
     * @return int
     */
    private function caret(int $i): int
    {
        if (isset($this->textNotes[$i]) && !$this->caretsOrdinary($i)) {
            if ($this->textNotes[$i] === $i + 1) {
                // C2-I-118: an unclosed note read as text still bounds what was read inside it while it was pushed.
                $this->depthTextNotes++;
                $this->textNoteFloors[] = [count($this->frames), count($this->capDelims)];
            }

            return $i + 2;
        }
        if ($i + 1 >= $this->n || $this->t[$i + 1] !== '[') {
            return -1;
        }
        if (!$this->caretPairOrdinary($i)) {
            return $this->noteOpener($i);
        }
        if ($this->candidateNotesOpen > 0 && isset($this->candidateNotes[$i])) {
            $this->swallowed[] = $i;
        }

        return -1;
    }

    private function collectSwallowedOpen(): void
    {
        if ($this->swallowed === []) {
            return;
        }
        // Past the cap (C2-I-118) a closer may pop a swallowed `[` that its own reading keeps open.
        $open = $this->passOwn?->on ? $this->passOwn->unclosed() : [];
        foreach ($this->frames as $frame) {
            $open[$frame[2]] = true;
        }
        foreach ($this->swallowed as $start) {
            if (isset($open[$start + 1])) {
                $this->swallowedOpen[] = $start;
            }
        }
    }

    /**
     * Candidate passes: counts an opener in the own readings of the swallowed notes, and returns whether it is the `[`
     * of a candidate note an open candidate note swallowed.
     */
    private function readsOwnInPass(int $kind, int $ts): bool
    {
        $probes = $kind === self::F_BRACKET && $this->candidateNotesOpen > 0 && $ts > 0 && $this->t[$ts - 1] === '^'
            && isset($this->candidateNotes[$ts - 1]);
        $own = $this->passOwn;
        if ($own === null || !$own->on) {
            return $probes;
        }
        $own->open();
        $open = $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
        if ($probes && $own->reads($open, $this->probesOpen)) {
            $own->add($ts);
        }

        return $probes;
    }

    private function closeNote(int $start, int $close): void
    {
        $this->notesOpen--;
        $this->noteStates[$start] = $close;
        if ($this->candidateNotes !== null && isset($this->candidateNotes[$start]) && --$this->candidateNotesOpen === 0) {
            $this->passOwn?->stop();
        }
    }

    private function leaveProbe(int $start): void
    {
        if ($this->passOwn === null) {
            return;
        }
        if ($this->passOwn->on) {
            $this->passOwn->close();
        }
        if (isset($this->probeFrames[$start])) {
            unset($this->probeFrames[$start]);
            $this->probesOpen--;
        }
    }

    /**
     * C2-I-118: a failed opener is text as a whole; scanning resumes behind it.
     *
     * @param int $kind
     * @param int $ts
     * @param int $cs
     * @param string $name
     *
     * @return int
     */
    private function pushFrameOrText(int $kind, int $ts, int $cs, string $name): int
    {
        $next = $this->pushFrame($kind, $ts, $cs, $name);

        return $next < 0 ? $cs : $next;
    }

    /**
     * C2-I-087: `[^label]` is a footnote reference; with no label the bracket is text.
     *
     * @param int $i
     *
     * @return int
     */
    private function openBracket(int $i): int
    {
        if ($i + 1 < $this->n && $this->t[$i + 1] === '^' ? $this->caretPairOrdinary($i) : $this->caretsOrdinary($i)) {
            return $this->pushFrame(self::F_BRACKET, $i, $i + 1, '');
        }
        if ($i + 1 < $this->n && $this->t[$i + 1] === '^') {
            $close = $this->label($i + 2);
            if ($close < 0) {
                return -1;
            }
            $key = Chars::fold(substr($this->t, $i + 2, $close - $i - 2));
            if ($key === '') {
                return -1;
            }
            $node = $this->node(NodeType::FootnoteRef, $i, $close + 1);
            $node->key = $key;
            $node->namespace = 'footnote';

            return $this->emit([self::NODE, $node, $i, $close + 1, true, null]);
        }

        return $this->pushFrame(self::F_BRACKET, $i, $i + 1, '');
    }

    /**
     * C2-I-089: an `^[` outside every note. Without its note reading's close it is text, and only those two
     * characters; when it would close only because a caret pair inside it opens, the caret pairs up to that close
     * are ordinary brackets.
     *
     * @param int $i
     *
     * @return int
     */
    private function noteOpener(int $i): int
    {
        if ($this->candidateNotes !== null) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        if ($this->notePlan === null || isset($this->notePlan[0][$i + 1]) || ($this->closingNotes[$i] ?? -1) >= 0) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        $close = $this->notePlan[1][$i + 1] ?? -1;
        // A preceding unclosed note can swallow this pair in the first scan. If it closes on its own without
        // another caret bracket inside it, that missing first-scan entry does not demote this note.
        if ($close === $i + 2) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        if ($close >= 0 && !$this->hasInnerPlannedCaret($i + 1, $close)) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        // The earlier scan could not push a note already at the cap, so it leaves no depth-only entry.
        if (
            $close < 0
            && $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes < Tables::INLINE_DEPTH
        ) {
            $this->depthTextNotes++;
            $this->textNoteFloors[] = [count($this->frames), count($this->capDelims)];
        }
        $this->ordinaryUntil = $close;

        return $i + 2;
    }

    /**
     * A text note inside the closing bracket ends with it.
     */
    private function dropTextNoteFloors(): void
    {
        $frames = count($this->frames);
        $floor = end($this->textNoteFloors);
        while ($floor !== false && $floor[0] > $frames) {
            array_pop($this->textNoteFloors);
            $floor = end($this->textNoteFloors);
        }
    }

    /**
     * C2-I-089: only a caret bracket that opened in the all-open scan can make this note close by changing the stack.
     */
    private function hasInnerPlannedCaret(int $opener, int $close): bool
    {
        if ($this->plannedCaretStarts === null) {
            $this->plannedCaretStarts = array_keys(($this->notePlan[1] ?? []) + $this->plannedRefCloses);
            sort($this->plannedCaretStarts, SORT_NUMERIC);
        }
        $starts = $this->plannedCaretStarts;
        $lo = 0;
        $hi = count($starts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($starts[$mid] <= $opener) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return isset($starts[$lo]) && $starts[$lo] <= $close;
    }

    /**
     * C2-I-089: whether a caret pair at `$i` opens nothing.
     *
     * @param int $i
     *
     * @return bool
     */
    private function caretsOrdinary(int $i): bool
    {
        if ($this->candidateNotes !== null) {
            return $this->candidateNotesOpen > 0 || $this->insideTextNote($i);
        }

        return $i <= $this->ordinaryUntil || $this->insideTextNote($i)
            || (!$this->caretsOpen && $this->insideFootnote());
    }

    private function insideTextNote(int $i): bool
    {
        $lo = 0;
        $hi = count($this->textNoteStarts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->textNoteStarts[$mid] < $i) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo > 0 && $i < $this->textNoteReach[$lo - 1];
    }

    /**
     * caretsOrdinary() for a caret pair the scan reads, noting one read inside a note.
     */
    private function caretPairOrdinary(int $i): bool
    {
        if (!$this->caretsOrdinary($i)) {
            return false;
        }
        $this->caretInNote = $this->caretInNote || $this->notesOpen > 0;

        return true;
    }

    private function insideFootnote(): bool
    {
        return $this->notesOpen > 0;
    }

    /**
     * C2-I-076, C2-I-077: the label runs to the next `]` that no backslash escapes; a line comment in it
     * leaves it unclosed. Returns the offset of that `]` or -1.
     *
     * @param int $q
     *
     * @return int
     */
    private function label(int $q): int
    {
        [$from, $stop, $result] = $this->labelCache;
        if ($q > $from && $q <= $stop && $from >= 0) {
            return $result;
        }
        $t = $this->t;
        $n = $this->n;
        $p = $q;
        $result = -1;
        while ($p < $n) {
            $p += strcspn($t, ']\\%', $p);
            if ($p >= $n) {
                break;
            }
            $c = $t[$p];
            if ($c === ']') {
                $result = $p;

                break;
            }
            if ($c === '\\') {
                $p += ($p + 1 < $n && ctype_punct($t[$p + 1])) ? 2 : 1;

                continue;
            }
            if ($p + 1 < $n && $t[$p + 1] === '%' && !$this->lineBlock && Chars::isSpace(Chars::before($t, $p))) {
                break;
            }
            $p++;
        }
        $this->labelCache = [$q, min($p, $n), $result];

        return $result;
    }

    /**
     * C2-I-006: a closing bracket pairs with the nearest open one.
     *
     * @param int $i
     *
     * @return int
     */
    private function closeBracket(int $i): int
    {
        if ($this->frames === []) {
            return -1;
        }
        $frame = array_pop($this->frames);
        $this->dropTextNoteFloors();
        $this->leaveProbe($frame[2]);
        if ($frame[0] === self::F_FOOTNOTE) {
            $this->closeNote($frame[2], $i);
        }
        if ($frame[0] === self::F_FOOTNOTE || ($frame[0] === self::F_BRACKET && $frame[2] > 0 && $this->t[$frame[2] - 1] === '^')) {
            $this->caretCloses[$frame[3] - 1] = $i;
        }
        if ($frame[0] === self::F_BRACKET && ($this->t[$frame[2] + 1] ?? '') === '^') {
            $this->caretRefCloses[$frame[2]] = $i;
        }
        $lastBrace = count($this->openBraces) - 1;
        while ($lastBrace >= 0 && $this->openBraces[$lastBrace][1] > $frame[2]) {
            array_pop($this->openBraces);
            $lastBrace--;
        }
        [$kind] = $frame;
        if ($kind === self::F_FOOTNOTE || $kind === self::F_EXTENSION) {
            $type = $kind === self::F_FOOTNOTE ? NodeType::InlineFootnote : NodeType::InlineExtension;
            $node = $this->node($type, $frame[2], $i + 1);
            if ($kind === self::F_EXTENSION) {
                $node->name = $frame[4];
            }

            $end = $this->form($frame, $node, $i, $i + 1);
            if ($kind === self::F_EXTENSION) {
                while (($this->t[$end] ?? '') === '{') {
                    $attrs = new Attrs();
                    $after = AttributeParser::read($this->t, $end, $this->lineEnd($end), $attrs);
                    if ($after <= $end || strspn($this->t, ' ', $end + 1, $after - $end - 2) !== $after - $end - 2) {
                        break;
                    }
                    $node->end = $this->c->src($after);
                    $this->tok[count($this->tok) - 1][3] = $after;
                    $this->textStart = $after;
                    $end = $after;
                }
            }

            return $end;
        }

        return $this->pair($frame, $i);
    }

    /**
     * Forms a bracket construct: the tokens of its content move into it.
     *
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param int $close Offset of the closing bracket.
     * @param int $end
     * @param bool $bang C2-I-074: the `!` of the opener stays as text before the node.
     *
     * @return int
     */
    private function form(array $frame, InlineBuilder $node, int $close, int $end, bool $bang = false): int
    {
        $this->capDelims = $frame[5];
        $this->capPoison = $frame[6];
        $this->flush($close);
        $inner = array_slice($this->tok, $frame[1] + 1);
        for ($k = count($this->tok) - 1; $k >= $frame[1]; $k--) {
            array_pop($this->tok);
        }
        $start = $frame[2];
        if ($bang) {
            $this->tok[] = [self::TEXT, '!', $start, $start + 1, false];
            $start++;
        }
        if ($node->kind === NodeType::Image) {
            $this->images = true;
            $this->formed[$frame[2]] = true;
        }
        $this->tok[] = [
            self::NODE, $node, $start, $end, true,
            new TokenList($node->kind === NodeType::Image ? [] : $inner, $frame[3], $close),
        ];
        $this->textStart = $end;

        return $end;
    }

    /**
     * C2-I-064 to C2-I-074, C2-I-125: what is glued to the closing bracket decides the construct.
     *
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param int $i
     *
     * @return int
     */
    private function pair(array $frame, int $i): int
    {
        $t = $this->t;
        $image = $frame[0] === self::F_IMAGE;
        $text = substr($t, $frame[3], $i - $frame[3]);
        $next = $t[$i + 1] ?? '';
        if ($next === '(') {
            $this->tails ??= new LinkTail($t, $this->n);
            $tail = $this->tails->read($i + 1);
            if ($tail === null) {
                // C2-I-069: the pair and the parenthesis are text.
                return $i + 2;
            }
            $node = $this->node($image ? NodeType::Image : NodeType::Link, $frame[2], $tail[2]);
            $node->href = $this->cellPipes($tail[0]);
            if ($tail[1] !== null) {
                $node->tooltip = $tail[1];
            }
            if ($image) {
                $node->alt = self::altText($text);
            }

            return $this->form($frame, $node, $i, $tail[2]);
        }
        if ($next === '[') {
            $r = $this->reference($frame, $i, $text, $image);
            if ($r !== -2) {
                return $r;
            }
        }
        if ($next === '{') {
            $attrs = new Attrs();
            $end = AttributeParser::readRun($t, $i + 1, $this->lineEnd($i + 1), $attrs, true);
            if ($end > 0) {
                $this->sourceIdRange($attrs);

                return $this->span($frame, $i, $end, $attrs);
            }
        }

        return $this->shortcut($frame, $i, $text, $image);
    }

    private function sourceIdRange(Attrs $attrs): void
    {
        if ($attrs->idRange !== null) {
            [$start, $end] = $attrs->idRange;
            $attrs->idRange = [$this->c->src($start), $this->c->src($end - 1) + 1];
        }
    }

    /**
     * C2-I-040, C2-I-064: a span; before it a `!` is text (C2-I-074).
     *
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param int $i
     * @param int $end
     * @param \MarkupCarve\Carve\Attrs $attrs
     *
     * @return int
     */
    private function span(array $frame, int $i, int $end, Attrs $attrs): int
    {
        $bang = $frame[0] === self::F_IMAGE;
        $node = $this->node(NodeType::Span, $frame[2] + ($bang ? 1 : 0), $end);
        $attrs->applyToBuilder($node);

        return $this->form($frame, $node, $i, $end, $bang);
    }

    /**
     * C2-I-072, C2-I-078: a full or collapsed reference; -2 when the glued bracket is no label.
     *
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param int $i
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function reference(array $frame, int $i, string $text, bool $image): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 2] === ']') {
            $key = Chars::fold($this->cellPipes($text));
            if ($key === '') {
                return $i + 1;
            }

            return $this->refNode($frame, $i, $i + 3, $key, 'collapsed', $text, $image);
        }
        $first = $t[$i + 2] ?? '';
        if ($first === '^' || $first === '@') {
            // C2-I-078: the pair stays text, the bracket behind it is read on its own.
            return $i + 1;
        }
        $close = $this->label($i + 2);
        if ($close < 0) {
            return -2;
        }
        $key = Chars::fold($this->cellPipes(substr($t, $i + 2, $close - $i - 2)));
        if ($key === '') {
            return -2;
        }

        return $this->refNode($frame, $i, $close + 1, $key, 'full', $text, $image);
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param int $i
     * @param int $end
     * @param string $key
     * @param string $form
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function refNode(array $frame, int $i, int $end, string $key, string $form, string $text, bool $image): int
    {
        $node = $this->node($image ? NodeType::Image : NodeType::Link, $frame[2], $end);
        $node->key = $key;
        $node->namespace = 'link';
        $node->refForm = $form;
        // C2-L-049: the bracket that closes the reference.
        $node->refEnd = $this->c->src($end - 1) + 1;
        if ($image) {
            $node->alt = self::altText($text);
        }

        return $this->form($frame, $node, $i, $end);
    }

    private static function altText(string $source): string
    {
        $out = '';
        $length = strlen($source);
        for ($i = 0; $i < $length; $i++) {
            if ($source[$i] === '\\' && $i + 1 < $length) {
                $ch = ord($source[$i + 1]);
                if (($ch >= 33 && $ch <= 47) || ($ch >= 58 && $ch <= 64) || ($ch >= 91 && $ch <= 96) || ($ch >= 123 && $ch <= 126)) {
                    $i++;
                }
            }
            $out .= $source[$i];
        }

        return $out;
    }

    /**
     * C2-I-072, C2-I-101, C2-I-125: a shortcut forms only for a defined key; otherwise the pair is text. In a cell its key
     * reads an escaped pipe as a pipe (C2-B-224).
     *
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param int $i
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function shortcut(array $frame, int $i, string $text, bool $image): int
    {
        $key = Chars::fold($this->cellPipes($text));
        if ($key === '' || $key[0] === '@' || !isset($this->ctx->linkKeys[$key])) {
            return -1;
        }

        return $this->refNode($frame, $i, $i + 1, $key, 'shortcut', $text, $image);
    }
}
