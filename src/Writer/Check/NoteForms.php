<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * Finds the leaves of a group that a `NoteForm` can write.
 *
 * @internal
 */
final class NoteForms
{
    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * The form of `$leaf`, null where the rounds have to find it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $leaf
     * @param bool $nearest Whether only the `^[` nearest before each caret pair stays bare, and not all of them.
     */
    public function of(Node $leaf, bool $nearest): ?NoteForm
    {
        if (!$this->holdsNoteEscape($leaf)) {
            return null;
        }
        $children = $leaf->children();
        $pairs = [];
        foreach ($children as $at => $child) {
            if ($this->isLabel($child)) {
                $pairs[$at] = Compare::holdsCaretPair($this->w, $child);
            } elseif ($child->kind !== NodeType::Text && $this->holdsBracket($child)) {
                // A bracket in another node pairs in ways that only the rounds follow.
                return null;
            }
        }
        [$bare, $kept, $late] = $this->keptNotes($children, array_filter($pairs), $nearest);
        // Where every opener stays bare, the bare parse reports none, and the rounds place the escapes of the others.
        if ($kept === 0 || !$late) {
            return null;
        }

        return new NoteForm($children, $bare, $kept);
    }

    /**
     * The bracket of each text `^[` that stays bare for one of `$pairs`, their number, and whether another `^[` stands
     * behind the last pair.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param array<int, true> $pairs
     * @param bool $nearest
     *
     * @return array{array<int, array<int, true>>, int, bool}
     */
    private function keptNotes(array $children, array $pairs, bool $nearest): array
    {
        $bare = [];
        $kept = 0;
        $pending = [];
        foreach ($children as $index => $child) {
            if ($child->kind === NodeType::Text) {
                $value = $child->value ?? '';
                for ($at = strpos($value, Atom::NOTE); $at !== false; $at = strpos($value, Atom::NOTE, $at + 2)) {
                    $pending[] = new Escape($child, $at + 1);
                }
            } elseif (isset($pairs[$index])) {
                foreach ($nearest ? array_slice($pending, -1) : $pending as $note) {
                    $bare[spl_object_id($note->node)][$note->at] = true;
                    $kept++;
                }
                $pending = [];
            }
        }

        return [$bare, $kept, $pending !== []];
    }

    private function isMark(string $char): bool
    {
        return $char === Atom::OPEN || $char === Atom::CLOSE || $char === Atom::CARET;
    }

    private function isLabel(Node $node): bool
    {
        return $node->kind === NodeType::Link && in_array($node->field('refForm'), ['collapsed', 'shortcut'], true);
    }

    private function holdsBracket(Node $node): bool
    {
        foreach (Compare::textsBelow($node) as $text) {
            if (strpbrk($text->value ?? '', '[]') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the rounds escaped a bracket or a caret in `$leaf`: a leaf whose bare text reads back has none (C2-W-088).
     */
    private function holdsNoteEscape(Node $leaf): bool
    {
        foreach (Compare::textsBelow($leaf) as $text) {
            foreach ($this->w->escapesOf($text) as $at) {
                if ($this->isMark($text->value[$at] ?? '')) {
                    return true;
                }
            }
        }

        return false;
    }
}
