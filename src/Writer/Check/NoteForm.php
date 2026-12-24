<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-125 case eight, C2-I-089: the bracket escapes of a leaf in which a text `^[` keeps the caret pair of a collapsed
 * reference ordinary. The key of that reference spells its caret, so only the text around it can take a backslash.
 *
 * The leaf is read with the bracket stack of C2-I-089, and the escapes replace the ones its texts have.
 *
 * @internal
 */
final class NoteForm
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $escapes = [];

    /**
     * @var list<bool> For each open bracket, whether it is the one of a `^[` that stays bare.
     */
    private array $open = [];

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children The inlines of the leaf.
     * @param array<int, array<int, true>> $bare The brackets that stay bare, by text and offset.
     * @param int $kept How many those are.
     */
    private function __construct(private readonly array $children, private readonly array $bare, public readonly int $kept)
    {
    }

    /**
     * The form of `$leaf`, null where the rounds have to find it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $leaf
     * @param bool $nearest Whether only the `^[` nearest before each caret pair stays bare, and not all of them.
     */
    public static function of(WriterState $w, Node $leaf, bool $nearest): ?self
    {
        if (!self::holdsNoteEscape($w, $leaf)) {
            return null;
        }
        $children = $leaf->children();
        $pairs = [];
        foreach ($children as $at => $child) {
            if (self::isLabel($child)) {
                $pairs[$at] = Compare::holdsCaretPair($w, $child);
            } elseif ($child->kind !== NodeType::Text && self::holdsBracket($child)) {
                // A bracket in another node pairs in ways that only the rounds follow.
                return null;
            }
        }
        [$bare, $kept, $late] = self::keptNotes($children, array_filter($pairs), $nearest);
        // Where every opener stays bare, the bare parse reports none, and the rounds place the escapes of the others.
        if ($kept === 0 || !$late) {
            return null;
        }
        $form = new self($children, $bare, $kept);
        $form->read();

        return $form;
    }

    /**
     * The texts whose bracket escapes the form decides anew.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function texts(): array
    {
        return array_values(array_filter($this->children, static fn (Node $child): bool => $child->kind === NodeType::Text));
    }

    public static function isMark(string $char): bool
    {
        return $char === Atom::OPEN || $char === Atom::CLOSE || $char === Atom::CARET;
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
    private static function keptNotes(array $children, array $pairs, bool $nearest): array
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

    private function read(): void
    {
        foreach ($this->children as $index => $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            for ($at = strcspn($value, '[]'), $n = strlen($value); $at < $n; $at += 1 + strcspn($value, '[]', $at + 1)) {
                if ($value[$at] === Atom::OPEN) {
                    $this->push($child, $value, $at);
                } else {
                    $this->close($child, $value, $at, $this->children[$index + 1] ?? null);
                }
            }
        }
    }

    private function push(Node $text, string $value, int $at): void
    {
        $stays = isset($this->bare[spl_object_id($text)][$at]);
        // C2-W-088: the opener of a kind is the first character of each run.
        if ($stays || ($at > 0 && $value[$at - 1] === Atom::OPEN)) {
            $this->open[] = $stays;
        } else {
            $this->escapes[] = new Escape($text, $at);
        }
    }

    private function close(Node $text, string $value, int $at, ?Node $next): void
    {
        if ($this->open === []) {
            return;
        }
        $isNote = $this->open[array_key_last($this->open)];
        if (!$isNote) {
            array_pop($this->open);
        }
        if ($isNote || self::takesNext($value, $at, $next)) {
            $this->escapes[] = new Escape($text, $at);
        }
    }

    /**
     * Whether a bracket pair that ends at `$at` would take what follows as its tail, label or attributes.
     */
    private static function takesNext(string $value, int $at, ?Node $next): bool
    {
        if ($at + 1 < strlen($value)) {
            return str_contains('([{', $value[$at + 1]);
        }

        return $next !== null && isset(Position::BRACKETED[$next->type]);
    }

    private static function isLabel(Node $node): bool
    {
        return $node->kind === NodeType::Link && in_array($node->field('refForm'), ['collapsed', 'shortcut'], true);
    }

    private static function holdsBracket(Node $node): bool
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
    private static function holdsNoteEscape(WriterState $w, Node $leaf): bool
    {
        foreach (Compare::textsBelow($leaf) as $text) {
            foreach ($w->escapesOf($text) as $at) {
                if (self::isMark($text->value[$at] ?? '')) {
                    return true;
                }
            }
        }

        return false;
    }
}
