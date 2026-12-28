<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The scan of text-note openers across the inline children of one node (carve-js `TextNoteScan`): the bracket depth
 * of the open note, its `]` at depth one, and whether the last text ended in a caret.
 *
 * @internal
 */
final class TextNoteScan
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BRACKETED = [NodeType::Link, NodeType::Span];

    /**
     * The nodes whose texts the scan reads itself.
     *
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const MARKED = [NodeType::Strong, NodeType::Emphasis];

    public int $depth = 0;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $closers = [];

    public bool $caret = false;

    /**
     * Whether a pair that no note lets form stands behind the closers. Its caret takes a backslash, so the note goes on.
     */
    public bool $waiting = false;

    /**
     * How many text `^[` stand open.
     */
    private int $notes = 0;

    /**
     * How many text `[` stood open where a later `^[` started its own count.
     */
    private int $unclosed = 0;

    /**
     * Behind a caret pair that the note keeps ordinary: the open text `[` and the other open `^[`, which a later `]`
     * closes before the note.
     *
     * @var array{brackets: int, notes: int}|null
     */
    private ?array $behind = null;

    /**
     * Whether the repair rounds decide the text behind the next caret pair: one stands before it, or its brackets are
     * not known.
     */
    private bool $deferred;

    /**
     * @param bool $late Whether the scan gives the closers behind a caret pair too.
     */
    public function __construct(private readonly bool $late)
    {
        $this->deferred = !$late;
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->closers = [];
        $this->caret = false;
        $this->waiting = false;
    }

    /**
     * The note keeps the caret pair just read ordinary, so it is still open behind that pair (C2-I-089).
     */
    public function passCaretPair(): void
    {
        $this->behind = $this->deferred ? null
            : ['brackets' => $this->unclosed + max(0, $this->depth - 1), 'notes' => $this->notes - 1];
        $this->deferred = true;
    }

    /**
     * Reads a node behind which the note goes on: one whose brackets are not known leaves the later text to the rounds.
     */
    public function enter(WriterState $w, Node $child, bool $taken): void
    {
        if (!$this->late || ($this->behind === null && $this->deferred)) {
            return;
        }
        // A link or span holds pairs of brackets, except where a `[^` takes the closer.
        $opener = in_array($child->kind, self::BRACKETED, true)
            ? Atom::OPEN . Atom::CARET : Atom::OPEN;
        if (!in_array($child->kind, self::MARKED, true) && $this->holdsText($child, $opener)) {
            $this->behind = null;
            $this->deferred = true;
        } elseif (!$taken && $this->behind !== null && Compare::holdsCaretPair($w, $child)) {
            $this->behind = null;
        } elseif ($this->behind !== null && $child->kind === NodeType::FootnoteRef) {
            // C2-I-089: a note that a later `]` closes would take this reference as text. The rounds decide which
            // closer ends a `[` of its label.
            $this->behind = str_contains($child->string('key') ?? '', Atom::OPEN) ? null
                : ['brackets' => $this->behind['brackets'], 'notes' => 0];
        }
    }

    private function holdsText(Node $node, string $part): bool
    {
        foreach ($node->children() as $child) {
            $holds = match ($child->kind) {
                NodeType::FootnoteRef => str_contains($child->string('key') ?? '', Atom::OPEN),
                NodeType::Text => str_contains($child->value ?? '', $part),
                default => $this->holdsText($child, $part),
            };
            if ($holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-125 case eight: each `]` of the text that would end the pending note behind its caret pair.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function lateClosers(Node $text, string $value): array
    {
        $late = [];
        $brackets = Atom::OPEN . Atom::CLOSE;
        if ($this->behind === null) {
            return $late;
        }
        $n = strlen($value);
        for ($at = strcspn($value, $brackets); $at < $n; $at += 1 + strcspn($value, $brackets, $at + 1)) {
            if ($value[$at] === Atom::OPEN) {
                if (($value[$at + 1] ?? '') === Atom::CARET) {
                    // The rounds decide which bracket a closer behind a `[^` of text ends, so they decide this text.
                    $this->behind = null;

                    return str_contains(substr($value, $at), Atom::CLOSE) ? [] : $late;
                }
                $this->behind['brackets']++;
            } elseif ($this->behind['brackets'] > 0) {
                $this->behind['brackets']--;
            } elseif ($this->behind['notes'] > 0) {
                $this->behind['notes']--;
            } else {
                $late[] = new Escape($text, $at);
            }
        }

        return $late;
    }

    private function openNote(): void
    {
        $this->unclosed += max(0, $this->depth - 1);
        $this->depth = 1;
        $this->notes++;
    }

    /**
     * Whether the note goes on behind the node, which is no text.
     */
    public function staysPending(WriterState $w, Node $child): bool
    {
        if ($child->kind !== NodeType::Link && $child->kind !== NodeType::Span) {
            return false;
        }
        $this->caret = false;
        $this->waiting = $this->waiting
            || ($this->closers !== [] && Compare::leadingCaret($child) && !Compare::holdsCaretPair($w, $child));

        return $this->waiting;
    }

    /**
     * Reads the text `text`; under Stage B a caret at the end of the text before opens a note with this text's `[`,
     * and a later `^[` restarts a note whose closers are known.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param bool $stageB
     * @param list<int> $escaped The offsets that take a backslash, which open nothing. Beside one, each `^[` starts a
     *   note of its own.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape> The closers behind a caret pair of the note.
     */
    public function scan(Node $text, bool $stageB, array $escaped = []): array
    {
        $value = $text->value ?? '';
        $masked = false;
        foreach ($escaped as $offset) {
            if ($value[$offset] === Atom::OPEN || $value[$offset] === Atom::CARET) {
                $value[$offset] = Atom::ESCAPE;
                $masked = true;
            }
        }
        $late = $this->lateClosers($text, $value);
        if ($this->depth === 0) {
            $this->notes = 0;
            $this->unclosed = 0;
        }
        $at = 0;
        if ($stageB && $this->caret && ($value[0] ?? '') === Atom::OPEN) {
            $this->openNote();
            $this->closers = [];
            $at = 1;
        }
        $this->caret = $stageB && str_ends_with($value, Atom::CARET);
        for ($n = strlen($value); $at < $n; $at++) {
            if (($masked || $this->depth === 0 || ($stageB && $this->closers !== [])) && substr($value, $at, 2) === Atom::NOTE) {
                $this->openNote();
                if (!$stageB) {
                    $this->closers = [];
                }
                $at++;
            } elseif ($this->depth > 0 && $value[$at] === Atom::OPEN) {
                $this->depth++;
            } elseif ($this->depth === 1 && $value[$at] === Atom::CLOSE) {
                $this->closers[] = new Escape($text, $at);
            } elseif ($this->depth > 1 && $value[$at] === Atom::CLOSE) {
                $this->depth--;
            }
        }

        return $late;
    }
}
