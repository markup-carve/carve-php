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

    private readonly string $source;

    /**
     * The unmatched `]` behind each line comment by its end.
     *
     * @var array<int, int>|null
     */
    private ?array $behindComments = null;

    /**
     * The unmatched `]` behind the end of an atom that the parse does not hold.
     *
     * @var array<int, int>
     */
    private array $behindAtoms = [];

    /**
     * The places of each closer of an atom in source order, and under the percent signs the lines that a comment fills: no
     * atom crosses one.
     *
     * @var array<string, list<int>>|null
     */
    private ?array $places = null;

    /**
     * @param \MarkupCarve\Carve\Lint\BracketText $part
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     */
    public function __construct(private readonly BracketText $part, private readonly CaretReading $reading)
    {
        $this->source = $part->source;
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
        // The text closes no more brackets than it has `]`, so only that many are read before it.
        $first = max($mark->note ?? 0, $mark->depth - substr_count($text, ']'));
        $read = $this->read($text, $end, 'x ' . $brackets->spelling($first, $mark->depth) . 'x');
        $behind = $read->next === $end ? ($this->behindComments()[$end] ?? 0) : $this->behindAtom($read->next);

        return $read->closers($behind) >= $first - ($mark->note ?? 0) + $read->before;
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
        // Without these no node in the text hides a bracket.
        $plain = strpbrk($text, '`{<(:[%') === false;
        $text = $before . $text;
        [$to, $next] = $this->openAtom($text, $end) ?? [strlen($text), $end];
        $text = substr($text, 0, $to);
        $nodes = $plain ? [] : (new BracketNode(Carve::parse($text)))->below();
        $part = new BracketText($text, 0, $to, $nodes);
        $brackets = new OpenBrackets($part, $this->reading);
        $brackets->advance(strlen($before));
        $depth = $brackets->depth();
        $counts = $brackets->advance($to);
        $label = $brackets->cutLabel();
        $close = $label === null ? null : (new LabelEnds($this->source))->close($end);
        if ($label !== null && $close !== null) {
            $brackets = new OpenBrackets($part, $this->reading);
            $brackets->advance(strlen($before));
            [$counts, $next] = [$brackets->advance($label), $close + 1];
        }

        return new HiddenPart($depth, $counts[0], $counts[1], $next);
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
        $wall = $this->nextPlace('%%', $end) ?? PHP_INT_MAX;
        $ends = [];
        foreach (array_unique($openers[0]) as $opener) {
            $close = $this->closer($opener);
            $at = $this->nextPlace($close, $end);
            if ($at !== null && $at < $wall) {
                $ends[$close] = $at + strlen($close);
            }
        }

        return $ends;
    }

    private function closer(string $opener): string
    {
        return $opener[0] === '{' ? $opener[1] . '}' : $opener;
    }

    private function nextPlace(string $mark, int $from): ?int
    {
        if ($this->places === null) {
            $this->places = [];
            preg_match_all('/`+|[%#]\}|^[ \t>]*%%/m', $this->source, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$text, $at]) {
                $this->places[str_ends_with($text, '%%') ? '%%' : $text][] = $at;
            }
        }
        $places = $this->places[$mark] ?? [];
        [$low, $high] = [0, count($places)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($places[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $places[$low] ?? null;
    }

    /**
     * The unmatched `]` behind an atom of the text. The parse read these lines with other atoms, so they are read anew up
     * to the end of a line comment, where both readings meet.
     */
    private function behindAtom(int $at): int
    {
        $parts = [];
        $behind = 0;
        $length = strlen($this->source);
        while ($at < $length) {
            if (isset($this->behindAtoms[$at])) {
                $behind = $this->behindAtoms[$at];

                break;
            }
            $feed = strpos($this->source, "\n", $at);
            $end = $feed === false ? $length : $feed;
            $read = $this->read(substr($this->source, $at, $end - $at), $end, $this->source[$at - 1] === "\n" ? 'x ' : 'x');
            $parts[$at] = $read;
            if ($read->next === $end && isset($this->behindComments()[$end])) {
                $behind = $this->behindComments()[$end];

                break;
            }
            $at = $read->next === $end ? $end + 1 : $read->next;
        }
        foreach (array_reverse($parts, true) as $start => $read) {
            $behind = $read->closers($behind);
            $this->behindAtoms[$start] = $behind;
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
