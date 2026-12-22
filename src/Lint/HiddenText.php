<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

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
     * The longest rest of a line that is read again for each comment, with the kinds of the brackets open before it. A
     * longer one is read once, with the count of the brackets only.
     *
     * @var int
     */
    private const LONGEST_REREAD = 256;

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
     * @param \MarkupCarve\Carve\Lint\BracketText $part
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     */
    public function __construct(private readonly BracketText $part, private readonly CaretReading $reading)
    {
        $this->source = $part->source;
        $this->marks = new SourceMarks($part->source);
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
        // The text closes no more brackets than it has `]`, so only that many are read before it. Their kinds count only
        // where a node or a label may start.
        $note = $mark->note ?? 0;
        $first = $this->isPlain($text) ? $mark->depth : max($note, $mark->depth - substr_count($text, ']'));
        $read = $this->read($text, $end, 'x ' . $brackets->spelling($first, $mark->depth) . '.');
        $needed = $first - $note + $read->before;
        if ($read->next === $end) {
            return $read->closers($this->behindComments()[$end] ?? 0) >= $needed;
        }

        if ($read->closed >= $needed) {
            return true;
        }
        $needed += $read->opened - $read->closed;
        $end = $this->lineEnd($read->next);
        if ($end - $read->next > self::LONGEST_REREAD) {
            return $this->behindAtom($read->next, $read->bars) >= $needed;
        }
        // The brackets the rest of the line may close: those of the part and, below them, those before it.
        $closers = substr_count($this->source, ']', $read->next, $end - $read->next);
        $depth = $read->brackets->depth();
        $inPart = min($closers, $depth);
        $outside = min($closers - $inPart, $first - $note);
        $before = $brackets->spelling($first - $outside, $first) . $read->brackets->spelling($depth - $inPart, $depth);
        $rest = $this->read(
            substr($this->source, $read->next, $end - $read->next),
            $end,
            'x ' . $before . $this->glue($read->bars),
        );

        return $rest->closers($this->behindPart($rest, $end)) >= $needed - $inPart - $outside + $rest->before;
    }

    /**
     * Whether no node in a text can hide a bracket.
     */
    private function isPlain(string $text): bool
    {
        return strpbrk($text, '`{<(:[%') === false;
    }

    /**
     * What stands for the source before a text: a letter where no extension may start.
     */
    private function glue(bool $bars): string
    {
        return $bars ? 'x' : '.';
    }

    private function lineEnd(int $at): int
    {
        $feed = strpos($this->source, "\n", $at);

        return $feed === false ? strlen($this->source) : $feed;
    }

    /**
     * Reads the text up to a line end, or up to an atom or a label that starts in it and ends on a later line.
     *
     * @param string $text
     * @param int $end The end of the text in the source.
     * @param string $before Source to read before the text: it opens the brackets there, and its letters keep the text
     * from starting a block and from joining a bracket.
     */
    private function read(string $text, int $end, string $before): HiddenPart
    {
        $plain = $this->isPlain($text);
        $text = $before . $text;
        [$to, $next] = $this->openAtom($text, $end) ?? [strlen($text), $end];
        $text = substr($text, 0, $to);
        $nodes = $plain ? [] : (new BracketNode(Carve::parse($text)))->below();
        $part = new BracketText($text, 0, $to, $nodes);
        [$brackets, $depth, $counts] = $this->brackets($part, strlen($before), $to);
        $label = $brackets->cutLabel();
        $close = $label === null ? null : $this->marks->labelClose($end);
        if ($label !== null && $close !== null) {
            [$to, $next] = [$label, $close + 1];
            [$brackets, $depth, $counts] = $this->brackets($part, strlen($before), $to);
        }
        // A braced comment leaves what stands before it to decide.
        $bars = $next !== $end && $close === null && $this->source[$next - 1] === '}' && $this->source[$next - 2] === '%'
            && OpenBrackets::barsExtension($part->text, $to);

        return new HiddenPart($brackets, $depth, $counts[0], $counts[1], $next, $bars);
    }

    /**
     * The brackets of a part read to a byte, how many are open at its start, and the unmatched `]` and `[` from there on.
     *
     * @return array{\MarkupCarve\Carve\Lint\OpenBrackets, int, array{int, int}}
     */
    private function brackets(BracketText $part, int $start, int $to): array
    {
        $brackets = new OpenBrackets($part, $this->reading);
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
        $document = Carve::parse($text . ' ' . implode(' ', array_keys($ends)));
        foreach ((new BracketNode($document))->below() as $node) {
            [$from, $to] = Support::bounds($node) ?? [0, 0];
            if (
                $to > strlen($text) && $from < strlen($text) && in_array($node->type()->value, self::ATOMS, true)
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
                $this->source[$at - 1] === "\n" ? 'x ' : $this->glue($bars),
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
     * The unmatched `]` behind a part that was read up to a line end or to an atom.
     */
    private function behindPart(HiddenPart $read, int $end): int
    {
        if ($read->next !== $end) {
            return $this->behindAtom($read->next, $read->bars);
        }

        return $this->behindComments()[$end] ?? $this->behindAtom($end + 1, false);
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
