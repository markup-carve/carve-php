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
     * Every backslash from the first escaped note caret `\^[` on, which only the bare form of the whole leaf leaves out.
     *
     * @var list<int>
     */
    private array $escaped = [];

    /**
     * Whether a caret pair stands behind that caret.
     */
    private bool $escapedPair = false;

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
     * @param list<array{int, int}> $skipped The ranges that are not read, in their order.
     */
    public function __construct(private readonly string $source, int $start, int $end, array $skipped)
    {
        $before = '';
        $last = -1;
        $skip = 0;
        // One mark at a time: a leaf can hold more of them than fit in memory.
        for ($at = $start; $at < $end; $at = $last) {
            $at += strcspn($source, '\\^[]', $at, $end - $at);
            if ($at >= $end) {
                return;
            }
            while (isset($skipped[$skip]) && $skipped[$skip][1] <= $at) {
                $skip++;
            }
            if (isset($skipped[$skip]) && $skipped[$skip][0] <= $at) {
                $before = '';
                $last = $skipped[$skip][1];

                continue;
            }
            $mark = substr($source, $at, $source[$at] === '\\' ? 2 : 1);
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
        $bare = $this->escapedPair ? $this->escaped : null;
        // An escaped note opener without other brackets was put there for the pair.
        if ($this->brackets === [] ? $this->carets === [] || $this->opener !== [] : $this->carets === [] && !$holdsPair) {
            return $bare === null ? null : new NoteCaretLeaf([], [], null, $bare);
        }
        $all = [...$this->opener, ...$this->brackets, ...$this->carets];
        sort($all);

        return new NoteCaretLeaf($this->carets, $all, $this->closes ? $this->closed : null, $bare);
    }

    /**
     * @param string $mark
     * @param int $at
     * @param string $glued The mark directly before it.
     */
    private function mark(string $mark, int $at, string $glued): void
    {
        $this->escaped($mark, $at, $glued);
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

    private function escaped(string $mark, int $at, string $glued): void
    {
        if ($glued === '\\^' && $mark === '[') {
            // In `[\^[` the caret of a pair is one of a note opener too.
            if (end($this->escaped) !== $at - 2) {
                $this->escaped[] = $at - 2;
            }
        } elseif ($this->escaped === []) {
            return;
        } elseif ($glued === '[' && $mark === '\\^') {
            if (!$this->isReference($at)) {
                $this->escaped[] = $at;
                $this->escapedPair = true;
            }
        } elseif ($mark === '\\[' || $mark === '\\]') {
            $this->escaped[] = $at;
        }
    }

    /**
     * A reference with a label keeps its raw text (C2-W-075).
     */
    private function isReference(int $caret): bool
    {
        return substr($this->source, $caret + 2, 2) === '][';
    }

    private function caret(int $at): void
    {
        if ($this->isReference($at)) {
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
