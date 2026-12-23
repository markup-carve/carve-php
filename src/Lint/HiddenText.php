<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Carve;

/**
 * Counts the unmatched `]` from a line comment on as if the comment were text, in one reading of the carets.
 *
 * @internal
 */
final class HiddenText
{
    /**
     * The openers of the atoms that may end on a later line: code spans, braced comments and editor comments.
     *
     * @var string
     */
    private const OPENER = '/\\\\.(*SKIP)(*FAIL)|`+|\{[%#]/s';

    /**
     * The nodes of these atoms.
     *
     * @var list<string>
     */
    private const ATOMS = ['code', 'math', 'literal_inline', 'raw_inline', 'comment', 'critic_comment'];

    /**
     * How often the text behind the atoms is read again, as a multiple of the content, with the kinds of the brackets open
     * before it. After that each line is read once, with the count of the brackets only.
     *
     * @var int
     */
    private const REREADS = 4;

    /**
     * What a short content may read again on top of that.
     *
     * @var int
     */
    private const REREAD_MIN = 65536;

    /**
     * The brackets whose kinds are kept beyond those the comment can close.
     *
     * @var int
     */
    private const KINDS = 256;

    private readonly string $source;

    /**
     * The unmatched `]` behind each line comment by its end.
     *
     * @var array<int, int>|null
     */
    private ?array $behindComments = null;

    /**
     * The unmatched `]` behind the end of an atom that the parse does not hold, by twice the end, plus one where no
     * extension may start there.
     *
     * @var array<int, int>
     */
    private array $behindAtoms = [];

    private readonly SourceMarks $marks;

    /**
     * The lines and rests of lines read so far, by their start and what stands before them.
     *
     * @var array<string, \MarkupCarve\Carve\Lint\HiddenPart>
     */
    private array $lines = [];

    /**
     * How many bytes may still be read again.
     */
    private int $left;

    /**
     * @param \MarkupCarve\Carve\Lint\BracketText $part
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     */
    public function __construct(private readonly BracketText $part, private readonly CaretReading $reading)
    {
        $this->source = $part->source;
        $this->marks = new SourceMarks($part->source);
        $this->left = self::REREAD_MIN + self::REREADS * strlen($part->source);
    }

    /**
     * Whether the note of a mark closes when a comment behind the mark is text.
     *
     * @param \MarkupCarve\Carve\Lint\OpenBrackets $brackets
     * @param \MarkupCarve\Carve\Lint\BracketMark $mark
     * @param int $from Where to start in the comment.
     * @param int $end The end of the comment.
     */
    public function closes(OpenBrackets $brackets, BracketMark $mark, int $from, int $end): bool
    {
        // With the percent signs changed no comment starts in the text.
        $text = str_replace('%%', 'xx', substr($this->source, $from, $end - $from));
        $note = $mark->note ?? 0;
        if ($this->isPlain($text)) {
            return $this->closersIn($text) + ($this->behindComments()[$end] ?? 0) >= $mark->depth - $note;
        }
        $first = max($note, $mark->depth - strlen($text) - self::KINDS);
        $outer = new OuterBrackets($first - $note, $brackets->kinds($first, $mark->depth));
        $inner = $outer->take(substr_count($text, ']'));
        $part = $this->read($text, $end, 'x ' . $this->spelling($inner) . '.', $outer->count() > 0);
        $outer->follow($part->closed - $part->before, $part->open);
        while (!$outer->isClosed()) {
            $start = $part->next === $end ? $end + 1 : $part->next;
            if ($start >= strlen($this->source)) {
                return false;
            }
            $end = $this->lineEnd($start);
            $this->left -= $end - $start;
            if ($this->left < 0) {
                return $this->behindAtom($start, $part->bars) >= $outer->count();
            }
            $part = $this->readBehind($outer, $start, $end, $this->glue($start, $part->bars));
            $outer->follow($part->closed - $part->before, $part->open);
        }

        return true;
    }

    /**
     * Reads the source to a line end with the innermost of the brackets before it, which it takes off. Comments in a row
     * leave the same ones, so each reading is kept.
     */
    private function readBehind(OuterBrackets $outer, int $start, int $end, string $glue): HiddenPart
    {
        $text = substr($this->source, $start, $end - $start);
        // The text closes no more brackets than it has `]`. Their kinds count only where a node or a label may start.
        $inner = $outer->take($this->isPlain($text) ? 0 : substr_count($text, ']'));
        if (trim($text, " \t") !== '') {
            $outer->fill();
        }
        $nested = $outer->count() > 0;
        $before = 'x ' . $this->spelling($inner) . $glue;

        return $this->lines[$start . $glue . (int)$nested . $inner] ??= $this->read($text, $end, $before, $nested);
    }

    /**
     * Source that opens brackets of these kinds. A held caret is text. A note that may be text is no note for the brackets
     * in it, and an extension bracket takes no label either. The semicolon keeps a pair from being blank.
     */
    private function spelling(string $kinds): string
    {
        return strtr($kinds, [
            BracketKind::Note->value => $this->reading === CaretReading::InNote ? '^[' : ' :s[',
            BracketKind::Extension->value => ' :s[',
            BracketKind::Pair->value => '[;',
            BracketKind::Held->value => '[;',
            BracketKind::Blank->value => '[',
        ]);
    }

    /**
     * What stands for the source before a text: a letter where no extension may start.
     */
    private function glue(int $at, bool $bars): string
    {
        return match (true) {
            $this->source[$at - 1] === "\n" => ' ',
            $bars => 'x',
            default => '.',
        };
    }

    private function lineEnd(int $at): int
    {
        $feed = strpos($this->source, "\n", $at);

        return $feed === false ? strlen($this->source) : $feed;
    }

    /**
     * How many `]` of a text no backslash escapes.
     */
    private function closersIn(string $text): int
    {
        $count = 0;
        for ($at = LabelEnds::nextClose($text, 0); $at !== null; $at = LabelEnds::nextClose($text, $at + 1)) {
            $count++;
        }

        return $count;
    }

    /**
     * Whether no node in a text can hide a bracket and no bracket opens in it.
     */
    private function isPlain(string $text): bool
    {
        return strpbrk($text, '`{<(:[%') === false;
    }

    /**
     * Reads the text up to a line end, or up to an atom or a label that starts in it and ends on a later line.
     *
     * @param string $text
     * @param int $end The end of the text in the source.
     * @param string $before Source to read before the text: it opens the brackets there, and its letters keep the text
     * from starting a block and from joining a bracket.
     * @param bool $nested Whether a note stands outside what is read.
     */
    private function read(string $text, int $end, string $before, bool $nested = true): HiddenPart
    {
        $plain = $this->isPlain($text);
        $text = $before . $text;
        [$to, $next] = $this->openAtom($text, $end) ?? [strlen($text), $end];
        $whole = $text;
        $text = substr($text, 0, $to);
        $nodes = $plain ? [] : $this->nodes($text);
        $part = new BracketText($text, 0, $to, $nodes);
        [$brackets, $depth, $counts] = $this->brackets($part, strlen($before), $to, $nested);
        $label = $brackets->cutLabel();
        $close = $label === null ? null : $this->marks->labelClose($end);
        if ($label !== null && $close !== null && $this->isBlankLabel($whole, $label, $end, $close)) {
            // C2-I-079: a blank label is none, so the bracket stays open.
            $next = $end + 1;
        } elseif ($label !== null && $close !== null) {
            [$to, $next] = [$label, $close + 1];
            [$brackets, $depth, $counts] = $this->brackets($part, strlen($before), $to, $nested);
        }
        // A braced comment leaves what stands before it to decide.
        $bars = $next > $end + 1 && $close === null && $this->source[$next - 1] === '}' && $this->source[$next - 2] === '%'
            && OpenBrackets::barsExtension($part->text, $to);

        $open = $brackets->kinds(0, $brackets->depth());
        if (str_ends_with($open, BracketKind::Pair->value) && str_ends_with(rtrim($text, " \t"), '[')) {
            $open = substr($open, 0, -1) . BracketKind::Blank->value;
        }

        return new HiddenPart($open, $depth, $counts[0], $counts[1], $next, $bars);
    }

    /**
     * The nodes of a text. In a note a caret pair is an ordinary one that is no reference label (C2-I-078, C2-I-089), so
     * other characters stand for its caret.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(string $text): array
    {
        if ($this->reading === CaretReading::InNote) {
            $text = strtr($text, ['][^' => '][@', '[^' => '[;']);
        }

        return (new BracketNode(Carve::parse($text)))->below();
    }

    /**
     * Whether only space stands in a label that starts in a text and closes on a later line.
     */
    private function isBlankLabel(string $text, int $label, int $end, int $close): bool
    {
        $start = $label + (($text[$label + 1] ?? '') === '^' ? 2 : 1);

        return trim(substr($text, $start), " \t") === ''
            && $end + strspn($this->source, " \t\n", $end, $close - $end) === $close;
    }

    /**
     * The brackets of a part read to a byte, how many are open at its start, and the unmatched `]` and `[` from there on.
     *
     * @return array{\MarkupCarve\Carve\Lint\OpenBrackets, int, array{int, int}}
     */
    private function brackets(BracketText $part, int $start, int $to, bool $nested): array
    {
        $brackets = new OpenBrackets($part, $this->reading, $nested);
        $brackets->advance($start);
        $depth = $brackets->depth();
        $counts = $brackets->advance($to);

        return [$brackets, $depth, $counts];
    }

    /**
     * The first atom that starts in a text and ends behind it: its start in the text and its end in the source.
     *
     * @return array{int, int}|null
     */
    private function openAtom(string $text, int $end): ?array
    {
        $ends = $this->atomEnds($text, $end);
        if ($ends === []) {
            return null;
        }
        // With its closer behind the text the atom is a node of the parse.
        foreach ($this->nodes($text . ' ' . implode(' ', array_keys($ends))) as $node) {
            [$from, $to] = Support::bounds($node) ?? [0, 0];
            if (
                $to > strlen($text) && $from < strlen($text) && in_array($node->type()->value, self::ATOMS, true)
                && !($node instanceof Comment && $node->form === CommentForm::Line)
                && preg_match(self::OPENER, $text, $opener, 0, $from) === 1
            ) {
                return [$from, $ends[$this->closer($opener[0])] ?? $end];
            }
        }

        return null;
    }

    /**
     * Where the atoms that a text may leave open end in the source, by their closers.
     *
     * @return array<string, int>
     */
    private function atomEnds(string $text, int $end): array
    {
        if (strpbrk($text, '`{') === false) {
            return [];
        }
        preg_match_all(self::OPENER, $text, $openers);
        $ends = [];
        foreach (array_unique($openers[0]) as $opener) {
            $close = $this->closer($opener);
            $at = $this->marks->atomClose($close, $end);
            if ($at !== null) {
                $ends[$close] = $at + strlen($close);
            }
        }

        return $ends;
    }

    private function closer(string $opener): string
    {
        return $opener[0] === '{' ? $opener[1] . '}' : $opener;
    }

    /**
     * The unmatched `]` behind an atom of the text. The parse read these lines with other atoms, so they are read anew up
     * to the end of a line comment, where both readings meet.
     */
    private function behindAtom(int $at, bool $bars): int
    {
        $parts = [];
        $behind = 0;
        $length = strlen($this->source);
        while ($at < $length) {
            $key = 2 * $at + (int)$bars;
            if (isset($this->behindAtoms[$key])) {
                $behind = $this->behindAtoms[$key];

                break;
            }
            $end = $this->lineEnd($at);
            $read = $this->read(
                substr($this->source, $at, $end - $at),
                $end,
                'x' . $this->glue($at, $bars),
            );
            $parts[$key] = $read;
            if ($read->next === $end && isset($this->behindComments()[$end])) {
                $behind = $this->behindComments()[$end];

                break;
            }
            [$at, $bars] = $read->next === $end ? [$end + 1, false] : [$read->next, $read->bars];
        }
        foreach (array_reverse($parts, true) as $key => $read) {
            $behind = $read->closers($behind);
            $this->behindAtoms[$key] = $behind;
        }

        return $behind;
    }

    /**
     * @return array<int, int>
     */
    private function behindComments(): array
    {
        if ($this->behindComments !== null) {
            return $this->behindComments;
        }
        $brackets = new OpenBrackets($this->part, $this->reading);
        $ends = $this->part->commentEnds;
        $brackets->advance($ends[0] ?? 0);
        $parts = [];
        foreach ([...array_slice($ends, 1), strlen($this->part->text)] as $end) {
            $parts[] = $brackets->advance($end);
        }
        $this->behindComments = [];
        $behind = 0;
        for ($index = count($ends) - 1; $index >= 0; $index--) {
            [$closed, $opened] = $parts[$index];
            $behind = $closed + max(0, $behind - $opened);
            $this->behindComments[$ends[$index]] = $behind;
        }

        return $this->behindComments;
    }
}
