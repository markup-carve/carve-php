<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\QuotedBraceCursor;

/**
 * The brackets of the text read by `PendingCarets`: the depth below the last text `^[`, and the `]` that would close it.
 *
 * @internal
 */
final class PendingNoteText
{
    /**
     * Whether the sequence held a `^[` at all.
     */
    public bool $seen = false;

    /**
     * The `]` at the depth of the note.
     */
    public int $closers = 0;

    /**
     * How many of the closers stand outside the wrapper being read.
     */
    public int $outside = 0;

    private int $depth = 0;

    /**
     * The closed `[^ ]` pairs without a label. Their bracket is text, so their `]` can end the note (C2-I-087).
     */
    private int $blanks = 0;

    /**
     * Whether a node or a brace stood behind the note.
     */
    private bool $crossed = false;

    private bool $inherited = false;

    /**
     * Whether the text before ended in a caret, which the `[` of this one completes.
     */
    private bool $caret = false;

    /**
     * Whether two text nodes hold the opener of the note. No escape reaches it as one text, so a blank pair ends it.
     */
    private bool $split = false;

    private PendingLabel $label = PendingLabel::None;

    public function startSequence(): void
    {
        $this->caret = false;
        $this->label = PendingLabel::None;
    }

    public function pending(bool $nested): bool
    {
        return $this->depth === 1 && $this->closers === 0 && ($this->blanks === 0 || (!$nested && !$this->crossed && !$this->split));
    }

    /**
     * A node ends the text before it. A span that opens in a reference key gives its `]` to that key.
     */
    public function enter(bool $span): void
    {
        if ($span && $this->label === PendingLabel::Key && $this->depth > 1) {
            $this->depth--;
        }
        $this->startSequence();
    }

    public function cross(): void
    {
        $this->crossed = $this->depth > 0;
        if ($this->blanks >= $this->depth) {
            $this->depth = 0;
        }
    }

    public function close(): void
    {
        $this->closers = 0;
        $this->outside = 0;
        $this->depth = 0;
        $this->blanks = 0;
    }

    /**
     * @return array{bool, int, int} The state `leaveWrapper()` takes back.
     */
    public function enterWrapper(): array
    {
        $this->cross();
        $outer = [$this->inherited, $this->closers, $this->outside];
        $this->inherited = true;
        $this->outside = $this->closers;

        return $outer;
    }

    /**
     * @param array{bool, int, int} $outer
     */
    public function leaveWrapper(array $outer): void
    {
        [$inherited, $closers, $outside] = $outer;
        if (!$this->inherited) {
            // An opener in the wrapper put these aside; a label behind the wrapper still needs them.
            $this->closers += $closers;
        }
        $this->outside = min($outside, $this->closers);
        $this->inherited = $inherited;
        $this->cross();
    }

    /**
     * @param string $value
     * @param list<int> $escaped The offsets that take a backslash.
     */
    public function read(string $value, array $escaped): void
    {
        if ($this->depth === 0) {
            $this->blanks = 0;
            $this->crossed = false;
        }
        $this->seen = $this->seen || str_contains($value, Atom::NOTE) || ($this->caret && str_starts_with($value, Atom::OPEN));
        $text = $this->masked($value, $escaped);
        $masked = $text !== $value;
        $at = 0;
        if ($this->caret && str_starts_with($text, Atom::OPEN) && ($this->depth === 0 || $this->closers > 0)) {
            $this->depth = 1;
            $this->split = true;
            $at = 1;
        }
        $this->caret = str_ends_with($text, Atom::CARET);
        for ($n = strlen($text); $at < $n; $at++) {
            $this->track($text[$at]);
            if (($masked || $this->depth === 0 || $this->closers > 0) && substr_compare($text, Atom::NOTE, $at, 2) === 0) {
                $this->openNote();
                $at++;
            } elseif ($this->depth > 0) {
                $this->bracket($text[$at]);
            }
        }
    }

    private function openNote(): void
    {
        if ($this->inherited) {
            $this->closers = 0;
            $this->outside = 0;
        }
        $this->inherited = false;
        $this->split = false;
        $this->depth = 1;
    }

    private function bracket(string $char): void
    {
        if ($char === Atom::OPEN) {
            $this->depth++;
        } elseif ($char === Atom::CLOSE && $this->depth === 1) {
            $this->closers++;
        } elseif ($char === Atom::CLOSE) {
            $this->blanks += $this->label === PendingLabel::Caret ? 1 : 0;
            $this->label = PendingLabel::None;
            $this->depth--;
        }
    }

    private function track(string $char): void
    {
        if ($this->blanks > 0 && $char === Marks::LBRACE) {
            $this->crossed = true;
        }
        $this->label = match (true) {
            $char === Atom::OPEN => PendingLabel::Open,
            $this->label === PendingLabel::Open => $char === Atom::CARET ? PendingLabel::Caret : PendingLabel::None,
            $this->label === PendingLabel::Caret => str_contains(" \t\n]", $char) ? PendingLabel::Caret : PendingLabel::Key,
            $this->label === PendingLabel::Key && $char === Atom::CLOSE => PendingLabel::None,
            default => $this->label,
        };
    }

    /**
     * The text with every bracket and caret replaced that opens nothing: an escaped one, one in a quoted attribute value
     * and a `[` in the label of a `[^` behind the note (C2-I-076).
     *
     * @param string $value
     * @param list<int> $escaped
     */
    private function masked(string $value, array $escaped): string
    {
        $text = $value;
        foreach ($escaped as $at) {
            if ($value[$at] === Atom::OPEN || $value[$at] === Atom::CARET) {
                $text[$at] = '!';
            }
        }
        if (str_contains($value, Marks::LBRACE) && strpbrk($value, '"\'') !== false) {
            $quotes = new QuotedBraceCursor();
            for ($at = strcspn($value, '[]'), $n = strlen($value); $at < $n; $at += 1 + strcspn($value, '[]', $at + 1)) {
                if ($quotes->contains($value, $at)) {
                    $text[$at] = ' ';
                }
            }
        }

        return $this->withoutLabelOpeners($text);
    }

    private function withoutLabelOpeners(string $text): string
    {
        $depth = $this->depth > 0 ? 1 : 0;
        for ($at = 0, $n = strlen($text); $at < $n; $at++) {
            if ($depth === 0) {
                $note = strpos($text, Atom::NOTE, $at);
                if ($note === false) {
                    break;
                }
                $at = $note + 1;
                $depth = 1;
            } elseif (substr_compare($text, Atom::REFERENCE, $at, 2) === 0) {
                $end = strpos($text, Atom::CLOSE, $at + 2);
                if ($end === false) {
                    break;
                }
                for ($at += 2 + strcspn($text, '[]', $at + 2); $at < $end; $at += 1 + strcspn($text, '[]', $at + 1)) {
                    $text[$at] = 'x';
                }
            } else {
                $depth += match ($text[$at]) {
                    Atom::OPEN => 1,
                    Atom::CLOSE => -1,
                    default => 0,
                };
            }
        }

        return $text;
    }
}
