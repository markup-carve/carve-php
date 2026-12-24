<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * One walk over a leaf block for the backslashes behind its first text `^[` (`NoteCaretLeaf`).
 *
 * @internal
 */
final class NoteCaretScan
{
    /**
     * @var list<int> The backslash before the leading caret of each pair.
     */
    private array $carets = [];

    /**
     * @var list<int> The backslash of each bracket.
     */
    private array $brackets = [];

    /**
     * @var list<int> The one of the note opener itself.
     */
    private array $opener = [];

    /**
     * The carets that C2-W-125 case eight leaves bare where an escaped `]` closes the note.
     *
     * @var list<int>
     */
    private array $closed = [];

    private bool $closes = false;

    private bool $keepsReference = false;

    private int $depth = 0;

    /**
     * @param string $source
     * @param int $start
     * @param int $end
     * @param list<array{int, int}> $notes The ranges of the inline footnotes, whose text is not read.
     */
    public function __construct(private readonly string $source, int $start, int $end, array $notes)
    {
        preg_match_all('/\\\\.|[\^\[\]]/s', substr($source, $start, $end - $start), $marks, PREG_OFFSET_CAPTURE);
        $before = '';
        $last = -1;
        $note = 0;
        foreach ($marks[0] as [$mark, $offset]) {
            $at = $start + $offset;
            while (isset($notes[$note]) && $notes[$note][1] <= $at) {
                $note++;
            }
            if (isset($notes[$note]) && $notes[$note][0] <= $at + 1) {
                continue;
            }
            $this->mark($mark, $at, $last === $at ? $before : '');
            $before = $mark;
            $last = $at + strlen($mark);
        }
    }

    /**
     * The trials of the leaf, null where it has nothing to decide.
     *
     * @param bool $holdsPair Whether the leaf holds a node whose text starts with a caret.
     */
    public function leaf(bool $holdsPair): ?NoteCaretLeaf
    {
        // An escaped note opener without other brackets was put there for the pair.
        if ($this->brackets === [] ? $this->carets === [] || $this->opener !== [] : $this->carets === [] && !$holdsPair) {
            return null;
        }
        $all = [...$this->opener, ...$this->brackets, ...$this->carets];
        sort($all);

        return new NoteCaretLeaf($this->carets, $all, $this->closes ? $this->closed : null);
    }

    /**
     * @param string $mark
     * @param int $at
     * @param string $glued The mark directly before it.
     */
    private function mark(string $mark, int $at, string $glued): void
    {
        if ($this->depth === 0) {
            if ($glued === '^' && $mark[-1] === '[') {
                $this->depth = 1;
                $this->opener = $mark === '[' ? [] : [$at];
            }
        } elseif ($glued === '[' && $mark === '\\^') {
            $this->caret($at);
        } elseif ($mark === '\\[' || $mark === '\\]') {
            $this->brackets[] = $at;
            $this->closes = $this->closes || ($mark === '\\]' && $this->depth === 1);
        } elseif ($mark === '[') {
            $this->depth++;
        } elseif ($mark === ']') {
            $this->depth = max(1, $this->depth - 1);
        }
    }

    private function caret(int $at): void
    {
        // A reference with a label keeps its raw text (C2-W-075).
        if (substr($this->source, $at + 2, 2) === '][') {
            return;
        }
        $this->carets[] = $at;
        // Behind a closed note the caret of a footnote reference keeps its backslash.
        if (preg_match('/\G[^\[\]\\\\\n]+\]/', $this->source, $label, 0, $at + 2) === 1) {
            $this->keepsReference = true;
        } elseif ($this->keepsReference) {
            $this->closed[] = $at;
        }
    }
}
